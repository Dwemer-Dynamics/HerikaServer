<?php

// The scheduler and compactor must agree on which original batches are due.
const CHIM_DUE_MEMORY_SQL = "summary IS NULL AND source_rowid IS NULL
    AND (scope IS NULL OR scope='global') AND classifier IN ('dialogue','diary')
    AND (summary_retry_at IS NULL OR summary_retry_at <= now())";

function chimMemorySummarySchemaReady($db): bool
{
    $row = $db->fetchOne("SELECT count(*) AS columns_found FROM pg_attribute
        WHERE attrelid=to_regclass('public.memory_summary') AND NOT attisdropped
          AND attname IN ('source_rowid','summary_failures','summary_retry_at')");
    return (int)($row['columns_found'] ?? 0) === 3;
}

// A stale response must never delay a completed, edited or replaced source.
function chimDeferMemorySummary($db, array $source): void
{
    $retry = $db->fetchOne("UPDATE memory_summary
        SET summary_failures=summary_failures+1,
            summary_retry_at=now()+CASE summary_failures
                WHEN 0 THEN interval '1 minute'
                WHEN 1 THEN interval '5 minutes'
                WHEN 2 THEN interval '30 minutes'
                ELSE interval '6 hours' END
        WHERE rowid=$1 AND packed_message IS NOT DISTINCT FROM $2 AND uid=$3
          AND gamets_truncated=$4 AND classifier=$5 AND " . CHIM_DUE_MEMORY_SQL . "
        RETURNING summary_failures, summary_retry_at",
        [$source['rowid'], $source['packed_message'], $source['uid'], $source['gamets_truncated'], $source['classifier']]);
    if ($retry) {
        Logger::warn("Memory summary failed for source {$source['rowid']} (attempt {$retry['summary_failures']}); retry after {$retry['summary_retry_at']}.");
        if (intval($retry['summary_failures']) === 5) {
            Logger::warn("Memory summary source {$source['rowid']} has failed 5 times; once newer summaries succeed, NPC memories continue past it.");
        }
    }
}

// Reject incomplete structured output as a whole; legacy custom prompts may still return one record.
function chimParseMemoryEpisodes($buffer): array
{
    if (!is_string($buffer) || strlen($buffer) > 131072) return [];
    $text = trim($buffer);
    if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/iD', $text, $match)) {
        $text = trim($match[1]);
    }
    if ($text === '') return [];
    $structured = in_array($text[0], ['{', '[', '`'], true);
    if ($structured) {
        $decoded = json_decode($text, true);
        if (!is_array($decoded) || !isset($decoded['memories']) || !is_array($decoded['memories'])
            || !array_is_list($decoded['memories']) || count($decoded['memories']) < 1
            || count($decoded['memories']) > 12) return [];
        $episodes = [];
        foreach ($decoded['memories'] as $entry) {
            if (!is_array($entry) || !isset($entry['summary'], $entry['tags'])
                || !is_string($entry['summary']) || !is_array($entry['tags'])
                || !array_is_list($entry['tags']) || count($entry['tags']) > 24) return [];
            $body = trim($entry['summary']);
            if ($body === '' || strlen($body) > 16384 || preg_match('/#(?:Summary|Tags):/i', $body)) return [];
            $tags = [];
            foreach ($entry['tags'] as $tag) {
                if (!is_string($tag) || strlen($tag) > 128) return [];
                $tag = preg_replace('/[^\p{L}\p{N}_]/u', '', $tag);
                if ($tag === null || $tag === '') return [];
                $tags[] = '#' . $tag;
            }
            $tags = array_values(array_unique($tags));
            $episodes[] = ['summary' => '#Summary: ' . $body . "\n\n#Tags: " . implode(' ', $tags),
                'tags' => implode(' ', $tags)];
        }
        return $episodes;
    }
    // Require the established marker so error prose and JSON wrapped in commentary stay retryable.
    $text = str_replace('**', '', $text);
    if (!preg_match('/^#Summary:/i', $text)) return [];
    $parts = preg_split('/#Tags:/i', substr($text, 9), 2);
    $body = trim($parts[0]);
    if ($body === '' || preg_match('/^[{\[`]/', $body)) return [];
    return [['summary' => $text, 'tags' => trim($parts[1] ?? '')]];
}

// One statement atomically claims an unfinished bucket and inserts every sibling.
// The conditional UPDATE serializes concurrent writers; a completed source cannot be duplicated.
function chimSaveMemoryEpisodes($db, array $source, array $episodes): bool
{
    if (!$episodes) return false;
    // A blank summary would leave the source due forever, so treat it as a failed attempt.
    foreach ($episodes as $episode) {
        if (!is_string($episode['summary'] ?? null) || trim($episode['summary']) === '') return false;
    }
    try {
        $saved = $db->fetchOne("WITH episodes AS (
                SELECT episode->>'summary' AS summary, episode->>'tags' AS tags, position
                FROM jsonb_array_elements($1::jsonb) WITH ORDINALITY AS item(episode,position)
            ), canonical AS (
                UPDATE memory_summary ms SET summary=e.summary, tags=e.tags,
                    summary_failures=0, summary_retry_at=NULL,
                    scope=COALESCE(ms.scope,'global'),
                    native_vec=setweight(to_tsvector(e.tags),'A') || setweight(to_tsvector(e.summary),'B')
                FROM episodes e WHERE e.position=1 AND ms.rowid=$2 AND ms.summary IS NULL
                    AND ms.source_rowid IS NULL AND ms.packed_message IS NOT DISTINCT FROM $3
                    AND ms.uid=$4 AND ms.gamets_truncated=$5
                    AND ms.classifier=$6 AND COALESCE(ms.scope,'global')=COALESCE($7,'global')
                RETURNING ms.*
            ), siblings AS (
                INSERT INTO memory_summary
                    (gamets_truncated,n,packed_message,summary,classifier,uid,companions,scope,tags,native_vec,source_rowid)
                SELECT c.gamets_truncated,0,NULL,e.summary,c.classifier,c.uid,c.companions,c.scope,e.tags,
                    setweight(to_tsvector(e.tags),'A') || setweight(to_tsvector(e.summary),'B'),c.rowid
                FROM canonical c CROSS JOIN episodes e WHERE e.position>1 ORDER BY e.position
                RETURNING rowid
            ) SELECT rowid, (SELECT count(*) FROM siblings)+1 AS episode_count FROM canonical",
            [json_encode($episodes, JSON_THROW_ON_ERROR), intval($source['rowid']), $source['packed_message'],
                $source['uid'], $source['gamets_truncated'], $source['classifier'], $source['scope'] ?? null]);
    } catch (Throwable $e) {
        Logger::warn('Memory episode save failed; source remains retryable.');
        return false;
    }
    if (empty($saved['rowid']) || intval($saved['episode_count']) !== count($episodes)) return false;
    // The first success after an outage retries older long-failing batches now, once, rather than up to
    // 6 hours later, so NPC memories do not move past batches that only failed because summaries were down.
    if ($source['classifier'] === 'dialogue') {
        $db->fetchOne("UPDATE memory_summary p SET summary_retry_at=now()
            WHERE p.summary IS NULL AND p.source_rowid IS NULL AND p.classifier='dialogue'
              AND p.summary_failures >= 5 AND p.summary_retry_at > now() AND p.gamets_truncated < $1
              AND NOT EXISTS (SELECT 1 FROM memory_summary s WHERE s.summary IS NOT NULL AND s.source_rowid IS NULL
                  AND s.classifier='dialogue' AND s.rowid <> $2 AND s.gamets_truncated > p.gamets_truncated)",
            [intval($source['gamets_truncated']), intval($source['rowid'])]);
    }
    return true;
}
