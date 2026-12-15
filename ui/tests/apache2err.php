<?php
// CHIM Server Logs: read-only viewer for this server's own log/ files.
// Ported from the DwemerDistro log viewer; only fixed server-side paths are read.
error_reporting(E_ERROR);

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Turns a log source id into a safe HTML id fragment.
function sanitizeId(string $value): string
{
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9_]+/', '_', $value) ?? $value;
    $value = trim($value, '_');
    return $value === '' ? 'log' : $value;
}

// Reads the last $lines lines of a file backwards in chunks, so large logs stay cheap.
function tailFile(string $filepath, int $lines = 6000): array
{
    if (!is_file($filepath) || !is_readable($filepath)) {
        return [];
    }

    $file = @fopen($filepath, 'r');
    if (!$file) {
        return [];
    }

    $bufferSize = 4096;
    $output = [];
    $chunk = '';

    fseek($file, 0, SEEK_END);
    $position = ftell($file);
    if ($position === false) {
        fclose($file);
        return [];
    }

    while ($position > 0 && count($output) < $lines) {
        $readLength = min($position, $bufferSize);
        $position -= $readLength;
        fseek($file, $position);
        $chunk = fread($file, $readLength) . $chunk;

        while (($newlinePos = strrpos($chunk, "\n")) !== false && count($output) < $lines) {
            $line = rtrim(substr($chunk, $newlinePos + 1), "\r\n");
            array_unshift($output, $line);
            $chunk = substr($chunk, 0, $newlinePos);
        }
    }

    $chunk = rtrim($chunk, "\r\n");
    if ($chunk !== '' && count($output) < $lines) {
        array_unshift($output, $chunk);
    }

    fclose($file);
    return $output;
}

function normalizeLogLevel(string $value): string
{
    $level = strtolower(trim($value));
    if ($level === '') {
        return '';
    }

    $map = [
        'warning' => 'warn',
        'warn' => 'warn',
        'notice' => 'info',
        'information' => 'info',
        'info' => 'info',
        'debug' => 'debug',
        'trace' => 'trace',
        'critical' => 'error',
        'crit' => 'error',
        'fatal' => 'error',
        'alert' => 'error',
        'emerg' => 'error',
        'emergency' => 'error',
        'error' => 'error',
    ];

    return $map[$level] ?? '';
}

// True when a whole line is just a level word, as some loggers print it on its own line.
function isStandaloneLevelToken(string $value): bool
{
    return preg_match('/^(TRACE|DEBUG|INFO|WARN(?:ING)?|ERROR|CRIT(?:ICAL)?|FATAL)$/i', trim($value)) === 1;
}

function normalizePhpSeverity(string $value): string
{
    $severity = strtolower(trim($value));
    if ($severity === '') {
        return '';
    }
    if (str_contains($severity, 'fatal') || str_contains($severity, 'parse') || str_contains($severity, 'error')) {
        return 'error';
    }
    if (str_contains($severity, 'warning') || str_contains($severity, 'deprecated')) {
        return 'warn';
    }
    if (str_contains($severity, 'notice') || str_contains($severity, 'strict')) {
        return 'info';
    }
    return normalizeLogLevel($severity);
}

// Recognises the first line of a log entry (bracketed, PHP or ISO timestamp formats) and returns its parts.
function parseStructuredStartLine(string $line): ?array
{
    $timestamp = '';
    $level = '';
    $message = $line;

    if (preg_match('/^\[(.*?)\]\s+\[(TRACE|DEBUG|INFO|WARN|WARNING|ERROR)\]\s*(.*)$/i', $line, $matches) === 1) {
        $timestamp = trim($matches[1]);
        $level = normalizeLogLevel($matches[2]);
        $message = trim($matches[3]);
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (
        preg_match(
            '/^\[(\d{2}-[A-Za-z]{3}-\d{4}\s+\d{2}:\d{2}:\d{2}(?:\s+(?:UTC|Z|[+\-]\d{2}:?\d{2}|[A-Z]{2,5}))?)\]\s+PHP\s+([^:]+):\s*(.*)$/i',
            $line,
            $matches
        ) === 1
    ) {
        $timestamp = trim($matches[1]);
        $phpSeverity = trim($matches[2]);
        $level = normalizePhpSeverity($phpSeverity);
        $phpMessage = trim($matches[3]);
        $message = 'PHP ' . $phpSeverity . ':';
        if ($phpMessage !== '') {
            $message .= ' ' . $phpMessage;
        }
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message,
        ];
    }

    if (preg_match('/^\[([^\]]+)\]\s+\[([^\]]+)\](?:\s+\[[^\]]+\])?\s*(.*)$/', $line, $matches) === 1) {
        $timestamp = trim($matches[1]);
        $token = trim($matches[2]);
        $parts = explode(':', strtolower($token));
        $levelToken = trim(end($parts) ?: $token);
        $level = normalizeLogLevel($levelToken);
        $message = trim($matches[3]);
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (preg_match('/^\[([A-Za-z][^\]]*)\]\s*(.*)$/', $line, $matches) === 1) {
        $token = trim($matches[1]);
        $message = trim($matches[2]);
        $level = normalizeLogLevel($token);

        if ($level === '') {
            $message = '[' . $token . ']' . ($message !== '' ? ' ' . $message : '');
        }

        return [
            'timestamp' => '',
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (
        preg_match(
            '/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:\s*(?:UTC|Z|[+\-]\d{2}:?\d{2}|[A-Z]{2,5}))?)\s+(TRACE|DEBUG|INFO|WARN(?:ING)?|ERROR|CRIT(?:ICAL)?|FATAL)\b\s*(.*)$/i',
            $line,
            $matches
        ) === 1
    ) {
        $timestamp = trim($matches[1]);
        $level = normalizeLogLevel($matches[2]);
        $message = trim($matches[3]);
        return [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message === '' ? $line : $message,
        ];
    }

    if (
        preg_match(
            '/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:\s*(?:UTC|Z|[+\-]\d{2}:?\d{2}|[A-Z]{2,5}))?)$/i',
            $line,
            $matches
        ) === 1
    ) {
        return [
            'timestamp' => trim($matches[1]),
            'level' => '',
            'message' => '',
        ];
    }

    return null;
}

// Groups raw lines into entries, folding continuation lines into the entry they belong to.
function parseStructuredLogEntries(array $lines): array
{
    $entries = [];

    foreach ($lines as $line) {
        $line = trim(strval($line));
        if ($line === '') {
            continue;
        }

        $startEntry = parseStructuredStartLine($line);
        if ($startEntry !== null) {
            $entries[] = $startEntry;
            continue;
        }

        $lastIndex = count($entries) - 1;
        if ($lastIndex >= 0) {
            if ($entries[$lastIndex]['level'] === '' && isStandaloneLevelToken($line)) {
                $entries[$lastIndex]['level'] = normalizeLogLevel($line);
                continue;
            }

            if ($entries[$lastIndex]['timestamp'] !== '' || $entries[$lastIndex]['level'] !== '') {
                $entries[$lastIndex]['message'] = $entries[$lastIndex]['message'] === ''
                    ? $line
                    : ($entries[$lastIndex]['message'] . "\n" . $line);
                continue;
            }
        }

        $level = '';
        if (preg_match('/\b(TRACE|DEBUG|INFO|WARN(?:ING)?|ERROR|CRIT(?:ICAL)?|FATAL)\b/i', $line, $matches) === 1) {
            $level = normalizeLogLevel($matches[1]);
        }

        $entries[] = [
            'timestamp' => '',
            'level' => $level,
            'message' => $line,
        ];
    }

    return $entries;
}

// Converts a log timestamp to UTC ISO 8601 so the browser can show UTC or local time.
function timestampToIso8601(string $timestamp): ?string
{
    $value = trim($timestamp);
    if ($value === '') {
        return null;
    }

    $timezoneName = date_default_timezone_get();
    $tz = new DateTimeZone($timezoneName !== '' ? $timezoneName : 'UTC');
    $formats = [
        'Y-m-d H:i:s.u',
        'Y-m-d H:i:s',
        'd-M-Y H:i:s T',
        'd-M-Y H:i:s',
        'Y-m-d\TH:i:s.uP',
        'Y-m-d\TH:i:sP',
        'D M d H:i:s.u Y',
        'D M d H:i:s Y',
        DateTime::RFC3339,
        DateTime::ATOM,
    ];

    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value, $tz);
        if ($dt instanceof DateTime) {
            $dt->setTimezone(new DateTimeZone('UTC'));
            return $dt->format(DateTime::ATOM);
        }
    }

    $parsed = strtotime($value);
    if ($parsed !== false) {
        $dt = new DateTime('@' . strval($parsed));
        $dt->setTimezone(new DateTimeZone('UTC'));
        return $dt->format(DateTime::ATOM);
    }

    return null;
}

function normalizeLlmNpcName(string $value): string
{
    $name = trim(strip_tags($value));
    if ($name === '') {
        return '';
    }

    $name = preg_replace('/\s+/', ' ', $name) ?? $name;
    $name = trim(stripcslashes($name), " \t\n\r\0\x0B\"',");

    if ($name === '' || strtoupper($name) === '#HERIKA_NAME#') {
        return '';
    }

    return $name;
}

function extractFirstLlmNpcMatch(string $content, array $patterns): string
{
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $content, $matches) !== 1) {
            continue;
        }

        $name = normalizeLlmNpcName(strval($matches[1] ?? ''));
        if ($name !== '') {
            return $name;
        }
    }

    return '';
}

// Finds the NPC a logged LLM request or response was for, used as the block title.
function extractLlmNpcName(string $content, string $mode): string
{
    $sharedPatterns = [
        '/<npc_name>\s*([^<]+?)\s*<\/npc_name>/i',
        '/\bNPC:\s*([^\r\n<]+?)\s*(?:\r?\n|$)/',
    ];

    $mode = strtolower(trim($mode));
    if ($mode === 'llm_output') {
        return extractFirstLlmNpcMatch($content, array_merge([
            "/'npc_name'\\s*=>\\s*'((?:\\\\.|[^'])+)'/",
            '/"npc_name"\s*:\s*"((?:\\\\.|[^"])*)"/',
            '/"character"\s*:\s*"((?:\\\\.|[^"])*)"/',
            "/'character'\\s*=>\\s*'((?:\\\\.|[^'])+)'/",
        ], $sharedPatterns));
    }

    return extractFirstLlmNpcMatch($content, array_merge([
        "/'npc_name'\\s*=>\\s*'((?:\\\\.|[^'])+)'/",
        '/\bDialogue turn for ([^.\r\n]+)\./i',
        '/\bYou are ([^,\r\n]+), you live in Skyrim\b/i',
        '/\bYou are ([^,\r\n]+) in a Skyrim adventure\b/i',
        '/\bYou are ([^,\r\n]+), a character in the Universe of Skyrim\b/i',
        '/-\s*You are ([^,\r\n]+), a product of a consciousness\b/i',
    ], $sharedPatterns));
}

function buildLlmTimeValueHtml(string $timestamp): string
{
    $timestamp = trim($timestamp);
    if ($timestamp === '') {
        return '<span class="time-value">Unknown time</span>';
    }

    $iso = timestampToIso8601($timestamp);
    if ($iso !== null) {
        return '<span class="time-value" data-utc="' . h($iso) . '" data-timezone-label="UTC">' . h($timestamp) . ' UTC</span>';
    }

    return '<span class="time-value">' . h($timestamp) . '</span>';
}

function buildLlmSummaryTimeRangeHtml(string $startTime, string $endTime = ''): string
{
    $html = buildLlmTimeValueHtml($startTime);
    if (trim($endTime) !== '') {
        $html .= '<span class="time-separator">&rarr;</span>';
        $html .= buildLlmTimeValueHtml($endTime);
    }

    return $html;
}

// Splits context_sent_to_llm logs into timestamped prompt blocks, newest first.
function parseLlmContextBlocks(array $lines): array
{
    $blocks = [];
    $currentTimestamp = '';
    $currentContentLines = [];
    $inPayload = false;

    $pushBlock = static function (string $timestamp, array $contentLines) use (&$blocks): void {
        $content = rtrim(implode("\n", $contentLines), "\r\n");
        if ($timestamp === '' || $content === '') {
            return;
        }
        $blocks[] = [
            'timestamp' => $timestamp,
            'content' => $content,
            'npc_name' => extractLlmNpcName($content, 'llm_context'),
        ];
    };

    foreach ($lines as $rawLine) {
        $line = rtrim(strval($rawLine), "\r\n");
        $trimmed = trim($line);

        if ($trimmed === '=') {
            if ($currentTimestamp === '') {
                continue;
            }
            if (!$inPayload) {
                $inPayload = true;
                continue;
            }

            $pushBlock($currentTimestamp, $currentContentLines);
            $currentTimestamp = '';
            $currentContentLines = [];
            $inPayload = false;
            continue;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+\-]\d{2}:\d{2})$/', $trimmed) === 1) {
            if ($currentTimestamp !== '' && !empty($currentContentLines)) {
                $pushBlock($currentTimestamp, $currentContentLines);
            }
            $currentTimestamp = $trimmed;
            $currentContentLines = [];
            $inPayload = false;
            continue;
        }

        if ($currentTimestamp !== '' && $inPayload) {
            $currentContentLines[] = $line;
        }
    }

    if ($currentTimestamp !== '' && !empty($currentContentLines)) {
        $pushBlock($currentTimestamp, $currentContentLines);
    }

    usort($blocks, static function (array $a, array $b): int {
        $aTime = strtotime(strval($a['timestamp'] ?? '')) ?: 0;
        $bTime = strtotime(strval($b['timestamp'] ?? '')) ?: 0;
        return $bTime <=> $aTime;
    });

    return $blocks;
}

// Splits output_from_llm.log into START/END response blocks, newest first.
function parseLlmOutputBlocks(array $lines): array
{
    $blocks = [];
    $currentBlock = null;
    $inBlock = false;
    $timestampPattern = '\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+\-]\d{2}:\d{2})';

    $pushBlock = static function (?array $block) use (&$blocks): void {
        if (!is_array($block)) {
            return;
        }
        $content = $block['content'] ?? [];
        if (!is_array($content) || count($content) === 0) {
            return;
        }
        $contentText = trim(implode("\n", array_map('strval', $content)), "\r\n");
        if ($contentText === '') {
            return;
        }
        $block['npc_name'] = extractLlmNpcName($contentText, 'llm_output');
        $blocks[] = $block;
    };

    foreach ($lines as $rawLine) {
        $line = rtrim(strval($rawLine), "\r\n");
        $trimmed = trim($line);
        if ($trimmed === '' || $trimmed === '==') {
            continue;
        }

        if (preg_match('/^(?:==\s+)?(' . $timestampPattern . ')\s+START\b.*$/i', $trimmed, $matches) === 1) {
            if ($inBlock) {
                $pushBlock($currentBlock);
            }
            $currentBlock = [
                'start_time' => trim($matches[1]),
                'content' => [],
            ];
            $inBlock = true;
            continue;
        }

        if (preg_match('/^(?:==\s+)?(' . $timestampPattern . ')\s+END\b.*$/i', $trimmed, $matches) === 1) {
            if ($inBlock && is_array($currentBlock)) {
                $currentBlock['end_time'] = trim($matches[1]);
                $pushBlock($currentBlock);
            }
            $currentBlock = null;
            $inBlock = false;
            continue;
        }

        if ($inBlock && is_array($currentBlock)) {
            $currentBlock['content'][] = $line;
        }
    }

    if ($inBlock) {
        $pushBlock($currentBlock);
    }

    usort($blocks, static function (array $a, array $b): int {
        $aTime = strtotime(strval($a['start_time'] ?? '')) ?: 0;
        $bTime = strtotime(strval($b['start_time'] ?? '')) ?: 0;
        return $bTime <=> $aTime;
    });

    return $blocks;
}

// Renders one log card (filters, entries and its expand modal) for a fixed source.
function renderLogSection(array $source): void
{
    $id = sanitizeId(strval($source['id'] ?? 'log'));
    $title = strval($source['title'] ?? 'Log');
    $candidates = array_values(array_filter(array_map('strval', $source['candidates'] ?? []), static fn($item) => $item !== ''));
    $specialMode = strtolower(trim(strval($source['special'] ?? '')));
    $isLlmContextMode = $specialMode === 'llm_context';
    $isLlmOutputMode = $specialMode === 'llm_output';
    $isSpecialMode = $isLlmContextMode || $isLlmOutputMode;
    $isLlmContextFastMode = $isLlmContextMode && str_ends_with($id, 'llm_context_fast');
    $rawMode = !$isSpecialMode && !empty($source['raw']);

    $resolvedPath = '';
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            $resolvedPath = $candidate;
            break;
        }
    }
    $displayPath = $resolvedPath !== '' ? $resolvedPath : ($candidates[0] ?? '');
    $exists = $resolvedPath !== '';
    $readable = $exists && is_readable($resolvedPath);
    $fileSize = $exists ? intval(@filesize($resolvedPath)) : 0;
    $rawLines = [];
    $entries = [];
    $contextBlocks = [];
    $outputBlocks = [];

    if ($exists && $readable) {
        $rawLines = tailFile($resolvedPath, 6000);
        if ($isLlmContextMode) {
            $contextBlocks = parseLlmContextBlocks($rawLines);
        } elseif ($isLlmOutputMode) {
            $outputBlocks = parseLlmOutputBlocks($rawLines);
        } elseif (!$rawMode) {
            $entries = parseStructuredLogEntries($rawLines);
        }

        if (!$isSpecialMode) {
            if ($rawMode) {
                $rawLines = array_reverse($rawLines);
            } else {
                $entries = array_reverse($entries);
            }
        }
    }

    echo '<section class="log-section">';
    echo '<div class="section-header">';
    echo '<h2>' . h($title) . '</h2>';
    echo '<button class="expand-button" type="button" data-source="' . h($id) . '_container" data-modal="' . h($id) . '_modal" title="Expand">';
    echo '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M7 14H5v5h5v-2H7v-3zm-2-4h2V7h3V5H5v5zm12 7h-3v2h5v-5h-2v3zM14 5v2h3v3h2V5h-5z"/></svg>';
    echo '</button>';
    echo '</div>';
    echo '<div class="source-meta">Source: <code>' . h($displayPath !== '' ? $displayPath : 'Path unresolved') . '</code></div>';
    echo '<div class="search-container">';
    echo '<input class="search-input" type="text" placeholder="Search in ' . h($title) . '..." data-target="' . h($id) . '_container">';
    echo '</div>';

    if ($isSpecialMode) {
        echo '<div class="llm-section-controls">';
        echo '<button class="filter-btn llm-section-btn" type="button" data-target="' . h($id) . '_container" data-details-action="open">Open all</button>';
        echo '<button class="filter-btn llm-section-btn" type="button" data-target="' . h($id) . '_container" data-details-action="close">Collapse all</button>';
        echo '</div>';
    }

    if (!$rawMode && !$isSpecialMode) {
        echo '<div class="log-filter-container" id="' . h($id) . '_filters">';
        echo '<div class="filter-header">Filter by Level:</div>';
        echo '<div class="filter-controls">';
        echo '<button class="filter-btn filter-btn-sm" type="button" data-action="all" data-container="' . h($id) . '">All</button>';
        echo '<button class="filter-btn filter-btn-sm" type="button" data-action="none" data-container="' . h($id) . '">None</button>';
        echo '</div>';
        foreach (['error', 'warn', 'info', 'debug', 'trace'] as $level) {
            $checked = in_array($level, ['error', 'warn'], true) ? 'checked' : '';
            echo '<label class="filter-checkbox">';
            echo '<input type="checkbox" class="level-filter" data-container="' . h($id) . '" data-level="' . h($level) . '" ' . $checked . '>';
            echo '<span class="filter-badge ' . h($level) . '-badge">' . strtoupper($level) . ' <span class="level-count" id="' . h($id . '_' . $level . '_count') . '">0</span></span>';
            echo '</label>';
        }
        echo '</div>';
    }

    echo '<div class="log-container" id="' . h($id) . '_container" data-level-filter="' . (($rawMode || $isSpecialMode) ? '0' : '1') . '">';
    if (!$exists) {
        echo '<div class="info-message">Log file does not exist yet.';
        if (count($candidates) > 0) {
            echo '<div class="checked-paths">';
            echo '<span>Checked paths:</span>';
            foreach ($candidates as $path) {
                echo '<code>' . h($path) . '</code>';
            }
            echo '</div>';
        }
        echo '</div>';
    } elseif (!$readable) {
        echo '<div class="error-message">Log file is not readable: <code>' . h($resolvedPath) . '</code></div>';
    } elseif (($isLlmContextMode ? count($contextBlocks) : ($isLlmOutputMode ? count($outputBlocks) : ($rawMode ? count($rawLines) : count($entries)))) === 0) {
        echo '<div class="info-message">Log is empty (' . h(strval($fileSize)) . ' bytes).</div>';
    } else {
        if ($isLlmContextMode) {
            foreach ($contextBlocks as $block) {
                $timestamp = trim(strval($block['timestamp'] ?? ''));
                $content = trim(strval($block['content'] ?? ''));
                $npcName = trim(strval($block['npc_name'] ?? '')) ?: 'Unknown NPC';
                if ($content === '') {
                    continue;
                }

                echo '<details class="log-entry llm-block llm-collapsible">';
                echo '<summary class="llm-summary">';
                echo '<div class="llm-summary-main' . ($isLlmContextFastMode ? ' llm-summary-main-time-only' : '') . '">';
                if ($isLlmContextFastMode) {
                    echo '<div class="llm-summary-title llm-summary-title-time">' . buildLlmSummaryTimeRangeHtml($timestamp) . '</div>';
                } else {
                    echo '<div class="llm-summary-title">' . h($npcName) . '</div>';
                    echo '<div class="llm-summary-subtitle">' . buildLlmSummaryTimeRangeHtml($timestamp) . '</div>';
                }
                echo '</div>';
                echo '<span class="llm-summary-chevron" aria-hidden="true"></span>';
                echo '</summary>';
                echo '<div class="llm-block-body">';
                echo '<div class="llm-block-tools">';
                echo '<button type="button" class="copy-llm-btn" title="Copy to clipboard" aria-label="Copy log block">';
                echo '<svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M2.5 1A1.5 1.5 0 0 0 1 2.5v8A1.5 1.5 0 0 0 2.5 12H3V2.5A1.5 1.5 0 0 1 4.5 1h-2z"/><path d="M4.5 2A1.5 1.5 0 0 0 3 3.5v10A1.5 1.5 0 0 0 4.5 15h8a1.5 1.5 0 0 0 1.5-1.5v-10A1.5 1.5 0 0 0 12.5 2h-8zm0 1h8a.5.5 0 0 1 .5.5v10a.5.5 0 0 1-.5.5h-8a.5.5 0 0 1-.5-.5v-10a.5.5 0 0 1 .5-.5z"/></svg>';
                echo '</button>';
                echo '</div>';
                echo '<div class="log-message"><pre class="llm-content llm-copy-content">' . h($content) . '</pre></div>';
                echo '</div>';
                echo '</details>';
            }
        } elseif ($isLlmOutputMode) {
            foreach ($outputBlocks as $block) {
                $startTime = trim(strval($block['start_time'] ?? ''));
                $endTime = trim(strval($block['end_time'] ?? ''));
                $contentLines = $block['content'] ?? [];
                $npcName = trim(strval($block['npc_name'] ?? '')) ?: 'Unknown NPC';
                if (!is_array($contentLines) || count($contentLines) === 0) {
                    continue;
                }
                $content = trim(implode("\n", array_map('strval', $contentLines)), "\r\n");
                if ($content === '') {
                    continue;
                }

                echo '<details class="log-entry llm-block llm-output-block llm-collapsible">';
                echo '<summary class="llm-summary">';
                echo '<div class="llm-summary-main">';
                echo '<div class="llm-summary-title">' . h($npcName) . '</div>';
                echo '<div class="llm-summary-subtitle">' . buildLlmSummaryTimeRangeHtml($startTime, $endTime) . '</div>';
                echo '</div>';
                echo '<span class="llm-summary-chevron" aria-hidden="true"></span>';
                echo '</summary>';
                echo '<div class="llm-block-body">';
                echo '<div class="llm-block-tools">';
                echo '<button type="button" class="copy-llm-btn" title="Copy to clipboard" aria-label="Copy log block">';
                echo '<svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M2.5 1A1.5 1.5 0 0 0 1 2.5v8A1.5 1.5 0 0 0 2.5 12H3V2.5A1.5 1.5 0 0 1 4.5 1h-2z"/><path d="M4.5 2A1.5 1.5 0 0 0 3 3.5v10A1.5 1.5 0 0 0 4.5 15h8a1.5 1.5 0 0 0 1.5-1.5v-10A1.5 1.5 0 0 0 12.5 2h-8zm0 1h8a.5.5 0 0 1 .5.5v10a.5.5 0 0 1-.5.5h-8a.5.5 0 0 1-.5-.5v-10a.5.5 0 0 1 .5-.5z"/></svg>';
                echo '</button>';
                echo '</div>';
                echo '<div class="log-message llm-output-message">';
                foreach ($contentLines as $line) {
                    $lineText = trim(strval($line));
                    if ($lineText === '') {
                        continue;
                    }
                    echo '<div class="llm-output-line llm-copy-content">' . h($lineText) . '</div>';
                }
                echo '</div>';
                echo '</div>';
                echo '</details>';
            }
        } elseif ($rawMode) {
            foreach ($rawLines as $line) {
                $text = strval($line);
                if ($text === '') {
                    $text = ' ';
                }
                echo '<div class="log-entry raw-entry">';
                echo '<div class="log-message raw-line">' . h($text) . '</div>';
                echo '</div>';
            }
        } else {
            foreach ($entries as $entry) {
                $timestamp = trim(strval($entry['timestamp'] ?? ''));
                $level = trim(strval($entry['level'] ?? ''));
                $message = strval($entry['message'] ?? '');

                $classes = 'log-entry';
                $levelAttr = '';
                if ($level !== '') {
                    $classes .= ' ' . $level . '-level';
                    $levelAttr = ' data-level="' . h($level) . '"';
                }

                echo '<div class="' . h($classes) . '"' . $levelAttr . '>';
                if ($timestamp !== '') {
                    $iso = timestampToIso8601($timestamp);
                    if ($iso !== null) {
                        echo '<div class="timestamp" data-utc="' . h($iso) . '" data-timezone-label="UTC">' . h($timestamp) . ' UTC</div>';
                    } else {
                        echo '<div class="timestamp">' . h($timestamp) . '</div>';
                    }
                }
                if ($level !== '') {
                    echo '<div class="log-level">' . h(strtoupper($level)) . '</div>';
                }
                echo '<div class="log-message">' . h($message) . '</div>';
                echo '</div>';
            }
        }
    }
    echo '</div>';
    echo '</section>';

    echo '<div id="' . h($id) . '_modal" class="log-modal">';
    echo '<div class="log-modal-content">';
    echo '<div class="log-modal-header">';
    echo '<h2 class="log-modal-title">' . h($title) . '</h2>';
    echo '<button class="close-modal" type="button" data-close-modal="' . h($id) . '_modal">&times;</button>';
    echo '</div>';
    echo '<div class="modal-search-container">';
    echo '<input type="text" class="modal-search-input" placeholder="Search in ' . h($title) . '..." data-target="' . h($id) . '_modal_content">';
    echo '</div>';
    echo '<div class="log-modal-body"><div id="' . h($id) . '_modal_content"></div></div>';
    echo '</div>';
    echo '</div>';
}


$serverLogDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR;
$serverLogPaths = static fn(string ...$filenames): array => array_map(
    static fn(string $filename): string => $serverLogDir . $filename,
    $filenames
);

$chimLogSources = [
    [
        'id' => 'chim_apache_error',
        'title' => 'Apache Logs (apache_error.log)',
        'candidates' => $serverLogPaths('apache_error.log'),
    ],
    [
        'id' => 'chim_core',
        'title' => 'CHIM Log (chim.log)',
        'candidates' => $serverLogPaths('chim.log'),
    ],
    [
        'id' => 'chim_llm_output',
        'title' => 'LLM Output (output_from_llm.log)',
        'special' => 'llm_output',
        'candidates' => $serverLogPaths('output_from_llm.log'),
    ],
    [
        'id' => 'chim_llm_context',
        'title' => 'LLM Context (context_sent_to_llm.log)',
        'special' => 'llm_context',
        'candidates' => $serverLogPaths('context_sent_to_llm.log'),
    ],
    [
        'id' => 'chim_llm_context_fast',
        'title' => 'LLM Context Fast (context_sent_to_llm_fast.log)',
        'special' => 'llm_context',
        'candidates' => $serverLogPaths('context_sent_to_llm_fast.log'),
    ],
    [
        'id' => 'chim_plugin_output',
        'title' => 'Plugin Output (output_to_plugin.log)',
        'candidates' => $serverLogPaths('output_to_plugin.log', 'ouput_to_plugin.log'),
    ],
    [
        'id' => 'chim_stt',
        'title' => 'Speech-to-Text Log (stt.log)',
        'candidates' => $serverLogPaths('stt.log'),
    ],
    [
        'id' => 'chim_monitor',
        'title' => 'Monitor Log (monitor.log)',
        'raw' => true,
        'candidates' => $serverLogPaths('monitor.log'),
    ],
    [
        'id' => 'chim_vision',
        'title' => 'Vision Log (vision.log)',
        'candidates' => $serverLogPaths('vision.log'),
    ],
    [
        'id' => 'chim_service',
        'title' => 'Service Log (service.log)',
        'raw' => true,
        'candidates' => $serverLogPaths('service.log'),
    ],
    [
        'id' => 'chim_debugstream',
        'title' => 'Debug Stream Log (debugStream.log)',
        'candidates' => $serverLogPaths('debugStream.log', 'debugstream.log'),
    ],
];

// Lazy loader: the page shell renders first, then fetches the log cards from here.
$requestedLogPanel = strtolower(trim(strval($_GET['log_panel'] ?? '')));
if ($requestedLogPanel !== '') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    if (strtoupper(strval($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        http_response_code(405);
        echo '<div class="error-message" role="alert">Method not allowed.</div>';
        exit;
    }

    if ($requestedLogPanel !== 'chim') {
        http_response_code(400);
        echo '<div class="error-message" role="alert">Unknown log panel.</div>';
        exit;
    }

    foreach ($chimLogSources as $source) {
        renderLogSection($source);
    }
    exit;
}

// Logs must render even when PostgreSQL is down, so this page never loads
// profile_loader.php (its database connection die()s) unless the database answers.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$scriptPath = strval($_SERVER['SCRIPT_NAME'] ?? '');
$uiPos = strpos($scriptPath, '/ui/');
$webRoot = $uiPos !== false ? substr($scriptPath, 0, $uiPos) : '';
$webRoot = rtrim($webRoot, '/');

$embedParam = strtolower(trim(strval($_GET['embed'] ?? '')));
$isEmbeddedView = in_array($embedParam, ['1', 'true', 'yes', 'on'], true);

if (empty($_SESSION['server_logs_csrf'])) {
    $_SESSION['server_logs_csrf'] = bin2hex(random_bytes(32));
}
$serverLogsCsrf = strval($_SESSION['server_logs_csrf']);

// Auto-trim (lib/log_trim.php) keeps the last 10,000 lines of each log on server startup.
// A short-timeout connection that fails quietly; the setting then shows as unknown.
$logsDbConn = function_exists('pg_connect')
    ? @pg_connect('host=localhost port=5432 dbname=dwemer user=dwemer password=dwemer connect_timeout=3')
    : false;
$isPost = strtoupper(strval($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
if ($isPost && strval($_POST['action'] ?? '') === 'toggle_auto_trim_logs') {
    if (!hash_equals($serverLogsCsrf, strval($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        echo 'Invalid or expired form. Reload the page and try again.';
        exit;
    }
    if ($logsDbConn) {
        // The button shows the stored state, so a failed write is visible after the redirect.
        @pg_query($logsDbConn, "CREATE SCHEMA IF NOT EXISTS chim_meta");
        @pg_query($logsDbConn, "CREATE TABLE IF NOT EXISTS chim_meta.settings (key TEXT PRIMARY KEY, value TEXT)");
        $result = @pg_query($logsDbConn, "SELECT value FROM chim_meta.settings WHERE key='AUTO_TRIM_LOGS_ENABLED' LIMIT 1");
        $row = $result ? pg_fetch_assoc($result) : false;
        $currentlyEnabled = !is_array($row) || in_array(strtolower(trim(strval($row['value'] ?? ''))), ['true', '1', 'yes', 'on'], true);
        @pg_query_params(
            $logsDbConn,
            "INSERT INTO chim_meta.settings (key, value) VALUES ('AUTO_TRIM_LOGS_ENABLED', $1) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            [$currentlyEnabled ? 'false' : 'true']
        );
    }
    $queryString = strval($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . $scriptPath . ($queryString !== '' ? '?' . $queryString : ''));
    exit;
}

// null means the database could not be reached, so the state is unknown.
$autoTrimEnabled = null;
if ($logsDbConn) {
    $autoTrimEnabled = true; // A missing row or settings table means the default (enabled) applies.
    $result = @pg_query($logsDbConn, "SELECT value FROM chim_meta.settings WHERE key='AUTO_TRIM_LOGS_ENABLED' LIMIT 1");
    $row = $result ? pg_fetch_assoc($result) : false;
    if (is_array($row) && isset($row['value'])) {
        $autoTrimEnabled = in_array(strtolower(trim(strval($row['value']))), ['true', '1', 'yes', 'on'], true);
    }
    pg_close($logsDbConn);
}

// The navbar needs the profile loader and the database, so it is skipped while the database is down.
$showNavbar = !$isEmbeddedView && $autoTrimEnabled !== null;
if ($showNavbar) {
    require_once(__DIR__ . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "profile_loader.php");
}

$TITLE = "🌲 CHIM Server Logs";
$debugPaneLink = false;
ob_start();
include(__DIR__ . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "tmpl" . DIRECTORY_SEPARATOR . "head.html");
if ($showNavbar) {
    include(__DIR__ . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "tmpl" . DIRECTORY_SEPARATOR . "navbar.php");
}
$serverLogsCssFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'css' . DIRECTORY_SEPARATOR . 'server-logs.css';
?>
<link rel="stylesheet" href="<?= h($webRoot) ?>/ui/css/main.css">
<link rel="stylesheet" href="<?= h($webRoot) ?>/ui/css/server-logs.css?v=<?= (int) @filemtime($serverLogsCssFile) ?>">

<main class="server-logs-page<?= $isEmbeddedView ? ' is-embedded' : '' ?>">
<div class="loading-overlay active" id="loadingOverlay">
    <div class="loading-content">
        <div class="loading-spinner"></div>
        <p class="loading-text">Loading logs...</p>
    </div>
</div>

<section class="server-logs-shell" id="tab-chim" data-loaded="0">
    <div class="title-container">
        <h1>CHIM Server Logs</h1>
        <div class="toolbar-actions">
            <a class="refresh-button diagnostics-button" href="http://127.0.0.1:7135/download-diagnostics" target="diagnosticsDownloadFrame" title="Generate the DwemerDistro Launcher diagnostic report and download it through your browser">
                <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M4 0h5.086A1.5 1.5 0 0 1 10.146.44l3.414 3.414A1.5 1.5 0 0 1 14 4.914V14a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V2a2 2 0 0 1 2-2zm5 1.5V4a.5.5 0 0 0 .5.5h2.5L9 1.5zM5 7.5h6V9H5V7.5zm0 3h6V12H5v-1.5z"/></svg>
                <span>Download Logs</span>
            </a>
            <button class="refresh-button tab-refresh-button" type="button" title="Reload CHIM logs">
                <svg viewBox="0 0 16 16" fill="currentColor"><path d="M8 3a5 5 0 0 0-5 5H1l3.5 3.5L8 8H6a2 2 0 1 1 2 2v2a4 4 0 1 0-4-4H2a6 6 0 1 1 6 6v-2a4 4 0 0 0 0-8z"/></svg>
                <span>Refresh Logs</span>
            </button>
            <button class="refresh-button tab-timezone-button" type="button" title="Toggle UTC/local browser time">
                <svg viewBox="0 0 16 16" fill="currentColor"><path d="M8 3.5a.5.5 0 0 0-1 0V9a.5.5 0 0 0 .252.434l3.5 2a.5.5 0 0 0 .496-.868L8 8.71V3.5z"/><path d="M8 16A8 8 0 1 0 8 0a8 8 0 0 0 0 16zm7-8A7 7 0 1 1 1 8a7 7 0 0 1 14 0z"/></svg>
                <span>Timezone: UTC</span>
            </button>
            <form class="auto-trim-form" method="post">
                <input type="hidden" name="action" value="toggle_auto_trim_logs">
                <input type="hidden" name="csrf" value="<?= h($serverLogsCsrf) ?>">
<?php if ($autoTrimEnabled === null): ?>
                <button class="refresh-button" type="button" disabled title="The CHIM database is not reachable, so the auto-trim setting cannot be read or changed">
                    <span>Auto-trim: unknown</span>
<?php else: ?>
                <button class="refresh-button" type="submit" title="Toggle auto-trim on server startup (keeps the last 10,000 lines of each log)">
                    <span>Auto-trim: <?= $autoTrimEnabled ? 'On' : 'Off' ?></span>
<?php endif; ?>
                </button>
            </form>
            <div class="toolbar-menu" data-toolbar-menu>
                <button class="refresh-button toolbar-menu-toggle" type="button" id="toolbarMenuButton-chim" aria-haspopup="menu" aria-expanded="false" aria-controls="toolbarMenu-chim" title="More CHIM log options">
                    <span>Other Logs</span>
                    <svg class="toolbar-menu-caret" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M3.5 5.5h9L8 11z"/></svg>
                </button>
                <div class="toolbar-menu-panel" id="toolbarMenu-chim" role="menu" aria-labelledby="toolbarMenuButton-chim" hidden>
                    <button class="toolbar-menu-item tab-download-button" type="button" role="menuitem">
                        <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 0a1 1 0 0 1 1 1v6h2.586l-2.293 2.293a1 1 0 0 1-1.414 0L5.586 7H8V1a1 1 0 0 1 1-1zM4 11h8a2 2 0 0 1 2 2v1a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-1a2 2 0 0 1 2-2z"/></svg>
                        <span>Download visible logs (.txt)</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    <div class="file-log-grid" data-log-grid="chim" aria-live="polite"></div>
</section>

<!-- Receives the launcher diagnostic report download so this page never navigates away. -->
<iframe name="diagnosticsDownloadFrame" title="Launcher diagnostics download target" tabindex="-1" aria-hidden="true" hidden></iframe>

<script>
(function() {
    const TIMEZONE_KEY = 'chim_server_logs_timezone';
    const UTC_MODE = 'utc';
    const LOCAL_MODE = 'local';
    const logPanelApiBase = <?= json_encode($scriptPath, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>;
    const diagnosticsDownloadOrigin = 'http://127.0.0.1:7135';
    const diagnosticsDownloadFrame = document.querySelector('iframe[name="diagnosticsDownloadFrame"]');
    const diagnosticsButtons = Array.from(document.querySelectorAll('.diagnostics-button'));
    const panel = document.getElementById('tab-chim');
    const grid = panel ? panel.querySelector('[data-log-grid="chim"]') : null;

    let useLocalTime = false;
    try {
        useLocalTime = (localStorage.getItem(TIMEZONE_KEY) || UTC_MODE) === LOCAL_MODE;
    } catch (error) {
        // Storage can be blocked in some embeds; UTC stays the default.
    }
    let panelLoadPromise = null;
    let diagnosticsLoadingButton = null;
    let diagnosticsLoadingTimeout = null;

    function setDiagnosticsLoading(button) {
        if (diagnosticsLoadingTimeout !== null) {
            window.clearTimeout(diagnosticsLoadingTimeout);
        }

        diagnosticsLoadingButton = button;
        button.setAttribute('aria-busy', 'true');
        button.setAttribute('aria-disabled', 'true');
        diagnosticsLoadingTimeout = window.setTimeout(clearDiagnosticsLoading, 120000);
    }

    function clearDiagnosticsLoading() {
        if (diagnosticsLoadingButton) {
            diagnosticsLoadingButton.removeAttribute('aria-busy');
            diagnosticsLoadingButton.removeAttribute('aria-disabled');
        }

        if (diagnosticsLoadingTimeout !== null) {
            window.clearTimeout(diagnosticsLoadingTimeout);
        }

        diagnosticsLoadingButton = null;
        diagnosticsLoadingTimeout = null;
    }

    diagnosticsButtons.forEach((button) => {
        button.addEventListener('click', (event) => {
            if (button.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }

            setDiagnosticsLoading(button);
        });
    });

    window.addEventListener('message', (event) => {
        if (event.origin !== diagnosticsDownloadOrigin
            || !diagnosticsDownloadFrame
            || event.source !== diagnosticsDownloadFrame.contentWindow
            || !event.data
            || (event.data.type !== 'dwemerdistro-diagnostics-ready'
                && event.data.type !== 'dwemerdistro-diagnostics-error')) {
            return;
        }

        clearDiagnosticsLoading();
    });

    function setTimezoneMode(mode) {
        try {
            localStorage.setItem(TIMEZONE_KEY, mode);
        } catch (error) {
            // Not persisted; the toggle still applies to this view.
        }
    }

    function formatUtc(date) {
        const pad = (value) => String(value).padStart(2, '0');
        return date.getUTCFullYear() + '-' +
            pad(date.getUTCMonth() + 1) + '-' +
            pad(date.getUTCDate()) + ' ' +
            pad(date.getUTCHours()) + ':' +
            pad(date.getUTCMinutes()) + ':' +
            pad(date.getUTCSeconds()) + ' UTC';
    }

    function formatLocal(date) {
        return date.toLocaleString() + ' Local';
    }

    function convertTimestampElements(scope) {
        const root = scope || document;
        root.querySelectorAll('.timestamp[data-utc], .time-value[data-utc]').forEach((element) => {
            const iso = element.getAttribute('data-utc');
            if (!iso) {
                return;
            }
            const date = new Date(iso);
            if (Number.isNaN(date.getTime())) {
                return;
            }
            element.textContent = useLocalTime ? formatLocal(date) : formatUtc(date);
        });
    }

    function updateTimezoneToggleText() {
        const label = useLocalTime ? 'Timezone: Local' : 'Timezone: UTC';
        document.querySelectorAll('.tab-timezone-button').forEach((toggle) => {
            const span = toggle.querySelector('span');
            if (span) {
                span.textContent = label;
            } else {
                toggle.textContent = label;
            }
        });
    }

    // Copies text, falling back to a hidden textarea where the async clipboard API is blocked (iframes, plain HTTP).
    async function copyTextToClipboard(text) {
        const value = String(text || '');
        if (value === '') {
            return false;
        }

        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(value);
                return true;
            }
        } catch (error) {
            // Fallback path below.
        }

        try {
            const textarea = document.createElement('textarea');
            textarea.value = value;
            textarea.setAttribute('readonly', 'readonly');
            textarea.style.position = 'fixed';
            textarea.style.top = '-9999px';
            textarea.style.left = '-9999px';
            document.body.appendChild(textarea);
            textarea.select();
            textarea.setSelectionRange(0, value.length);
            const copied = document.execCommand('copy');
            document.body.removeChild(textarea);
            return copied;
        } catch (error) {
            return false;
        }
    }

    function applySearchToContainer(container, query) {
        const q = query.trim().toLowerCase();
        container.querySelectorAll('.log-entry, tr').forEach((row) => {
            if (!q) {
                row.style.display = '';
                return;
            }
            const text = (row.textContent || '').toLowerCase();
            row.style.display = text.includes(q) ? '' : 'none';
        });
    }

    function updateLevelCounts(containerId) {
        const container = document.getElementById(containerId + '_container');
        if (!container) {
            return;
        }
        ['error', 'warn', 'info', 'debug', 'trace'].forEach((level) => {
            const countEl = document.getElementById(containerId + '_' + level + '_count');
            if (!countEl) {
                return;
            }
            const count = container.querySelectorAll('.log-entry[data-level="' + level + '"]').length;
            countEl.textContent = String(count);
        });
    }

    function applyLevelFilters(containerId) {
        const container = document.getElementById(containerId + '_container');
        if (!container) {
            return;
        }

        const queryInput = document.querySelector('.search-input[data-target="' + containerId + '_container"]');
        const query = queryInput ? (queryInput.value || '').trim().toLowerCase() : '';

        const levelEnabled = {};
        document.querySelectorAll('.level-filter[data-container="' + containerId + '"]').forEach((checkbox) => {
            levelEnabled[checkbox.dataset.level] = checkbox.checked;
        });

        container.querySelectorAll('.log-entry').forEach((entry) => {
            const level = entry.dataset.level || '';
            const levelPass = !level || !!levelEnabled[level];
            const searchPass = !query || ((entry.textContent || '').toLowerCase().includes(query));
            entry.style.display = levelPass && searchPass ? '' : 'none';
        });
    }

    // Fetches the rendered log cards; Refresh calls it again with force set.
    function loadLogPanel(force) {
        if (!panel || !grid) {
            return Promise.resolve(false);
        }
        if (panelLoadPromise) {
            return panelLoadPromise;
        }
        if (panel.dataset.loaded === '1' && !force) {
            return Promise.resolve(true);
        }

        panelLoadPromise = (async () => {
            grid.setAttribute('aria-busy', 'true');
            grid.innerHTML = '<div class="info-message" role="status">Loading logs...</div>';

            try {
                const url = new URL(logPanelApiBase, window.location.href);
                url.search = '';
                url.searchParams.set('log_panel', 'chim');
                const response = await fetch(url.toString(), {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'text/html' },
                });
                if (!response.ok) {
                    throw new Error('HTTP ' + String(response.status));
                }

                grid.innerHTML = await response.text();
                panel.dataset.loaded = '1';
                initializeLogControls(grid);
                return true;
            } catch (error) {
                grid.innerHTML = '<div class="error-message" role="alert">Could not load logs. <button class="filter-btn lazy-panel-retry" type="button">Retry</button></div>';
                const retryButton = grid.querySelector('.lazy-panel-retry');
                if (retryButton) {
                    retryButton.addEventListener('click', () => {
                        loadLogPanel(true);
                    });
                }
                return false;
            } finally {
                grid.removeAttribute('aria-busy');
                panelLoadPromise = null;
            }
        })();

        return panelLoadPromise;
    }

    // Saves only the entries currently visible after level and search filters.
    function downloadPanelLogs() {
        if (!panel) {
            return;
        }

        const chunks = [];
        panel.querySelectorAll('.log-section').forEach((section) => {
            const titleNode = section.querySelector('.section-header h2');
            const title = titleNode ? titleNode.textContent.trim() : 'Log';
            chunks.push('==== ' + title + ' ====');
            section.querySelectorAll('.log-entry').forEach((row) => {
                if (row instanceof HTMLElement) {
                    const display = window.getComputedStyle(row).display;
                    if (display === 'none') {
                        return;
                    }
                }
                const line = String(row.textContent || '').replace(/\r?\n$/, '');
                if (line !== '') {
                    chunks.push(line);
                }
            });
            chunks.push('');
        });

        const blob = new Blob([chunks.join('\n')], { type: 'text/plain;charset=utf-8' });
        const now = new Date();
        const stamp = [
            now.getUTCFullYear(),
            String(now.getUTCMonth() + 1).padStart(2, '0'),
            String(now.getUTCDate()).padStart(2, '0'),
            String(now.getUTCHours()).padStart(2, '0'),
            String(now.getUTCMinutes()).padStart(2, '0'),
            String(now.getUTCSeconds()).padStart(2, '0')
        ].join('');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'chim_logs_' + stamp + '.txt';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(link.href);
    }

    function closeToolbarMenu(menu, returnFocus) {
        if (!menu || !menu.classList.contains('open')) {
            return;
        }
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const menuPanel = menu.querySelector('.toolbar-menu-panel');
        menu.classList.remove('open');
        if (menuPanel) {
            menuPanel.hidden = true;
        }
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'false');
            if (returnFocus) {
                toggle.focus();
            }
        }
    }

    function openToolbarMenu(menu) {
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const menuPanel = menu.querySelector('.toolbar-menu-panel');
        if (!toggle || !menuPanel) {
            return;
        }
        menu.classList.add('open');
        menuPanel.hidden = false;
        toggle.setAttribute('aria-expanded', 'true');
        const firstItem = menuPanel.querySelector('.toolbar-menu-item');
        if (firstItem) {
            firstItem.focus();
        }
    }

    function setLlmSectionOpenState(containerId, open) {
        const container = document.getElementById(containerId);
        if (!container) {
            return;
        }

        container.querySelectorAll('details.llm-collapsible').forEach((entry) => {
            entry.open = open;
        });
    }

    // Wires search, level filters, LLM open/close and expand buttons inside freshly loaded log cards.
    function initializeLogControls(scope) {
        const root = scope || document;

        root.querySelectorAll('.search-input').forEach((input) => {
            input.addEventListener('input', () => {
                const targetId = input.dataset.target || '';
                const containerId = targetId.replace('_container', '');
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.modal-search-input').forEach((input) => {
            input.addEventListener('input', () => {
                const targetId = input.dataset.target || '';
                const target = document.getElementById(targetId);
                if (!target) {
                    return;
                }
                applySearchToContainer(target, input.value || '');
            });
        });

        root.querySelectorAll('.level-filter').forEach((checkbox) => {
            checkbox.addEventListener('change', () => {
                const containerId = checkbox.dataset.container || '';
                if (!containerId) {
                    return;
                }
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.filter-btn').forEach((button) => {
            button.addEventListener('click', () => {
                const containerId = button.dataset.container || '';
                const action = button.dataset.action || '';
                if (!containerId) {
                    return;
                }
                document.querySelectorAll('.level-filter[data-container="' + containerId + '"]').forEach((checkbox) => {
                    checkbox.checked = action === 'all';
                });
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.llm-section-btn').forEach((button) => {
            button.addEventListener('click', () => {
                const targetId = button.dataset.target || '';
                const action = button.dataset.detailsAction || '';
                if (!targetId) {
                    return;
                }

                setLlmSectionOpenState(targetId, action === 'open');
            });
        });

        root.querySelectorAll('.log-container[data-level-filter="1"]').forEach((container) => {
            const containerId = (container.id || '').replace('_container', '');
            if (containerId === '') {
                return;
            }
            updateLevelCounts(containerId);
            applyLevelFilters(containerId);
        });

        root.querySelectorAll('.expand-button').forEach((button) => {
            button.addEventListener('click', () => {
                const sourceId = button.getAttribute('data-source') || '';
                const modalId = button.getAttribute('data-modal') || '';
                if (!sourceId || !modalId) {
                    return;
                }

                const source = document.getElementById(sourceId);
                const modal = document.getElementById(modalId);
                const modalContent = document.getElementById(modalId + '_content');
                if (!source || !modal || !modalContent) {
                    return;
                }

                modalContent.innerHTML = '<div class="log-container">' + source.innerHTML + '</div>';
                modal.style.display = 'block';
                convertTimestampElements(modal);
            });
        });

        convertTimestampElements(root);
    }

    document.body.addEventListener('click', async (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const closeButton = target ? target.closest('.close-modal') : null;
        if (closeButton instanceof HTMLElement) {
            const modalId = closeButton.getAttribute('data-close-modal');
            const modal = modalId ? document.getElementById(modalId) : null;
            if (modal) {
                modal.style.display = 'none';
            }
            return;
        }

        const copyBtn = target ? target.closest('.copy-llm-btn') : null;
        if (!(copyBtn instanceof HTMLElement)) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();

        const llmBlock = copyBtn.closest('.llm-block');
        if (!(llmBlock instanceof HTMLElement)) {
            return;
        }

        const copyChunks = Array.from(llmBlock.querySelectorAll('.llm-copy-content'));
        let content = '';
        if (copyChunks.length > 0) {
            content = copyChunks
                .map((node) => String(node.textContent || ''))
                .join('\n')
                .replace(/\s+$/, '');
        } else {
            const contentNode = llmBlock.querySelector('.log-message .llm-content');
            content = contentNode ? String(contentNode.textContent || '').replace(/\s+$/, '') : '';
        }
        const copied = content !== '' ? await copyTextToClipboard(content) : false;

        copyBtn.classList.remove('copied', 'failed');
        copyBtn.classList.add(copied ? 'copied' : 'failed');
        copyBtn.setAttribute('title', copied ? 'Copied' : 'Copy failed');
        window.setTimeout(() => {
            copyBtn.classList.remove('copied', 'failed');
            copyBtn.setAttribute('title', 'Copy to clipboard');
        }, 1200);
    });

    window.addEventListener('click', (event) => {
        if (event.target && event.target.classList && event.target.classList.contains('log-modal')) {
            event.target.style.display = 'none';
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        document.querySelectorAll('.log-modal').forEach((modal) => {
            modal.style.display = 'none';
        });
        const openMenu = document.querySelector('[data-toolbar-menu].open');
        if (openMenu) {
            closeToolbarMenu(openMenu, true);
        }
    });

    document.querySelectorAll('.tab-refresh-button').forEach((refreshBtn) => {
        refreshBtn.addEventListener('click', () => {
            loadLogPanel(true);
        });
    });

    document.querySelectorAll('.tab-download-button').forEach((downloadBtn) => {
        downloadBtn.addEventListener('click', () => {
            downloadPanelLogs();
        });
    });

    document.querySelectorAll('[data-toolbar-menu]').forEach((menu) => {
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const menuPanel = menu.querySelector('.toolbar-menu-panel');
        if (!toggle || !menuPanel) {
            return;
        }

        toggle.addEventListener('click', () => {
            if (menu.classList.contains('open')) {
                closeToolbarMenu(menu, false);
            } else {
                openToolbarMenu(menu);
            }
        });

        toggle.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                openToolbarMenu(menu);
            }
        });

        menuPanel.addEventListener('keydown', (event) => {
            const items = Array.from(menuPanel.querySelectorAll('.toolbar-menu-item'));
            if (items.length === 0) {
                return;
            }
            const current = items.indexOf(document.activeElement);
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                items[(current + 1 + items.length) % items.length].focus();
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                items[(current - 1 + items.length) % items.length].focus();
            } else if (event.key === 'Home') {
                event.preventDefault();
                items[0].focus();
            } else if (event.key === 'End') {
                event.preventDefault();
                items[items.length - 1].focus();
            } else if (event.key === 'Tab') {
                closeToolbarMenu(menu, false);
            }
        });

        menuPanel.addEventListener('click', (event) => {
            if (event.target && event.target.closest('.toolbar-menu-item')) {
                closeToolbarMenu(menu, true);
            }
        });
    });

    document.addEventListener('click', (event) => {
        const openMenu = document.querySelector('[data-toolbar-menu].open');
        if (openMenu && !openMenu.contains(event.target)) {
            closeToolbarMenu(openMenu, false);
        }
    });

    document.querySelectorAll('.tab-timezone-button').forEach((timezoneBtn) => {
        timezoneBtn.addEventListener('click', () => {
            useLocalTime = !useLocalTime;
            setTimezoneMode(useLocalTime ? LOCAL_MODE : UTC_MODE);
            updateTimezoneToggleText();
            convertTimestampElements(document);
        });
    });

    updateTimezoneToggleText();

    const loadingOverlay = document.getElementById('loadingOverlay');
    loadLogPanel(false).finally(() => {
        if (loadingOverlay) {
            window.setTimeout(() => {
                loadingOverlay.classList.remove('active');
            }, 180);
        }
    });
})();
</script>

<?php
include(__DIR__ . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "tmpl" . DIRECTORY_SEPARATOR . "footer.html");
$buffer = ob_get_contents();
ob_end_clean();
$buffer = preg_replace('/(<title>)(.*?)(<\/title>)/i', '$1' . $TITLE . '$3', $buffer);
echo $buffer;
