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
    $path = $root . '/' . $relative;
    $contents = is_file($path) && !is_link($path) ? file_get_contents($path) : false;
    if (!is_string($contents)) {
        throw new RuntimeException('Required Phase 3A source is unavailable: ' . $relative);
    }
    return $contents;
};
$containsAll = static function (string $source, array $needles): bool {
    foreach ($needles as $needle) {
        if (!str_contains($source, $needle)) {
            return false;
        }
    }
    return true;
};

$migration = $read('database/migrations/20260717120000_identity_admin_invitations.sql');
$service = $read('app/Account/AccountProvisioningService.php');
$normalizer = $read('app/Account/IdentityNormalizer.php');
$cli = $read('bin/pageflow-admin.php');

$check(
    $containsAll($migration, [
        'ALTER TABLE users', 'ADD COLUMN auth_version INTEGER NOT NULL DEFAULT 1',
        'CREATE TABLE account_identity_claims',
        "CHECK (identity_type IN ('username', 'email'))",
        'normalized_value = lower(trim(normalized_value))',
        'PRIMARY KEY (identity_type, normalized_value)',
        'UNIQUE (user_id, identity_type)',
        'CREATE TABLE admin_invitations', 'token_hash_sha256 TEXT NOT NULL UNIQUE',
        'issued_by_user_id INTEGER NOT NULL', 'expires_at_utc TEXT NOT NULL',
        'consumed_at_utc TEXT', 'consumed_by_user_id INTEGER',
        'admin_invitations_pending_expiry_idx', 'admin_invitations_issuer_idx',
    ]),
    'migration defines additive auth version, prospective identity claims and expiring invitations'
);
$check(
    !preg_match('/\b(?:DROP|DELETE|UPDATE|INSERT|REPLACE)\b/i', $migration)
        && substr_count($migration, 'ALTER TABLE users') === 1,
    'migration contains no legacy data rewrite, cleanup, or destructive statement'
);
$check(
    !preg_match('/CREATE\s+UNIQUE\s+INDEX[^;]*(?:users|LOWER\s*\()/is', $migration)
        && !preg_match('/INSERT\s+INTO\s+account_identity_claims/i', $migration),
    'migration cannot fail on duplicate-normalization legacy users through backfill or expression index'
);
$check(
    !preg_match('/\btoken\s+TEXT\b/i', $migration)
        && preg_match('/token_hash_sha256[^\n]+NOT NULL UNIQUE/i', $migration) === 1,
    'invitation schema has a unique hash column and no raw-token column'
);

$registerMethod = preg_match(
    '/public function registerPublicUser\b.*?(?=\n    public function )/s',
    $service,
    $registerMatch
) === 1 ? $registerMatch[0] : '';
$check(
    $registerMethod !== ''
        && str_contains($registerMethod, "insertAccount('user', 'NNU'")
        && !preg_match('/\$input\s*\[\s*[\'\"](?:role|account_status|admin|gate)/i', $registerMethod),
    'public provisioning hard-codes user role and reads no client role/status/gate input'
);
$check(
    $containsAll($service, [
        'BEGIN IMMEDIATE', 'LOWER(TRIM(username)) = :username',
        'LOWER(TRIM(email)) = :email', 'account_identity_claims',
        "'identity_type' => \$type", "'role' => \$role", "'auth_version' => 1",
        'PDOException', 'isConstraintViolation',
    ]),
    'service serializes account creation and checks both legacy identities and unique claims'
);
$check(
    $containsAll($normalizer, [
        'strtolower(trim($value))', 'FILTER_VALIDATE_EMAIL', "preg_match('//u'",
        'MIN_PASSWORD_BYTES = 12', 'MAX_PASSWORD_BYTES = 72', 'hash_equals',
    ]),
    'identity normalizer enforces canonical valid identity and bounded confirmed passwords'
);
$check(
    $containsAll($service, [
        'random_bytes(self::INVITATION_TOKEN_BYTES)', "hash('sha256', \$token)",
        'token_hash_sha256 = :token_hash', 'consumed_at_utc IS NULL',
        'consumed_by_user_id IS NULL', 'expires_at_utc > :consumed_at',
        "'admin.invitation.issued'", "'admin.invitation.consumed'",
        "'admin.bootstrap.created'", 'AdminMutationExecutor', 'AuditLogger',
    ]),
    'administrator bootstrap/invitation paths are random, hashed, expiring, one-use and audited'
);
$check(
    !preg_match('/\$audit->record\([^;]*(?:token|token_hash|password)/is', $service)
        && !preg_match('/metadata[^;]*(?:token|token_hash|password)/is', $service),
    'audit calls contain no invitation token, token hash, or password material'
);
$check(
    substr_count($service, 'assertLocalCli();') === 3
        && str_contains($service, "PHP_SAPI !== 'cli'"),
    'all administrator bootstrap, issuance and consumption service entry points are CLI-only'
);

$check(
    $containsAll($cli, [
        "PHP_SAPI !== 'cli'", 'Autoloader::register()',
        "['bootstrap', 'invite', 'consume']", '--secrets-stdin=confirmed',
        'fgets(STDIN, 4098)', 'stream_isatty(STDIN)',
        'PDO::SQLITE_OPEN_READWRITE', 'PRAGMA integrity_check',
        'account_identity_claims', 'admin_invitations', 'auth_version',
    ]),
    'local CLI exposes only strict bootstrap/invite/consume commands on a migrated private database'
);
$check(
    !str_contains($cli, "app/bootstrap.php")
        && !preg_match('/\$_(?:GET|POST|REQUEST|COOKIE|FILES|SESSION)/', $cli)
        && !preg_match('/--(?:token|password)(?:=|>)/i', $cli),
    'CLI has no HTTP/session dependency and accepts no token or password process argument'
);
$check(
    str_contains($cli, "'Invitation token (shown once): '")
        && !preg_match('/Invitation token[^\n]*(?:header|http_response_code)/i', $cli),
    'raw invitation token is emitted only by the explicitly local one-time CLI output'
);
$check(
    str_contains($service, 'password_verify($currentPassword, $storedHash)')
        && !preg_match('/UPDATE\s+users\s+SET\s+password/i', $service)
        && !preg_match('/ALTER\s+COLUMN\s+password/i', $migration),
    'administrator authentication accepts existing hashes without rewriting credentials'
);

foreach ($passes as $description) {
    echo 'PASS: ' . $description . PHP_EOL;
}
if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, 'FAIL: ' . $description . PHP_EOL);
    }
    exit(1);
}

echo 'Phase 3A identity static checks passed: ' . count($passes) . " assertions.\n";
