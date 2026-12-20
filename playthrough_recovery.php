<?php
// A game response can affect only the exact automatic copy offered with this load.
require_once __DIR__ . '/lib/playthrough_switching.php';
require_once __DIR__ . '/lib/playthrough_transfer.php';

// Merge only the history pruned by init. Keep the original timestamps in the protected copy.
function restoreRollbackHistory($conn, string $schema, array $offer): void {
    $target = (int)($offer['target'] ?? 0);
    if ($target < 1 || !preg_match('/^chim_profile_save_[a-f0-9]{16}$/D', $schema)) {
        throw new RuntimeException('Invalid recovery source.');
    }
    if (pg_fetch_result(pth_query($conn, "SELECT pg_try_advisory_xact_lock(hashtext('chim_rollback_history'))"), 0, 0) !== 't') {
        throw new RuntimeException('Another save is loading.');
    }
    $load = pg_fetch_assoc(pth_query($conn,
        "SELECT rowid,gamets FROM public.eventlog WHERE type IN ('init','playerdied') ORDER BY rowid DESC LIMIT 1"));
    if (!$load || $load['rowid'] !== ($offer['load_rowid'] ?? null) || (int)$load['gamets'] !== $target) {
        throw new RuntimeException('Another save has loaded.');
    }

    // The same save can report a slightly different clock on reload. Allow one game minute
    // of drift and keep the original ordering without advancing the rollback clock.
    $end = max(0, $target - 6945);
    $lastTs = (int)pg_fetch_result(pth_query($conn, 'SELECT MAX(ts) FROM public.eventlog WHERE gamets>0'), 0, 0);
    // The prompt crops dialogue covered by summaries. All tables must share one timeline.
    pth_query($conn, "CREATE TEMP TABLE recovery_clock ON COMMIT DROP AS
        SELECT original, GREATEST(0, $2::bigint + 1 - row_number() OVER (ORDER BY original DESC)) AS mapped
        FROM (SELECT gamets AS original FROM $schema.eventlog WHERE gamets >= $1
              UNION SELECT gamets FROM $schema.speech WHERE gamets >= $1
              UNION SELECT gamets FROM $schema.diarylog WHERE gamets >= $1
              UNION SELECT gamets FROM $schema.memory WHERE gamets > $1
              UNION SELECT gamets_truncated FROM $schema.memory_summary WHERE gamets_truncated > $1) times",
        [$target, $end]);
    pth_query($conn, 'ANALYZE pg_temp.recovery_clock');
    foreach (['eventlog', 'speech', 'diarylog', 'memory', 'memory_summary'] as $table) {
        $clock = $table === 'memory_summary' ? 'gamets_truncated' : 'gamets';
        $cutoff = in_array($table, ['memory','memory_summary'], true) ? '>' : '>=';
        $filter = "s.$clock $cutoff $1";
        if ($table === 'eventlog') {
            // A cancelled stream may close before the client receives the ID to abort.
            // Keep legacy lines, but require playback evidence for identified in-flight chat.
            $filter .= " AND (s.type IN ('inputtext','inputtext_s','ginputtext','ginputtext_s',
                'narrator_inputtext','chat_background','innerchat') OR
                (s.type='chat' AND (COALESCE(s.delivery_state,'spoken')='spoken' OR
                    (s.delivery_state='emitted' AND (COALESCE(s.utterance_id,'')='' OR
                        s.utterance_id IN (SELECT utterance_id FROM $schema.speech WHERE gamets >= $1))))))";
        }
        $columns = $values = [];
        foreach (ptx_columns($conn, 'public', $table) as $column) {
            if ($column['generated'] !== '') continue;
            $name = $column['name'];
            $columns[] = $quoted = pg_escape_identifier($conn, $name);
            $values[] = match ($name) {
                $clock => 'c.mapped',
                'ts' => $table === 'diarylog' ? 's.ts' : "CASE WHEN s.ts > $lastTs THEN $lastTs ELSE s.ts END",
                'dynamic_profile_pending' => 'false',
                default => "s.$quoted",
            };
        }
        // init deletes rows without resetting sequences. Reuse their IDs for diary and
        // summary references. Any conflicting write aborts the whole decision.
        pth_query($conn, "INSERT INTO public.$table (" . implode(',', $columns) . ")
            SELECT " . implode(',', $values) . " FROM $schema.$table s
            JOIN pg_temp.recovery_clock c ON c.original=s.$clock WHERE $filter", [$target]);
    }
}

header('Content-Type: application/json');
header('Cache-Control: no-store');
$conn = null;
$locked = false;
try {
    $session = $_SERVER['HTTP_X_CHIM_PLAYTHROUGH'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || isset($_SERVER['HTTP_ORIGIN'])
        || $session === '' || $session === 'blocked'
        || !str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        http_response_code(403);
        throw new InvalidArgumentException('A game-client request is required.');
    }
    $raw = file_get_contents('php://input', false, null, 0, 1025);
    $input = strlen($raw) <= 1024 ? json_decode($raw, true, 4) : null;
    $ticket = $input['ticket'] ?? null;
    $decision = $input['decision'] ?? null;
    if (!is_string($ticket) || !preg_match('/^[a-f0-9]{32}$/D', $ticket)
        || !in_array($decision, ['keep','delete'], true)) {
        http_response_code(400);
        throw new InvalidArgumentException('Invalid recovery decision.');
    }

    ptr_runtime_enter();
    $conn = ptp_connect();
    if (!$conn || !($locked = ptr_lock($conn))) throw new RuntimeException('Playthrough busy.');
    pas_guard($conn, true);
    $offer = ptr_read($conn, 'PLAYTHROUGH_RECOVERY_OFFER', []);
    if (($offer['expires'] ?? 0) <= time() || !hash_equals($offer['proof'] ?? '', hash('sha256', $ticket . ':' . $session))) {
        throw new RuntimeException('The recovery offer has expired.');
    }
    $id = $offer['saved_id'];
    if ($decision === 'delete') {
        // The manager rechecks both revisions and ownership under its own transaction.
        pth_delete($conn, ['profile_id'=>$id, 'delete_confirmation'=>$input['confirmation'] ?? '',
            'expected_token'=>$offer['expected_token'], 'delete_token'=>$offer['delete_token']]);
    } else {
        pth_query($conn, 'BEGIN');
        pth_query($conn, "SET LOCAL lock_timeout='2s'");
        $source = pg_fetch_assoc(pth_query($conn,
            'SELECT schema_name FROM chim_meta.playthrough_profiles WHERE id=$1 FOR UPDATE', [$id]));
        $home = pth_state($conn);
        $copy = array_column($home['playthroughs'], null, 'id')[$id] ?? null;
        if (!$copy || !$copy['can_delete'] || $copy['kind'] !== 'dragon_break'
            || !hash_equals($offer['expected_token'], $home['token']) || !hash_equals($offer['delete_token'], $copy['delete_token'])) {
            throw new RuntimeException('The recovery copy changed.');
        }
        restoreRollbackHistory($conn, $source['schema_name'], $offer);
        pth_query($conn, 'UPDATE chim_meta.playthrough_profiles SET retention_pinned=true WHERE id=$1', [$id]);
        ptr_write($conn, 'PLAYTHROUGH_RECOVERY_OFFER', []);
        pth_query($conn, 'COMMIT');
    }
    echo json_encode(['ok'=>true, 'decision'=>$decision, 'restored'=>$decision === 'keep']);
} catch (Throwable $error) {
    if ($conn && pg_transaction_status($conn) !== PGSQL_TRANSACTION_IDLE) @pg_query($conn,'ROLLBACK');
    if (http_response_code() < 400) http_response_code(409);
    echo json_encode(['ok'=>false, 'error'=>'Check the recovery copy in Playthrough Saves.']);
} finally {
    if ($locked) ptr_unlock($conn);
    if ($conn) pg_close($conn);
}
