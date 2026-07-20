<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This verification tool is CLI-only.\n");
    exit(2);
}

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php tests/db_logical_manifest.php /absolute/path/database.sqlite\n");
    exit(2);
}

$requestedPath = $argv[1];
if ($requestedPath === '' || !str_starts_with($requestedPath, '/')) {
    fwrite(STDERR, "The database path must be absolute.\n");
    exit(2);
}

if (!is_file($requestedPath) || is_link($requestedPath)) {
    fwrite(STDERR, "The database must be an existing regular, non-symbolic-link file.\n");
    exit(2);
}

$canonicalPath = realpath($requestedPath);
if ($canonicalPath === false || $canonicalPath !== $requestedPath) {
    fwrite(STDERR, "The supplied path must already be canonical.\n");
    exit(2);
}

function pageflow_quote_identifier(string $identifier): string
{
    return '"' . str_replace('"', '""', $identifier) . '"';
}

function pageflow_query_rows(SQLite3 $database, string $sql): array
{
    $result = $database->query($sql);
    if (!$result instanceof SQLite3Result) {
        throw new RuntimeException('SQLite did not return a result for a verification query.');
    }

    $rows = [];
    while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
        $rows[] = $row;
    }

    return $rows;
}

function pageflow_hash_lines(array $lines): string
{
    return hash('sha256', implode("\n", $lines) . ($lines === [] ? '' : "\n"));
}

try {
    $database = new SQLite3($canonicalPath, SQLITE3_OPEN_READONLY);
    $database->enableExceptions(true);
    $database->busyTimeout(5000);

    $versionRow = $database->querySingle('SELECT sqlite_version() AS version', true);
    $userVersion = (int) $database->querySingle('PRAGMA user_version');

    $integrityRows = pageflow_query_rows($database, 'PRAGMA integrity_check');
    $integrity = array_map(
        static fn(array $row): string => (string) array_values($row)[0],
        $integrityRows
    );

    $foreignKeyRows = pageflow_query_rows($database, 'PRAGMA foreign_key_check');
    $foreignKeyLines = [];
    foreach ($foreignKeyRows as $row) {
        $foreignKeyLines[] = json_encode(
            array_values($row),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }
    sort($foreignKeyLines, SORT_STRING);

    $schemaRows = pageflow_query_rows(
        $database,
        "SELECT type, name, tbl_name, sql\n"
        . "FROM sqlite_schema\n"
        . "WHERE sql IS NOT NULL\n"
        . "ORDER BY type, name, tbl_name, sql"
    );
    $schemaLines = [];
    foreach ($schemaRows as $row) {
        $schemaLines[] = json_encode(
            array_values($row),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    $tableRows = pageflow_query_rows(
        $database,
        "SELECT name FROM sqlite_schema\n"
        . "WHERE type = 'table' AND name NOT LIKE 'sqlite_%'\n"
        . "ORDER BY name"
    );

    $tables = [];
    $aggregateLines = [];
    foreach ($tableRows as $tableRow) {
        $table = (string) $tableRow['name'];
        $quotedTable = pageflow_quote_identifier($table);
        $columnRows = pageflow_query_rows($database, 'PRAGMA table_xinfo(' . $quotedTable . ')');
        $columns = array_map(
            static fn(array $column): string => (string) $column['name'],
            array_values(array_filter(
                $columnRows,
                static fn(array $column): bool => (int) ($column['hidden'] ?? 0) !== 1
            ))
        );

        $count = (int) $database->querySingle('SELECT COUNT(*) FROM ' . $quotedTable);
        $logicalRows = [];
        if ($columns !== []) {
            $expressions = [];
            foreach ($columns as $column) {
                $quotedColumn = pageflow_quote_identifier($column);
                $expressions[] = 'typeof(' . $quotedColumn . ')';
                $expressions[] = 'quote(' . $quotedColumn . ')';
            }

            $contentResult = $database->query(
                'SELECT ' . implode(', ', $expressions) . ' FROM ' . $quotedTable
            );
            if (!$contentResult instanceof SQLite3Result) {
                throw new RuntimeException('Could not read logical content for table ' . $table . '.');
            }

            while (($row = $contentResult->fetchArray(SQLITE3_NUM)) !== false) {
                $logicalRows[] = json_encode(
                    $row,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                );
            }
            sort($logicalRows, SORT_STRING);
        }

        $contentFingerprint = pageflow_hash_lines($logicalRows);
        $tables[$table] = [
            'row_count' => $count,
            'columns' => $columns,
            'logical_content_sha256' => $contentFingerprint,
        ];
        $aggregateLines[] = implode("\t", [$table, (string) $count, $contentFingerprint]);
    }

    $permissions = substr(sprintf('%o', fileperms($canonicalPath)), -4);
    $manifest = [
        'canonical_path' => $canonicalPath,
        'permissions' => $permissions,
        'size_bytes' => filesize($canonicalPath),
        'file_sha256' => hash_file('sha256', $canonicalPath),
        'sqlite_version' => (string) ($versionRow['version'] ?? ''),
        'user_version' => $userVersion,
        'integrity_check' => $integrity,
        'foreign_key_check' => [
            'violation_count' => count($foreignKeyLines),
            'manifest_sha256' => pageflow_hash_lines($foreignKeyLines),
            'rows' => array_map(
                static fn(string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
                $foreignKeyLines
            ),
        ],
        'schema' => [
            'object_count' => count($schemaLines),
            'fingerprint_sha256' => pageflow_hash_lines($schemaLines),
        ],
        'tables' => $tables,
        'aggregate_logical_manifest_sha256' => pageflow_hash_lines($aggregateLines),
    ];

    $database->close();
    echo json_encode(
        $manifest,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    ) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'Verification failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
