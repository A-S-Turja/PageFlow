<?php

declare(strict_types=1);

use PageFlow\Account\PasswordRecoveryService;
use PageFlow\Account\RecoveryThrottle;
use PageFlow\Support\Autoloader;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once dirname(__DIR__) . '/app/Support/Autoloader.php';
Autoloader::register();
require_once dirname(__DIR__) . '/app/config.php';

const PAGEFLOW_DEVELOPMENT_RECOVERY_CONFIRMATION = 'ISSUE-DEVELOPMENT-RECOVERY-TOKEN';
const PAGEFLOW_DEVELOPMENT_RECOVERY_FIXTURE_MARKER =
    'PAGEFLOW-DISPOSABLE-DEVELOPMENT-RECOVERY-FIXTURE-V1';
const PAGEFLOW_DEVELOPMENT_RECOVERY_MIGRATION_ID = '20260717121000';
const PAGEFLOW_DEVELOPMENT_RECOVERY_MIGRATION_FILE =
    '20260717121000_account_recovery.sql';

try {
    exit(pageflow_development_recovery_main($argv));
} catch (Throwable $exception) {
    fwrite(STDERR, 'Development recovery command failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

/** @param list<string> $arguments */
function pageflow_development_recovery_main(array $arguments): int
{
    $command = $arguments[1] ?? 'help';
    if (in_array($command, ['help', '--help', '-h'], true)) {
        pageflow_development_recovery_usage(STDOUT);
        return 0;
    }
    if ($command !== 'issue') {
        pageflow_development_recovery_usage(STDERR);
        throw new InvalidArgumentException(
            'Only issue is supported; raw tokens cannot be retrieved from stored SHA-256 hashes.'
        );
    }
    if (strtolower(trim((string) (getenv('PAGEFLOW_ENV') ?: 'production'))) !== 'development') {
        throw new RuntimeException('This command refuses to reveal tokens outside development.');
    }

    $options = pageflow_development_recovery_options(array_slice($arguments, 2));
    foreach (array_keys($options) as $option) {
        if (!in_array($option, ['database', 'account-id', 'confirm'], true)) {
            throw new InvalidArgumentException('Unknown option: --' . $option);
        }
    }
    if (($options['confirm'] ?? null) !== PAGEFLOW_DEVELOPMENT_RECOVERY_CONFIRMATION) {
        throw new RuntimeException(
            '--confirm=' . PAGEFLOW_DEVELOPMENT_RECOVERY_CONFIRMATION . ' is required.'
        );
    }

    $databasePath = pageflow_development_recovery_database($options['database'] ?? null);
    $accountInput = $options['account-id'] ?? null;
    if (!is_string($accountInput)
        || preg_match('/^[1-9][0-9]{0,9}$/D', $accountInput) !== 1
        || (int) $accountInput > 2147483647
    ) {
        throw new InvalidArgumentException('--account-id must be a positive account ID.');
    }

    $database = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $database->exec('PRAGMA foreign_keys = ON');
    $database->exec('PRAGMA busy_timeout = 5000');
    pageflow_development_recovery_assert_fixture($database);
    pageflow_development_recovery_assert_no_sidecars($databasePath);

    $developmentThrottle = new class implements RecoveryThrottle {
        public function consume(string $scope, string $subjectHashSha256, int $nowEpoch): bool
        {
            // Public request/consume paths are not used by this explicit local
            // issuer; the required adapter cannot silently become a production
            // no-op because this class exists only in this CLI process.
            return true;
        }
    };
    $service = new PasswordRecoveryService($database, $developmentThrottle);
    $issued = $service->issueForDevelopment((int) $accountInput);

    fwrite(STDOUT, 'Development account ID: ' . $issued->accountId() . PHP_EOL);
    fwrite(STDOUT, 'Expires at UTC: ' . $issued->expiresAtUtc() . PHP_EOL);
    fwrite(STDOUT, 'Recovery token (shown once): ' . $issued->token() . PHP_EOL);
    fwrite(STDOUT, 'Only its SHA-256 hash was stored; this token cannot be retrieved later.' . PHP_EOL);
    return 0;
}

/** @param list<string> $arguments @return array<string, string> */
function pageflow_development_recovery_options(array $arguments): array
{
    $options = [];
    foreach ($arguments as $argument) {
        if (!str_starts_with($argument, '--') || !str_contains($argument, '=')) {
            throw new InvalidArgumentException('Options must use --name=value syntax.');
        }
        [$name, $value] = explode('=', substr($argument, 2), 2);
        if ($name === '' || $value === '' || array_key_exists($name, $options)) {
            throw new InvalidArgumentException('Each non-empty option may be provided once.');
        }
        $options[$name] = $value;
    }
    return $options;
}

function pageflow_development_recovery_database(mixed $value): string
{
    if (!is_string($value) || !str_starts_with($value, '/') || is_link($value) || !is_file($value)) {
        throw new RuntimeException('--database must select an existing absolute regular file.');
    }
    $canonical = realpath($value);
    $repository = realpath(dirname(__DIR__));
    $permissions = fileperms($value);
    $parent = dirname($value);
    $canonicalParent = realpath($parent);
    $parentPermissions = fileperms($parent);
    if ($canonical === false || $canonical !== $value || $repository === false
        || $canonical === $repository || str_starts_with($canonical, $repository . DIRECTORY_SEPARATOR)
        || !is_readable($canonical) || !is_writable($canonical)
        || $permissions === false || ($permissions & 0777) !== 0600
        || is_link($parent) || !is_dir($parent)
        || $canonicalParent === false || $canonicalParent !== $parent
        || !is_readable($parent) || !is_writable($parent) || !is_executable($parent)
        || $parentPermissions === false || ($parentPermissions & 0777) !== 0700
        || fileowner($canonical) === false || fileowner($parent) === false
        || fileowner($canonical) !== fileowner($parent)
    ) {
        throw new RuntimeException('The development database path is unsafe or not private.');
    }

    $stream = fopen($canonical, 'rb');
    if (!is_resource($stream)) {
        throw new RuntimeException('The development database header cannot be verified.');
    }
    try {
        $header = fread($stream, 16);
    } finally {
        fclose($stream);
    }
    if ($header !== "SQLite format 3\0") {
        throw new RuntimeException('The development database is not a SQLite 3 database.');
    }

    pageflow_development_recovery_assert_no_sidecars($canonical);

    $active = pageflow_development_recovery_active_database();
    if ($active !== null && hash_equals($active, $canonical)) {
        throw new RuntimeException('The development issuer refuses the configured active database.');
    }

    return $canonical;
}

function pageflow_development_recovery_active_database(): ?string
{
    try {
        $configured = pageflow_config_string('database_path', 'PAGEFLOW_DB_PATH');
    } catch (Throwable) {
        throw new RuntimeException('The configured active database cannot be verified.');
    }
    if ($configured === null) {
        return null;
    }
    if (!pageflow_is_absolute_path($configured) || is_link($configured) || !is_file($configured)) {
        throw new RuntimeException('The configured active database cannot be verified.');
    }

    $canonical = realpath($configured);
    if ($canonical === false || $canonical !== $configured || !is_file($canonical)
        || pageflow_path_is_in_repository($canonical)
    ) {
        throw new RuntimeException('The configured active database cannot be verified.');
    }

    return $canonical;
}

function pageflow_development_recovery_assert_no_sidecars(string $databasePath): void
{
    foreach (['-wal', '-shm', '-journal'] as $suffix) {
        if (file_exists($databasePath . $suffix) || is_link($databasePath . $suffix)) {
            throw new RuntimeException('The development database has an unexpected SQLite sidecar.');
        }
    }
}

function pageflow_development_recovery_assert_fixture(PDO $database): void
{
    $database->exec('PRAGMA query_only = ON');
    try {
        if ($database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']
            || $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM) !== []
        ) {
            throw new RuntimeException('The development database failed SQLite integrity checks.');
        }

        pageflow_development_recovery_assert_marker($database);
        pageflow_development_recovery_assert_ledger($database);
        pageflow_development_recovery_assert_schema($database);
    } finally {
        $database->exec('PRAGMA query_only = OFF');
    }
}

function pageflow_development_recovery_assert_marker(PDO $database): void
{
    $columns = pageflow_development_recovery_columns($database, 'pageflow_development_fixture');
    if (array_keys($columns) !== ['marker', 'created_at_utc']
        || strtoupper((string) $columns['marker']['type']) !== 'TEXT'
        || (int) $columns['marker']['pk'] !== 1
        || strtoupper((string) $columns['created_at_utc']['type']) !== 'TEXT'
        || (int) $columns['created_at_utc']['notnull'] !== 1
    ) {
        throw new RuntimeException('The database lacks the disposable development-fixture marker.');
    }

    $rows = $database->query(
        'SELECT marker, created_at_utc FROM pageflow_development_fixture ORDER BY marker'
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1
        || !is_string($rows[0]['marker'] ?? null)
        || !hash_equals(PAGEFLOW_DEVELOPMENT_RECOVERY_FIXTURE_MARKER, $rows[0]['marker'])
        || !is_string($rows[0]['created_at_utc'] ?? null)
        || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $rows[0]['created_at_utc']) !== 1
    ) {
        throw new RuntimeException('The database lacks the disposable development-fixture marker.');
    }
}

function pageflow_development_recovery_assert_ledger(PDO $database): void
{
    $columns = pageflow_development_recovery_columns($database, 'schema_migrations');
    if (array_keys($columns) !== [
        'migration_id',
        'filename',
        'checksum_sha256',
        'applied_at_utc',
    ]) {
        throw new RuntimeException('The development database migration ledger is invalid.');
    }
    foreach (array_keys($columns) as $name) {
        if (strtoupper((string) $columns[$name]['type']) !== 'TEXT') {
            throw new RuntimeException('The development database migration ledger is invalid.');
        }
    }
    if ((int) $columns['migration_id']['pk'] !== 1
        || (int) $columns['filename']['notnull'] !== 1
        || (int) $columns['checksum_sha256']['notnull'] !== 1
        || (int) $columns['applied_at_utc']['notnull'] !== 1
    ) {
        throw new RuntimeException('The development database migration ledger is invalid.');
    }
    $filenameUnique = false;
    foreach ($database->query(
        "PRAGMA index_list('schema_migrations')"
    )->fetchAll(PDO::FETCH_ASSOC) as $index) {
        if ((int) ($index['unique'] ?? 0) !== 1 || !is_string($index['name'] ?? null)) {
            continue;
        }
        $indexColumns = $database->query(
            'PRAGMA index_info(' . $database->quote($index['name']) . ')'
        )->fetchAll(PDO::FETCH_ASSOC);
        if (count($indexColumns) === 1 && ($indexColumns[0]['name'] ?? null) === 'filename') {
            $filenameUnique = true;
            break;
        }
    }
    if (!$filenameUnique) {
        throw new RuntimeException('The development database migration ledger is invalid.');
    }

    $migrationPath = dirname(__DIR__) . '/database/migrations/'
        . PAGEFLOW_DEVELOPMENT_RECOVERY_MIGRATION_FILE;
    $expectedChecksum = hash_file('sha256', $migrationPath);
    if (!is_string($expectedChecksum)) {
        throw new RuntimeException('The recovery migration artifact cannot be verified.');
    }
    $statement = $database->prepare(
        'SELECT filename, checksum_sha256, applied_at_utc FROM schema_migrations '
        . 'WHERE migration_id = :migration_id LIMIT 1'
    );
    $statement->execute(['migration_id' => PAGEFLOW_DEVELOPMENT_RECOVERY_MIGRATION_ID]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)
        || !is_string($row['filename'] ?? null)
        || !hash_equals(PAGEFLOW_DEVELOPMENT_RECOVERY_MIGRATION_FILE, $row['filename'])
        || !is_string($row['checksum_sha256'] ?? null)
        || !hash_equals($expectedChecksum, $row['checksum_sha256'])
        || !is_string($row['applied_at_utc'] ?? null)
        || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $row['applied_at_utc']) !== 1
    ) {
        throw new RuntimeException('The recovery migration ledger entry is missing or invalid.');
    }
}

function pageflow_development_recovery_assert_schema(PDO $database): void
{
    $users = pageflow_development_recovery_columns($database, 'users');
    foreach (['id' => 'INTEGER', 'email' => 'TEXT', 'password' => 'TEXT',
        'account_status' => 'TEXT', 'auth_version' => 'INTEGER'] as $name => $type
    ) {
        if (!isset($users[$name]) || strtoupper((string) $users[$name]['type']) !== $type) {
            throw new RuntimeException('The development account schema is incompatible.');
        }
    }
    if ((int) $users['id']['pk'] !== 1) {
        throw new RuntimeException('The development account schema is incompatible.');
    }

    $recovery = pageflow_development_recovery_columns($database, 'account_recovery_tokens');
    $expectedRecovery = [
        'id' => ['type' => 'INTEGER', 'notnull' => 0, 'pk' => 1],
        'account_id' => ['type' => 'INTEGER', 'notnull' => 1, 'pk' => 0],
        'token_hash_sha256' => ['type' => 'TEXT', 'notnull' => 1, 'pk' => 0],
        'issued_at_utc' => ['type' => 'TEXT', 'notnull' => 1, 'pk' => 0],
        'expires_at_utc' => ['type' => 'TEXT', 'notnull' => 1, 'pk' => 0],
        'activated_at_utc' => ['type' => 'TEXT', 'notnull' => 0, 'pk' => 0],
        'used_at_utc' => ['type' => 'TEXT', 'notnull' => 0, 'pk' => 0],
        'invalidated_at_utc' => ['type' => 'TEXT', 'notnull' => 0, 'pk' => 0],
    ];
    if (array_keys($recovery) !== array_keys($expectedRecovery)) {
        throw new RuntimeException('The development recovery schema is incompatible.');
    }
    foreach ($expectedRecovery as $name => $expected) {
        if (strtoupper((string) $recovery[$name]['type']) !== $expected['type']
            || (int) $recovery[$name]['notnull'] !== $expected['notnull']
            || (int) $recovery[$name]['pk'] !== $expected['pk']
        ) {
            throw new RuntimeException('The development recovery schema is incompatible.');
        }
    }

    $recoveryTable = 'account_' . 'recovery_tokens';
    $schemaStatement = $database->prepare(
        "SELECT sql FROM sqlite_schema WHERE type = 'table' AND name = :name LIMIT 1"
    );
    $schemaStatement->execute(['name' => $recoveryTable]);
    $actualSchema = $schemaStatement->fetchColumn();
    $migrationPath = dirname(__DIR__) . '/database/migrations/'
        . PAGEFLOW_DEVELOPMENT_RECOVERY_MIGRATION_FILE;
    $migration = file_get_contents($migrationPath);
    if (!is_string($actualSchema) || !is_string($migration)) {
        throw new RuntimeException('The development recovery schema is incompatible.');
    }
    $tableStart = strpos($migration, 'CREATE TABLE account_recovery_tokens');
    $indexStart = strpos($migration, 'CREATE INDEX account_recovery_tokens_account_state_idx');
    if ($tableStart === false || $indexStart === false || $indexStart <= $tableStart) {
        throw new RuntimeException('The recovery migration artifact cannot be verified.');
    }
    $expectedSchema = rtrim(trim(substr($migration, $tableStart, $indexStart - $tableStart)), ";\r\n ");
    $normalizeSql = static function (string $sql): string {
        $normalized = preg_replace('/\s+/', ' ', trim($sql));
        return is_string($normalized) ? $normalized : '';
    };
    if (!hash_equals($normalizeSql($expectedSchema), $normalizeSql($actualSchema))) {
        throw new RuntimeException('The development recovery schema is incompatible.');
    }

    $foreignKeys = $database->query(
        "PRAGMA foreign_key_list('account_recovery_tokens')"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($foreignKeys) !== 1
        || ($foreignKeys[0]['table'] ?? null) !== 'users'
        || ($foreignKeys[0]['from'] ?? null) !== 'account_id'
        || ($foreignKeys[0]['to'] ?? null) !== 'id'
    ) {
        throw new RuntimeException('The development recovery account binding is invalid.');
    }

    $indexes = [];
    foreach ($database->query(
        "PRAGMA index_list('account_recovery_tokens')"
    )->fetchAll(PDO::FETCH_ASSOC) as $index) {
        $name = $index['name'] ?? null;
        if (!is_string($name)) {
            continue;
        }
        $indexColumns = $database->query(
            'PRAGMA index_info(' . $database->quote($name) . ')'
        )->fetchAll(PDO::FETCH_ASSOC);
        $indexes[$name] = [
            'unique' => (int) ($index['unique'] ?? 0),
            'columns' => array_values(array_map(
                static fn (array $column): string => (string) ($column['name'] ?? ''),
                $indexColumns
            )),
        ];
    }
    if (($indexes['account_recovery_tokens_account_state_idx']['columns'] ?? null) !== [
        'account_id', 'used_at_utc', 'invalidated_at_utc', 'expires_at_utc', 'id',
    ] || ($indexes['account_recovery_tokens_expiry_idx']['columns'] ?? null) !== [
        'expires_at_utc', 'id',
    ]) {
        throw new RuntimeException('The development recovery indexes are incompatible.');
    }
    $tokenHashUnique = false;
    foreach ($indexes as $index) {
        if ($index['unique'] === 1 && $index['columns'] === ['token_hash_sha256']) {
            $tokenHashUnique = true;
            break;
        }
    }
    if (!$tokenHashUnique) {
        throw new RuntimeException('The development recovery token uniqueness is missing.');
    }
}

/** @return array<string, array<string, mixed>> */
function pageflow_development_recovery_columns(PDO $database, string $table): array
{
    $columns = [];
    foreach ($database->query(
        'PRAGMA table_info(' . $database->quote($table) . ')'
    )->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $name = $column['name'] ?? null;
        if (is_string($name)) {
            $columns[$name] = $column;
        }
    }
    return $columns;
}

/** @param resource $stream */
function pageflow_development_recovery_usage($stream): void
{
    fwrite(
        $stream,
        "Usage:\n"
        . "  PAGEFLOW_ENV=development php bin/pageflow-development-recovery-token.php issue \\\n"
        . "    --database=/absolute/private/development.sqlite \\\n"
        . "    --account-id=123 \\\n"
        . '    --confirm=' . PAGEFLOW_DEVELOPMENT_RECOVERY_CONFIRMATION . "\n\n"
        . "The database must be a marked, private, disposable development fixture.\n"
        . "The token is shown once. Production retrieval and stored-token retrieval are impossible.\n"
    );
}
