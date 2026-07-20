<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "Usage: php tests/phase2c_migration_verify.php PHASE2A.sqlite PHASE2C.sqlite\n");
    exit(2);
}

const PAGEFLOW_PHASE2A_MIGRATION_ID = '20260717075420';
const PAGEFLOW_PHASE2A_MIGRATION_FILE = '20260717075420_account_status.sql';
const PAGEFLOW_PHASE2C_MIGRATION_ID = '20260717110500';
const PAGEFLOW_PHASE2C_MIGRATION_FILE = '20260717110500_audit_events.sql';

/** @return array{path: string, database: SQLite3} */
function pageflow_phase2c_open(string $path): array
{
    if (!str_starts_with($path, '/') || is_link($path) || !is_file($path)) {
        throw new RuntimeException('Each database must be an absolute regular non-symbolic-link file.');
    }
    $canonical = realpath($path);
    if ($canonical === false || $canonical !== $path) {
        throw new RuntimeException('Each database path must already be canonical.');
    }

    $database = new SQLite3($canonical, SQLITE3_OPEN_READONLY);
    $database->enableExceptions(true);
    $database->busyTimeout(5000);
    $database->exec('PRAGMA query_only = ON');

    return ['path' => $canonical, 'database' => $database];
}

function pageflow_phase2c_identifier(string $identifier): string
{
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
        throw new RuntimeException('Unsafe schema identifier.');
    }
    return '"' . str_replace('"', '""', $identifier) . '"';
}

/** @return list<array<string, mixed>> */
function pageflow_phase2c_rows(SQLite3 $database, string $sql): array
{
    $result = $database->query($sql);
    if (!$result instanceof SQLite3Result) {
        throw new RuntimeException('A verification query returned no result.');
    }
    $rows = [];
    while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
        $rows[] = $row;
    }
    return $rows;
}

/** @return list<string> */
function pageflow_phase2c_tables(SQLite3 $database): array
{
    return array_map(
        static fn (array $row): string => (string) $row['name'],
        pageflow_phase2c_rows(
            $database,
            "SELECT name FROM sqlite_schema WHERE type='table' "
            . "AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )
    );
}

/** @return list<string> */
function pageflow_phase2c_columns(SQLite3 $database, string $table): array
{
    return array_map(
        static fn (array $row): string => (string) $row['name'],
        pageflow_phase2c_rows(
            $database,
            'PRAGMA table_xinfo(' . pageflow_phase2c_identifier($table) . ')'
        )
    );
}

/** @return list<string> */
function pageflow_phase2c_schema(SQLite3 $database, array $excludedNames): array
{
    $manifest = [];
    foreach (pageflow_phase2c_rows(
        $database,
        "SELECT type, name, tbl_name, sql FROM sqlite_schema "
        . "WHERE sql IS NOT NULL ORDER BY type, name, tbl_name, sql"
    ) as $row) {
        if (in_array((string) $row['name'], $excludedNames, true)
            || in_array((string) $row['tbl_name'], $excludedNames, true)
        ) {
            continue;
        }
        $manifest[] = json_encode(
            array_values($row),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }
    return $manifest;
}

/** @return list<string> */
function pageflow_phase2c_fk_manifest(SQLite3 $database): array
{
    $manifest = array_map(
        static fn (array $row): string => json_encode(
            array_values($row),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ),
        pageflow_phase2c_rows($database, 'PRAGMA foreign_key_check')
    );
    sort($manifest, SORT_STRING);
    return $manifest;
}

function pageflow_phase2c_content(SQLite3 $database, string $table): string
{
    $columns = pageflow_phase2c_columns($database, $table);
    $expressions = [];
    foreach ($columns as $column) {
        $quoted = pageflow_phase2c_identifier($column);
        $expressions[] = 'typeof(' . $quoted . ')';
        $expressions[] = 'quote(' . $quoted . ')';
    }
    $result = $database->query(
        'SELECT ' . implode(', ', $expressions)
        . ' FROM ' . pageflow_phase2c_identifier($table)
    );
    if (!$result instanceof SQLite3Result) {
        throw new RuntimeException('Could not fingerprint a legacy table.');
    }
    $rows = [];
    while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
        $rows[] = json_encode(
            $row,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }
    sort($rows, SORT_STRING);
    return hash('sha256', implode("\n", $rows) . ($rows === [] ? '' : "\n"));
}

try {
    $before = pageflow_phase2c_open($argv[1]);
    $after = pageflow_phase2c_open($argv[2]);
    $beforeDb = $before['database'];
    $afterDb = $after['database'];

    if ($beforeDb->querySingle('PRAGMA integrity_check') !== 'ok'
        || $afterDb->querySingle('PRAGMA integrity_check') !== 'ok'
    ) {
        throw new RuntimeException('integrity_check did not return ok.');
    }
    if ((int) $beforeDb->querySingle('PRAGMA user_version')
        !== (int) $afterDb->querySingle('PRAGMA user_version')
    ) {
        throw new RuntimeException('PRAGMA user_version changed.');
    }
    $beforeForeignKeys = pageflow_phase2c_fk_manifest($beforeDb);
    $afterForeignKeys = pageflow_phase2c_fk_manifest($afterDb);
    if ($beforeForeignKeys !== $afterForeignKeys) {
        throw new RuntimeException('The foreign-key violation manifest changed.');
    }

    $beforeTables = pageflow_phase2c_tables($beforeDb);
    $afterTables = pageflow_phase2c_tables($afterDb);
    $expectedTables = $beforeTables;
    $expectedTables[] = 'audit_events';
    sort($expectedTables, SORT_STRING);
    if ($afterTables !== $expectedTables) {
        throw new RuntimeException('The migrated table set is not the approved additive set.');
    }
    if (pageflow_phase2c_schema($beforeDb, [])
        !== pageflow_phase2c_schema($afterDb, ['audit_events'])
    ) {
        throw new RuntimeException('A pre-existing schema object changed.');
    }

    foreach ($beforeTables as $table) {
        if (pageflow_phase2c_columns($beforeDb, $table)
            !== pageflow_phase2c_columns($afterDb, $table)
        ) {
            throw new RuntimeException('A legacy table column layout changed: ' . $table);
        }
        if ($table === 'schema_migrations') {
            continue;
        }
        if (!hash_equals(
            pageflow_phase2c_content($beforeDb, $table),
            pageflow_phase2c_content($afterDb, $table)
        )) {
            throw new RuntimeException('Legacy logical content changed: ' . $table);
        }
    }

    $auditColumns = pageflow_phase2c_rows($afterDb, 'PRAGMA table_info(audit_events)');
    if (array_map(static fn (array $row): string => (string) $row['name'], $auditColumns)
        !== ['id', 'occurred_at_utc', 'actor_user_id', 'action', 'resource_type', 'resource_id', 'metadata_json']
        || (int) $afterDb->querySingle('SELECT COUNT(*) FROM audit_events') !== 0
    ) {
        throw new RuntimeException('The audit_events table is not the approved empty additive table.');
    }
    $expectedIndexes = [
        'audit_events_action_time_idx' => [['action', 0], ['occurred_at_utc', 1], ['id', 1]],
        'audit_events_actor_time_idx' => [['actor_user_id', 0], ['occurred_at_utc', 1], ['id', 1]],
        'audit_events_resource_idx' => [
            ['resource_type', 0], ['resource_id', 0], ['occurred_at_utc', 1], ['id', 1],
        ],
    ];
    $actualIndexes = [];
    foreach (pageflow_phase2c_rows($afterDb, 'PRAGMA index_list(audit_events)') as $index) {
        $name = (string) $index['name'];
        $actualIndexes[$name] = array_map(
            static fn (array $row): array => [(string) $row['name'], (int) $row['desc']],
            array_values(array_filter(
                pageflow_phase2c_rows(
                    $afterDb,
                    'PRAGMA index_xinfo(' . pageflow_phase2c_identifier($name) . ')'
                ),
                static fn (array $row): bool => (int) $row['key'] === 1
            ))
        );
    }
    ksort($actualIndexes, SORT_STRING);
    if ($actualIndexes !== $expectedIndexes) {
        throw new RuntimeException('The audit_events indexes are invalid.');
    }

    $expectedLedger = [];
    foreach ([
        [PAGEFLOW_PHASE2A_MIGRATION_ID, PAGEFLOW_PHASE2A_MIGRATION_FILE],
        [PAGEFLOW_PHASE2C_MIGRATION_ID, PAGEFLOW_PHASE2C_MIGRATION_FILE],
    ] as [$id, $filename]) {
        $checksum = hash_file(
            'sha256',
            dirname(__DIR__) . '/database/migrations/' . $filename
        );
        if (!is_string($checksum)) {
            throw new RuntimeException('A migration artifact could not be fingerprinted.');
        }
        $expectedLedger[] = [$id, $filename, $checksum];
    }
    $actualLedger = array_map(
        static fn (array $row): array => [
            (string) $row['migration_id'],
            (string) $row['filename'],
            (string) $row['checksum_sha256'],
        ],
        pageflow_phase2c_rows(
            $afterDb,
            'SELECT migration_id, filename, checksum_sha256 '
            . 'FROM schema_migrations ORDER BY migration_id'
        )
    );
    if ($actualLedger !== $expectedLedger) {
        throw new RuntimeException('The ordered migration ledger is invalid.');
    }

    $summary = [
        'pre_migration' => $before['path'],
        'migrated' => $after['path'],
        'integrity_check' => 'ok',
        'user_version' => (int) $afterDb->querySingle('PRAGMA user_version'),
        'foreign_key_violations' => count($afterForeignKeys),
        'legacy_tables_compared' => count($beforeTables) - 1,
        'legacy_schema' => 'match',
        'legacy_logical_content' => 'match',
        'audit_events_rows' => 0,
        'migration_ledger' => 'verified',
    ];
    $beforeDb->close();
    $afterDb->close();
    echo json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'Phase 2C migration verification failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
