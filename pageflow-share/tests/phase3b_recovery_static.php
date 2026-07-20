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
$read = static function (string $relative) use ($root): string {
    $contents = file_get_contents($root . '/' . $relative);
    if (!is_string($contents)) {
        throw new RuntimeException('Missing Phase 3B recovery artifact: ' . $relative);
    }
    return $contents;
};

$migration = $read('database/migrations/20260717121000_account_recovery.sql');
$migrationWithoutComments = preg_replace('/--[^\r\n]*/', '', $migration);
$check(
    is_string($migrationWithoutComments)
        && substr_count($migrationWithoutComments, 'CREATE TABLE ') === 1
        && str_contains($migrationWithoutComments, 'CREATE TABLE account_recovery_tokens'),
    'Phase 3B migration adds exactly one recovery-token ledger'
);
$check(
    is_string($migrationWithoutComments)
        && preg_match('/\b(?:ALTER|DROP|DELETE|UPDATE|INSERT|REPLACE)\b/i', $migrationWithoutComments) !== 1,
    'Phase 3B migration contains no destructive operation or existing-row rewrite'
);
foreach ([
    'account_id INTEGER NOT NULL',
    'token_hash_sha256 TEXT NOT NULL UNIQUE',
    'length(token_hash_sha256) = 64',
    "token_hash_sha256 NOT GLOB '*[^0-9a-f]*'",
    'FOREIGN KEY (account_id) REFERENCES users(id)',
    'expires_at_utc > issued_at_utc',
    'account_recovery_tokens_account_state_idx',
    'account_recovery_tokens_expiry_idx',
] as $fragment) {
    $check(str_contains($migration, $fragment), 'recovery schema contains exact contract: ' . $fragment);
}
$check(
    preg_match('/\b(?:raw_?token|token_?raw|plaintext|secret)\b/i', $migrationWithoutComments) !== 1,
    'recovery schema has no raw-token or recoverable-secret column'
);

$runner = $read('bin/pageflow-migrate.php');
$check(
    str_contains($runner, "const PAGEFLOW_RECOVERY_MIGRATION = '20260717121000'")
        && str_contains($runner, "'filename' => '20260717121000_account_recovery.sql'")
        && str_contains(
            $runner,
            "'sha256' => 'e675027dc26af20e35a3f292c7798a8121212b9add1fc82fc339ac72973c6728'"
        ),
    'ordered runner pins the exact Phase 3B migration identity and checksum'
);
$check(
    str_contains($runner, 'pageflow_migration_assert_recovery_definition')
        && str_contains($runner, "'account_recovery_tokens_account_state_idx'")
        && str_contains($runner, "'account_recovery_tokens_expiry_idx'"),
    'runner independently verifies the exact recovery table constraints and indexes'
);
$check(
    str_contains($runner, "\$migration['id'] === PAGEFLOW_RECOVERY_MIGRATION")
        && str_contains($runner, 'The recovery migration unexpectedly created token rows.')
        && str_contains($runner, 'An existing users value changed during the recovery migration.'),
    'runner applies recovery additively and verifies empty new state plus legacy users'
);

$service = $read('app/Account/PasswordRecoveryService.php');
$outcome = $read('app/Account/RecoveryRequestOutcome.php');
$throttle = $read('app/Account/RecoveryThrottle.php');
$delivery = $read('app/Account/RecoveryTokenDelivery.php');
$developmentValue = $read('app/Account/DevelopmentRecoveryToken.php');

$check(
    str_contains($service, 'public const TOKEN_BYTES = 32')
        && str_contains($service, 'random_bytes(self::TOKEN_BYTES)')
        && str_contains($service, "hash('sha256', \$rawToken)"),
    'service creates 256-bit random raw tokens and immediately derives SHA-256 digests'
);
$check(
    str_contains($service, 'public const TOKEN_TTL_SECONDS = 900')
        && str_contains($service, '$now + self::TOKEN_TTL_SECONDS'),
    'service fixes recovery lifetime at a short 15-minute interval'
);
$check(
    substr_count($service, 'INSERT INTO account_recovery_tokens') === 2
        && preg_match_all(
            '/INSERT INTO account_recovery_tokens\s*[\s\S]{0,220}?token_hash_sha256[\s\S]{0,220}?VALUES/',
            $service
        ) === 2
        && !preg_match('/INSERT INTO account_recovery_tokens[\s\S]{0,250}?raw/i', $service),
    'all service token inserts persist the hash and never the raw token'
);
$check(
    str_contains($service, 'recovery.account_id = :account_id')
        && str_contains($service, 'id = :id AND account_id = :account_id')
        && str_contains($migration, 'FOREIGN KEY (account_id) REFERENCES users(id)'),
    'lookup, consume and schema retain explicit account binding'
);
$check(
    substr_count($service, "exec('BEGIN IMMEDIATE')") >= 4
        && str_contains($service, 'used_at_utc IS NULL')
        && str_contains($service, '$consume->rowCount() !== 1')
        && str_contains($service, "exec('ROLLBACK')")
        && str_contains($service, "exec('COMMIT')"),
    'one-time consumption and token-state transitions use immediate atomic transactions and CAS checks'
);
$check(
    str_contains($service, 'auth_version = auth_version + 1')
        && str_contains($service, 'auth_version = :auth_version')
        && str_contains($service, '$updateAccount->rowCount() !== 1'),
    'password reset atomically increments the session-invalidating auth_version'
);
$check(
    str_contains($service, 'new RecoveryRequestOutcome()')
        && substr_count($service, 'return $outcome;') >= 5
        && str_contains($outcome, 'GENERIC_MESSAGE')
        && !preg_match('/\b(?:accountId|email|exists|eligible|tokenHash|rawToken)\s*[;=]/', $outcome),
    'request path returns one field-free generic outcome without account or token state'
);
$check(
    str_contains($service, '$this->throttle->consume(')
        && str_contains($service, "hash('sha256', \$email ?? 'invalid-email')")
        && str_contains($service, "hash('sha256', \$clientKey)")
        && str_contains($throttle, 'subjectHashSha256')
        && !str_contains($throttle, 'PageFlow\\Security\\RateLimiter'),
    'recovery throttling has an isolated hashed-subject integration boundary'
);
$check(
    str_contains($delivery, '#[\SensitiveParameter] string $rawToken')
        && str_contains($service, '$this->delivery->deliver(')
        && !preg_match('/return\s+\$rawToken\s*;/', $service),
    'raw request token crosses only the sensitive delivery boundary and is never returned publicly'
);
$check(
    str_contains($service, "getenv('PAGEFLOW_ENV')")
        && str_contains($service, "\$environment !== 'development'")
        && str_contains($service, 'There is intentionally no retrieval API')
        && str_contains($developmentValue, '#[\SensitiveParameter]'),
    'raw-token value is guarded by an explicit development-only issuer with no retrieval API'
);

$cli = $read('bin/pageflow-development-recovery-token.php');
$check(
    str_contains($cli, "PHP_SAPI !== 'cli'")
        && str_contains($cli, "!== 'development'")
        && str_contains($cli, "Only issue is supported")
        && !preg_match('/SELECT[\s\S]{0,120}account_recovery_tokens/i', $cli),
    'local command refuses web/production execution and cannot retrieve a stored token'
);
$check(
    str_contains($cli, 'ISSUE-DEVELOPMENT-RECOVERY-TOKEN')
        && str_contains($cli, "(\$permissions & 0777) !== 0600")
        && str_contains($cli, "['-wal', '-shm', '-journal']")
        && str_contains($cli, 'refuses the configured active database')
        && str_contains($cli, 'str_starts_with($canonical, $repository . DIRECTORY_SEPARATOR)'),
    'development command requires explicit confirmation and a private isolated SQLite file'
);

$compatibilityRoute = $read('forgot_password.php');
$check(
    str_contains($compatibilityRoute, 'http_response_code(503)')
        && !str_contains($compatibilityRoute, 'PasswordRecoveryService')
        && preg_match('/\b(?:SELECT|UPDATE|INSERT|DELETE)\b/i', $compatibilityRoute) !== 1,
    'public recovery route remains contained and disconnected from the foundation'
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
echo 'Phase 3B recovery static checks passed: ' . count($passes) . " assertions.\n";
