<?php

declare(strict_types=1);

/**
 * PageFlow ordered SQLite migration runner.
 *
 * Safety contract:
 * - CLI only; there is no route or default database path.
 * - The target must be an existing canonical regular SQLite file outside the
 *   repository and must have no journal/WAL/SHM sidecar at preflight.
 * - `plan` and `verify` set SQLite query_only before inspecting the database.
 * - `apply` requires the exact pre-migration SHA-256, an environment-specific
 *   confirmation, and an operator attestation that the independently verified
 *   backup exists and application writes are quiesced.
 * - Every migration and its ledger row commit in one SQLite transaction.
 * - Applied migration files are immutable: filename/checksum drift fails closed.
 *
 * Rollback contract:
 * This additive migration has no down migration. Before writes reopen, a failed
 * acceptance check is handled by closing all connections and restoring the
 * independently verified whole-file backup to a new filename. After application
 * writes resume, retain the additive column and use a reviewed forward repair;
 * never drop/rebuild `users` merely to remove account_status.
 */

const PAGEFLOW_MIGRATION_DIRECTORY = __DIR__ . '/../database/migrations';
const PAGEFLOW_ACCOUNT_STATUS_MIGRATION = '20260717075420';
const PAGEFLOW_AUDIT_EVENTS_MIGRATION = '20260717110500';
const PAGEFLOW_IDENTITY_MIGRATION = '20260717120000';
const PAGEFLOW_RECOVERY_MIGRATION = '20260717121000';
const PAGEFLOW_ABUSE_MEDIA_MIGRATION = '20260717122000';
const PAGEFLOW_MIGRATION_REGISTRY = [
    PAGEFLOW_ACCOUNT_STATUS_MIGRATION => [
        'filename' => '20260717075420_account_status.sql',
        'sha256' => '10fb0639851ea79178bcf3c778b2e60ca92dbc5a946e7d66dbf7087a5e82e844',
    ],
    PAGEFLOW_AUDIT_EVENTS_MIGRATION => [
        'filename' => '20260717110500_audit_events.sql',
        'sha256' => 'e20f584724829a6003bf632edc7f139d75aeaaca65f46cd716513e065afd62ae',
    ],
    PAGEFLOW_IDENTITY_MIGRATION => [
        'filename' => '20260717120000_identity_admin_invitations.sql',
        'sha256' => '71ff3f5ed87fe2d13a8e8aea7dc537b907bbea306d5780603283f1db0d385b2e',
    ],
    PAGEFLOW_RECOVERY_MIGRATION => [
        'filename' => '20260717121000_account_recovery.sql',
        'sha256' => 'e675027dc26af20e35a3f292c7798a8121212b9add1fc82fc339ac72973c6728',
    ],
    PAGEFLOW_ABUSE_MEDIA_MIGRATION => [
        'filename' => '20260717122000_abuse_media.sql',
        'sha256' => '6e890f6c3816f135c1ed81c5940d66277841eaaecdd686b440be3b274ec2a35f',
    ],
];
const PAGEFLOW_PREFLIGHT_ATTESTATION = 'BACKUP_VERIFIED_WRITES_QUIESCED';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

try {
    exit(pageflow_migration_main($argv));
} catch (Throwable $exception) {
    fwrite(STDERR, 'Migration tool failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

/**
 * @param list<string> $arguments
 */
function pageflow_migration_main(array $arguments): int
{
    $command = $arguments[1] ?? 'help';
    if (in_array($command, ['help', '--help', '-h'], true)) {
        pageflow_migration_usage(STDOUT);
        return 0;
    }

    if (!in_array($command, ['plan', 'verify', 'apply'], true)) {
        pageflow_migration_usage(STDERR);
        throw new InvalidArgumentException('Unknown command.');
    }

    $options = pageflow_migration_parse_options(array_slice($arguments, 2));
    $allowedOptions = ['database', 'through'];
    if ($command === 'apply') {
        $allowedOptions = [
            'database',
            'environment',
            'expect-sha256',
            'preflight',
            'confirm',
            'through',
        ];
    }
    pageflow_migration_reject_unknown_options($options, $allowedOptions);

    $databaseOption = $options['database'] ?? null;
    if (!is_string($databaseOption) || $databaseOption === '') {
        throw new InvalidArgumentException('--database=/absolute/private/file.sqlite is required.');
    }

    $migrations = pageflow_migration_select_through(
        pageflow_migration_load_files(),
        $options['through'] ?? null,
        $command === 'apply'
    );
    $databasePath = pageflow_migration_validate_database_path(
        $databaseOption,
        $command === 'apply'
    );

    if ($command === 'apply') {
        pageflow_migration_validate_apply_authorization($options, $databasePath);
    }

    $preMigrationHash = hash_file('sha256', $databasePath);
    if (!is_string($preMigrationHash)) {
        throw new RuntimeException('Unable to fingerprint the database file.');
    }

    if ($command === 'apply') {
        $expectedHash = strtolower((string) $options['expect-sha256']);
        if (!hash_equals($expectedHash, $preMigrationHash)) {
            throw new RuntimeException('The database SHA-256 does not match --expect-sha256.');
        }
    }

    $pdo = pageflow_migration_open_database($databasePath, $command !== 'apply');
    $sqliteVersion = pageflow_migration_assert_sqlite_version($pdo);
    $writeTransaction = false;

    try {
        if ($command === 'apply') {
            // Acquire SQLite's reserved write lock before trusting any logical
            // snapshot or the expected whole-file fingerprint.
            $pdo->exec('BEGIN IMMEDIATE');
            $writeTransaction = true;
            clearstatcache(true, $databasePath);
            $lockedHash = hash_file('sha256', $databasePath);
            if (!is_string($lockedHash)
                || !hash_equals(strtolower((string) $options['expect-sha256']), $lockedHash)
            ) {
                throw new RuntimeException(
                    'The database changed before the migration write lock was acquired.'
                );
            }
        }

        pageflow_migration_assert_integrity($pdo);
        $foreignKeyViolations = pageflow_migration_count_foreign_key_violations($pdo);
        $applied = pageflow_migration_read_ledger($pdo);
        $state = pageflow_migration_reconcile_ledger($migrations, $applied);
        pageflow_migration_assert_schema_state($pdo, $state['applied_ids']);

        if ($command === 'plan') {
            pageflow_migration_print_plan(
                $databasePath,
                $preMigrationHash,
                $sqliteVersion,
                $foreignKeyViolations,
                $state
            );
            return 0;
        }

        if ($command === 'verify') {
            if ($state['pending'] !== []) {
                throw new RuntimeException('Verification failed: ordered migrations are pending.');
            }

            pageflow_migration_print_verification(
                $databasePath,
                $preMigrationHash,
                $sqliteVersion,
                $foreignKeyViolations,
                pageflow_migration_capture_account_manifest($pdo)
            );
            return 0;
        }

        $appliedMessages = [];
        foreach ($state['pending'] as $migration) {
            pageflow_migration_apply_one($pdo, $migration);
            $appliedMessages[] = sprintf(
                'Applied %s (%s).',
                $migration['id'],
                $migration['filename']
            );
        }

        pageflow_migration_assert_integrity($pdo);
        $finalApplied = pageflow_migration_read_ledger($pdo);
        $finalState = pageflow_migration_reconcile_ledger($migrations, $finalApplied);
        if ($finalState['pending'] !== []) {
            throw new RuntimeException('Post-migration verification found pending migrations.');
        }
        pageflow_migration_assert_schema_state($pdo, $finalState['applied_ids']);
        $finalForeignKeyViolations = pageflow_migration_count_foreign_key_violations($pdo);
        $finalManifest = pageflow_migration_capture_account_manifest($pdo);

        $pdo->exec('COMMIT');
        $writeTransaction = false;
        $pdo = null;

        foreach ($appliedMessages as $message) {
            fwrite(STDOUT, $message . PHP_EOL);
        }

        clearstatcache(true, $databasePath);
        $postMigrationHash = hash_file('sha256', $databasePath);
        if (!is_string($postMigrationHash)) {
            throw new RuntimeException('Unable to fingerprint the migrated database file.');
        }

        pageflow_migration_print_verification(
            $databasePath,
            $postMigrationHash,
            $sqliteVersion,
            $finalForeignKeyViolations,
            $finalManifest
        );

        return 0;
    } catch (Throwable $exception) {
        if ($writeTransaction) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $rollbackException) {
                fwrite(STDERR, 'Warning: SQLite rollback could not be confirmed.' . PHP_EOL);
            }
        }
        throw $exception;
    }
}

/**
 * @param resource $stream
 */
function pageflow_migration_usage($stream): void
{
    $usage = <<<'TEXT'
Usage:
  php bin/pageflow-migrate.php plan \
    --database=/absolute/private/staging.sqlite \
    --through=20260717122000

  php bin/pageflow-migrate.php verify \
    --database=/absolute/private/staging.sqlite \
    --through=20260717122000

  php bin/pageflow-migrate.php apply \
    --database=/absolute/private/staging.sqlite \
    --through=20260717122000 \
    --environment=staging \
    --expect-sha256=<64-lowercase-hex> \
    --preflight=BACKUP_VERIFIED_WRITES_QUIESCED \
    --confirm=APPLY-STAGING

For the active private database, use --environment=active and
--confirm=APPLY-ACTIVE only during the approved maintenance window. `apply`
requires an exact registered `--through` boundary, never creates a database or
backup, and never substitutes for the documented backup/restore drill.
TEXT;

    fwrite($stream, $usage . PHP_EOL);
}

/**
 * @param list<string> $arguments
 * @return array<string, string>
 */
function pageflow_migration_parse_options(array $arguments): array
{
    $options = [];
    foreach ($arguments as $argument) {
        if (!str_starts_with($argument, '--') || !str_contains($argument, '=')) {
            throw new InvalidArgumentException('Options must use --name=value syntax.');
        }

        [$name, $value] = explode('=', substr($argument, 2), 2);
        if ($name === '' || $value === '' || array_key_exists($name, $options)) {
            throw new InvalidArgumentException('Every option must have one non-empty value.');
        }
        $options[$name] = $value;
    }

    return $options;
}

/**
 * @param array<string, string> $options
 * @param list<string> $allowed
 */
function pageflow_migration_reject_unknown_options(array $options, array $allowed): void
{
    foreach (array_keys($options) as $option) {
        if (!in_array($option, $allowed, true)) {
            throw new InvalidArgumentException('Unknown option --' . $option . '.');
        }
    }
}

function pageflow_migration_validate_database_path(string $path, bool $writeRequired): string
{
    if (!str_starts_with($path, '/')) {
        throw new InvalidArgumentException('The database path must be absolute.');
    }
    if (is_link($path)) {
        throw new RuntimeException('Symbolic-link database targets are forbidden.');
    }

    $canonicalPath = realpath($path);
    if ($canonicalPath === false || $canonicalPath !== $path || !is_file($canonicalPath)) {
        throw new RuntimeException('The database must be an existing canonical regular file.');
    }

    $repositoryRoot = realpath(dirname(__DIR__));
    if ($repositoryRoot === false) {
        throw new RuntimeException('Unable to resolve the repository root.');
    }
    if ($canonicalPath === $repositoryRoot
        || str_starts_with($canonicalPath, $repositoryRoot . DIRECTORY_SEPARATOR)
    ) {
        throw new RuntimeException('Database targets inside the source repository are forbidden.');
    }

    if (!is_readable($canonicalPath) || ($writeRequired && !is_writable($canonicalPath))) {
        throw new RuntimeException('Database file permissions do not permit the requested operation.');
    }

    $filePermissions = fileperms($canonicalPath);
    $parentPath = dirname($canonicalPath);
    $parentPermissions = fileperms($parentPath);
    if ($filePermissions === false
        || ($filePermissions & 0600) !== 0600
        || ($filePermissions & 0077) !== 0
        || $parentPermissions === false
        || ($parentPermissions & 0700) !== 0700
        || ($parentPermissions & 0077) !== 0
    ) {
        throw new RuntimeException('The database target is not stored with private permissions.');
    }

    $handle = fopen($canonicalPath, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Unable to inspect the database header.');
    }
    $header = fread($handle, 16);
    fclose($handle);
    if ($header !== "SQLite format 3\0") {
        throw new RuntimeException('The target is not a SQLite 3 database file.');
    }

    foreach (['-journal', '-wal', '-shm'] as $suffix) {
        if (file_exists($canonicalPath . $suffix)) {
            throw new RuntimeException(
                'A SQLite sidecar is present; close writers and complete the backup preflight first.'
            );
        }
    }

    return $canonicalPath;
}

/**
 * @param array<string, string> $options
 */
function pageflow_migration_validate_apply_authorization(array $options, string $databasePath): void
{
    foreach (['environment', 'expect-sha256', 'preflight', 'confirm'] as $required) {
        if (!isset($options[$required])) {
            throw new InvalidArgumentException('--' . $required . ' is required for apply.');
        }
    }

    $environment = $options['environment'];
    if (!in_array($environment, ['staging', 'active'], true)) {
        throw new InvalidArgumentException('--environment must be staging or active.');
    }
    if (!preg_match('/^[0-9a-f]{64}$/', $options['expect-sha256'])) {
        throw new InvalidArgumentException('--expect-sha256 must be 64 lowercase hex characters.');
    }
    if (!hash_equals(PAGEFLOW_PREFLIGHT_ATTESTATION, $options['preflight'])) {
        throw new RuntimeException('The backup/write-free preflight was not attested.');
    }

    $expectedConfirmation = $environment === 'active' ? 'APPLY-ACTIVE' : 'APPLY-STAGING';
    if (!hash_equals($expectedConfirmation, $options['confirm'])) {
        throw new RuntimeException('The environment-specific apply confirmation is invalid.');
    }

    if (basename($databasePath) === '') {
        throw new RuntimeException('The database target is invalid.');
    }
}

function pageflow_migration_open_database(string $path, bool $queryOnly): PDO
{
    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('The pdo_sqlite extension is required.');
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
        PDO::SQLITE_ATTR_OPEN_FLAGS => $queryOnly
            ? PDO::SQLITE_OPEN_READONLY
            : PDO::SQLITE_OPEN_READWRITE,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    if ($queryOnly) {
        $pdo->exec('PRAGMA query_only = ON');
    }

    return $pdo;
}

function pageflow_migration_assert_sqlite_version(PDO $pdo): string
{
    $version = $pdo->query('SELECT sqlite_version()')->fetchColumn();
    if (!is_string($version) || version_compare($version, '3.37.0', '<')) {
        throw new RuntimeException('SQLite 3.37.0 or newer is required for this migration.');
    }

    return $version;
}

/**
 * @return list<array{id: string, filename: string, path: string, sql: string, checksum: string}>
 */
function pageflow_migration_load_files(): array
{
    $directory = realpath(PAGEFLOW_MIGRATION_DIRECTORY);
    if ($directory === false || !is_dir($directory)) {
        throw new RuntimeException('The migration directory is unavailable.');
    }

    $paths = glob($directory . '/*.sql');
    if ($paths === false || $paths === []) {
        throw new RuntimeException('No ordered SQL migrations were found.');
    }
    sort($paths, SORT_STRING);

    $actualFilenames = array_map('basename', $paths);
    $expectedFilenames = array_column(PAGEFLOW_MIGRATION_REGISTRY, 'filename');
    sort($expectedFilenames, SORT_STRING);
    if ($actualFilenames !== $expectedFilenames) {
        throw new RuntimeException(
            'The migration directory does not match the closed migration registry.'
        );
    }

    $migrations = [];
    $seenIds = [];
    foreach ($paths as $path) {
        $filename = basename($path);
        if (!preg_match('/^(\d{14})_[a-z0-9_]+\.sql$/', $filename, $matches)) {
            throw new RuntimeException('Invalid ordered migration filename: ' . $filename);
        }

        $id = $matches[1];
        if (isset($seenIds[$id])) {
            throw new RuntimeException('Duplicate migration ID: ' . $id);
        }
        $seenIds[$id] = true;
        $registered = PAGEFLOW_MIGRATION_REGISTRY[$id] ?? null;
        if (!is_array($registered)
            || !hash_equals((string) $registered['filename'], $filename)
        ) {
            throw new RuntimeException('Unregistered ordered migration: ' . $filename);
        }

        $sql = file_get_contents($path);
        if (!is_string($sql) || trim($sql) === '') {
            throw new RuntimeException('Migration is empty: ' . $filename);
        }
        pageflow_migration_reject_transaction_control($sql, $filename);

        $checksum = hash('sha256', $sql);
        if (!hash_equals((string) $registered['sha256'], $checksum)) {
            throw new RuntimeException(
                'Registered migration checksum mismatch: ' . $filename
            );
        }
        $migrations[] = [
            'id' => $id,
            'filename' => $filename,
            'path' => $path,
            'sql' => $sql,
            'checksum' => $checksum,
        ];
    }

    return $migrations;
}

/**
 * @param list<array{id: string, filename: string, path: string, sql: string, checksum: string}> $migrations
 * @return list<array{id: string, filename: string, path: string, sql: string, checksum: string}>
 */
function pageflow_migration_select_through(
    array $migrations,
    mixed $requestedThrough,
    bool $required
): array {
    if ($requestedThrough === null) {
        if ($required) {
            throw new InvalidArgumentException(
                '--through=<registered-migration-id> is required for apply.'
            );
        }
        return $migrations;
    }
    if (!is_string($requestedThrough)
        || !array_key_exists($requestedThrough, PAGEFLOW_MIGRATION_REGISTRY)
    ) {
        throw new InvalidArgumentException('--through must name a registered migration ID.');
    }

    $selected = [];
    foreach ($migrations as $migration) {
        $selected[] = $migration;
        if ($migration['id'] === $requestedThrough) {
            return $selected;
        }
    }

    throw new RuntimeException('The selected migration boundary is unavailable.');
}

function pageflow_migration_reject_transaction_control(string $sql, string $filename): void
{
    $withoutBlockComments = preg_replace('~/\*.*?\*/~s', ' ', $sql);
    $withoutComments = preg_replace('/--[^\r\n]*/', ' ', (string) $withoutBlockComments);
    if (preg_match(
        '/(?:^|;)\s*(?:BEGIN|COMMIT|END|ROLLBACK|SAVEPOINT|RELEASE|VACUUM|ATTACH|DETACH|PRAGMA)\b/i',
        (string) $withoutComments
    )) {
        throw new RuntimeException(
            'Migration controls its own transaction or connection state: ' . $filename
        );
    }
}

function pageflow_migration_table_exists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1"
    );
    $statement->execute([$table]);
    return $statement->fetchColumn() !== false;
}

/**
 * @return list<array{id: string, filename: string, checksum: string}>
 */
function pageflow_migration_read_ledger(PDO $pdo): array
{
    if (!pageflow_migration_table_exists($pdo, 'schema_migrations')) {
        return [];
    }

    pageflow_migration_assert_ledger_structure($pdo);

    $rows = $pdo->query(
        'SELECT migration_id, filename, checksum_sha256 '
        . 'FROM schema_migrations ORDER BY migration_id ASC'
    )->fetchAll();

    $applied = [];
    $seenIds = [];
    foreach ($rows as $row) {
        $id = (string) $row['migration_id'];
        if (isset($seenIds[$id])) {
            throw new RuntimeException('The migration ledger contains a duplicate ID.');
        }
        $seenIds[$id] = true;
        $applied[] = [
            'id' => $id,
            'filename' => (string) $row['filename'],
            'checksum' => (string) $row['checksum_sha256'],
        ];
    }

    return $applied;
}

function pageflow_migration_assert_ledger_structure(PDO $pdo): void
{
    $columns = pageflow_migration_table_columns($pdo, 'schema_migrations');
    $expectedNames = [
        'migration_id',
        'filename',
        'checksum_sha256',
        'applied_at_utc',
    ];
    if (array_keys($columns) !== $expectedNames) {
        throw new RuntimeException('The migration ledger structure is invalid.');
    }

    foreach ($expectedNames as $name) {
        if (strtoupper((string) $columns[$name]['type']) !== 'TEXT') {
            throw new RuntimeException('The migration ledger structure is invalid.');
        }
    }
    if ((int) $columns['migration_id']['pk'] !== 1
        || (int) $columns['filename']['notnull'] !== 1
        || (int) $columns['checksum_sha256']['notnull'] !== 1
        || (int) $columns['applied_at_utc']['notnull'] !== 1
    ) {
        throw new RuntimeException('The migration ledger constraints are invalid.');
    }

    $filenameUnique = false;
    foreach ($pdo->query('PRAGMA index_list(schema_migrations)')->fetchAll() as $index) {
        if ((int) ($index['unique'] ?? 0) !== 1 || !is_string($index['name'] ?? null)) {
            continue;
        }
        $indexName = (string) $index['name'];
        $indexColumns = $pdo->query(
            'PRAGMA index_info(' . $pdo->quote($indexName) . ')'
        )->fetchAll();
        if (count($indexColumns) === 1
            && ($indexColumns[0]['name'] ?? null) === 'filename'
        ) {
            $filenameUnique = true;
            break;
        }
    }
    if (!$filenameUnique) {
        throw new RuntimeException('The migration ledger filename uniqueness constraint is missing.');
    }
}

/**
 * @param list<array{id: string, filename: string, path: string, sql: string, checksum: string}> $migrations
 * @param list<array{id: string, filename: string, checksum: string}> $applied
 * @return array{pending: list<array{id: string, filename: string, path: string, sql: string, checksum: string}>, applied_ids: list<string>}
 */
function pageflow_migration_reconcile_ledger(array $migrations, array $applied): array
{
    $available = [];
    foreach ($migrations as $migration) {
        $available[$migration['id']] = $migration;
    }

    foreach ($applied as $ledgerRow) {
        $id = $ledgerRow['id'];
        if (!isset($available[$id])) {
            throw new RuntimeException('The ledger references an unavailable migration: ' . $id);
        }
        $migration = $available[$id];
        if (!hash_equals($migration['filename'], $ledgerRow['filename'])
            || !hash_equals($migration['checksum'], $ledgerRow['checksum'])
        ) {
            throw new RuntimeException('Applied migration artifact drift detected: ' . $id);
        }
    }

    $orderedIds = array_column($migrations, 'id');
    $appliedIds = array_column($applied, 'id');
    if ($appliedIds !== array_slice($orderedIds, 0, count($appliedIds))) {
        throw new RuntimeException('Applied migrations are not an ordered prefix of the artifacts.');
    }

    $pending = [];
    foreach ($migrations as $migration) {
        if (!in_array($migration['id'], $appliedIds, true)) {
            $pending[] = $migration;
        }
    }

    return [
        'pending' => $pending,
        'applied_ids' => $appliedIds,
    ];
}

/**
 * @param list<string> $appliedIds
 */
function pageflow_migration_assert_schema_state(PDO $pdo, array $appliedIds): void
{
    if (!pageflow_migration_table_exists($pdo, 'users')) {
        throw new RuntimeException('Required users table is missing.');
    }

    $columns = pageflow_migration_table_columns($pdo, 'users');
    foreach (['id', 'role', 'password'] as $requiredColumn) {
        if (!isset($columns[$requiredColumn])) {
            throw new RuntimeException('Required users column is missing: ' . $requiredColumn);
        }
    }

    $migrationApplied = in_array(PAGEFLOW_ACCOUNT_STATUS_MIGRATION, $appliedIds, true);
    $columnExists = isset($columns['account_status']);
    if ($migrationApplied !== $columnExists) {
        throw new RuntimeException(
            'account_status and its migration ledger row disagree; forward repair is required.'
        );
    }

    if ($migrationApplied) {
        pageflow_migration_assert_account_status_definition($pdo, $columns['account_status']);
    }

    $auditMigrationApplied = in_array(PAGEFLOW_AUDIT_EVENTS_MIGRATION, $appliedIds, true);
    $auditTableExists = pageflow_migration_table_exists($pdo, 'audit_events');
    if ($auditMigrationApplied !== $auditTableExists) {
        throw new RuntimeException(
            'audit_events and its migration ledger row disagree; forward repair is required.'
        );
    }
    if ($auditMigrationApplied) {
        pageflow_migration_assert_audit_events_definition($pdo);
    }

    $identityMigrationApplied = in_array(PAGEFLOW_IDENTITY_MIGRATION, $appliedIds, true);
    $identityStatePresent = isset($columns['auth_version'])
        && pageflow_migration_table_exists($pdo, 'account_identity_claims')
        && pageflow_migration_table_exists($pdo, 'admin_invitations');
    $identityStateAbsent = !isset($columns['auth_version'])
        && !pageflow_migration_table_exists($pdo, 'account_identity_claims')
        && !pageflow_migration_table_exists($pdo, 'admin_invitations');
    if (($identityMigrationApplied && !$identityStatePresent)
        || (!$identityMigrationApplied && !$identityStateAbsent)
    ) {
        throw new RuntimeException(
            'Identity schema and its migration ledger row disagree; forward repair is required.'
        );
    }
    if ($identityMigrationApplied) {
        pageflow_migration_assert_identity_definition($pdo, $columns['auth_version']);
    }

    $recoveryMigrationApplied = in_array(PAGEFLOW_RECOVERY_MIGRATION, $appliedIds, true);
    $recoveryTableExists = pageflow_migration_table_exists($pdo, 'account_recovery_tokens');
    if ($recoveryMigrationApplied !== $recoveryTableExists) {
        throw new RuntimeException(
            'Account-recovery schema and its migration ledger row disagree; forward repair is required.'
        );
    }
    if ($recoveryMigrationApplied) {
        pageflow_migration_assert_recovery_definition($pdo);
    }

    $abuseMediaMigrationApplied = in_array(
        PAGEFLOW_ABUSE_MEDIA_MIGRATION,
        $appliedIds,
        true
    );
    $rateLimitTableExists = pageflow_migration_table_exists($pdo, 'rate_limit_buckets');
    $mediaAssetsTableExists = pageflow_migration_table_exists($pdo, 'media_assets');
    $abuseMediaStatePresent = $rateLimitTableExists && $mediaAssetsTableExists;
    $abuseMediaStateAbsent = !$rateLimitTableExists && !$mediaAssetsTableExists;
    if (($abuseMediaMigrationApplied && !$abuseMediaStatePresent)
        || (!$abuseMediaMigrationApplied && !$abuseMediaStateAbsent)
    ) {
        throw new RuntimeException(
            'Abuse/media schema and its migration ledger row disagree; forward repair is required.'
        );
    }
    if ($abuseMediaMigrationApplied) {
        pageflow_migration_assert_abuse_media_definition($pdo);
    }
}

function pageflow_migration_assert_recovery_definition(PDO $pdo): void
{
    $columns = pageflow_migration_table_columns($pdo, 'account_recovery_tokens');
    $expected = [
        'id' => ['INTEGER', 0, null, 1],
        'account_id' => ['INTEGER', 1, null, 0],
        'token_hash_sha256' => ['TEXT', 1, null, 0],
        'issued_at_utc' => ['TEXT', 1, null, 0],
        'expires_at_utc' => ['TEXT', 1, null, 0],
        'activated_at_utc' => ['TEXT', 0, null, 0],
        'used_at_utc' => ['TEXT', 0, null, 0],
        'invalidated_at_utc' => ['TEXT', 0, null, 0],
    ];
    pageflow_migration_assert_columns($columns, $expected, 'account_recovery_tokens');

    $createSql = $pdo->query(
        "SELECT sql FROM sqlite_master WHERE type = 'table' "
        . "AND name = 'account_recovery_tokens'"
    )->fetchColumn();
    $normalized = preg_replace('/\s+/', ' ', strtolower((string) $createSql));
    foreach ([
        'account_id integer not null check (account_id > 0)',
        'token_hash_sha256 text not null unique',
        'length(token_hash_sha256) = 64',
        "token_hash_sha256 not glob '*[^0-9a-f]*'",
        'expires_at_utc > issued_at_utc',
        'check (invalidated_at_utc is null or used_at_utc is null)',
        'foreign key (account_id) references users(id)',
    ] as $clause) {
        if (!is_string($normalized) || !str_contains($normalized, $clause)) {
            throw new RuntimeException('The account_recovery_tokens constraints are invalid.');
        }
    }

    pageflow_migration_assert_index(
        $pdo,
        'account_recovery_tokens_account_state_idx',
        [
            ['account_id', 0],
            ['used_at_utc', 0],
            ['invalidated_at_utc', 0],
            ['expires_at_utc', 1],
            ['id', 1],
        ],
        false
    );
    pageflow_migration_assert_index(
        $pdo,
        'account_recovery_tokens_expiry_idx',
        [['expires_at_utc', 0], ['id', 0]],
        false
    );
}

function pageflow_migration_assert_abuse_media_definition(PDO $pdo): void
{
    $rateLimitColumns = pageflow_migration_table_columns($pdo, 'rate_limit_buckets');
    pageflow_migration_assert_columns($rateLimitColumns, [
        'bucket_key_sha256' => ['TEXT', 0, null, 1],
        'scope' => ['TEXT', 1, null, 0],
        'window_started_at' => ['INTEGER', 1, null, 0],
        'window_expires_at' => ['INTEGER', 1, null, 0],
        'hit_count' => ['INTEGER', 1, null, 0],
        'blocked_until' => ['INTEGER', 1, '0', 0],
        'expires_at' => ['INTEGER', 1, null, 0],
        'updated_at' => ['INTEGER', 1, null, 0],
    ], 'rate_limit_buckets');

    $mediaColumns = pageflow_migration_table_columns($pdo, 'media_assets');
    pageflow_migration_assert_columns($mediaColumns, [
        'id' => ['INTEGER', 0, null, 1],
        'public_id' => ['TEXT', 1, null, 0],
        'owner_user_id' => ['INTEGER', 0, null, 0],
        'purpose' => ['TEXT', 1, null, 0],
        'original_storage_key' => ['TEXT', 1, null, 0],
        'served_storage_key' => ['TEXT', 1, null, 0],
        'original_sha256' => ['TEXT', 1, null, 0],
        'served_sha256' => ['TEXT', 1, null, 0],
        'original_mime' => ['TEXT', 1, null, 0],
        'served_mime' => ['TEXT', 1, "'image/png'", 0],
        'original_bytes' => ['INTEGER', 1, null, 0],
        'served_bytes' => ['INTEGER', 1, null, 0],
        'width' => ['INTEGER', 1, null, 0],
        'height' => ['INTEGER', 1, null, 0],
        'created_at_utc' => ['TEXT', 1, null, 0],
    ], 'media_assets');

    $tableSql = [];
    foreach (['rate_limit_buckets', 'media_assets'] as $table) {
        $statement = $pdo->prepare(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?"
        );
        $statement->execute([$table]);
        $normalized = preg_replace(
            '/\s+/',
            ' ',
            strtolower(trim((string) $statement->fetchColumn()))
        );
        if (!is_string($normalized)) {
            throw new RuntimeException('The ' . $table . ' table SQL is unavailable.');
        }
        $tableSql[$table] = $normalized;
    }

    $rateLimitClauses = [
        'bucket_key_sha256 text primary key',
        'length(bucket_key_sha256) = 64',
        "bucket_key_sha256 not glob '*[^0-9a-f]*'",
        "scope in ('login', 'registration', 'recovery', 'comments', 'reactions', 'messages')",
        'window_started_at integer not null check (window_started_at >= 0)',
        'window_expires_at integer not null check (window_expires_at > window_started_at)',
        'hit_count integer not null check (hit_count >= 0)',
        'blocked_until integer not null default 0 check (blocked_until >= 0)',
        'expires_at integer not null check (expires_at >= window_expires_at)',
        'updated_at integer not null check (updated_at >= window_started_at)',
    ];
    foreach ($rateLimitClauses as $clause) {
        if (!str_contains($tableSql['rate_limit_buckets'], $clause)) {
            throw new RuntimeException('The rate_limit_buckets constraints are invalid.');
        }
    }
    if (substr_count($tableSql['rate_limit_buckets'], 'check (') !== 8) {
        throw new RuntimeException('The rate_limit_buckets constraint set is incomplete.');
    }

    $mediaClauses = [
        'id integer primary key autoincrement',
        'public_id text not null unique',
        'length(public_id) = 32',
        "public_id not glob '*[^0-9a-f]*'",
        "purpose in ('profile', 'author', 'book_cover', 'news')",
        'original_storage_key text not null unique',
        'length(original_storage_key) = 46',
        "original_storage_key glob 'originals/[0-9a-f]*.bin'",
        "substr(original_storage_key, 11, 32) not glob '*[^0-9a-f]*'",
        'served_storage_key text not null unique',
        'length(served_storage_key) = 43',
        "served_storage_key glob 'served/[0-9a-f]*.png'",
        "substr(served_storage_key, 8, 32) not glob '*[^0-9a-f]*'",
        'length(original_sha256) = 64',
        "original_sha256 not glob '*[^0-9a-f]*'",
        'length(served_sha256) = 64',
        "served_sha256 not glob '*[^0-9a-f]*'",
        "original_mime in ('image/jpeg', 'image/png', 'image/webp')",
        "served_mime text not null default 'image/png'",
        "check (served_mime = 'image/png')",
        'original_bytes integer not null check (original_bytes between 1 and 10485760)',
        'served_bytes integer not null check (served_bytes between 1 and 15728640)',
        'width integer not null check (width between 1 and 4096)',
        'height integer not null check (height between 1 and 4096)',
        'created_at_utc text not null',
        'foreign key (owner_user_id) references users(id)',
    ];
    foreach ($mediaClauses as $clause) {
        if (!str_contains($tableSql['media_assets'], $clause)) {
            throw new RuntimeException('The media_assets constraints are invalid.');
        }
    }
    if (substr_count($tableSql['media_assets'], 'check (') !== 12
        || substr_count($tableSql['media_assets'], ' unique') !== 3
    ) {
        throw new RuntimeException('The media_assets constraint set is incomplete.');
    }

    if ($pdo->query('PRAGMA foreign_key_list(rate_limit_buckets)')->fetchAll() !== []) {
        throw new RuntimeException('rate_limit_buckets has an unexpected foreign key.');
    }
    $mediaForeignKeys = array_map(
        static fn (array $foreignKey): array => [
            'id' => (int) $foreignKey['id'],
            'seq' => (int) $foreignKey['seq'],
            'table' => (string) $foreignKey['table'],
            'from' => (string) $foreignKey['from'],
            'to' => (string) $foreignKey['to'],
            'on_update' => (string) $foreignKey['on_update'],
            'on_delete' => (string) $foreignKey['on_delete'],
            'match' => (string) $foreignKey['match'],
        ],
        $pdo->query('PRAGMA foreign_key_list(media_assets)')->fetchAll()
    );
    if ($mediaForeignKeys !== [[
        'id' => 0,
        'seq' => 0,
        'table' => 'users',
        'from' => 'owner_user_id',
        'to' => 'id',
        'on_update' => 'NO ACTION',
        'on_delete' => 'NO ACTION',
        'match' => 'NONE',
    ]]) {
        throw new RuntimeException('The media_assets foreign-key contract is invalid.');
    }

    pageflow_migration_assert_index_set($pdo, 'rate_limit_buckets', [
        'rate_limit_buckets_expiry_idx' => [0, 'c', 0],
        'rate_limit_buckets_scope_window_idx' => [0, 'c', 0],
        'sqlite_autoindex_rate_limit_buckets_1' => [1, 'pk', 0],
    ]);
    pageflow_migration_assert_index(
        $pdo,
        'rate_limit_buckets_expiry_idx',
        [['expires_at', 0], ['bucket_key_sha256', 0]],
        false
    );
    pageflow_migration_assert_index(
        $pdo,
        'rate_limit_buckets_scope_window_idx',
        [['scope', 0], ['window_expires_at', 0], ['bucket_key_sha256', 0]],
        false
    );
    pageflow_migration_assert_index(
        $pdo,
        'sqlite_autoindex_rate_limit_buckets_1',
        [['bucket_key_sha256', 0]],
        true
    );

    pageflow_migration_assert_index_set($pdo, 'media_assets', [
        'media_assets_owner_time_idx' => [0, 'c', 0],
        'media_assets_purpose_time_idx' => [0, 'c', 0],
        'sqlite_autoindex_media_assets_1' => [1, 'u', 0],
        'sqlite_autoindex_media_assets_2' => [1, 'u', 0],
        'sqlite_autoindex_media_assets_3' => [1, 'u', 0],
    ]);
    pageflow_migration_assert_index(
        $pdo,
        'media_assets_owner_time_idx',
        [['owner_user_id', 0], ['created_at_utc', 1], ['id', 1]],
        false
    );
    pageflow_migration_assert_index(
        $pdo,
        'media_assets_purpose_time_idx',
        [['purpose', 0], ['created_at_utc', 1], ['id', 1]],
        false
    );
    foreach ([
        'sqlite_autoindex_media_assets_1' => 'public_id',
        'sqlite_autoindex_media_assets_2' => 'original_storage_key',
        'sqlite_autoindex_media_assets_3' => 'served_storage_key',
    ] as $indexName => $columnName) {
        pageflow_migration_assert_index($pdo, $indexName, [[$columnName, 0]], true);
    }
}

/** @param array<string, mixed> $authVersionColumn */
function pageflow_migration_assert_identity_definition(PDO $pdo, array $authVersionColumn): void
{
    if (strtoupper((string) $authVersionColumn['type']) !== 'INTEGER'
        || (int) $authVersionColumn['notnull'] !== 1
        || (string) $authVersionColumn['dflt_value'] !== '1'
        || (int) $authVersionColumn['pk'] !== 0
    ) {
        throw new RuntimeException('The users.auth_version definition is invalid.');
    }
    $usersSql = (string) $pdo->query(
        "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'users'"
    )->fetchColumn();
    $normalizedUsers = preg_replace('/\s+/', ' ', strtolower($usersSql));
    if (!is_string($normalizedUsers)
        || !str_contains(
            $normalizedUsers,
            'auth_version integer not null default 1 check (auth_version between 1 and 2147483647)'
        )
    ) {
        throw new RuntimeException('The users.auth_version constraint is invalid.');
    }
    if ((int) $pdo->query(
        'SELECT COUNT(*) FROM users WHERE auth_version < 1 OR auth_version > 2147483647'
    )->fetchColumn() !== 0) {
        throw new RuntimeException('An invalid users.auth_version value is present.');
    }

    $claims = pageflow_migration_table_columns($pdo, 'account_identity_claims');
    $expectedClaims = [
        'identity_type' => ['TEXT', 1, null, 1],
        'normalized_value' => ['TEXT', 1, null, 2],
        'user_id' => ['INTEGER', 1, null, 0],
        'claimed_at_utc' => ['TEXT', 1, null, 0],
    ];
    pageflow_migration_assert_columns($claims, $expectedClaims, 'account_identity_claims');

    $invitations = pageflow_migration_table_columns($pdo, 'admin_invitations');
    $expectedInvitations = [
        'id' => ['INTEGER', 0, null, 1],
        'token_hash_sha256' => ['TEXT', 1, null, 0],
        'issued_by_user_id' => ['INTEGER', 1, null, 0],
        'issued_at_utc' => ['TEXT', 1, null, 0],
        'expires_at_utc' => ['TEXT', 1, null, 0],
        'consumed_at_utc' => ['TEXT', 0, null, 0],
        'consumed_by_user_id' => ['INTEGER', 0, null, 0],
    ];
    pageflow_migration_assert_columns($invitations, $expectedInvitations, 'admin_invitations');

    foreach ([
        'account_identity_claims' => [
            "identity_type in ('username', 'email')",
            'primary key (identity_type, normalized_value)',
            'unique (user_id, identity_type)',
            'foreign key (user_id) references users(id)',
        ],
        'admin_invitations' => [
            'token_hash_sha256 text not null unique',
            'expires_at_utc > issued_at_utc',
            'foreign key (issued_by_user_id) references users(id)',
            'foreign key (consumed_by_user_id) references users(id)',
        ],
    ] as $table => $clauses) {
        $statement = $pdo->prepare(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?"
        );
        $statement->execute([$table]);
        $normalized = preg_replace('/\s+/', ' ', strtolower((string) $statement->fetchColumn()));
        foreach ($clauses as $clause) {
            if (!is_string($normalized) || !str_contains($normalized, $clause)) {
                throw new RuntimeException('The ' . $table . ' constraints are invalid.');
            }
        }
    }

    pageflow_migration_assert_index(
        $pdo,
        'admin_invitations_pending_expiry_idx',
        [['consumed_at_utc', 0], ['expires_at_utc', 0], ['id', 0]],
        false
    );
    pageflow_migration_assert_index(
        $pdo,
        'admin_invitations_issuer_idx',
        [['issued_by_user_id', 0], ['issued_at_utc', 0], ['id', 0]],
        false
    );
}

function pageflow_migration_assert_audit_events_definition(PDO $pdo): void
{
    $columns = pageflow_migration_table_columns($pdo, 'audit_events');
    $expected = [
        'id' => ['type' => 'INTEGER', 'notnull' => 0, 'default' => null, 'pk' => 1],
        'occurred_at_utc' => ['type' => 'TEXT', 'notnull' => 1, 'default' => null, 'pk' => 0],
        'actor_user_id' => ['type' => 'INTEGER', 'notnull' => 1, 'default' => null, 'pk' => 0],
        'action' => ['type' => 'TEXT', 'notnull' => 1, 'default' => null, 'pk' => 0],
        'resource_type' => ['type' => 'TEXT', 'notnull' => 1, 'default' => null, 'pk' => 0],
        'resource_id' => ['type' => 'TEXT', 'notnull' => 0, 'default' => null, 'pk' => 0],
        'metadata_json' => ['type' => 'TEXT', 'notnull' => 1, 'default' => "'{}'", 'pk' => 0],
    ];
    if (array_keys($columns) !== array_keys($expected)) {
        throw new RuntimeException('The audit_events column layout is invalid.');
    }
    foreach ($expected as $name => $definition) {
        $column = $columns[$name];
        if (strtoupper((string) $column['type']) !== $definition['type']
            || (int) $column['notnull'] !== $definition['notnull']
            || $column['dflt_value'] !== $definition['default']
            || (int) $column['pk'] !== $definition['pk']
        ) {
            throw new RuntimeException('The audit_events column definition is invalid: ' . $name);
        }
    }

    $createSql = $pdo->query(
        "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'audit_events'"
    )->fetchColumn();
    $normalized = preg_replace('/\s+/', ' ', strtolower((string) $createSql));
    foreach ([
        'check (length(action) between 1 and 100)',
        'check (length(resource_type) between 1 and 80)',
        'foreign key (actor_user_id) references users(id)',
    ] as $requiredClause) {
        if (!is_string($normalized) || !str_contains($normalized, $requiredClause)) {
            throw new RuntimeException('The audit_events constraint definition is invalid.');
        }
    }

    $expectedIndexes = [
        'audit_events_action_time_idx' => [
            ['name' => 'action', 'desc' => 0],
            ['name' => 'occurred_at_utc', 'desc' => 1],
            ['name' => 'id', 'desc' => 1],
        ],
        'audit_events_actor_time_idx' => [
            ['name' => 'actor_user_id', 'desc' => 0],
            ['name' => 'occurred_at_utc', 'desc' => 1],
            ['name' => 'id', 'desc' => 1],
        ],
        'audit_events_resource_idx' => [
            ['name' => 'resource_type', 'desc' => 0],
            ['name' => 'resource_id', 'desc' => 0],
            ['name' => 'occurred_at_utc', 'desc' => 1],
            ['name' => 'id', 'desc' => 1],
        ],
    ];
    $actualIndexes = [];
    foreach ($pdo->query('PRAGMA index_list(audit_events)')->fetchAll() as $index) {
        $name = $index['name'] ?? null;
        if (!is_string($name) || (int) ($index['unique'] ?? 0) !== 0) {
            continue;
        }
        $indexColumns = $pdo->query('PRAGMA index_xinfo(' . $pdo->quote($name) . ')')->fetchAll();
        $actualIndexes[$name] = array_map(
            static fn (array $column): array => [
                'name' => (string) $column['name'],
                'desc' => (int) $column['desc'],
            ],
            array_values(array_filter(
                $indexColumns,
                static fn (array $column): bool => (int) ($column['key'] ?? 0) === 1
            ))
        );
    }
    ksort($actualIndexes, SORT_STRING);
    if ($actualIndexes !== $expectedIndexes) {
        throw new RuntimeException('The audit_events index layout is invalid.');
    }
}

/**
 * @param array<string, array<string, mixed>> $actual
 * @param array<string, array{0: string, 1: int, 2: mixed, 3: int}> $expected
 */
function pageflow_migration_assert_columns(
    array $actual,
    array $expected,
    string $table
): void {
    if (array_keys($actual) !== array_keys($expected)) {
        throw new RuntimeException('The ' . $table . ' column layout is invalid.');
    }
    foreach ($expected as $name => [$type, $notNull, $default, $primaryKey]) {
        $column = $actual[$name];
        if (strtoupper((string) $column['type']) !== $type
            || (int) $column['notnull'] !== $notNull
            || $column['dflt_value'] !== $default
            || (int) $column['pk'] !== $primaryKey
        ) {
            throw new RuntimeException('The ' . $table . ' column definition is invalid: ' . $name);
        }
    }
}

/** @param list<array{0: string, 1: int}> $expectedTerms */
function pageflow_migration_assert_index(
    PDO $pdo,
    string $indexName,
    array $expectedTerms,
    bool $expectedUnique
): void {
    if (preg_match('/^[a-z_][a-z0-9_]*$/D', $indexName) !== 1) {
        throw new InvalidArgumentException('Invalid migration index identifier.');
    }
    $indexList = [];
    foreach ($pdo->query(
        "SELECT tbl_name FROM sqlite_master WHERE type = 'index' AND name = "
        . $pdo->quote($indexName)
    )->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (is_string($table)) {
            $indexList = $pdo->query(
                'PRAGMA index_list(' . $pdo->quote($table) . ')'
            )->fetchAll();
            break;
        }
    }
    $definition = null;
    foreach ($indexList as $index) {
        if (($index['name'] ?? null) === $indexName) {
            $definition = $index;
            break;
        }
    }
    if (!is_array($definition)
        || ((int) ($definition['unique'] ?? 0) === 1) !== $expectedUnique
    ) {
        throw new RuntimeException('The ' . $indexName . ' index definition is invalid.');
    }

    $terms = [];
    foreach ($pdo->query('PRAGMA index_xinfo(' . $indexName . ')')->fetchAll() as $term) {
        if ((int) ($term['key'] ?? 0) === 1) {
            $terms[] = [(string) $term['name'], (int) $term['desc']];
        }
    }
    if ($terms !== $expectedTerms) {
        throw new RuntimeException('The ' . $indexName . ' index terms are invalid.');
    }
}

/**
 * @param array<string, array{0: int, 1: string, 2: int}> $expected
 */
function pageflow_migration_assert_index_set(PDO $pdo, string $table, array $expected): void
{
    if (preg_match('/^[a-z_][a-z0-9_]*$/D', $table) !== 1) {
        throw new InvalidArgumentException('Invalid migration table identifier.');
    }

    $actual = [];
    foreach ($pdo->query('PRAGMA index_list(' . $table . ')')->fetchAll() as $index) {
        $name = $index['name'] ?? null;
        if (!is_string($name)) {
            throw new RuntimeException('The ' . $table . ' index set is invalid.');
        }
        $actual[$name] = [
            (int) ($index['unique'] ?? -1),
            (string) ($index['origin'] ?? ''),
            (int) ($index['partial'] ?? -1),
        ];
    }
    ksort($actual, SORT_STRING);
    ksort($expected, SORT_STRING);
    if ($actual !== $expected) {
        throw new RuntimeException('The ' . $table . ' index set is invalid.');
    }
}

/**
 * @return array<string, array<string, mixed>>
 */
function pageflow_migration_table_columns(PDO $pdo, string $table): array
{
    if (!preg_match('/^[a-z_][a-z0-9_]*$/', $table)) {
        throw new InvalidArgumentException('Invalid table identifier.');
    }

    $columns = [];
    foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll() as $column) {
        $columns[(string) $column['name']] = $column;
    }
    return $columns;
}

/**
 * @param array<string, mixed> $column
 */
function pageflow_migration_assert_account_status_definition(PDO $pdo, array $column): void
{
    if ((int) $column['notnull'] !== 1 || (string) $column['dflt_value'] !== "'active'") {
        throw new RuntimeException('account_status nullability/default does not match the migration.');
    }

    $statement = $pdo->prepare(
        "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'users'"
    );
    $statement->execute();
    $createSql = $statement->fetchColumn();
    $normalized = preg_replace('/\s+/', ' ', strtolower((string) $createSql));
    $requiredClause = "account_status text not null default 'active' "
        . "check (account_status in ('active', 'disabled', 'locked'))";
    if (!is_string($normalized) || !str_contains($normalized, $requiredClause)) {
        throw new RuntimeException('account_status domain constraint is missing or unexpected.');
    }

    $invalidCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM users "
        . "WHERE account_status IS NULL "
        . "OR account_status NOT IN ('active', 'disabled', 'locked')"
    )->fetchColumn();
    if ($invalidCount !== 0) {
        throw new RuntimeException('Invalid account_status values are present.');
    }
}

/**
 * @param array{id: string, filename: string, path: string, sql: string, checksum: string} $migration
 */
function pageflow_migration_apply_one(PDO $pdo, array $migration): void
{
    $beforeColumns = pageflow_migration_table_columns($pdo, 'users');
    $legacyColumnNames = array_keys($beforeColumns);
    $beforeLegacyRows = pageflow_migration_capture_legacy_users_manifest(
        $pdo,
        $legacyColumnNames
    );
    $before = pageflow_migration_capture_account_manifest($pdo);

    if ($migration['id'] === PAGEFLOW_AUDIT_EVENTS_MIGRATION
        && pageflow_migration_table_exists($pdo, 'audit_events')
    ) {
        throw new RuntimeException('The audit_events table already exists without its ledger row.');
    }
    if ($migration['id'] === PAGEFLOW_IDENTITY_MIGRATION
        && (isset($beforeColumns['auth_version'])
            || pageflow_migration_table_exists($pdo, 'account_identity_claims')
            || pageflow_migration_table_exists($pdo, 'admin_invitations'))
    ) {
        throw new RuntimeException('The identity schema already exists without its ledger row.');
    }
    if ($migration['id'] === PAGEFLOW_RECOVERY_MIGRATION
        && pageflow_migration_table_exists($pdo, 'account_recovery_tokens')
    ) {
        throw new RuntimeException('The account-recovery schema already exists without its ledger row.');
    }
    if ($migration['id'] === PAGEFLOW_ABUSE_MEDIA_MIGRATION
        && (pageflow_migration_table_exists($pdo, 'rate_limit_buckets')
            || pageflow_migration_table_exists($pdo, 'media_assets'))
    ) {
        throw new RuntimeException(
            'The abuse/media schema already exists in partial or unledgered form.'
        );
    }

    $legacyContentTables = [];
    $beforeLegacyContent = [];
    if ($migration['id'] === PAGEFLOW_ABUSE_MEDIA_MIGRATION) {
        $legacyContentTables = pageflow_migration_legacy_content_tables($pdo);
        $beforeLegacyContent = pageflow_migration_capture_legacy_content_manifest(
            $pdo,
            $legacyContentTables
        );
    }

    $pdo->exec($migration['sql']);

    if (!pageflow_migration_table_exists($pdo, 'schema_migrations')) {
        throw new RuntimeException('Migration did not create the ledger table.');
    }

    if ($migration['id'] === PAGEFLOW_ACCOUNT_STATUS_MIGRATION) {
        $columns = pageflow_migration_table_columns($pdo, 'users');
        $expectedNames = array_merge($legacyColumnNames, ['account_status']);
        if (array_keys($columns) !== $expectedNames) {
            throw new RuntimeException('The users-column layout changed unexpectedly.');
        }
        foreach ($legacyColumnNames as $columnName) {
            if ($columns[$columnName] !== $beforeColumns[$columnName]) {
                throw new RuntimeException(
                    'A pre-existing users-column definition changed: ' . $columnName
                );
            }
        }

        pageflow_migration_assert_account_status_definition($pdo, $columns['account_status']);
        pageflow_migration_assert_all_accounts_active($pdo);

        $afterLegacyRows = pageflow_migration_capture_legacy_users_manifest(
            $pdo,
            $legacyColumnNames
        );
        if ($beforeLegacyRows !== $afterLegacyRows) {
            throw new RuntimeException(
                'A pre-existing users value changed during the additive migration.'
            );
        }

        $after = pageflow_migration_capture_account_manifest($pdo);
        pageflow_migration_assert_account_identity_invariants($before, $after);
    }

    if ($migration['id'] === PAGEFLOW_AUDIT_EVENTS_MIGRATION) {
        pageflow_migration_assert_audit_events_definition($pdo);
        if ((int) $pdo->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() !== 0) {
            throw new RuntimeException('The audit migration unexpectedly created event rows.');
        }
        $afterLegacyRows = pageflow_migration_capture_legacy_users_manifest(
            $pdo,
            $legacyColumnNames
        );
        if ($beforeLegacyRows !== $afterLegacyRows) {
            throw new RuntimeException('An existing users value changed during the audit migration.');
        }
        pageflow_migration_assert_account_identity_invariants(
            $before,
            pageflow_migration_capture_account_manifest($pdo)
        );
    }

    if ($migration['id'] === PAGEFLOW_IDENTITY_MIGRATION) {
        $columns = pageflow_migration_table_columns($pdo, 'users');
        $expectedNames = array_merge($legacyColumnNames, ['auth_version']);
        if (array_keys($columns) !== $expectedNames) {
            throw new RuntimeException('The identity migration changed users unexpectedly.');
        }
        foreach ($legacyColumnNames as $columnName) {
            if ($columns[$columnName] !== $beforeColumns[$columnName]) {
                throw new RuntimeException(
                    'A pre-existing users-column definition changed: ' . $columnName
                );
            }
        }
        pageflow_migration_assert_identity_definition($pdo, $columns['auth_version']);
        if ((int) $pdo->query('SELECT COUNT(*) FROM account_identity_claims')->fetchColumn() !== 0
            || (int) $pdo->query('SELECT COUNT(*) FROM admin_invitations')->fetchColumn() !== 0
        ) {
            throw new RuntimeException('The identity migration unexpectedly provisioned data.');
        }
        $afterLegacyRows = pageflow_migration_capture_legacy_users_manifest(
            $pdo,
            $legacyColumnNames
        );
        if ($beforeLegacyRows !== $afterLegacyRows) {
            throw new RuntimeException('An existing users value changed during the identity migration.');
        }
        pageflow_migration_assert_account_identity_invariants(
            $before,
            pageflow_migration_capture_account_manifest($pdo)
        );
    }

    if ($migration['id'] === PAGEFLOW_RECOVERY_MIGRATION) {
        pageflow_migration_assert_recovery_definition($pdo);
        if ((int) $pdo->query(
            'SELECT COUNT(*) FROM account_recovery_tokens'
        )->fetchColumn() !== 0) {
            throw new RuntimeException('The recovery migration unexpectedly created token rows.');
        }
        $afterLegacyRows = pageflow_migration_capture_legacy_users_manifest(
            $pdo,
            $legacyColumnNames
        );
        if ($beforeLegacyRows !== $afterLegacyRows) {
            throw new RuntimeException(
                'An existing users value changed during the recovery migration.'
            );
        }
        pageflow_migration_assert_account_identity_invariants(
            $before,
            pageflow_migration_capture_account_manifest($pdo)
        );
    }

    if ($migration['id'] === PAGEFLOW_ABUSE_MEDIA_MIGRATION) {
        pageflow_migration_assert_abuse_media_definition($pdo);
        if ((int) $pdo->query('SELECT COUNT(*) FROM rate_limit_buckets')->fetchColumn() !== 0
            || (int) $pdo->query('SELECT COUNT(*) FROM media_assets')->fetchColumn() !== 0
        ) {
            throw new RuntimeException('The abuse/media migration unexpectedly created rows.');
        }
        if ($beforeColumns !== pageflow_migration_table_columns($pdo, 'users')) {
            throw new RuntimeException('The abuse/media migration changed the users schema.');
        }
        $afterLegacyRows = pageflow_migration_capture_legacy_users_manifest(
            $pdo,
            $legacyColumnNames
        );
        if ($beforeLegacyRows !== $afterLegacyRows) {
            throw new RuntimeException(
                'An existing users value changed during the abuse/media migration.'
            );
        }
        if ($beforeLegacyContent !== pageflow_migration_capture_legacy_content_manifest(
            $pdo,
            $legacyContentTables
        )) {
            throw new RuntimeException(
                'Existing application content changed during the abuse/media migration.'
            );
        }
        pageflow_migration_assert_account_identity_invariants(
            $before,
            pageflow_migration_capture_account_manifest($pdo)
        );
    }

    $insert = $pdo->prepare(
        'INSERT INTO schema_migrations '
        . '(migration_id, filename, checksum_sha256, applied_at_utc) '
        . 'VALUES (?, ?, ?, ?)'
    );
    $insert->execute([
        $migration['id'],
        $migration['filename'],
        $migration['checksum'],
        gmdate('Y-m-d\TH:i:s\Z'),
    ]);
}

/** @return list<string> */
function pageflow_migration_legacy_content_tables(PDO $pdo): array
{
    $tables = $pdo->query(
        "SELECT name FROM sqlite_master WHERE type = 'table' "
        . "AND name NOT LIKE 'sqlite_%' ORDER BY name ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        if (!is_string($table)
            || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1
        ) {
            throw new RuntimeException('An existing application table name is invalid.');
        }
    }

    return $tables;
}

/**
 * Fingerprint every value in every pre-existing application table. The table
 * list is captured before additive CREATE statements, so newly introduced
 * empty tables are deliberately outside this legacy-content comparison.
 *
 * @param list<string> $tables
 * @return array<string, array{row_count: int, content_digest: string}>
 */
function pageflow_migration_capture_legacy_content_manifest(
    PDO $pdo,
    array $tables
): array {
    $manifest = [];
    foreach ($tables as $table) {
        if (!is_string($table)
            || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1
            || !pageflow_migration_table_exists($pdo, $table)
        ) {
            throw new RuntimeException('A legacy content table is unavailable.');
        }
        $columns = array_keys(pageflow_migration_table_columns($pdo, $table));
        if ($columns === []) {
            throw new RuntimeException('A legacy content table has no columns.');
        }

        $quotedTable = '"' . str_replace('"', '""', $table) . '"';
        $quotedColumns = array_map(
            static fn (string $column): string => '"' . str_replace('"', '""', $column) . '"',
            $columns
        );
        $tableSql = $pdo->prepare(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?"
        );
        $tableSql->execute([$table]);
        $withoutRowId = stripos((string) $tableSql->fetchColumn(), 'WITHOUT ROWID') !== false;
        $orderBy = $withoutRowId ? implode(', ', $quotedColumns) : 'rowid ASC';
        $statement = $pdo->query(
            'SELECT ' . implode(', ', $quotedColumns) . ' FROM ' . $quotedTable
            . ' ORDER BY ' . $orderBy
        );

        $context = hash_init('sha256');
        hash_update($context, pageflow_migration_encode_manifest_value($table));
        foreach ($columns as $column) {
            hash_update($context, pageflow_migration_encode_manifest_value($column));
        }
        $rowCount = 0;
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            ++$rowCount;
            hash_update($context, 'R' . $rowCount . ';');
            foreach ($columns as $column) {
                hash_update(
                    $context,
                    pageflow_migration_encode_manifest_value($row[$column] ?? null)
                );
            }
        }
        $manifest[$table] = [
            'row_count' => $rowCount,
            'content_digest' => hash_final($context),
        ];
    }

    return $manifest;
}

/**
 * Fingerprint every value in each pre-existing users column without exposing
 * any value or credential-derived digest in command output.
 *
 * @param list<string> $columnNames
 * @return array{row_count: int, content_digest: string}
 */
function pageflow_migration_capture_legacy_users_manifest(
    PDO $pdo,
    array $columnNames
): array {
    if ($columnNames === [] || !in_array('id', $columnNames, true)) {
        throw new RuntimeException('The legacy users-column manifest is invalid.');
    }

    $quotedColumns = [];
    foreach ($columnNames as $columnName) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $columnName) !== 1) {
            throw new RuntimeException('A users-column name is invalid.');
        }
        $quotedColumns[] = '"' . str_replace('"', '""', $columnName) . '"';
    }

    $context = hash_init('sha256');
    foreach ($columnNames as $columnName) {
        hash_update($context, pageflow_migration_encode_manifest_value($columnName));
    }

    $rowCount = 0;
    $statement = $pdo->query(
        'SELECT ' . implode(', ', $quotedColumns) . ' FROM users ORDER BY "id" ASC'
    );
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
        ++$rowCount;
        hash_update($context, 'R' . $rowCount . ';');
        foreach ($columnNames as $columnName) {
            hash_update(
                $context,
                pageflow_migration_encode_manifest_value($row[$columnName] ?? null)
            );
        }
    }

    return [
        'row_count' => $rowCount,
        'content_digest' => hash_final($context),
    ];
}

function pageflow_migration_assert_all_accounts_active(PDO $pdo): void
{
    $notActive = (int) $pdo->query(
        "SELECT COUNT(*) FROM users WHERE account_status <> 'active' OR account_status IS NULL"
    )->fetchColumn();
    if ($notActive !== 0) {
        throw new RuntimeException('Not every existing account resolves to active.');
    }
}

/**
 * @return array{row_count: int, id_digest: string, role_digest: string, password_hash_digest: string, role_counts: array<string, int>}
 */
function pageflow_migration_capture_account_manifest(PDO $pdo): array
{
    $idContext = hash_init('sha256');
    $roleContext = hash_init('sha256');
    $passwordContext = hash_init('sha256');
    $roleCounts = [];
    $rowCount = 0;

    $statement = $pdo->query('SELECT id, role, password FROM users ORDER BY id ASC');
    while (($row = $statement->fetch()) !== false) {
        ++$rowCount;
        $id = pageflow_migration_encode_manifest_value($row['id']);
        $role = pageflow_migration_encode_manifest_value($row['role']);
        $password = pageflow_migration_encode_manifest_value($row['password']);

        hash_update($idContext, $id);
        hash_update($roleContext, $id . $role);
        hash_update($passwordContext, $id . $password);

        $roleLabel = $row['role'] === null ? '<NULL>' : (string) $row['role'];
        $roleCounts[$roleLabel] = ($roleCounts[$roleLabel] ?? 0) + 1;
    }
    ksort($roleCounts, SORT_STRING);

    return [
        'row_count' => $rowCount,
        'id_digest' => hash_final($idContext),
        'role_digest' => hash_final($roleContext),
        'password_hash_digest' => hash_final($passwordContext),
        'role_counts' => $roleCounts,
    ];
}

/**
 * @param mixed $value
 */
function pageflow_migration_encode_manifest_value($value): string
{
    if ($value === null) {
        return 'N;';
    }
    if (is_int($value)) {
        return 'I' . $value . ';';
    }
    if (is_float($value)) {
        return 'F' . bin2hex(pack('E', $value)) . ';';
    }
    if (is_bool($value)) {
        return $value ? 'B1;' : 'B0;';
    }
    if (!is_string($value)) {
        throw new RuntimeException('A database manifest value has an unsupported type.');
    }

    return 'S' . strlen($value) . ':' . $value . ';';
}

/**
 * @param array{row_count: int, id_digest: string, role_digest: string, password_hash_digest: string, role_counts: array<string, int>} $before
 * @param array{row_count: int, id_digest: string, role_digest: string, password_hash_digest: string, role_counts: array<string, int>} $after
 */
function pageflow_migration_assert_account_identity_invariants(array $before, array $after): void
{
    foreach (['row_count', 'id_digest', 'role_digest', 'password_hash_digest', 'role_counts'] as $key) {
        if ($before[$key] !== $after[$key]) {
            throw new RuntimeException(
                'Account row/ID/role/password invariant changed during migration: ' . $key
            );
        }
    }
}

function pageflow_migration_assert_integrity(PDO $pdo): void
{
    $results = $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
    if ($results !== ['ok']) {
        throw new RuntimeException('SQLite integrity_check did not return ok.');
    }
}

function pageflow_migration_count_foreign_key_violations(PDO $pdo): int
{
    $count = 0;
    $statement = $pdo->query('PRAGMA foreign_key_check');
    while ($statement->fetch() !== false) {
        ++$count;
    }
    return $count;
}

/**
 * @param array{pending: list<array{id: string, filename: string, path: string, sql: string, checksum: string}>, applied_ids: list<string>} $state
 */
function pageflow_migration_print_plan(
    string $databasePath,
    string $databaseHash,
    string $sqliteVersion,
    int $foreignKeyViolations,
    array $state
): void {
    fwrite(STDOUT, 'Database: ' . $databasePath . PHP_EOL);
    fwrite(STDOUT, 'SHA-256: ' . $databaseHash . PHP_EOL);
    fwrite(STDOUT, 'SQLite version: ' . $sqliteVersion . PHP_EOL);
    fwrite(STDOUT, 'Applied migrations: ' . count($state['applied_ids']) . PHP_EOL);
    fwrite(STDOUT, 'Pending migrations: ' . count($state['pending']) . PHP_EOL);
    fwrite(STDOUT, 'Existing foreign-key violations (baseline, not changed by migrations): '
        . $foreignKeyViolations . PHP_EOL);

    foreach ($state['pending'] as $migration) {
        fwrite(
            STDOUT,
            sprintf(
                "  %s  %s  sha256:%s\n",
                $migration['id'],
                $migration['filename'],
                $migration['checksum']
            )
        );
    }
}

/**
 * @param array{row_count: int, id_digest: string, role_digest: string, password_hash_digest: string, role_counts: array<string, int>} $manifest
 */
function pageflow_migration_print_verification(
    string $databasePath,
    string $databaseHash,
    string $sqliteVersion,
    int $foreignKeyViolations,
    array $manifest
): void {
    fwrite(STDOUT, 'Verification passed for: ' . $databasePath . PHP_EOL);
    fwrite(STDOUT, 'Database SHA-256: ' . $databaseHash . PHP_EOL);
    fwrite(STDOUT, 'SQLite version: ' . $sqliteVersion . PHP_EOL);
    fwrite(STDOUT, 'Account rows: ' . $manifest['row_count'] . PHP_EOL);
    fwrite(STDOUT, 'Role counts: ' . json_encode($manifest['role_counts'], JSON_THROW_ON_ERROR) . PHP_EOL);
    fwrite(STDOUT, 'Account IDs preserved: yes' . PHP_EOL);
    fwrite(STDOUT, 'Role assignments preserved: yes' . PHP_EOL);
    fwrite(STDOUT, 'Password hashes preserved: yes' . PHP_EOL);
    fwrite(STDOUT, 'Existing foreign-key violations (baseline only): '
        . $foreignKeyViolations . PHP_EOL);
}
