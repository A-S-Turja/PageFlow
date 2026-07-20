<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/Security/RateLimiter.php';

use PageFlow\Security\RateLimiter;

$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
    } else {
        $failures[] = $description;
    }
};

$database = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$database->exec('CREATE TABLE users (id INTEGER PRIMARY KEY); CREATE TABLE legacy_records (id INTEGER PRIMARY KEY, value TEXT NOT NULL); INSERT INTO legacy_records VALUES (1, \'preserved\');');
$migration = file_get_contents($root . '/database/migrations/20260717122000_abuse_media.sql');
if (!is_string($migration)) {
    throw new RuntimeException('The Phase 3C migration is unavailable.');
}
$database->exec($migration);

$tables = $database->query(
    "SELECT name FROM sqlite_schema WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
)->fetchAll(PDO::FETCH_COLUMN);
$check(
    $tables === ['legacy_records', 'media_assets', 'rate_limit_buckets', 'users'],
    'Phase 3C migration adds only the rate-limit and media ledger tables'
);
$check(
    $database->query('SELECT value FROM legacy_records WHERE id = 1')->fetchColumn() === 'preserved',
    'Phase 3C migration preserves pre-existing logical content'
);

$policies = [
    'login' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'registration' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'recovery' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'comments' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'reactions' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'messages' => ['limit' => 2, 'window' => 10, 'block' => 20],
];
$secret = 'phase3c-test-key-0123456789-ABCDEFGHIJKLMNOPQRSTUVWXYZ';
$limiter = new RateLimiter($database, $secret, $policies);

$first = $limiter->consume('login', ' User@Example.Invalid ', 100);
$second = $limiter->consume('login', 'user@example.invalid', 101);
$denied = $limiter->consume('login', 'USER@EXAMPLE.INVALID', 102);
$check(
    $first === ['allowed' => true, 'limit' => 2, 'remaining' => 1, 'retry_after' => 0, 'reset_at' => 110],
    'first fixed-window hit is allowed with deterministic remaining/reset metadata'
);
$check(
    $second['allowed'] && $second['remaining'] === 0 && $second['reset_at'] === 110,
    'limit-th hit remains allowed in the same atomic window'
);
$check(
    !$denied['allowed'] && $denied['remaining'] === 0
        && $denied['retry_after'] === 20 && $denied['reset_at'] === 122,
    'over-limit hit starts the configured block and returns exact retry metadata'
);
$blockedAfterWindow = $limiter->consume('login', 'user@example.invalid', 111);
$check(
    !$blockedAfterWindow['allowed'] && $blockedAfterWindow['retry_after'] === 11,
    'active block survives the shorter fixed-window expiry'
);
$afterBlock = $limiter->consume('login', 'user@example.invalid', 122);
$check(
    $afterBlock['allowed'] && $afterBlock['remaining'] === 1 && $afterBlock['reset_at'] === 132,
    'expired block starts a fresh fixed window'
);

$otherSubject = $limiter->consume('login', 'other@example.invalid', 102);
$otherScope = $limiter->consume('recovery', 'user@example.invalid', 102);
$check($otherSubject['allowed'] && $otherSubject['remaining'] === 1, 'rate limits isolate distinct subjects');
$check($otherScope['allowed'] && $otherScope['remaining'] === 1, 'rate limits isolate distinct scopes');

$storedBuckets = $database->query(
    'SELECT bucket_key_sha256, scope, window_started_at, window_expires_at, hit_count, '
    . 'blocked_until, expires_at, updated_at FROM rate_limit_buckets ORDER BY scope, bucket_key_sha256'
)->fetchAll();
$storedJson = json_encode($storedBuckets, JSON_THROW_ON_ERROR);
$check(
    is_string($storedJson)
        && !str_contains(strtolower($storedJson), 'user@example.invalid')
        && preg_match('/^[0-9a-f]{64}$/D', (string) $storedBuckets[0]['bucket_key_sha256']) === 1,
    'SQLite stores only opaque HMAC bucket keys, never raw identifiers'
);

$limiter->reset('recovery', 'USER@example.invalid');
$check(
    (int) $database->query("SELECT COUNT(*) FROM rate_limit_buckets WHERE scope = 'recovery'")->fetchColumn() === 0,
    'successful-flow reset removes only the normalized scope/subject bucket'
);

foreach (['login', 'registration', 'recovery', 'comments', 'reactions', 'messages'] as $index => $scope) {
    $decision = $limiter->consume($scope, 'scope-' . $index, 200);
    $check($decision['allowed'], $scope . ' has a maintainable configured rate-limit policy');
}
$pruned = $limiter->prune(1000, 1000);
$check(
    $pruned >= 6 && (int) $database->query('SELECT COUNT(*) FROM rate_limit_buckets')->fetchColumn() === 0,
    'bounded expiry pruning removes stale buckets without retaining identifiers'
);

$invalidScopeRejected = false;
try {
    $limiter->consume('not-a-scope', 'subject', 1);
} catch (InvalidArgumentException) {
    $invalidScopeRejected = true;
}
$check($invalidScopeRejected, 'unknown abuse-control scope fails closed');

$invalidSubjectRejected = false;
try {
    $limiter->consume('login', "bad\0subject", 1);
} catch (InvalidArgumentException) {
    $invalidSubjectRejected = true;
}
$check($invalidSubjectRejected, 'invalid rate-limit subject fails closed');

$weakSecretRejected = false;
try {
    new RateLimiter($database, str_repeat('a', 64));
} catch (InvalidArgumentException) {
    $weakSecretRejected = true;
}
$check($weakSecretRejected, 'low-diversity rate-limit key material fails minimum entropy checks');

$binarySecret = '';
foreach (range(0, 31) as $byte) {
    $binarySecret .= chr($byte);
}
$binarySecretAccepted = true;
try {
    new RateLimiter($database, $binarySecret, $policies);
} catch (InvalidArgumentException) {
    $binarySecretAccepted = false;
}
$check($binarySecretAccepted, 'deployment HMAC key material may use all binary byte values');

$incompletePoliciesRejected = false;
try {
    $incompletePolicies = $policies;
    unset($incompletePolicies['messages']);
    new RateLimiter($database, $secret, $incompletePolicies);
} catch (InvalidArgumentException) {
    $incompletePoliciesRejected = true;
}
$check($incompletePoliciesRejected, 'custom policy overrides must retain every approved abuse-control scope');

$overflowTimeRejected = false;
try {
    $limiter->consume('login', 'overflow', PHP_INT_MAX);
} catch (InvalidArgumentException) {
    $overflowTimeRejected = true;
}
$check($overflowTimeRejected, 'window arithmetic rejects timestamps that could overflow');

$nestedTransactionRejected = false;
$database->beginTransaction();
try {
    $limiter->consume('login', 'nested', 1);
} catch (RuntimeException) {
    $nestedTransactionRejected = true;
} finally {
    $database->rollBack();
}
$check($nestedTransactionRejected, 'rate limiting refuses a non-independent caller transaction');
$check(
    $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'],
    'Phase 3C unit database retains SQLite integrity'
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
echo 'Phase 3C unit checks passed: ' . count($passes) . " assertions.\n";
