<?php
// A game response can affect only the exact automatic copy offered with this load.
require_once __DIR__ . '/lib/playthrough_switching.php';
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
        pth_query($conn, 'SELECT id FROM chim_meta.playthrough_profiles WHERE id=$1 FOR UPDATE', [$id]);
        $home = pth_state($conn);
        $copy = array_column($home['playthroughs'], null, 'id')[$id] ?? null;
        if (!$copy || !$copy['can_delete'] || $copy['kind'] !== 'dragon_break'
            || !hash_equals($offer['expected_token'], $home['token']) || !hash_equals($offer['delete_token'], $copy['delete_token'])) {
            throw new RuntimeException('The recovery copy changed.');
        }
        pth_query($conn, 'UPDATE chim_meta.playthrough_profiles SET retention_pinned=true WHERE id=$1', [$id]);
        ptr_write($conn, 'PLAYTHROUGH_RECOVERY_OFFER', []);
        pth_query($conn, 'COMMIT');
    }
    echo json_encode(['ok'=>true, 'decision'=>$decision]);
} catch (Throwable $error) {
    if ($conn && pg_transaction_status($conn) !== PGSQL_TRANSACTION_IDLE) @pg_query($conn,'ROLLBACK');
    if (http_response_code() < 400) http_response_code(409);
    echo json_encode(['ok'=>false, 'error'=>'Check the recovery copy in Playthrough Saves.']);
} finally {
    if ($locked) ptr_unlock($conn);
    if ($conn) pg_close($conn);
}
