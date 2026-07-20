<?php

declare(strict_types=1);

use PageFlow\Account\RecoveryRateLimiter;
use PageFlow\Account\RecoveryThrottle;
use PageFlow\Security\RateLimiter;
use PageFlow\Support\Autoloader;

$root = dirname(__DIR__);
require_once $root . '/app/Support/Autoloader.php';
Autoloader::register();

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
$database->exec('PRAGMA foreign_keys = ON');
$database->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
$migration = file_get_contents($root . '/database/migrations/20260717122000_abuse_media.sql');
if (!is_string($migration)) {
    throw new RuntimeException('The shared rate-limit migration is unavailable.');
}
$database->exec($migration);

$policies = [
    'login' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'registration' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'recovery' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'comments' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'reactions' => ['limit' => 2, 'window' => 10, 'block' => 20],
    'messages' => ['limit' => 2, 'window' => 10, 'block' => 20],
];
$secret = 'phase3b-recovery-adapter-0123456789-ABCDEFGHIJKLMNOPQRSTUVWXYZ';
$sharedLimiter = new RateLimiter($database, $secret, $policies);
$adapter = new RecoveryRateLimiter($sharedLimiter);
$check(
    $adapter instanceof RecoveryThrottle,
    'shared recovery adapter implements the narrow recovery throttle contract'
);

$scopes = [
    'account_recovery.request.identity',
    'account_recovery.request.client',
    'account_recovery.consume.token',
    'account_recovery.consume.client',
];
$subject = hash('sha256', 'same-recovery-subject');
$allFirstHitsAllowed = true;
foreach ($scopes as $scope) {
    $allFirstHitsAllowed = $adapter->consume($scope, $subject, 100)
        && $allFirstHitsAllowed;
}
$check(
    $allFirstHitsAllowed,
    'all four recovery service subscopes delegate an allowed first decision'
);

$initialBuckets = $database->query(
    'SELECT bucket_key_sha256, scope, hit_count FROM rate_limit_buckets ORDER BY bucket_key_sha256'
)->fetchAll();
$initialKeys = array_column($initialBuckets, 'bucket_key_sha256');
$check(
    count($initialBuckets) === 4
        && count(array_unique($initialKeys)) === 4
        && array_unique(array_column($initialBuckets, 'scope')) === ['recovery']
        && array_unique(array_map('intval', array_column($initialBuckets, 'hit_count'))) === [1],
    'four namespaced subjects create four distinct buckets in the exact shared recovery scope'
);

$storedJson = json_encode($initialBuckets, JSON_THROW_ON_ERROR);
$check(
    !str_contains($storedJson, $subject)
        && !str_contains($storedJson, 'account_recovery')
        && preg_match('/^[0-9a-f]{64}$/D', (string) $initialKeys[0]) === 1,
    'SQLite persists only opaque HMAC keys rather than recovery digests or subscopes'
);

$tokenScope = 'account_recovery.consume.token';
$clientScope = 'account_recovery.consume.client';
$check(
    $adapter->consume($tokenScope, $subject, 101)
        && !$adapter->consume($tokenScope, $subject, 102),
    'adapter returns the shared limiter allowed decision at and above the token-subject limit'
);
$check(
    $adapter->consume($clientScope, $subject, 101)
        && !$adapter->consume($clientScope, $subject, 102),
    'the same digest in the client subscope has an independent decision window'
);

$otherSubject = hash('sha256', 'different-recovery-subject');
$check(
    $adapter->consume($tokenScope, $otherSubject, 102),
    'a different digest in the same recovery subscope uses an independent bucket'
);

$sharedLimiter->consume('login', $subject, 102);
$bucketsBeforeReset = (int) $database->query(
    'SELECT COUNT(*) FROM rate_limit_buckets'
)->fetchColumn();
$adapter->reset($tokenScope, $subject);
$bucketsAfterReset = (int) $database->query(
    'SELECT COUNT(*) FROM rate_limit_buckets'
)->fetchColumn();
$check(
    $bucketsAfterReset === $bucketsBeforeReset - 1
        && $adapter->consume($tokenScope, $subject, 103),
    'successful-token reset removes and restarts only its exact namespaced bucket'
);
$check(
    !$adapter->consume($clientScope, $subject, 103),
    'successful-token reset does not clear the same digest in the consume-client subscope'
);
$loginDecision = $sharedLimiter->consume('login', $subject, 103);
$check(
    $loginDecision['allowed'] && $loginDecision['remaining'] === 0,
    'recovery reset does not collide with the same digest in another shared policy scope'
);
$check(
    $adapter->consume($tokenScope, $otherSubject, 103)
        && !$adapter->consume($tokenScope, $otherSubject, 104),
    'successful-token reset does not clear another digest in the token subscope'
);

$countBeforeInvalid = (int) $database->query(
    'SELECT COUNT(*) FROM rate_limit_buckets'
)->fetchColumn();
$invalidScopesRejected = true;
foreach (['recovery', 'ACCOUNT_RECOVERY.CONSUME.TOKEN', '', 'account_recovery.consume'] as $scope) {
    try {
        $adapter->consume($scope, $subject, 200);
        $invalidScopesRejected = false;
    } catch (InvalidArgumentException) {
    }
}
$check(
    $invalidScopesRejected
        && (int) $database->query('SELECT COUNT(*) FROM rate_limit_buckets')->fetchColumn()
            === $countBeforeInvalid,
    'unknown or non-canonical recovery subscopes fail closed without a bucket write'
);

$invalidSubjectsRejected = true;
$invalidSubjects = [
    '',
    substr($subject, 0, 63),
    strtoupper($subject),
    str_repeat('g', 64),
    ' ' . $subject,
    $subject . "\0",
];
foreach ($invalidSubjects as $invalidSubject) {
    try {
        $adapter->consume($tokenScope, $invalidSubject, 200);
        $invalidSubjectsRejected = false;
    } catch (InvalidArgumentException) {
    }
}
$check(
    $invalidSubjectsRejected
        && (int) $database->query('SELECT COUNT(*) FROM rate_limit_buckets')->fetchColumn()
            === $countBeforeInvalid,
    'only canonical lowercase 64-hex SHA-256 recovery subjects are accepted'
);

$invalidResetRejected = false;
try {
    $adapter->reset('account_recovery.unknown', $subject);
} catch (InvalidArgumentException) {
    $invalidResetRejected = true;
}
$check(
    $invalidResetRejected
        && (int) $database->query('SELECT COUNT(*) FROM rate_limit_buckets')->fetchColumn()
            === $countBeforeInvalid,
    'reset applies the same scope and subject validation before deleting a bucket'
);

$invalidTimeRejected = false;
try {
    $adapter->consume($tokenScope, hash('sha256', 'invalid-time'), -1);
} catch (InvalidArgumentException) {
    $invalidTimeRejected = true;
}
$check(
    $invalidTimeRejected
        && (int) $database->query('SELECT COUNT(*) FROM rate_limit_buckets')->fetchColumn()
            === $countBeforeInvalid,
    'adapter preserves the shared limiter clock validation without writing'
);
$check(
    $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok']
        && $database->query('PRAGMA foreign_key_check')->fetchAll() === [],
    'recovery rate-limiter unit database retains SQLite and foreign-key integrity'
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
echo 'Phase 3B recovery rate-limiter checks passed: ' . count($passes) . " assertions.\n";
