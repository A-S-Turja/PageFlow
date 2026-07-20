<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "Usage: php tests/phase2a_migration_verify.php PRE_MIGRATION.sqlite MIGRATED.sqlite\n");
    exit(2);
}

const PAGEFLOW_PHASE2A_MIGRATION_ID = '20260717075420';
const PAGEFLOW_PHASE2A_MIGRATION_FILE = '20260717075420_account_status.sql';

/** @return array{path: string, database: SQLite3} */
function pageflow_phase2a_open(string $path): array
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

    return ['path' => $canonical, 'database' => $database];
}

function pageflow_phase2a_identifier(string $identifier): string
{
    return '"' . str_replace('"', '""', $identifier) . '"';
}

/** @return list<array<string, mixed>> */
function pageflow_phase2a_rows(SQLite3 $database, string $sql): array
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
function pageflow_phase2a_columns(SQLite3 $database, string $table): array
{
    $rows = pageflow_phase2a_rows(
        $database,
        'PRAGMA table_xinfo(' . pageflow_phase2a_identifier($table) . ')'
    );

    return array_map(
        static fn (array $row): string => (string) $row['name'],
        array_values(array_filter(
            $rows,
            static fn (array $row): bool => (int) ($row['hidden'] ?? 0) !== 1
        ))
    );
}

/** @param list<string> $columns */
function pageflow_phase2a_content_fingerprint(
    SQLite3 $database,
    string $table,
    array $columns
): string {
    $expressions = [];
    foreach ($columns as $column) {
        $quoted = pageflow_phase2a_identifier($column);
        $expressions[] = 'typeof(' . $quoted . ')';
        $expressions[] = 'quote(' . $quoted . ')';
    }

    $result = $database->query(
        'SELECT ' . implode(', ', $expressions)
        . ' FROM ' . pageflow_phase2a_identifier($table)
    );
    if (!$result instanceof SQLite3Result) {
        throw new RuntimeException('Could not fingerprint a legacy table.');
    }

    $lines = [];
    while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
        $lines[] = json_encode(
            $row,
            JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }
    sort($lines, SORT_STRING);

    return hash('sha256', implode("\n", $lines) . ($lines === [] ? '' : "\n"));
}

/** @return list<string> */
function pageflow_phase2a_table_names(SQLite3 $database): array
{
    return array_map(
        static fn (array $row): string => (string) $row['name'],
        pageflow_phase2a_rows(
            $database,
            "SELECT name FROM sqlite_schema "
            . "WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )
    );
}

/** @return list<string> */
function pageflow_phase2a_foreign_key_manifest(SQLite3 $database): array
{
    $lines = array_map(
        static fn (array $row): string => json_encode(
            array_values($row),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ),
        pageflow_phase2a_rows($database, 'PRAGMA foreign_key_check')
    );
    sort($lines, SORT_STRING);

    return $lines;
}

/** @return list<string> */
function pageflow_phase2a_schema_manifest(SQLite3 $database, array $excludedNames): array
{
    $rows = pageflow_phase2a_rows(
        $database,
        "SELECT type, name, tbl_name, sql FROM sqlite_schema "
        . "WHERE sql IS NOT NULL ORDER BY type, name, tbl_name, sql"
    );
    $lines = [];
    foreach ($rows as $row) {
        if (in_array((string) $row['name'], $excludedNames, true)
            || in_array((string) $row['tbl_name'], $excludedNames, true)
        ) {
            continue;
        }
        $lines[] = json_encode(
            array_values($row),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    return $lines;
}

try {
    $before = pageflow_phase2a_open($argv[1]);
    $after = pageflow_phase2a_open($argv[2]);
    $beforeDb = $before['database'];
    $afterDb = $after['database'];

    foreach ([$beforeDb, $afterDb] as $database) {
        if ($database->querySingle('PRAGMA integrity_check') !== 'ok') {
            throw new RuntimeException('integrity_check did not return ok.');
        }
    }
    if ((int) $beforeDb->querySingle('PRAGMA user_version')
        !== (int) $afterDb->querySingle('PRAGMA user_version')
    ) {
        throw new RuntimeException('PRAGMA user_version changed.');
    }

    $beforeForeignKeys = pageflow_phase2a_foreign_key_manifest($beforeDb);
    $afterForeignKeys = pageflow_phase2a_foreign_key_manifest($afterDb);
    if ($beforeForeignKeys !== $afterForeignKeys) {
        throw new RuntimeException('The foreign-key violation manifest changed.');
    }

    $beforeTables = pageflow_phase2a_table_names($beforeDb);
    $afterTables = pageflow_phase2a_table_names($afterDb);
    $expectedAfterTables = $beforeTables;
    $expectedAfterTables[] = 'schema_migrations';
    sort($expectedAfterTables, SORT_STRING);
    if ($afterTables !== $expectedAfterTables) {
        throw new RuntimeException('The migrated table set is not the approved additive set.');
    }

    if (pageflow_phase2a_schema_manifest($beforeDb, ['users'])
        !== pageflow_phase2a_schema_manifest($afterDb, ['users', 'schema_migrations'])
    ) {
        throw new RuntimeException('A pre-existing non-users schema object changed.');
    }

    foreach ($beforeTables as $table) {
        $beforeColumns = pageflow_phase2a_columns($beforeDb, $table);
        $afterColumns = pageflow_phase2a_columns($afterDb, $table);
        if ($table === 'users') {
            if ($afterColumns !== array_merge($beforeColumns, ['account_status'])) {
                throw new RuntimeException('users has an unexpected column change.');
            }
        } elseif ($beforeColumns !== $afterColumns) {
            throw new RuntimeException('A legacy table column layout changed: ' . $table);
        }

        $quotedTable = pageflow_phase2a_identifier($table);
        if ((int) $beforeDb->querySingle('SELECT COUNT(*) FROM ' . $quotedTable)
            !== (int) $afterDb->querySingle('SELECT COUNT(*) FROM ' . $quotedTable)
            || !hash_equals(
                pageflow_phase2a_content_fingerprint($beforeDb, $table, $beforeColumns),
                pageflow_phase2a_content_fingerprint($afterDb, $table, $beforeColumns)
            )
        ) {
            throw new RuntimeException('Legacy logical content changed: ' . $table);
        }
    }

    $inactiveAccounts = (int) $afterDb->querySingle(
        "SELECT COUNT(*) FROM users WHERE account_status <> 'active' OR account_status IS NULL"
    );
    if ($inactiveAccounts !== 0) {
        throw new RuntimeException('Not every existing account is active.');
    }

    $migrationPath = dirname(__DIR__)
        . '/database/migrations/' . PAGEFLOW_PHASE2A_MIGRATION_FILE;
    $migrationChecksum = hash_file('sha256', $migrationPath);
    $ledger = pageflow_phase2a_rows(
        $afterDb,
        'SELECT migration_id, filename, checksum_sha256 FROM schema_migrations'
    );
    if (!is_string($migrationChecksum)
        || count($ledger) !== 1
        || ($ledger[0]['migration_id'] ?? null) !== PAGEFLOW_PHASE2A_MIGRATION_ID
        || ($ledger[0]['filename'] ?? null) !== PAGEFLOW_PHASE2A_MIGRATION_FILE
        || !hash_equals($migrationChecksum, (string) ($ledger[0]['checksum_sha256'] ?? ''))
    ) {
        throw new RuntimeException('The ordered migration ledger is invalid.');
    }

    $summary = [
        'pre_migration' => [
            'path' => $before['path'],
            'size_bytes' => filesize($before['path']),
            'sha256' => hash_file('sha256', $before['path']),
        ],
        'migrated' => [
            'path' => $after['path'],
            'size_bytes' => filesize($after['path']),
            'sha256' => hash_file('sha256', $after['path']),
        ],
        'integrity_check' => 'ok',
        'user_version' => (int) $afterDb->querySingle('PRAGMA user_version'),
        'foreign_key_violations' => count($afterForeignKeys),
        'legacy_tables_compared' => count($beforeTables),
        'legacy_schema' => 'match',
        'legacy_row_counts' => 'match',
        'legacy_logical_content' => 'match',
        'all_existing_accounts_active' => true,
        'migration_ledger' => 'verified',
    ];

    $beforeDb->close();
    $afterDb->close();
    echo json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'Phase 2A migration verification failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
