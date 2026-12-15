<?php
session_start();

// Get the relative web path from document root to our application
$scriptPath = $_SERVER['SCRIPT_NAME'];
$webRoot = dirname(dirname($scriptPath)); // Go up two levels from the script location
if ($webRoot == '/') $webRoot = '';
$webRoot = rtrim($webRoot, '/');

require_once(__DIR__.DIRECTORY_SEPARATOR."profile_loader.php");


$enginePath =__DIR__.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR;

require_once($enginePath."conf".DIRECTORY_SEPARATOR."conf.php");
require_once($enginePath."lib".DIRECTORY_SEPARATOR."{$GLOBALS["DBDRIVER"]}.class.php");
require_once($enginePath."lib".DIRECTORY_SEPARATOR."logger.php");


ob_start();

include(__DIR__.DIRECTORY_SEPARATOR."tmpl/head.html");
?>
<link rel="stylesheet" href="<?php echo $webRoot; ?>/ui/css/main.css">
<?php

$isEmbed = true; // Always embedded inside config hub; do not show navbar
$debugPaneLink = false;

if (isset($_SESSION["PROFILE"])) {
    require_once($_SESSION["PROFILE"]);
}

$pattern = '/conf_([a-f0-9]+)\.php/';
preg_match($pattern, basename($_SESSION["PROFILE"]), $matches);
$hash = isset($matches[1]) ? $matches[1] : 'default';    

$db=new sql();
$GLOBALS["db"] = $db;
$res=$db->fetchAll("select max(gamets) as last_gamets from eventlog");
$last_gamets=$res[0]["last_gamets"]+1;

// Enable error reporting (for development purposes)
error_reporting(E_ALL);
ini_set('display_errors', '1');

// Paths
$rootPath = __DIR__ . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR;
$enginePath = $rootPath . ".." . DIRECTORY_SEPARATOR;
$configFilepath = $rootPath . "conf" . DIRECTORY_SEPARATOR;

// Database connection details
$host = 'localhost';
$port = '5432';
$dbname = 'dwemer';
$schema = 'public';
$username = 'dwemer';
$password = 'dwemer';

// Initialize message variable
$message = '';

// Every POST on this page changes the database, so each one must carry this page's token.
if (empty($_SESSION['import_db_csrf'])) {
    $_SESSION['import_db_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = (string)$_SESSION['import_db_csrf'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    echo 'Invalid or expired form. Reload the page and try again. Nothing was changed.';
    exit;
}

// Post/Redirect/Get: keep the result message across the redirect.
function redirectWithMessage(string $message): void {
    $_SESSION['import_db_flash'] = $message;
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    $redirectUrl = ($_SERVER['PHP_SELF'] ?? 'import_db.php') . ($qs ? ('?' . $qs) : '');
    header('Location: ' . $redirectUrl);
    exit;
}

function execOrThrow(sql $db, string $query): void {
    $result = $db->execQuery($query);
    if ($result === false) {
        throw new RuntimeException(trim($db->GetLastError()));
    }
}

// Normalises Oghma topics, removes duplicate topics (keeping the most complete row) and restores the topic uniqueness CSV imports rely on.
function repairOghmaTable(sql $db): array {
    $table = $db->fetchOne("SELECT to_regclass('public.oghma') AS rel");
    if (!is_array($table) || trim((string)($table['rel'] ?? '')) === '') {
        throw new RuntimeException('public.oghma table does not exist.');
    }

    $before = $db->fetchOne("SELECT COUNT(*) AS count FROM public.oghma");
    $beforeCount = intval($before['count'] ?? 0);
    $duplicatesBefore = $db->fetchOne("
        SELECT COUNT(*) AS count
        FROM (
            SELECT LOWER(BTRIM(topic::text)) AS topic_key
            FROM public.oghma
            WHERE topic IS NOT NULL AND BTRIM(topic::text) <> ''
            GROUP BY LOWER(BTRIM(topic::text))
            HAVING COUNT(*) > 1
        ) d
    ");
    $duplicateGroups = intval($duplicatesBefore['count'] ?? 0);
    $topicUniqueAlreadyPresent = hasSingleColumnUniqueIndex($db, 'public.oghma', 'topic');

    execOrThrow($db, "BEGIN");
    try {
        execOrThrow($db, "LOCK TABLE public.oghma IN ACCESS EXCLUSIVE MODE");
        execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS native_vector tsvector");
        execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS knowledge_class TEXT");
        execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS topic_desc_basic TEXT");
        execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS knowledge_class_basic TEXT");
        execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS tags TEXT");
        execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS category TEXT");
        execOrThrow($db, "DELETE FROM public.oghma WHERE topic IS NULL OR BTRIM(topic::text) = ''");
        execOrThrow($db, "
            WITH ranked AS (
                SELECT
                    ctid,
                    ROW_NUMBER() OVER (
                        PARTITION BY LOWER(BTRIM(topic::text))
                        ORDER BY
                            (
                                CASE WHEN COALESCE(topic_desc::text, '') <> '' THEN 1 ELSE 0 END +
                                CASE WHEN COALESCE(topic_desc_basic, '') <> '' THEN 1 ELSE 0 END +
                                CASE WHEN COALESCE(knowledge_class, '') <> '' THEN 1 ELSE 0 END +
                                CASE WHEN COALESCE(knowledge_class_basic, '') <> '' THEN 1 ELSE 0 END +
                                CASE WHEN COALESCE(tags, '') <> '' THEN 1 ELSE 0 END +
                                CASE WHEN COALESCE(category, '') <> '' THEN 1 ELSE 0 END
                            ) DESC,
                            ctid DESC
                    ) AS rn
                FROM public.oghma
                WHERE topic IS NOT NULL AND BTRIM(topic::text) <> ''
            )
            DELETE FROM public.oghma o
            USING ranked r
            WHERE o.ctid = r.ctid
              AND r.rn > 1
        ");
        // Lowercase only after duplicates are gone, or case variants would collide on the unique topic index.
        execOrThrow($db, "UPDATE public.oghma SET topic = LOWER(BTRIM(topic::text)) WHERE topic IS NOT NULL AND topic::text <> LOWER(BTRIM(topic::text))");
        execOrThrow($db, "
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1
                    FROM pg_index i
                    JOIN pg_class t ON t.oid = i.indrelid
                    JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(i.indkey)
                    WHERE t.oid = 'public.oghma'::regclass
                      AND i.indisunique
                      AND i.indpred IS NULL
                      AND i.indnkeyatts = 1
                      AND a.attname = 'topic'
                ) THEN
                    IF NOT EXISTS (
                        SELECT 1
                        FROM pg_constraint
                        WHERE conrelid = 'public.oghma'::regclass
                          AND contype = 'p'
                    ) THEN
                        ALTER TABLE public.oghma ADD CONSTRAINT oghma_pkey PRIMARY KEY (topic);
                    ELSE
                        ALTER TABLE public.oghma ADD CONSTRAINT oghma_topic_unique UNIQUE (topic);
                    END IF;
                END IF;
            END $$;
        ");
        execOrThrow($db, "
            UPDATE public.oghma
            SET native_vector =
                  setweight(to_tsvector(coalesce(topic, '')), 'A')
                || setweight(to_tsvector(coalesce(topic_desc, '')), 'B')
                || setweight(to_tsvector(coalesce(topic_desc_basic, '')), 'C')
        ");
        execOrThrow($db, "COMMIT");
    } catch (Throwable $e) {
        $db->execQuery("ROLLBACK");
        throw $e;
    }

    $after = $db->fetchOne("SELECT COUNT(*) AS count FROM public.oghma");
    $afterCount = intval($after['count'] ?? 0);
    $topicUniquePresent = hasSingleColumnUniqueIndex($db, 'public.oghma', 'topic');

    return [
        'before' => $beforeCount,
        'after' => $afterCount,
        'removed' => max(0, $beforeCount - $afterCount),
        'duplicate_groups' => $duplicateGroups,
        'topic_unique_added' => !$topicUniqueAlreadyPresent && $topicUniquePresent,
        'topic_unique_present' => $topicUniquePresent,
    ];
}

// True when the column already has a plain (non-partial) single-column unique index, which ON CONFLICT needs.
function hasSingleColumnUniqueIndex(sql $db, string $tableRegclass, string $columnName): bool {
    $safeTable = str_replace("'", "''", $tableRegclass);
    $safeColumn = str_replace("'", "''", $columnName);
    $row = $db->fetchOne("
        SELECT 1 AS found
        FROM pg_index i
        JOIN pg_class t ON t.oid = i.indrelid
        JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(i.indkey)
        WHERE t.oid = '{$safeTable}'::regclass
          AND i.indisunique
          AND i.indpred IS NULL
          AND i.indnkeyatts = 1
          AND a.attname = '{$safeColumn}'
        LIMIT 1
    ");

    return is_array($row) && !empty($row);
}

// Restores the oghma.topic and conf_opts.id uniqueness that ON CONFLICT upserts need, copying removed duplicates to backup tables first.
function repairCoreConstraints(sql $db): array {
    $timestamp = gmdate('Ymd_His');
    $results = [
        'oghma' => [
            'table_exists' => false,
            'before' => 0,
            'after' => 0,
            'removed' => 0,
            'duplicate_groups' => 0,
            'backup_table' => '',
            'unique_present' => false,
        ],
        'conf_opts' => [
            'table_exists' => false,
            'before' => 0,
            'after' => 0,
            'removed' => 0,
            'duplicate_groups' => 0,
            'backup_table' => '',
            'unique_present' => false,
        ],
    ];

    $oghmaTable = $db->fetchOne("SELECT to_regclass('public.oghma') AS rel");
    if (is_array($oghmaTable) && trim((string)($oghmaTable['rel'] ?? '')) !== '') {
        $results['oghma']['table_exists'] = true;
        $before = $db->fetchOne("SELECT COUNT(*) AS count FROM public.oghma");
        $duplicates = $db->fetchOne("
            SELECT COUNT(*) AS count
            FROM (
                SELECT LOWER(BTRIM(topic::text)) AS topic_key
                FROM public.oghma
                WHERE topic IS NOT NULL AND BTRIM(topic::text) <> ''
                GROUP BY LOWER(BTRIM(topic::text))
                HAVING COUNT(*) > 1
            ) d
        ");
        $results['oghma']['before'] = intval($before['count'] ?? 0);
        $results['oghma']['duplicate_groups'] = intval($duplicates['count'] ?? 0);
        $oghmaBackupTable = 'db_repair_backup_oghma_' . $timestamp;

        execOrThrow($db, "BEGIN");
        try {
            execOrThrow($db, "LOCK TABLE public.oghma IN ACCESS EXCLUSIVE MODE");
            execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS native_vector tsvector");
            execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS knowledge_class TEXT");
            execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS topic_desc_basic TEXT");
            execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS knowledge_class_basic TEXT");
            execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS tags TEXT");
            execOrThrow($db, "ALTER TABLE public.oghma ADD COLUMN IF NOT EXISTS category TEXT");

            if ($results['oghma']['duplicate_groups'] > 0) {
                execOrThrow($db, "CREATE TABLE public.{$oghmaBackupTable} AS SELECT * FROM public.oghma WHERE false");
                execOrThrow($db, "
                    WITH ranked AS (
                        SELECT
                            *,
                            ROW_NUMBER() OVER (
                                PARTITION BY LOWER(BTRIM(topic::text))
                                ORDER BY
                                    (
                                        CASE WHEN COALESCE(topic_desc::text, '') <> '' THEN 1 ELSE 0 END +
                                        CASE WHEN COALESCE(topic_desc_basic, '') <> '' THEN 1 ELSE 0 END +
                                        CASE WHEN COALESCE(knowledge_class, '') <> '' THEN 1 ELSE 0 END +
                                        CASE WHEN COALESCE(knowledge_class_basic, '') <> '' THEN 1 ELSE 0 END +
                                        CASE WHEN COALESCE(tags, '') <> '' THEN 1 ELSE 0 END +
                                        CASE WHEN COALESCE(category, '') <> '' THEN 1 ELSE 0 END
                                    ) DESC,
                                    ctid DESC
                            ) AS rn
                        FROM public.oghma
                        WHERE topic IS NOT NULL AND BTRIM(topic::text) <> ''
                    )
                    INSERT INTO public.{$oghmaBackupTable} (
                        topic, topic_desc, native_vector, knowledge_class,
                        topic_desc_basic, knowledge_class_basic, tags, category
                    )
                    SELECT topic, topic_desc, native_vector, knowledge_class,
                        topic_desc_basic, knowledge_class_basic, tags, category
                    FROM ranked
                    WHERE rn > 1
                ");
                $results['oghma']['backup_table'] = 'public.' . $oghmaBackupTable;
            }

            execOrThrow($db, "DELETE FROM public.oghma WHERE topic IS NULL OR BTRIM(topic::text) = ''");
            execOrThrow($db, "
                WITH ranked AS (
                    SELECT
                        ctid,
                        ROW_NUMBER() OVER (
                            PARTITION BY LOWER(BTRIM(topic::text))
                            ORDER BY
                                (
                                    CASE WHEN COALESCE(topic_desc::text, '') <> '' THEN 1 ELSE 0 END +
                                    CASE WHEN COALESCE(topic_desc_basic, '') <> '' THEN 1 ELSE 0 END +
                                    CASE WHEN COALESCE(knowledge_class, '') <> '' THEN 1 ELSE 0 END +
                                    CASE WHEN COALESCE(knowledge_class_basic, '') <> '' THEN 1 ELSE 0 END +
                                    CASE WHEN COALESCE(tags, '') <> '' THEN 1 ELSE 0 END +
                                    CASE WHEN COALESCE(category, '') <> '' THEN 1 ELSE 0 END
                                ) DESC,
                                ctid DESC
                        ) AS rn
                    FROM public.oghma
                    WHERE topic IS NOT NULL AND BTRIM(topic::text) <> ''
                )
                DELETE FROM public.oghma o
                USING ranked r
                WHERE o.ctid = r.ctid
                  AND r.rn > 1
            ");
            // Lowercase only after duplicates are gone, or case variants would collide on the unique topic index.
            execOrThrow($db, "UPDATE public.oghma SET topic = LOWER(BTRIM(topic::text)) WHERE topic IS NOT NULL AND topic::text <> LOWER(BTRIM(topic::text))");
            execOrThrow($db, "
                DO $$
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1
                        FROM pg_index i
                        JOIN pg_class t ON t.oid = i.indrelid
                        JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(i.indkey)
                        WHERE t.oid = 'public.oghma'::regclass
                          AND i.indisunique
                          AND i.indpred IS NULL
                          AND i.indnkeyatts = 1
                          AND a.attname = 'topic'
                    ) THEN
                        IF NOT EXISTS (
                            SELECT 1
                            FROM pg_constraint
                            WHERE conrelid = 'public.oghma'::regclass
                              AND contype = 'p'
                        ) THEN
                            ALTER TABLE public.oghma ADD CONSTRAINT oghma_pkey PRIMARY KEY (topic);
                        ELSE
                            ALTER TABLE public.oghma ADD CONSTRAINT oghma_topic_unique UNIQUE (topic);
                        END IF;
                    END IF;
                END $$;
            ");
            execOrThrow($db, "
                UPDATE public.oghma
                SET native_vector =
                      setweight(to_tsvector(coalesce(topic, '')), 'A')
                    || setweight(to_tsvector(coalesce(topic_desc, '')), 'B')
                    || setweight(to_tsvector(coalesce(topic_desc_basic, '')), 'C')
            ");
            execOrThrow($db, "COMMIT");
        } catch (Throwable $e) {
            $db->execQuery("ROLLBACK");
            throw $e;
        }

        $after = $db->fetchOne("SELECT COUNT(*) AS count FROM public.oghma");
        $results['oghma']['after'] = intval($after['count'] ?? 0);
        $results['oghma']['removed'] = max(0, $results['oghma']['before'] - $results['oghma']['after']);
        $results['oghma']['unique_present'] = hasSingleColumnUniqueIndex($db, 'public.oghma', 'topic');
        if (!$results['oghma']['unique_present']) {
            throw new RuntimeException('Oghma topic uniqueness repair did not verify successfully.');
        }
    }

    $confOptsTable = $db->fetchOne("SELECT to_regclass('public.conf_opts') AS rel");
    if (is_array($confOptsTable) && trim((string)($confOptsTable['rel'] ?? '')) !== '') {
        $results['conf_opts']['table_exists'] = true;
        $before = $db->fetchOne("SELECT COUNT(*) AS count FROM public.conf_opts");
        $duplicates = $db->fetchOne("
            SELECT COUNT(*) AS count
            FROM (
                SELECT id
                FROM public.conf_opts
                WHERE id IS NOT NULL AND BTRIM(id::text) <> ''
                GROUP BY id
                HAVING COUNT(*) > 1
            ) d
        ");
        $results['conf_opts']['before'] = intval($before['count'] ?? 0);
        $results['conf_opts']['duplicate_groups'] = intval($duplicates['count'] ?? 0);
        $confBackupTable = 'db_repair_backup_conf_opts_' . $timestamp;

        execOrThrow($db, "BEGIN");
        try {
            execOrThrow($db, "LOCK TABLE public.conf_opts IN ACCESS EXCLUSIVE MODE");

            if ($results['conf_opts']['duplicate_groups'] > 0) {
                execOrThrow($db, "CREATE TABLE public.{$confBackupTable} AS SELECT * FROM public.conf_opts WHERE false");
                execOrThrow($db, "
                    WITH ranked AS (
                        SELECT
                            *,
                            ROW_NUMBER() OVER (
                                PARTITION BY id
                                ORDER BY ctid DESC
                            ) AS rn
                        FROM public.conf_opts
                        WHERE id IS NOT NULL AND BTRIM(id::text) <> ''
                    )
                    INSERT INTO public.{$confBackupTable} (id, value)
                    SELECT id, value
                    FROM ranked
                    WHERE rn > 1
                ");
                $results['conf_opts']['backup_table'] = 'public.' . $confBackupTable;
            }

            execOrThrow($db, "DELETE FROM public.conf_opts WHERE id IS NULL OR BTRIM(id::text) = ''");
            execOrThrow($db, "ALTER TABLE public.conf_opts ALTER COLUMN id SET NOT NULL");
            execOrThrow($db, "
                WITH ranked AS (
                    SELECT
                        ctid,
                        ROW_NUMBER() OVER (
                            PARTITION BY id
                            ORDER BY ctid DESC
                        ) AS rn
                    FROM public.conf_opts
                    WHERE id IS NOT NULL AND BTRIM(id::text) <> ''
                )
                DELETE FROM public.conf_opts c
                USING ranked r
                WHERE c.ctid = r.ctid
                  AND r.rn > 1
            ");
            execOrThrow($db, "
                DO $$
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1
                        FROM pg_index i
                        JOIN pg_class t ON t.oid = i.indrelid
                        JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(i.indkey)
                        WHERE t.oid = 'public.conf_opts'::regclass
                          AND i.indisunique
                          AND i.indpred IS NULL
                          AND i.indnkeyatts = 1
                          AND a.attname = 'id'
                    ) THEN
                        IF NOT EXISTS (
                            SELECT 1
                            FROM pg_constraint
                            WHERE conrelid = 'public.conf_opts'::regclass
                              AND contype = 'p'
                        ) THEN
                            ALTER TABLE public.conf_opts ADD CONSTRAINT pid PRIMARY KEY (id);
                        ELSE
                            ALTER TABLE public.conf_opts ADD CONSTRAINT conf_opts_id_unique UNIQUE (id);
                        END IF;
                    END IF;
                END $$;
            ");
            execOrThrow($db, "COMMIT");
        } catch (Throwable $e) {
            $db->execQuery("ROLLBACK");
            throw $e;
        }

        $after = $db->fetchOne("SELECT COUNT(*) AS count FROM public.conf_opts");
        $results['conf_opts']['after'] = intval($after['count'] ?? 0);
        $results['conf_opts']['removed'] = max(0, $results['conf_opts']['before'] - $results['conf_opts']['after']);
        $results['conf_opts']['unique_present'] = hasSingleColumnUniqueIndex($db, 'public.conf_opts', 'id');
        if (!$results['conf_opts']['unique_present']) {
            throw new RuntimeException('conf_opts id uniqueness repair did not verify successfully.');
        }
    }

    return $results;
}

// Runs one psql invocation against this server's database and captures its output.
function runPsql(string $psqlArguments, string $host, string $port, string $username, string $password, string $dbname, string &$outputText = ''): bool {
    $command = "PGPASSWORD=" . escapeshellarg($password)
        . " psql -h " . escapeshellarg($host)
        . " -p " . escapeshellarg($port)
        . " -U " . escapeshellarg($username)
        . " -d " . escapeshellarg($dbname)
        . " -v ON_ERROR_STOP=1 " . $psqlArguments;

    $output = [];
    $returnVar = 0;
    exec($command . " 2>&1", $output, $returnVar);
    $outputText = trim(implode(PHP_EOL, $output));
    return $returnVar === 0;
}

// Runs a PHP CLI script (the database update runner) and captures its output.
function runPhpScriptAndCapture(string $scriptPath, string &$outputText = ''): bool {
    $phpCandidates = array_values(array_unique(array_filter([
        trim(strval(PHP_BINARY ?? '')),
        '/usr/bin/php',
        '/usr/local/bin/php',
        'php',
    ], static fn($candidate) => $candidate !== '')));

    foreach ($phpCandidates as $candidate) {
        $output = [];
        $returnVar = 0;
        exec(escapeshellarg($candidate) . ' ' . escapeshellarg($scriptPath) . ' 2>&1', $output, $returnVar);
        $outputText = trim(implode(PHP_EOL, $output));
        if ($returnVar === 0) {
            return true;
        }
    }

    return false;
}

// CHIM database backups (CHIM only). lib/automatic_backup.php writes the automatic ones on server startup.
require_once($rootPath . "lib" . DIRECTORY_SEPARATOR . "automatic_backup.php");
$autoBackup = new AutomaticBackup();

// Returns the full path of a listed automatic backup, or null for any name that is not in the list.
function autoBackupPath(AutomaticBackup $autoBackup, string $filename): ?string {
    foreach ($autoBackup->getBackups() as $backup) {
        if ($backup['filename'] === $filename && is_file($backup['filepath'])) {
            return $backup['filepath'];
        }
    }
    return null;
}

// Replaces the CHIM database with an SQL file. On success it sends the browser home and exits; on failure it returns the error HTML.
// Every non-system schema (public, chim_meta and each playthrough schema) is dropped first so the dump recreates them cleanly.
// Automatic backups leave out chim_meta.settings, so $keepLocalSettings carries those rows across the restore.
function restoreChimDatabaseFromFile(string $sqlPath, bool $keepLocalSettings, string $successText, string $webRoot, string $host, string $port, string $username, string $password, string $dbname): string {
    $conn = @pg_connect("host=$host port=$port dbname=$dbname user=$username password=$password");
    if (!$conn) {
        return "<p><strong>Error:</strong> Failed to connect to the CHIM database.</p>";
    }

    $localSettings = [];
    if ($keepLocalSettings) {
        $settingsResult = @pg_query($conn, "SELECT key, value FROM chim_meta.settings");
        if ($settingsResult) {
            $localSettings = pg_fetch_all($settingsResult) ?: [];
            pg_free_result($settingsResult);
        }
    }

    $schemaResult = @pg_query($conn, "SELECT schema_name FROM information_schema.schemata WHERE schema_name <> 'information_schema' AND schema_name NOT LIKE 'pg_%' ORDER BY CASE WHEN schema_name = 'public' THEN 1 ELSE 0 END, schema_name");
    if (!$schemaResult) {
        $error = "<p><strong>Error:</strong> Failed to list CHIM database schemas: " . htmlspecialchars(pg_last_error($conn)) . "</p>";
        pg_close($conn);
        return $error;
    }
    $queries = [];
    foreach (pg_fetch_all_columns($schemaResult, 0) as $schemaName) {
        $queries[] = "DROP SCHEMA IF EXISTS " . pg_escape_identifier($conn, $schemaName) . " CASCADE;";
    }
    pg_free_result($schemaResult);
    $queries[] = "CREATE SCHEMA public;";

    // The schema drops and the dump run in one transaction, so a failed restore leaves the database unchanged.
    $dropFile = tempnam(sys_get_temp_dir(), 'chim-restore-');
    if ($dropFile === false || file_put_contents($dropFile, implode("\n", $queries) . "\n") === false) {
        pg_close($conn);
        return "<p><strong>Error:</strong> Could not prepare the restore. Nothing was changed.</p>";
    }

    $psqlOutput = '';
    $restored = runPsql('-q --single-transaction -f ' . escapeshellarg($dropFile) . ' -f ' . escapeshellarg($sqlPath), $host, $port, $username, $password, $dbname, $psqlOutput);
    @unlink($dropFile);
    if (!$restored) {
        pg_close($conn);
        if (strlen($psqlOutput) > 4000) {
            $psqlOutput = "...\n" . substr($psqlOutput, -4000);
        }
        return "<p><strong>Error:</strong> The CHIM database restore failed and was rolled back. Nothing was changed.</p><pre>" . htmlspecialchars($psqlOutput) . "</pre>";
    }

    if ($localSettings) {
        $ok = @pg_query($conn, "CREATE SCHEMA IF NOT EXISTS chim_meta")
            && @pg_query($conn, "CREATE TABLE IF NOT EXISTS chim_meta.settings (key TEXT PRIMARY KEY, value TEXT)");
        foreach ($localSettings as $setting) {
            $ok = $ok && @pg_query_params($conn, "INSERT INTO chim_meta.settings (key, value) VALUES ($1, $2) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value", [$setting['key'], $setting['value']]);
        }
        if (!$ok) {
            $error = "<p><strong>Error:</strong> The CHIM database was restored, but its local settings could not be put back: " . htmlspecialchars(pg_last_error($conn)) . "</p>";
            pg_close($conn);
            return $error;
        }
    }
    pg_close($conn);

    $jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES;
    $home = json_encode($webRoot . '/ui/home.php', $jsonFlags);
    $msg = json_encode($successText, $jsonFlags);
    echo "<script type='text/javascript'>\n"
        . "  try {\n"
        . "    if (window.top && window.top !== window) {\n"
        . "      window.top.postMessage({type:'toast', message: $msg}, '*');\n"
        . "      setTimeout(function(){ window.top.location.href = $home; }, 1200);\n"
        . "    } else {\n"
        . "      alert($msg);\n"
        . "      setTimeout(function(){ window.location.href = $home; }, 1200);\n"
        . "    }\n"
        . "  } catch(e) { window.location.href = $home; }\n"
        . "</script>";
    exit;
}

// Streams a backup file as a download and ends the request.
function streamBackupDownload(string $path, string $downloadName): void {
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    while (ob_get_level() > 0) { ob_end_clean(); }
    $fh = fopen($path, 'rb');
    if ($fh !== false) {
        set_time_limit(0);
        while (!feof($fh)) {
            echo fread($fh, 8192);
            flush();
        }
        fclose($fh);
    }
}

// Download an automatic backup (read-only, so it stays a GET link).
if (($_GET['action'] ?? '') === 'download_auto' && isset($_GET['filename'])) {
    $backupPath = autoBackupPath($autoBackup, (string)$_GET['filename']);
    if ($backupPath !== null) {
        streamBackupDownload($backupPath, basename($backupPath));
        exit();
    }
    $message = "<p><strong>Error:</strong> Backup file not found.</p>";
}

// Manual backup: dump the CHIM database and stream it as a download.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'backup') {
    shell_exec('echo "localhost:5432:dwemer:dwemer:dwemer" > /tmp/.pgpass; chmod 600 /tmp/.pgpass');
    $filename = "manual_backup_" . date("Y-m-d_H-i-s") . ".sql";
    $backupFile = $rootPath . 'data/export_' . $filename;
    $result = shell_exec("HOME=/tmp pg_dump -d dwemer -U dwemer -h localhost > " . escapeshellarg($backupFile) . " 2>&1");
    $firstLine = is_file($backupFile) ? (string)file_get_contents($backupFile, false, null, 0, 100) : '';
    if ($firstLine !== '' && strpos($firstLine, 'pg_dump: error:') === false && strpos($firstLine, 'FATAL:') === false) {
        streamBackupDownload($backupFile, 'dwemer_backup_' . $filename);
        unlink($backupFile);
        exit();
    }
    $message = "<p><strong>Error:</strong> CHIM database backup failed.</p>";
    $detail = $firstLine !== '' ? $firstLine : (string)$result;
    if ($detail !== '') {
        $message .= "<pre>" . htmlspecialchars(substr($detail, 0, 1000)) . "</pre>";
    }
    if (is_file($backupFile)) {
        unlink($backupFile);
    }
    redirectWithMessage($message);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_auto_enabled') {
    try {
        $db->execQuery("CREATE SCHEMA IF NOT EXISTS chim_meta");
        $db->execQuery("CREATE TABLE IF NOT EXISTS chim_meta.settings (key TEXT PRIMARY KEY, value TEXT)");
        $row = $db->fetchOne("SELECT value FROM chim_meta.settings WHERE key='AUTOMATIC_DATABASE_BACKUPS'");
        $enabled = is_array($row) && in_array(strtolower(trim((string)($row['value'] ?? ''))), ['true', '1', 'yes', 'on'], true);
        $db->upsertRowOnConflict('chim_meta.settings', ['key' => 'AUTOMATIC_DATABASE_BACKUPS', 'value' => $enabled ? 'false' : 'true'], 'key');
        $message = "<p><strong>CHIM automatic backups turned " . ($enabled ? 'off' : 'on') . ".</strong></p>";
    } catch (Throwable $e) {
        $message = "<p><strong>Error:</strong> " . htmlspecialchars($e->getMessage()) . "</p>";
    }
    redirectWithMessage($message);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_auto_max') {
    try {
        $maxKeep = max(1, min(10, intval($_POST['auto_max'] ?? 5)));
        $db->execQuery("CREATE SCHEMA IF NOT EXISTS chim_meta");
        $db->execQuery("CREATE TABLE IF NOT EXISTS chim_meta.settings (key TEXT PRIMARY KEY, value TEXT)");
        $db->upsertRowOnConflict('chim_meta.settings', ['key' => 'AUTOMATIC_BACKUP_MAX_COUNT', 'value' => (string)$maxKeep], 'key');
        $message = "<p><strong>CHIM automatic backups now keep up to {$maxKeep} files.</strong></p>";
    } catch (Throwable $e) {
        $message = "<p><strong>Error:</strong> " . htmlspecialchars($e->getMessage()) . "</p>";
    }
    redirectWithMessage($message);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_auto') {
    $filename = (string)($_POST['filename'] ?? '');
    $message = autoBackupPath($autoBackup, $filename) !== null && $autoBackup->deleteBackup($filename)
        ? "<p><strong>✅ Automatic backup deleted:</strong> " . htmlspecialchars($filename) . "</p>"
        : "<p><strong>Error:</strong> Failed to delete backup file.</p>";
    redirectWithMessage($message);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'restore_auto') {
    $backupPath = autoBackupPath($autoBackup, (string)($_POST['filename'] ?? ''));
    $message = $backupPath === null
        ? "<p><strong>Error:</strong> Invalid backup file specified.</p>"
        : restoreChimDatabaseFromFile($backupPath, true, 'CHIM database restored from automatic backup.', $webRoot, $host, $port, $username, $password, $dbname);
    redirectWithMessage($message);
}

// Restore a manual backup that was copied into ui/data/manualbackup (no PHP upload size limit).
$manualBackupDir = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'manualbackup' . DIRECTORY_SEPARATOR;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_from_server') {
    $fullPath = realpath($manualBackupDir . basename((string)($_POST['server_file'] ?? '')));
    $baseDir = realpath($manualBackupDir);
    $message = ($fullPath && $baseDir && strpos($fullPath, $baseDir . DIRECTORY_SEPARATOR) === 0 && strtolower(pathinfo($fullPath, PATHINFO_EXTENSION)) === 'sql' && is_file($fullPath))
        ? restoreChimDatabaseFromFile($fullPath, false, 'CHIM database restored from server file.', $webRoot, $host, $port, $username, $password, $dbname)
        : "<p><strong>Error:</strong> Invalid file selected or file does not exist.</p>";
    redirectWithMessage($message);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'repair_oghma_table') {
    try {
        $repair = repairOghmaTable($db);
        $message = "<p><strong>Oghma table repair completed.</strong></p>";
        $message .= "<p>Rows before: <strong>" . intval($repair['before']) . "</strong> | rows after: <strong>" . intval($repair['after']) . "</strong> | rows removed: <strong>" . intval($repair['removed']) . "</strong>.</p>";
        $message .= "<p>Duplicate topic groups found: <strong>" . intval($repair['duplicate_groups']) . "</strong>.</p>";
        $message .= "<p>Topic uniqueness: <strong>" . (!empty($repair['topic_unique_present']) ? 'ready' : 'not detected') . "</strong>" . (!empty($repair['topic_unique_added']) ? " (repaired)" : "") . ".</p>";
    } catch (Throwable $e) {
        $message = "<p><strong>Error repairing Oghma table:</strong> " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</p>";
    }
    redirectWithMessage($message);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'repair_core_constraints') {
    try {
        $repair = repairCoreConstraints($db);
        $message = "<p><strong>Database constraint repair completed.</strong></p>";

        foreach (['oghma' => 'Oghma', 'conf_opts' => 'Configuration Options'] as $key => $label) {
            $item = $repair[$key] ?? [];
            if (empty($item['table_exists'])) {
                $message .= "<p><strong>{$label}:</strong> table not found, skipped.</p>";
                continue;
            }

            $message .= "<p><strong>{$label}:</strong> rows before <strong>" . intval($item['before'] ?? 0) . "</strong>, rows after <strong>" . intval($item['after'] ?? 0) . "</strong>, rows removed <strong>" . intval($item['removed'] ?? 0) . "</strong>.</p>";
            $message .= "<p>Duplicate groups found: <strong>" . intval($item['duplicate_groups'] ?? 0) . "</strong>. Constraint status: <strong>" . (!empty($item['unique_present']) ? 'ready' : 'not detected') . "</strong>.</p>";
            if (!empty($item['backup_table'])) {
                $message .= "<p>Duplicate rows were backed up to <strong>" . htmlspecialchars(strval($item['backup_table']), ENT_QUOTES, 'UTF-8') . "</strong>.</p>";
            }
        }
    } catch (Throwable $e) {
        $message = "<p><strong>Error repairing database constraints:</strong> " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</p>";
    }
    redirectWithMessage($message);
}

// Factory reset: empty the public schema, load the default database, then apply every database update.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'factory_reset') {
    $serverRoot = dirname(__DIR__);
    $steps = [];
    $stepOutput = '';
    $ok = runPsql('-c ' . escapeshellarg("DROP SCHEMA IF EXISTS public CASCADE; CREATE SCHEMA public;"), $host, $port, $username, $password, $dbname, $stepOutput);
    $steps[] = ['Reset public schema', $ok, $stepOutput];
    if ($ok) {
        $baseSql = $serverRoot . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'database_default.sql';
        $ok = is_file($baseSql) && runPsql('-f ' . escapeshellarg($baseSql), $host, $port, $username, $password, $dbname, $stepOutput);
        $steps[] = ['Import default database', $ok, is_file($baseSql) ? $stepOutput : "SQL file not found: data/database_default.sql"];
    }
    if ($ok) {
        $ok = runPhpScriptAndCapture($serverRoot . DIRECTORY_SEPARATOR . 'debug' . DIRECTORY_SEPARATOR . 'apply_db_updates.php', $stepOutput);
        $steps[] = ['Apply database updates', $ok, $stepOutput];
    }

    $message = $ok
        ? "<p><strong>Factory reset complete.</strong> The CHIM database was reset and rebuilt.</p>"
        : "<p><strong>Error:</strong> Factory reset failed. Check the step output below.</p>";
    foreach ($steps as [$label, $stepOk, $output]) {
        $message .= "<p><strong>" . htmlspecialchars($label) . ":</strong> " . ($stepOk ? 'Success' : 'Failed') . "</p>";
        $output = trim($output);
        if (strlen($output) > 4000) {
            // psql echoes every statement; keep the tail, where errors appear.
            $output = "...\n" . substr($output, -4000);
        }
        if ($output !== '') {
            $message .= "<pre>" . htmlspecialchars($output) . "</pre>";
        }
    }
    redirectWithMessage($message);
}


// Handle reset database versioning entry (single entry)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_db_version') {
    try {
        $tablename = $_POST['tablename'] ?? '';
        if (!empty($tablename)) {
            $db->execQuery("DELETE FROM public.database_versioning WHERE tablename = " . $db->escapeLiteral($tablename));
            $message = "<p><strong>✅ Database version reset successfully!</strong></p>";
            $message .= "<p>Table: <strong>" . htmlspecialchars($tablename) . "</strong></p>";
            $message .= "<p>CHIM re-applies this update automatically the next time a CHIM page loads.</p>";
        } else {
            $message = "<p><strong>Error:</strong> Invalid table name.</p>";
        }
    } catch (Throwable $e) {
        $message = "<p><strong>Error:</strong> " . htmlspecialchars($e->getMessage()) . "</p>";
    }
    redirectWithMessage($message);
}

// Handle reset all database versioning entries
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_all_db_versions') {
    try {
        $result = $db->fetchOne("SELECT COUNT(*) as count FROM public.database_versioning");
        $count = intval($result['count'] ?? 0);
        $db->execQuery("DELETE FROM public.database_versioning");
        $message = "<p><strong>✅ All database versions reset successfully!</strong></p>";
        $message .= "<p>Reset <strong>{$count}</strong> version entries.</p>";
        $message .= "<p><strong>⚠️ Important:</strong> CHIM re-applies these updates automatically the next time a CHIM page loads. This may take several minutes.</p>";
    } catch (Throwable $e) {
        $message = "<p><strong>Error:</strong> " . htmlspecialchars($e->getMessage()) . "</p>";
    }
    redirectWithMessage($message);
}

if (!empty($_SESSION['import_db_flash'])) {
    $message = (string)$_SESSION['import_db_flash'];
    unset($_SESSION['import_db_flash']);
}
?>

<!DOCTYPE html>
<html>
<head>
    <link rel="icon" type="image/x-icon" href="images/favicon.ico">
    <title>Database</title>
    <style>
        /* Font declaration */
        @font-face {
            font-family: 'MagicCards';
            src: url('<?php echo $webRoot; ?>/ui/css/font/MagicCardsNormal.ttf') format('truetype');
            font-weight: normal;
            font-style: normal;
        }
        
        /* Database Manager - Modern styling */
        body {
            font-family: 'Futura CondensedLight', Arial, sans-serif;
            background-color: #2c2c2c;
            color: #f8f9fa;
            font-size: 18px;
            min-height: 100vh;
        }

        h1, h2, h3, h4, h5, h6 {
            color: rgb(242, 124, 17);
            font-family: 'MagicCards', serif;
            margin-bottom: 15px;
        }

        h1 {
            font-size: 32px;
            font-family: 'MagicCards', serif;
            font-weight: normal;
            letter-spacing: 0.5px;
            word-spacing: 8px;
        }

        label {
            font-weight: bold;
            color: #f8f9fa;
        }

        .message {
            background: linear-gradient(135deg, rgba(42, 42, 42, 0.95), rgba(34, 34, 34, 0.98));
            border: 1px solid #3a3a3a;
            border-radius: 10px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15), inset 0 1px rgba(255, 255, 255, 0.03);
            transition: border-color 0.3s ease, box-shadow 0.3s ease;
        }
        
        .message:hover {
            border-color: rgba(242, 124, 17, 0.3);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.25), inset 0 1px rgba(255, 255, 255, 0.05);
        }

        .message p {
            margin: 0 0 10px 0;
            line-height: 150%;
            font-size: 16px;
        }
        
        /* Page header styling */
        .page-header {
            background: linear-gradient(180deg, rgba(42, 42, 42, 0.95), rgba(34, 34, 34, 0.98));
            border: 1px solid #3a3a3a;
            border-radius: 10px;
            padding: 20px 24px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15), inset 0 1px rgba(255, 255, 255, 0.03);
        }
        
        .page-header h1 {
            margin: 0 0 8px 0;
            font-size: 32px;
            color: rgb(242, 124, 17);
            font-family: 'MagicCards', serif;
            font-weight: normal;
            letter-spacing: 0.5px;
            word-spacing: 8px;
        }
        
        .page-subtitle {
            color: #9fb1c9;
            font-size: 16px;
            margin: 0;
            font-family: 'Futura CondensedLight', Arial, sans-serif;
        }
        
        /* Grid container */
        .grid-container {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 20px;
            margin-bottom: 20px;
            align-items: stretch;
        }
        
        @media (max-width: 1400px) {
            .grid-container {
                grid-template-columns: repeat(2, 1fr);
            }
        }
        
        @media (max-width: 768px) {
            .grid-container {
                grid-template-columns: 1fr;
            }
        }
        
        /* Card styling */
        .card-tile {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            height: 100%;
            background: linear-gradient(135deg, rgba(42, 42, 42, 0.95), rgba(34, 34, 34, 0.98));
            border: 1px solid #3a3a3a;
            border-radius: 10px;
            padding: 20px;
            transition: border-color 0.3s ease, box-shadow 0.3s ease;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15), inset 0 1px rgba(255, 255, 255, 0.03);
        }
        
        .card-tile:hover {
            border-color: rgba(242, 124, 17, 0.3);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.25), inset 0 1px rgba(255, 255, 255, 0.05);
        }
        
        .card-content {
            flex-grow: 1;
        }
        
        .card-actions {
            margin-top: auto;
        }
        
        .response-container {
            margin-top: 20px;
        }

        .indent {
            padding-left: 10ch;
        }

        .indent5 {
            padding-left: 5ch;
            padding-right: 20px;
        }

        .button {
            padding: 10px 20px;
            color: #ffffff;
            background: linear-gradient(135deg, rgba(42, 42, 42, 0.95), rgba(34, 34, 34, 0.98));
            border: 1px solid #3a3a3a;
            border-radius: 8px;
            cursor: pointer;
            font-size: 15px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.3s ease;
            margin: 5px;
            font-weight: 500;
            letter-spacing: 0.3px;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.2), inset 0 1px rgba(255, 255, 255, 0.05);
        }

        .button:hover {
            transform: translateY(-1px);
            border-color: rgba(242, 124, 17, 0.5);
            color: rgb(242, 124, 17);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.3), inset 0 1px rgba(255, 255, 255, 0.1);
            text-decoration: none;
        }

        .button:active {
            transform: translateY(1px);
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.2), inset 0 1px rgba(255, 255, 255, 0.05);
        }

        /* Form elements using modern styling */
        input[type="text"],
        select {
            background: rgba(26, 26, 26, 0.8);
            color: #f8f9fa;
            padding: 10px 12px;
            border-radius: 6px;
            border: 1px solid #3a3a3a;
            cursor: pointer;
            width: auto;
            transition: border-color 0.3s ease, box-shadow 0.3s ease, background 0.3s ease;
        }
        
        input[type="text"]:focus,
        select:focus {
            outline: none;
            border-color: rgb(242, 124, 17);
            box-shadow: 0 0 0 3px rgba(242, 124, 17, 0.1);
            background: rgba(26, 26, 26, 0.95);
        }

        pre {
            background-color: #2c2c2c;
            padding: 10px;
            border: 1px solid #4a4a4a;
            border-radius: 8px;
            color: #f8f9fa;
            overflow: auto;
        }

        
        /* Stats grid styling */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
            margin: 15px 0;
        }
        
        .stat-tile {
            background: rgba(26, 26, 26, 0.8);
            border: 1px solid #3a3a3a;
            padding: 10px;
            border-radius: 8px;
            text-align: center;
            transition: border-color 0.3s ease, box-shadow 0.3s ease;
        }
        
        .stat-tile:hover {
            border-color: rgba(242, 124, 17, 0.3);
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
        }
        
        .stat-tile h5 {
            margin: 0 0 5px 0;
            color: #f8f9fa;
            font-size: 14px;
        }
        
        .stat-value {
            margin: 0;
            font-size: 16px;
            font-weight: bold;
            color: #f8f9fa;
        }

        /* Backup list container */
        .backup-list {
            background: rgba(26, 26, 26, 0.8);
            border: 1px solid #3a3a3a;
            border-radius: 8px;
            max-height: 300px;
            overflow-y: auto;
            padding: 0;
            margin: 0;
        }

        .backup-item {
            padding: 12px;
            border-bottom: 1px solid #3a3a3a;
            transition: all 0.3s ease;
        }

        .backup-item:hover {
            background: rgba(42, 42, 42, 0.5);
        }
        
        .backup-info {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 8px;
        }
        
        .backup-details {
            flex-grow: 1;
            min-width: 0;
        }
        
        .backup-filename {
            font-weight: bold;
            font-size: 13px;
            margin-bottom: 4px;
            word-break: break-all;
            color: #f8f9fa;
        }
        
        .backup-meta {
            font-size: 11px;
            color: #ccc;
            display: flex;
            justify-content: space-between;
        }
        
        .backup-actions {
            display: flex;
            gap: 4px;
            flex-wrap: wrap;
        }
        
        .backup-btn {
            color: white;
            padding: 4px 8px;
            border: none;
            border-radius: 3px;
            font-size: 11px;
            cursor: pointer;
            flex: 1;
        }

        .backup-actions form {
            display: contents;
        }

        /* Instruction box styling */
        .instruction-box {
            background: rgba(23, 101, 41, 0.1);
            border: 1px solid #176529;
            border-radius: 8px;
            padding: 15px;
            margin: 15px 0;
        }
        
        code {
            background-color: #000000;
            padding: 2px 6px;
            border-radius: 3px;
            color: #f8f9fa;
        }
        
        /* Empty state styling */
        .empty-state {
            text-align: center;
            padding: 30px 20px;
            color: #888;
            font-style: italic;
            background: rgba(26, 26, 26, 0.8);
            border-radius: 8px;
            border: 1px dashed #3a3a3a;
            margin: 15px 0;
        }
        
        .empty-state-icon {
            font-size: 24px;
            margin-bottom: 10px;
        }
        
        /* Version table styling */
        .version-table-container {
            max-height: 400px;
            overflow-y: auto;
            border: 1px solid #3a3a3a;
            border-radius: 8px;
            background: rgba(26, 26, 26, 0.8);
        }
        
        .version-table {
            width: 100%;
            border-collapse: collapse;
        }
        
        .version-table thead {
            position: sticky;
            top: 0;
            background: rgba(26, 26, 26, 0.95);
            border-bottom: 2px solid rgba(242, 124, 17, 0.3);
            z-index: 1;
        }
        
        .version-table th {
            padding: 12px;
            font-weight: bold;
            color: rgb(242, 124, 17);
            border-bottom: 1px solid #3a3a3a;
        }
        
        .version-table tbody tr {
            border-bottom: 1px solid #3a3a3a;
            transition: background-color 0.3s ease;
        }
        
        .version-table tbody tr:hover {
            background: rgba(242, 124, 17, 0.05);
        }
        
        .version-table td {
            padding: 10px;
            color: #f8f9fa;
        }

        /* Loading overlay */
        .loading-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.85);
            z-index: 9999;
            justify-content: center;
            align-items: center;
            flex-direction: column;
        }

        .loading-overlay.active {
            display: flex;
        }

        .loading-content {
            text-align: center;
            color: #f8f9fa;
        }

        .loading-spinner {
            width: 60px;
            height: 60px;
            border: 6px solid rgba(138, 155, 182, 0.3);
            border-top: 6px solid #3b82f6;
            border-radius: 50%;
            animation: spin 1s linear infinite;
            margin: 0 auto 20px;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        .loading-text {
            font-size: 24px;
            margin-bottom: 10px;
            font-weight: bold;
        }

        .loading-subtext {
            font-size: 14px;
            color: #ccc;
            max-width: 400px;
            line-height: 1.5;
        }

        .loading-bar-container {
            width: 400px;
            height: 6px;
            background-color: rgba(138, 155, 182, 0.3);
            border-radius: 3px;
            margin: 20px auto 10px;
            overflow: hidden;
        }

        .loading-bar {
            height: 100%;
            background: linear-gradient(90deg, #3b82f6, #60a5fa);
            animation: progress 2s ease-in-out infinite;
        }

        @keyframes progress {
            0% { width: 0%; }
            50% { width: 70%; }
            100% { width: 100%; }
        }
    </style>
</head>
<body>
    <!-- Restore Loading Overlay -->
    <div id="importLoadingOverlay" class="loading-overlay">
        <div class="loading-content">
            <div class="loading-spinner"></div>
            <div class="loading-text">Restoring CHIM Database...</div>
            <div class="loading-bar-container">
                <div class="loading-bar"></div>
            </div>
            <div class="loading-subtext">
                This may take several minutes for large databases.<br>
                Please do not close or refresh this page.
            </div>
        </div>
    </div>
    <!-- Loading Overlay -->
    <div id="factoryResetOverlay" class="loading-overlay">
        <div class="loading-content">
            <div class="loading-spinner"></div>
            <div class="loading-text">Resetting Database...</div>
            <div class="loading-bar-container">
                <div class="loading-bar"></div>
            </div>
            <div class="loading-subtext">
                This may take several minutes.<br>
                Please do not close or refresh this page.
            </div>
        </div>
    </div>
<?php if ($isEmbed): ?>
<style> main { padding-top: 20px; } </style>
<?php endif; ?>
<div class="indent5">
    <div class="page-header">
        <h1>Database</h1>
        <div class="page-subtitle">Back up, restore, repair, reset and inspect the CHIM database.</div>
    </div>

    <?php
    if (!empty($message)) {
        echo '<div class="message">';
        echo $message;
        echo '</div>';
    }
    ?>

    <!-- Main Grid Container -->
    <div class="grid-container">

        <!-- Manual Backup Section (CHIM database only) -->
        <div class="card-tile">
            <div class="card-content">
                <h3>📦 Manual Backup</h3>
                <p>Download a backup of the CHIM database as an SQL file.</p>
                <p style="color: #ccc; font-size: 14px;">CHIM only. Other mods' databases are not included.</p>
            </div>
            <div class="card-actions">
                <form method="post" style="margin: 0;">
                    <input type="hidden" name="action" value="backup">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <button type="submit" class="button" style="background-color: #176529; color: white; width: 100%;">
                        Create Backup
                    </button>
                </form>
            </div>
        </div>

        <!-- Database Manager Section -->
        <div class="card-tile">
            <div class="card-content">
                <h3>🗄️ Database Access</h3>
                <p>Access the pgAdmin database manager for advanced database management.</p>
                <p><strong>Login:</strong> username = dwemer & password = dwemer</p>
            </div>
            <div class="card-actions">
                <a href="/pgAdmin/" target="_blank" class="button" style="background-color: rgb(1 53 166 / 90%); color: white; width: 100%; text-align: center;">
                    Open Database Manager
                </a>
            </div>
        </div>

        <!-- Maintenance Section -->
        <div class="card-tile">
            <div class="card-content">
                <h3>🔧 Database Maintenance</h3>
                <p>Optimize and clean your database. This will compact the database and reclaim unused space.</p>
                <p><strong>⚠️ Important:</strong> Make sure Skyrim is stopped before running maintenance.</p>
            </div>
            <div class="card-actions">
                <form method="post" action="<?php echo $webRoot; ?>/ui/vacuum_db.php" target="Database_maintenance" style="margin: 0;" onsubmit="if (!confirm('Database maintenance will optimize and compact the database.\n\n- Make sure Skyrim game is stopped\n- To reclaim unused space, free temporary space is required\n- During this operation tables will be locked, do not interrupt\n- This could take some time, please wait until you see the confirmation\n\nContinue?')) { return false; } window.open('', 'Database_maintenance', 'resizable=yes,scrollbars=yes,titlebar=no,width=800,height=600'); return true;">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <button type="submit" class="button" style="background-color: #fd7e14; color: white; width: 100%;">
                        Run Database Maintenance
                    </button>
                </form>
            </div>
        </div>

        <!-- Factory Reset Section -->
        <div class="card-tile" style="border-color: #dc3545;">
            <div class="card-content">
                <h3>💥 Factory Reset Database</h3>
                <p>Completely wipe and reinstall the entire database to the default configuration.</p>
                <p><strong>⚠️ DANGER:</strong> This will permanently delete data including events, diaries, and memories.</p>
            </div>
            <div class="card-actions">
                <form method="post" style="margin: 0;" onsubmit="if (!confirm('⚠️ FACTORY RESET DATABASE\n\nThis will wipe and reinstall the entire database to the default configuration.\n\n❌ ALL DATA WILL BE PERMANENTLY LOST:\n- All event logs\n- All diaries and memories\n- All custom Oghma and NPC Biography management profiles\n\n✅ Database will be reset to fresh installation state\n\nThis action CANNOT be undone!\n\nAre you absolutely sure you want to continue?')) { return false; } document.getElementById('factoryResetOverlay').classList.add('active'); return true;">
                    <input type="hidden" name="action" value="factory_reset">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <button type="submit" class="button" style="background-color: #dc3545; color: white; width: 100%;">
                        Factory Reset Database
                    </button>
                </form>
            </div>
        </div>

    </div>

    <!-- CHIM database backups (CHIM only) -->
    <?php
    $automaticBackups = $autoBackup->getBackups();
    $totalBackupsSize = 0;
    foreach ($automaticBackups as $backup) {
        $totalBackupsSize += $backup['size'];
    }
    $currentMax = 5;
    $autoEnabled = false;
    try {
        $rowEn = $db->fetchOne("SELECT value FROM chim_meta.settings WHERE key='AUTOMATIC_DATABASE_BACKUPS'");
        if (is_array($rowEn) && isset($rowEn['value'])) {
            $autoEnabled = in_array(strtolower(trim((string)$rowEn['value'])), ['true', '1', 'yes', 'on'], true);
        }
        $rowMax = $db->fetchOne("SELECT value FROM chim_meta.settings WHERE key='AUTOMATIC_BACKUP_MAX_COUNT'");
        if (is_array($rowMax) && isset($rowMax['value'])) {
            $v = intval($rowMax['value']);
            if ($v >= 1 && $v <= 10) { $currentMax = $v; }
        }
    } catch (Throwable $e) {
        // chim_meta.settings may not exist yet; the defaults apply.
    }
    if (!is_dir($manualBackupDir)) {
        @mkdir($manualBackupDir, 0755, true);
    }
    $sqlFiles = glob($manualBackupDir . '*.sql') ?: [];
    ?>
    <div class="message" style="margin-bottom: 10px;">
        <h3 style="margin-bottom: 6px;">💾 CHIM database backups (CHIM only)</h3>
        <p style="margin: 0;">These tools back up the CHIM database only.</p>
    </div>
    <div class="grid-container" style="grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));">

        <!-- Automatic backups -->
        <div class="message">
            <h3>🤖 Automatic Backups</h3>
            <p>CHIM backs up its database each time the server starts, keeping the newest <?php echo (int)$currentMax; ?> and deleting older ones.</p>

            <div class="stats-grid">
                <div class="stat-tile">
                    <h5>Status</h5>
                    <form method="post" style="margin:0;">
                        <input type="hidden" name="action" value="toggle_auto_enabled">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <button type="submit" class="button" style="background-color: <?php echo ($autoEnabled ? '#176529' : '#6c757d'); ?>; color: #fff; padding: 6px 12px; font-size: 14px;">
                            <?php echo ($autoEnabled ? '✅ On' : '❌ Off'); ?>
                        </button>
                    </form>
                </div>

                <div class="stat-tile">
                    <h5>Available</h5>
                    <form method="post" style="margin:0; display:flex; gap:6px; justify-content:center; align-items:center;">
                        <input type="hidden" name="action" value="update_auto_max">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <span style="font-size: 16px; font-weight: bold; color: #f8f9fa;"><?php echo count($automaticBackups); ?> / </span>
                        <select name="auto_max" aria-label="Automatic backups to keep" onchange="this.form.submit()">
                            <?php for ($i = 1; $i <= 10; $i++): ?>
                                <option value="<?php echo $i; ?>" <?php echo ((int)$currentMax === $i ? 'selected' : ''); ?>><?php echo $i; ?></option>
                            <?php endfor; ?>
                        </select>
                    </form>
                </div>

                <div class="stat-tile">
                    <h5>Total Size</h5>
                    <p class="stat-value" style="color: #eaee05;">
                        <?php echo AutomaticBackup::formatFileSize($totalBackupsSize); ?>
                    </p>
                </div>
            </div>

            <?php if (!empty($automaticBackups)): ?>
                <div class="backup-list">
                    <?php foreach ($automaticBackups as $index => $backup):
                        $backupName = (string)$backup['filename'];
                        $backupNameJs = htmlspecialchars(json_encode($backupName, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
                    ?>
                        <div class="backup-item" style="<?php echo $index === count($automaticBackups) - 1 ? 'border-bottom: none;' : ''; ?>">
                            <div class="backup-info">
                                <div class="backup-details">
                                    <div class="backup-filename"><?php echo htmlspecialchars($backupName); ?></div>
                                    <div class="backup-meta">
                                        <span>📁 <?php echo AutomaticBackup::formatFileSize($backup['size']); ?></span>
                                    </div>
                                </div>
                            </div>

                            <div class="backup-actions">
                                <a href="?action=download_auto&amp;filename=<?php echo urlencode($backupName); ?>"
                                   class="button backup-btn" style="background-color: #176529;"
                                   title="Download backup file" aria-label="Download <?php echo htmlspecialchars($backupName); ?>">📥</a>
                                <form method="post" onsubmit="if (!confirm('⚠️ RESTORE CHIM DATABASE\n\nRestore from: ' + <?php echo $backupNameJs; ?> + '\n\nThis will COMPLETELY REPLACE the CHIM database with this backup.\n\n❌ All current CHIM data will be lost!\n\nAre you absolutely sure you want to continue?')) { return false; } document.getElementById('importLoadingOverlay').classList.add('active'); return true;">
                                    <input type="hidden" name="action" value="restore_auto">
                                    <input type="hidden" name="filename" value="<?php echo htmlspecialchars($backupName); ?>">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                    <button type="submit" class="button backup-btn" style="background-color: rgb(1 53 166 / 90%);"
                                            title="Restore the CHIM database from this backup" aria-label="Restore <?php echo htmlspecialchars($backupName); ?>">🔄</button>
                                </form>
                                <form method="post" onsubmit="return confirm('⚠️ DELETE BACKUP\n\nDelete: ' + <?php echo $backupNameJs; ?> + '\n\nThis action cannot be undone!\n\nAre you sure you want to permanently delete this backup?');">
                                    <input type="hidden" name="action" value="delete_auto">
                                    <input type="hidden" name="filename" value="<?php echo htmlspecialchars($backupName); ?>">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                    <button type="submit" class="button backup-btn" style="background-color: rgba(166, 53, 63, 0.9);"
                                            title="Delete this backup file" aria-label="Delete <?php echo htmlspecialchars($backupName); ?>">🗑️</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">📂</div>
                    <p style="margin: 0;">No automatic backups available yet.</p>
                    <?php if ($autoEnabled): ?>
                        <small style="color: #ffffff; display: block; margin-top: 8px;">Backups will be created on server restart.</small>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Restore a manual backup from the server folder -->
        <div class="message">
            <h3>📂 Restore Manual Backup</h3>
            <p>Restore a CHIM database backup file from the server folder.</p>

            <div class="instruction-box">
                <h4 style="color: #4ade80; margin: 0 0 10px 0;">Instructions</h4>
                <ol style="color: #f8f9fa; margin: 0; padding-left: 20px; font-size: 14px;">
                    <li>Click [Open Server Folder] in CHIM.exe</li>
                    <li>Navigate to: ui/data/manualbackup</li>
                    <li>Copy your <code>backup.sql</code> backup file there</li>
                    <li>Refresh this page, select the file below and click Import. Large files take a while, so do not refresh the page.</li>
                </ol>
                <p style="margin: 10px 0 0 0; font-size: 13px; color: #ccc;">This bypasses PHP upload limits and handles files of any size.</p>
            </div>

            <?php if (!empty($sqlFiles)): ?>
                <form method="post" onsubmit="if (!confirm('⚠️ RESTORE CHIM DATABASE\n\nThis will COMPLETELY REPLACE the CHIM database with the selected backup.\n\n❌ All current CHIM data will be lost!\n\nAre you absolutely sure?')) { return false; } document.getElementById('importLoadingOverlay').classList.add('active'); return true;">
                    <input type="hidden" name="action" value="import_from_server">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <label for="server_file" style="color: #f8f9fa; font-weight: bold; display: block; margin-bottom: 8px;">Available SQL files on server:</label>
                    <select name="server_file" id="server_file" required style="width: 100%; padding: 10px; margin: 10px 0;">
                        <?php foreach ($sqlFiles as $sqlFile): ?>
                            <option value="<?php echo htmlspecialchars(basename($sqlFile)); ?>">
                                <?php echo htmlspecialchars(basename($sqlFile)); ?> (<?php echo AutomaticBackup::formatFileSize(filesize($sqlFile)); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="button" style="background-color: #176529; color: white; padding: 12px 24px; margin-top: 10px; width: 100%; font-size: 16px;">
                        🚀 Import from Server
                    </button>
                </form>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">📁</div>
                    <p style="margin: 0; color: #ccc;">No SQL files found in the manual backup folder.</p>
                    <small style="color: #888; display: block; margin-top: 5px;">Place .sql files in the ui/data/manualbackup folder to import them.</small>
                </div>
            <?php endif; ?>
        </div>

    </div>

    <!-- Database Versioning Manager Section -->
    <?php
    // Query database versioning entries
    $dbVersions = [];
    try {
        $dbVersions = $db->fetchAll("SELECT tablename, version FROM public.database_versioning ORDER BY tablename ASC");
    } catch (Throwable $e) {
        // Table might not exist yet, ignore error
    }
    
    // Helper function to format version number as readable date
    function formatVersionDate($version) {
        // Version format: YYYYMMDDNNN (e.g., 20251207001)
        $str = (string)$version;
        if (strlen($str) >= 8) {
            $year = substr($str, 0, 4);
            $month = substr($str, 4, 2);
            $day = substr($str, 6, 2);
            $revision = strlen($str) > 8 ? substr($str, 8) : '001';
            return "{$year}-{$month}-{$day} (rev {$revision})";
        }
        return $version;
    }
    ?>
    
    <div class="message">
        <h3>🗄️ Database Versioning Manager</h3>
        <p>This table tracks which database updates have been applied. Resetting an entry makes CHIM re-apply that update automatically the next time a CHIM page loads.</p>
        
        <div class="instruction-box">
            <h4 style="color: #4ade80; margin: 0 0 10px 0;">ℹ️ How It Works</h4>
            <ul style="color: #f8f9fa; margin: 0; padding-left: 20px; font-size: 14px; line-height: 1.6;">
                <li>Each entry represents a database update that has been applied</li>
                <li><strong>Reset Individual Entry:</strong> Deletes one entry - CHIM re-applies that update automatically the next time a CHIM page loads</li>
                <li><strong>Reset All:</strong> Deletes all entries - CHIM re-applies these updates automatically the next time a CHIM page loads (may take several minutes)</li>
                <li><strong>⚠️ Important:</strong> No restart is needed; the next CHIM page load applies the updates</li>
            </ul>
        </div>
        
        <?php if (!empty($dbVersions)): ?>
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
                <h4 style="margin: 0;">Version Entries (<?php echo count($dbVersions); ?> total)</h4>
                <div style="display: flex; gap: 8px; flex-wrap: wrap; justify-content: flex-end;">
                <form method="post" style="margin: 0;" onsubmit="return confirm('Repair Oghma Table\n\nThis fixes missing Oghma topic uniqueness required for CSV imports and game-startup imports. It preserves custom entries where possible. Continue?');">
                    <input type="hidden" name="action" value="repair_oghma_table">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <button type="submit" class="button" style="background-color: #176529; color: white; padding: 8px 16px; font-size: 14px;">
                        Repair Oghma Table
                    </button>
                </form>
                <form method="post" style="margin: 0;" onsubmit="return confirm('Repair Database Constraints\n\nUse this when Oghma CSV imports, settings, or startup imports fail with ON CONFLICT constraint errors. Duplicate rows will be backed up before repair. Make sure Skyrim is stopped before continuing.');">
                    <input type="hidden" name="action" value="repair_core_constraints">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <button type="submit" class="button" style="background-color: #0d6efd; color: white; padding: 8px 16px; font-size: 14px;">
                        Repair Database Constraints
                    </button>
                </form>
                <form method="post" style="margin: 0;" onsubmit="return confirm('⚠️ RESET ALL DATABASE VERSIONS\n\nThis will delete ALL version entries.\n\n⚠️ WARNING:\n- CHIM re-applies these updates automatically the next time a CHIM page loads\n- This may take several minutes\n- Some updates may overwrite or modify data\n\nAre you absolutely sure you want to continue?');">
                    <input type="hidden" name="action" value="reset_all_db_versions">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <button type="submit" class="button" style="background-color: #dc3545; color: white; padding: 8px 16px; font-size: 14px;">
                        🔄 Reset All Versions
                    </button>
                </form>
                </div>
            </div>
            
            <div class="version-table-container">
                <table class="version-table">
                    <thead>
                        <tr>
                            <th style="text-align: left;">Table/Feature Name</th>
                            <th style="text-align: left;">Version</th>
                            <th style="text-align: center; width: 120px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dbVersions as $index => $entry): ?>
                            <tr>
                                <td style="font-family: monospace; font-size: 13px;">
                                    <?php echo htmlspecialchars($entry['tablename']); ?>
                                </td>
                                <td style="font-size: 12px; color: #ccc;">
                                    <?php echo htmlspecialchars(formatVersionDate($entry['version'])); ?>
                                </td>
                                <td style="text-align: center;">
                                    <form method="post" style="margin: 0;" onsubmit="return confirm('⚠️ RESET VERSION ENTRY\n\nTable: ' + <?php echo htmlspecialchars(json_encode((string)$entry['tablename'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8'); ?> + '\nVersion: ' + <?php echo htmlspecialchars(json_encode((string)$entry['version'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8'); ?> + '\n\nCHIM re-applies this update automatically the next time a CHIM page loads.\n\nAre you sure?');">
                                        <input type="hidden" name="action" value="reset_db_version">
                                        <input type="hidden" name="tablename" value="<?php echo htmlspecialchars($entry['tablename']); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                        <button type="submit" class="button" style="background-color: #fd7e14; color: white; padding: 4px 12px; font-size: 12px;">
                                            🔄 Reset
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon">📋</div>
                <p style="margin: 0;">No database versioning entries found.</p>
                <small style="color: #666; display: block; margin-top: 8px;">The database_versioning table is empty or does not exist yet.</small>
            </div>
        <?php endif; ?>
    </div>
</div>

</body>
</html>
