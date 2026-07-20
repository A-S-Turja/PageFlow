<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
    } else {
        $failures[] = $description;
    }
};

$fixtureRoot = sys_get_temp_dir() . '/pageflow-phase3b-cli-' . bin2hex(random_bytes(10));
if (!mkdir($fixtureRoot, 0700) || !chmod($fixtureRoot, 0700)) {
    throw new RuntimeException('Unable to create a private Phase 3B fixture directory.');
}
register_shutdown_function(static function () use ($fixtureRoot): void {
    if (!is_dir($fixtureRoot) || is_link($fixtureRoot)) {
        return;
    }
    $entries = scandir($fixtureRoot);
    if (!is_array($entries)) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $fixtureRoot . '/' . $entry;
        if (is_file($path) || is_link($path)) {
            unlink($path);
        }
    }
    rmdir($fixtureRoot);
});

$migrationPath = $root . '/database/migrations/20260717121000_account_recovery.sql';
$migration = file_get_contents($migrationPath);
$migrationChecksum = hash_file('sha256', $migrationPath);
if (!is_string($migration) || !is_string($migrationChecksum)) {
    throw new RuntimeException('The Phase 3B recovery migration is unavailable.');
}

/**
 * @return PDO
 */
$connect = static function (string $path): PDO {
    return new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
};

/**
 * @return string
 */
$createDatabase = static function (
    string $name,
    bool $includeMarker = true,
    bool $includeLedger = true,
    bool $includeRecovery = true,
    ?string $ledgerChecksum = null
) use ($fixtureRoot, $migration, $migrationChecksum, $connect): string {
    $path = $fixtureRoot . '/' . $name;
    $database = $connect($path);
    $database->exec('PRAGMA foreign_keys = ON');
    $database->exec(
        <<<'SQL'
CREATE TABLE users (
    id INTEGER PRIMARY KEY,
    email TEXT NOT NULL,
    password TEXT NOT NULL,
    account_status TEXT NOT NULL,
    auth_version INTEGER NOT NULL DEFAULT 1
        CHECK (auth_version BETWEEN 1 AND 2147483647)
);
INSERT INTO users (id, email, password, account_status, auth_version)
VALUES (31, 'developer@example.test', 'unchanged-password', 'active', 3);
SQL
    );
    if ($includeRecovery) {
        $database->exec($migration);
    }
    if ($includeLedger) {
        $database->exec(
            <<<'SQL'
CREATE TABLE schema_migrations (
    migration_id TEXT PRIMARY KEY
        CHECK (length(migration_id) = 14 AND migration_id NOT GLOB '*[^0-9]*'),
    filename TEXT NOT NULL UNIQUE,
    checksum_sha256 TEXT NOT NULL
        CHECK (
            length(checksum_sha256) = 64
            AND checksum_sha256 NOT GLOB '*[^0-9a-f]*'
        ),
    applied_at_utc TEXT NOT NULL
);
SQL
        );
        $ledger = $database->prepare(
            'INSERT INTO schema_migrations '
            . '(migration_id, filename, checksum_sha256, applied_at_utc) '
            . 'VALUES (:migration_id, :filename, :checksum_sha256, :applied_at_utc)'
        );
        $ledger->execute([
            'migration_id' => '20260717121000',
            'filename' => '20260717121000_account_recovery.sql',
            'checksum_sha256' => $ledgerChecksum ?? $migrationChecksum,
            'applied_at_utc' => '2026-07-17T12:10:00Z',
        ]);
    }
    if ($includeMarker) {
        $database->exec(
            <<<'SQL'
CREATE TABLE pageflow_development_fixture (
    marker TEXT PRIMARY KEY,
    created_at_utc TEXT NOT NULL
);
INSERT INTO pageflow_development_fixture (marker, created_at_utc)
VALUES (
    'PAGEFLOW-DISPOSABLE-DEVELOPMENT-RECOVERY-FIXTURE-V1',
    '2026-07-17T12:10:00Z'
);
SQL
        );
    }
    $database = null;
    if (!chmod($path, 0600)) {
        throw new RuntimeException('Unable to make a disposable Phase 3B database private.');
    }
    return $path;
};

$databasePath = $createDatabase('development.sqlite');
$otherDatabasePath = $createDatabase('other.sqlite');
$missingMarkerPath = $createDatabase('missing-marker.sqlite', false);
$missingLedgerPath = $createDatabase('missing-ledger.sqlite', true, false);
$missingRecoveryPath = $createDatabase('missing-recovery.sqlite', true, true, false);
$driftLedgerPath = $createDatabase(
    'drift-ledger.sqlite',
    true,
    true,
    true,
    str_repeat('0', 64)
);
$sidecarDatabasePath = $createDatabase('sidecar.sqlite');

$invalidHeaderPath = $fixtureRoot . '/invalid-header.sqlite';
if (file_put_contents($invalidHeaderPath, 'not a SQLite database') === false
    || !chmod($invalidHeaderPath, 0600)
) {
    throw new RuntimeException('Unable to create the invalid-header fixture.');
}
$corruptDatabasePath = $fixtureRoot . '/corrupt.sqlite';
if (file_put_contents($corruptDatabasePath, "SQLite format 3\0" . str_repeat("\0", 112)) === false
    || !chmod($corruptDatabasePath, 0600)
) {
    throw new RuntimeException('Unable to create the corrupt SQLite fixture.');
}

$targetConfiguration = $fixtureRoot . '/target-config.php';
$otherConfiguration = $fixtureRoot . '/other-config.php';
foreach ([
    $targetConfiguration => $databasePath,
    $otherConfiguration => $otherDatabasePath,
] as $configurationPath => $configuredDatabase) {
    $contents = "<?php\nreturn " . var_export(['database_path' => $configuredDatabase], true) . ";\n";
    if (file_put_contents($configurationPath, $contents) === false
        || !chmod($configurationPath, 0600)
    ) {
        throw new RuntimeException('Unable to create a private runtime configuration fixture.');
    }
}

/**
 * @param list<string> $arguments
 * @param array<string, string> $environment
 * @return array{exit: int, stdout: string, stderr: string}
 */
$run = static function (array $arguments, array $environment = []) use ($root): array {
    $pipes = [];
    $process = proc_open(
        array_merge(
            [PHP_BINARY, $root . '/bin/pageflow-development-recovery-token.php'],
            $arguments
        ),
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $root,
        array_replace([
            'PAGEFLOW_ENV' => 'production',
            'PAGEFLOW_CONFIG_PATH' => '',
            'PAGEFLOW_DB_PATH' => '',
        ], $environment),
        ['bypass_shell' => true]
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to execute the Phase 3B development command.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return [
        'exit' => $exit,
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
};

$argumentsFor = static fn (string $path): array => [
    'issue',
    '--database=' . $path,
    '--account-id=31',
    '--confirm=ISSUE-DEVELOPMENT-RECOVERY-TOKEN',
];
$developmentEnvironment = ['PAGEFLOW_ENV' => 'development'];
$common = $argumentsFor($databasePath);

$production = $run($common);
$check(
    $production['exit'] === 1
        && $production['stdout'] === ''
        && str_contains($production['stderr'], 'refuses to reveal tokens outside development'),
    'development command refuses token issuance and output in production'
);

$verification = $connect($databasePath);
$check(
    (int) $verification->query('SELECT COUNT(*) FROM account_recovery_tokens')->fetchColumn() === 0,
    'production refusal leaves the disposable database unchanged'
);
$verification = null;

$environmentActive = $run($common, [
    'PAGEFLOW_ENV' => 'development',
    'PAGEFLOW_CONFIG_PATH' => $otherConfiguration,
    'PAGEFLOW_DB_PATH' => $databasePath,
]);
$check(
    $environmentActive['exit'] === 1
        && $environmentActive['stdout'] === ''
        && str_contains($environmentActive['stderr'], 'refuses the configured active database'),
    'PAGEFLOW_DB_PATH takes precedence and cannot target the development issuer database'
);

$configurationActive = $run($common, [
    'PAGEFLOW_ENV' => 'development',
    'PAGEFLOW_CONFIG_PATH' => $targetConfiguration,
    'PAGEFLOW_DB_PATH' => '',
]);
$check(
    $configurationActive['exit'] === 1
        && $configurationActive['stdout'] === ''
        && str_contains($configurationActive['stderr'], 'refuses the configured active database'),
    'PAGEFLOW_CONFIG_PATH cannot select the development issuer target as active'
);

$missingConfiguration = $run($common, [
    'PAGEFLOW_ENV' => 'development',
    'PAGEFLOW_CONFIG_PATH' => $fixtureRoot . '/missing-config.php',
]);
$check(
    $missingConfiguration['exit'] === 1
        && $missingConfiguration['stdout'] === ''
        && str_contains($missingConfiguration['stderr'], 'active database cannot be verified'),
    'an invalid explicit runtime configuration fails closed before token issuance'
);

if (!chmod($fixtureRoot, 0755)) {
    throw new RuntimeException('Unable to prepare the non-private parent fixture.');
}
try {
    $nonPrivateParent = $run($common, $developmentEnvironment);
} finally {
    if (!chmod($fixtureRoot, 0700)) {
        throw new RuntimeException('Unable to restore the private fixture directory mode.');
    }
}
$check(
    $nonPrivateParent['exit'] === 1
        && $nonPrivateParent['stdout'] === ''
        && str_contains($nonPrivateParent['stderr'], 'unsafe or not private'),
    'development command refuses a database without a canonical 0700 private parent'
);

if (!chmod($databasePath, 0644)) {
    throw new RuntimeException('Unable to prepare the non-private database fixture.');
}
try {
    $nonPrivateDatabase = $run($common, $developmentEnvironment);
} finally {
    if (!chmod($databasePath, 0600)) {
        throw new RuntimeException('Unable to restore the private fixture database mode.');
    }
}
$check(
    $nonPrivateDatabase['exit'] === 1
        && $nonPrivateDatabase['stdout'] === ''
        && str_contains($nonPrivateDatabase['stderr'], 'unsafe or not private'),
    'development command requires exact 0600 database permissions'
);

$invalidHeader = $run($argumentsFor($invalidHeaderPath), $developmentEnvironment);
$check(
    $invalidHeader['exit'] === 1
        && $invalidHeader['stdout'] === ''
        && str_contains($invalidHeader['stderr'], 'not a SQLite 3 database'),
    'development command validates the SQLite file header'
);

$corrupt = $run($argumentsFor($corruptDatabasePath), $developmentEnvironment);
$check(
    $corrupt['exit'] === 1
        && $corrupt['stdout'] === ''
        && !str_contains($corrupt['stderr'], 'Recovery token (shown once)'),
    'development command rejects a corrupt SQLite file before issuance'
);

$sidecarPath = $sidecarDatabasePath . '-wal';
if (file_put_contents($sidecarPath, '') === false || !chmod($sidecarPath, 0600)) {
    throw new RuntimeException('Unable to create the SQLite sidecar fixture.');
}
$sidecar = $run($argumentsFor($sidecarDatabasePath), $developmentEnvironment);
$check(
    $sidecar['exit'] === 1
        && $sidecar['stdout'] === ''
        && str_contains($sidecar['stderr'], 'unexpected SQLite sidecar'),
    'development command refuses SQLite WAL, SHM, and journal sidecars'
);

foreach ([
    [$missingMarkerPath, 'disposable development-fixture marker', 'no explicit database fixture marker'],
    [$missingLedgerPath, 'migration ledger is invalid', 'missing migration ledger'],
    [$missingRecoveryPath, 'recovery schema is incompatible', 'missing recovery-token schema'],
    [$driftLedgerPath, 'ledger entry is missing or invalid', 'drifted recovery migration ledger'],
] as [$invalidPath, $errorFragment, $description]) {
    $result = $run($argumentsFor($invalidPath), $developmentEnvironment);
    $check(
        $result['exit'] === 1
            && $result['stdout'] === ''
            && str_contains($result['stderr'], $errorFragment),
        'development command refuses a database with ' . $description
    );
}

$verification = $connect($databasePath);
$check(
    (int) $verification->query('SELECT COUNT(*) FROM account_recovery_tokens')->fetchColumn() === 0,
    'all active-database and fixture-validation refusals leave the target unchanged'
);
$verification = null;

$development = $run($common, $developmentEnvironment);
$tokenMatches = [];
$matched = preg_match_all(
    '/^Recovery token \(shown once\): ([A-Za-z0-9_-]{43})$/mD',
    $development['stdout'],
    $tokenMatches
);
$check(
    $development['exit'] === 0 && $development['stderr'] === '' && $matched === 1,
    'explicit development issue command emits exactly one well-formed token'
);

$rawToken = $matched === 1 ? $tokenMatches[1][0] : '';
$verification = $connect($databasePath);
$record = $verification->query(
    'SELECT account_id, token_hash_sha256, activated_at_utc, used_at_utc, invalidated_at_utc '
    . 'FROM account_recovery_tokens'
)->fetch();
$check(
    is_array($record)
        && (int) $record['account_id'] === 31
        && $record['token_hash_sha256'] === hash('sha256', $rawToken)
        && !in_array($rawToken, array_values($record), true),
    'command persists only the account-bound SHA-256 digest'
);
$check(
    is_array($record)
        && is_string($record['activated_at_utc'])
        && $record['used_at_utc'] === null
        && $record['invalidated_at_utc'] === null,
    'development command creates one active, unconsumed recovery record'
);
$check(
    $verification->query('SELECT password FROM users WHERE id = 31')->fetchColumn()
        === 'unchanged-password',
    'development token issuance does not mutate the account credential'
);
$check(
    $verification->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok']
        && $verification->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM) === [],
    'process-level disposable database retains integrity and account binding'
);
$verification = null;

$retrieval = $run(['retrieve'], $developmentEnvironment);
$check(
    $retrieval['exit'] === 1
        && !str_contains($retrieval['stdout'], $rawToken)
        && !str_contains($retrieval['stderr'], $rawToken)
        && str_contains($retrieval['stderr'], 'raw tokens cannot be retrieved'),
    'command has no stored-token retrieval operation'
);

foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}
if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}
echo 'Phase 3B recovery CLI checks passed: ' . count($passes) . " assertions.\n";
