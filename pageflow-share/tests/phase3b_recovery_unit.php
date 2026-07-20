<?php

declare(strict_types=1);

use PageFlow\Account\PasswordRecoveryService;
use PageFlow\Account\RecoveryPasswordRejected;
use PageFlow\Account\RecoveryRequestOutcome;
use PageFlow\Account\RecoveryThrottle;
use PageFlow\Account\RecoveryTokenDelivery;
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

final class Phase3bRecoveryThrottle implements RecoveryThrottle
{
    public bool $allowed = true;

    /** @var list<array{scope: string, subject: string, now: int}> */
    public array $calls = [];

    public function consume(string $scope, string $subjectHashSha256, int $nowEpoch): bool
    {
        $this->calls[] = ['scope' => $scope, 'subject' => $subjectHashSha256, 'now' => $nowEpoch];
        return $this->allowed;
    }
}

final class Phase3bRecoveryDelivery implements RecoveryTokenDelivery
{
    public bool $succeeds = true;
    public ?Closure $beforeResult = null;

    /** @var list<array{account_id: int, destination: string, token: string, expires: string}> */
    public array $deliveries = [];

    public function deliver(
        int $accountId,
        string $destinationEmail,
        #[\SensitiveParameter] string $rawToken,
        string $expiresAtUtc
    ): bool {
        $this->deliveries[] = [
            'account_id' => $accountId,
            'destination' => $destinationEmail,
            'token' => $rawToken,
            'expires' => $expiresAtUtc,
        ];
        $beforeResult = $this->beforeResult;
        $this->beforeResult = null;
        if ($beforeResult !== null) {
            $beforeResult();
        }
        return $this->succeeds;
    }
}

$database = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$database->exec('PRAGMA foreign_keys = ON');
$database->exec(
    <<<'SQL'
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL,
    password TEXT NOT NULL,
    reset_code TEXT,
    reset_expiry TEXT,
    account_status TEXT NOT NULL DEFAULT 'active'
        CHECK (account_status IN ('active', 'disabled', 'locked')),
    auth_version INTEGER NOT NULL DEFAULT 1
        CHECK (auth_version BETWEEN 1 AND 2147483647)
);
INSERT INTO users
    (id, email, password, reset_code, reset_expiry, account_status, auth_version)
VALUES
    (1, '  Alice@Example.test  ', 'legacy-password-1', 'legacy-code-1', '2030-01-02', 'active', 7),
    (2, 'disabled@example.test', 'legacy-password-2', 'legacy-code-2', '2030-02-03', 'disabled', 2),
    (3, 'other@example.test', 'legacy-password-3', NULL, NULL, 'active', 4),
    (4, 'locked@example.test', 'legacy-password-4', NULL, NULL, 'locked', 1),
    (5, 'duplicate@example.test', 'legacy-password-5', NULL, NULL, 'active', 1),
    (6, 'Duplicate@Example.test', 'legacy-password-6', NULL, NULL, 'active', 1);
SQL
);

$beforeMigration = $database->query(
    'SELECT id, email, password, reset_code, reset_expiry, account_status, auth_version '
    . 'FROM users ORDER BY id'
)->fetchAll();
$migration = file_get_contents($root . '/database/migrations/20260717121000_account_recovery.sql');
if (!is_string($migration)) {
    throw new RuntimeException('The Phase 3B recovery migration is unavailable.');
}
$database->exec($migration);
$afterMigration = $database->query(
    'SELECT id, email, password, reset_code, reset_expiry, account_status, auth_version '
    . 'FROM users ORDER BY id'
)->fetchAll();
$check($afterMigration === $beforeMigration, 'additive recovery migration preserves every existing account value');
$check(
    (int) $database->query('SELECT COUNT(*) FROM account_recovery_tokens')->fetchColumn() === 0,
    'additive recovery migration creates an empty token ledger'
);

$throttle = new Phase3bRecoveryThrottle();
$delivery = new Phase3bRecoveryDelivery();
$service = new PasswordRecoveryService($database, $throttle, $delivery);
$now = 1_800_000_000;

$missing = $service->requestRecovery('missing@example.test', 'client-a', $now);
$malformed = $service->requestRecovery("not-an-email\0", 'client-a', $now);
$disabled = $service->requestRecovery('disabled@example.test', 'client-a', $now);
$locked = $service->requestRecovery('locked@example.test', 'client-a', $now);
$ambiguous = $service->requestRecovery('DUPLICATE@example.test', 'client-a', $now);
$check(
    $missing instanceof RecoveryRequestOutcome
        && $missing->message() === $malformed->message()
        && $missing->message() === $disabled->message()
        && $missing->message() === $locked->message()
        && $missing->message() === $ambiguous->message(),
    'missing, malformed, disabled, locked and ambiguous identities receive one generic outcome'
);
$check(
    get_object_vars($missing) === []
        && !str_contains(strtolower($missing->message()), 'found')
        && !str_contains(strtolower($missing->message()), 'token'),
    'public request outcome exposes no account state or raw token field'
);
$check($delivery->deliveries === [], 'ineligible and ambiguous recovery requests invoke no delivery channel');
$check(
    (int) $database->query('SELECT COUNT(*) FROM account_recovery_tokens')->fetchColumn() === 0,
    'ineligible and ambiguous recovery requests persist no token record'
);

$throttle->allowed = false;
$throttled = $service->requestRecovery('alice@example.test', 'client-a', $now);
$throttle->allowed = true;
$check(
    $throttled->message() === $missing->message() && $delivery->deliveries === [],
    'throttled eligible request remains indistinguishable and undelivered'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM account_recovery_tokens')->fetchColumn() === 0,
    'throttled request persists no recovery token'
);

$malformedThrottleStart = count($throttle->calls);
$malformedNull = $service->resetPassword(
    null,
    'Malformed token passphrase!',
    'Malformed token passphrase!',
    'malformed-client',
    $now
);
$malformedText = $service->resetPassword(
    'not-a-recovery-token',
    'Malformed token passphrase!',
    'Malformed token passphrase!',
    'malformed-client',
    $now + 1
);
$malformedThrottleCalls = array_slice($throttle->calls, $malformedThrottleStart);
$check(
    !$malformedNull && !$malformedText && count($malformedThrottleCalls) === 4,
    'every malformed reset attempt is rejected only after token and client throttling'
);
$check(
    $malformedThrottleCalls[0]['scope'] === 'account_recovery.consume.token'
        && $malformedThrottleCalls[1]['scope'] === 'account_recovery.consume.client'
        && $malformedThrottleCalls[2]['scope'] === 'account_recovery.consume.token'
        && $malformedThrottleCalls[3]['scope'] === 'account_recovery.consume.client',
    'malformed reset attempts use the same consume throttle scopes as well-formed tokens'
);
$check(
    $malformedThrottleCalls[0]['subject'] === $malformedThrottleCalls[2]['subject']
        && preg_match('/^[0-9a-f]{64}$/D', $malformedThrottleCalls[0]['subject']) === 1
        && $malformedThrottleCalls[0]['subject'] !== hash('sha256', 'not-a-recovery-token')
        && $malformedThrottleCalls[1]['subject'] === hash('sha256', 'malformed-client')
        && $malformedThrottleCalls[3]['subject'] === hash('sha256', 'malformed-client'),
    'malformed raw values collapse to one constant synthetic token subject without exposing either value'
);

$delivery->succeeds = false;
$failedDeliveryOutcome = $service->requestRecovery('alice@example.test', 'client-a', $now);
$failedDelivery = $delivery->deliveries[array_key_last($delivery->deliveries)];
$failedHash = hash('sha256', $failedDelivery['token']);
$failedRowStatement = $database->prepare(
    'SELECT token_hash_sha256, activated_at_utc, used_at_utc, invalidated_at_utc '
    . 'FROM account_recovery_tokens WHERE token_hash_sha256 = :token_hash'
);
$failedRowStatement->execute(['token_hash' => $failedHash]);
$failedRow = $failedRowStatement->fetch();
$check(
    $failedDeliveryOutcome->message() === $missing->message(),
    'delivery failure retains the generic public request outcome'
);
$check(
    is_array($failedRow)
        && $failedRow['activated_at_utc'] === null
        && $failedRow['used_at_utc'] === null
        && is_string($failedRow['invalidated_at_utc']),
    'failed delivery leaves its hash-bound token permanently unusable'
);

$olderRaceThrottle = new Phase3bRecoveryThrottle();
$newerRaceThrottle = new Phase3bRecoveryThrottle();
$olderRaceDelivery = new Phase3bRecoveryDelivery();
$newerRaceDelivery = new Phase3bRecoveryDelivery();
$newerRaceDelivery->succeeds = false;
$olderRaceService = new PasswordRecoveryService(
    $database,
    $olderRaceThrottle,
    $olderRaceDelivery
);
$newerRaceService = new PasswordRecoveryService(
    $database,
    $newerRaceThrottle,
    $newerRaceDelivery
);
$newerRaceOutcome = null;
$olderRaceDelivery->beforeResult = static function () use (
    $newerRaceService,
    $now,
    &$newerRaceOutcome
): void {
    $newerRaceOutcome = $newerRaceService->requestRecovery(
        'alice@example.test',
        'race-client-newer',
        $now + 2
    );
};
$olderRaceOutcome = $olderRaceService->requestRecovery(
    'alice@example.test',
    'race-client-older',
    $now + 1
);
$olderRaceToken = $olderRaceDelivery->deliveries[0]['token'] ?? '';
$newerRaceToken = $newerRaceDelivery->deliveries[0]['token'] ?? '';
$raceRows = $database->prepare(
    'SELECT id, token_hash_sha256, activated_at_utc, invalidated_at_utc '
    . 'FROM account_recovery_tokens WHERE token_hash_sha256 IN (:older_hash, :newer_hash) '
    . 'ORDER BY id ASC'
);
$raceRows->execute([
    'older_hash' => hash('sha256', $olderRaceToken),
    'newer_hash' => hash('sha256', $newerRaceToken),
]);
$raceRecords = $raceRows->fetchAll();
$check(
    $olderRaceOutcome->message() === $missing->message()
        && $newerRaceOutcome instanceof RecoveryRequestOutcome
        && $newerRaceOutcome->message() === $missing->message(),
    'overlapping issue and delivery requests retain identical generic public outcomes'
);
$check(
    count($raceRecords) === 2
        && (int) $raceRecords[0]['id'] < (int) $raceRecords[1]['id'],
    'overlapping requests receive a deterministic per-account ledger sequence'
);
$check(
    $raceRecords[0]['activated_at_utc'] === null
        && is_string($raceRecords[0]['invalidated_at_utc'])
        && $raceRecords[1]['activated_at_utc'] === null
        && is_string($raceRecords[1]['invalidated_at_utc']),
    'a newer failed issuance prevents an older delayed delivery from activating out of sequence'
);

$delivery->succeeds = true;
$service->requestRecovery('  ALICE@example.test ', 'client-a', $now + 10);
$firstDelivery = $delivery->deliveries[array_key_last($delivery->deliveries)];
$firstToken = $firstDelivery['token'];
$firstHash = hash('sha256', $firstToken);
$firstRowStatement = $database->prepare(
    'SELECT account_id, token_hash_sha256, issued_at_utc, expires_at_utc, '
    . 'activated_at_utc, used_at_utc, invalidated_at_utc '
    . 'FROM account_recovery_tokens WHERE token_hash_sha256 = :token_hash'
);
$firstRowStatement->execute(['token_hash' => $firstHash]);
$firstRow = $firstRowStatement->fetch();
$check(
    preg_match('/^[A-Za-z0-9_-]{43}$/D', $firstToken) === 1,
    'delivery receives a 256-bit base64url recovery token'
);
$check(
    is_array($firstRow)
        && (int) $firstRow['account_id'] === 1
        && $firstRow['token_hash_sha256'] === $firstHash
        && !in_array($firstToken, array_values($firstRow), true),
    'token ledger binds the account and stores only the SHA-256 token digest'
);
$check(
    $firstDelivery['destination'] === 'Alice@Example.test'
        && $firstDelivery['expires'] === gmdate('Y-m-d\TH:i:s\Z', $now + 10 + 900)
        && $firstRow['expires_at_utc'] === $firstDelivery['expires']
        && $database->query('SELECT email FROM users WHERE id = 1')->fetchColumn()
            === '  Alice@Example.test  ',
    'legacy padded email matches through LOWER(TRIM), delivers a validated trimmed destination and remains stored unchanged'
);
$recentThrottleCalls = array_slice($throttle->calls, -2);
$check(
    $recentThrottleCalls[0]['subject'] === hash('sha256', 'alice@example.test')
        && $recentThrottleCalls[1]['subject'] === hash('sha256', 'client-a')
        && preg_match('/^[0-9a-f]{64}$/D', $recentThrottleCalls[0]['subject']) === 1,
    'request throttling receives only SHA-256 identity and client subjects'
);

$service->requestRecovery('alice@example.test', 'client-a', $now + 11);
$secondDelivery = $delivery->deliveries[array_key_last($delivery->deliveries)];
$secondToken = $secondDelivery['token'];
$secondHash = hash('sha256', $secondToken);
$firstInvalidated = $database->prepare(
    'SELECT invalidated_at_utc FROM account_recovery_tokens WHERE token_hash_sha256 = :token_hash'
);
$firstInvalidated->execute(['token_hash' => $firstHash]);
$check(
    is_string($firstInvalidated->fetchColumn()),
    'activating a replacement token invalidates every prior outstanding token for that account'
);
$check(
    !$service->resetPassword($firstToken, 'Replacement passphrase 1!', 'Replacement passphrase 1!', 'client-a', $now + 12),
    'superseded recovery token cannot reset the account'
);
$consumeThrottleCalls = array_slice($throttle->calls, -2);
$check(
    $consumeThrottleCalls[0]['subject'] === $firstHash
        && $consumeThrottleCalls[1]['subject'] === hash('sha256', 'client-a'),
    'consume throttling receives only token and client SHA-256 digests'
);

$passwordRejected = false;
try {
    $service->resetPassword($secondToken, 'short', 'different', 'client-a', $now + 12);
} catch (RecoveryPasswordRejected $exception) {
    $passwordRejected = array_keys($exception->errors()) === ['password', 'password_confirmation'];
}
$secondUsed = $database->prepare(
    'SELECT used_at_utc FROM account_recovery_tokens WHERE token_hash_sha256 = :token_hash'
);
$secondUsed->execute(['token_hash' => $secondHash]);
$check($passwordRejected && $secondUsed->fetchColumn() === null, 'invalid replacement password cannot consume a valid token');
$check(
    !$service->resetPassword(
        $secondToken,
        'Replacement passphrase 2!',
        'Replacement passphrase 2!',
        'client-a',
        $now + 11 + 900
    ),
    'token is rejected at its exact short-expiry boundary'
);

$service->requestRecovery('alice@example.test', 'client-a', $now + 912);
$thirdDelivery = $delivery->deliveries[array_key_last($delivery->deliveries)];
$thirdToken = $thirdDelivery['token'];
$thirdHash = hash('sha256', $thirdToken);
$newPassword = 'Correct horse battery staple!';
$reset = $service->resetPassword($thirdToken, $newPassword, $newPassword, 'client-a', $now + 913);
$updatedAlice = $database->query(
    'SELECT password, reset_code, reset_expiry, auth_version FROM users WHERE id = 1'
)->fetch();
$thirdRecord = $database->prepare(
    'SELECT account_id, used_at_utc, invalidated_at_utc '
    . 'FROM account_recovery_tokens WHERE token_hash_sha256 = :token_hash'
);
$thirdRecord->execute(['token_hash' => $thirdHash]);
$thirdRow = $thirdRecord->fetch();
$check(
    $reset
        && is_array($updatedAlice)
        && password_verify($newPassword, (string) $updatedAlice['password'])
        && (int) $updatedAlice['auth_version'] === 8,
    'atomic consume replaces the bound credential and increments auth_version to invalidate sessions'
);
$check(
    is_array($thirdRow)
        && (int) $thirdRow['account_id'] === 1
        && is_string($thirdRow['used_at_utc'])
        && $thirdRow['invalidated_at_utc'] === null,
    'successful token is consumed once while retaining its exact account binding'
);
$check(
    $updatedAlice['reset_code'] === 'legacy-code-1'
        && $updatedAlice['reset_expiry'] === '2030-01-02'
        && $database->query('SELECT password FROM users WHERE id = 3')->fetchColumn() === 'legacy-password-3',
    'password recovery leaves legacy recovery fields and every unrelated account unchanged'
);
$check(
    !$service->resetPassword($thirdToken, $newPassword, $newPassword, 'client-a', $now + 914)
        && (int) $database->query('SELECT auth_version FROM users WHERE id = 1')->fetchColumn() === 8,
    'consumed token is one-time and cannot increment auth_version twice'
);

$previousEnvironment = getenv('PAGEFLOW_ENV');
putenv('PAGEFLOW_ENV=production');
$productionRefused = false;
try {
    $service->issueForDevelopment(3, $now + 1000);
} catch (RuntimeException $exception) {
    $productionRefused = str_contains($exception->getMessage(), 'outside development');
}
$check($productionRefused, 'raw-token development issuer refuses a production environment');

putenv('PAGEFLOW_ENV=development');
$developmentToken = $service->issueForDevelopment(3, $now + 1000);
$developmentHash = hash('sha256', $developmentToken->token());
$developmentRow = $database->prepare(
    'SELECT account_id, token_hash_sha256, activated_at_utc, used_at_utc '
    . 'FROM account_recovery_tokens WHERE token_hash_sha256 = :token_hash'
);
$developmentRow->execute(['token_hash' => $developmentHash]);
$developmentRecord = $developmentRow->fetch();
$check(
    preg_match('/^[A-Za-z0-9_-]{43}$/D', $developmentToken->token()) === 1
        && is_array($developmentRecord)
        && (int) $developmentRecord['account_id'] === 3
        && $developmentRecord['token_hash_sha256'] === $developmentHash
        && !in_array($developmentToken->token(), array_values($developmentRecord), true),
    'explicit development issuer reveals a new token once while SQLite retains only its digest'
);

$database->exec('UPDATE users SET auth_version = 2147483647 WHERE id = 3');
$atomicRollback = false;
try {
    $service->resetPassword(
        $developmentToken->token(),
        'Atomic rollback passphrase!',
        'Atomic rollback passphrase!',
        'client-a',
        $now + 1001
    );
} catch (Throwable) {
    $atomicRollback = true;
}
$developmentUsed = $database->prepare(
    'SELECT used_at_utc FROM account_recovery_tokens WHERE token_hash_sha256 = :token_hash'
);
$developmentUsed->execute(['token_hash' => $developmentHash]);
$check(
    $atomicRollback
        && $developmentUsed->fetchColumn() === null
        && (int) $database->query('SELECT auth_version FROM users WHERE id = 3')->fetchColumn() === 2147483647
        && $database->query('SELECT password FROM users WHERE id = 3')->fetchColumn() === 'legacy-password-3',
    'credential-update failure rolls back token consumption and every account mutation atomically'
);

$pruneNow = $now + 1100;
$legacyRecoveryBeforePrune = $database->query(
    'SELECT id, reset_code, reset_expiry FROM users ORDER BY id'
)->fetchAll();
$tokensBeforePrune = (int) $database->query(
    'SELECT COUNT(*) FROM account_recovery_tokens'
)->fetchColumn();
$expiredBeforePrune = $database->prepare(
    'SELECT COUNT(*) FROM account_recovery_tokens '
    . 'WHERE used_at_utc IS NULL AND expires_at_utc <= :now_utc'
);
$expiredBeforePrune->execute(['now_utc' => gmdate('Y-m-d\TH:i:s\Z', $pruneNow)]);
$expiredCountBeforePrune = (int) $expiredBeforePrune->fetchColumn();
$prunedConsumed = $service->pruneExpiredOrConsumedTokens($pruneNow, 1);
$consumedTokenRemaining = $database->prepare(
    'SELECT COUNT(*) FROM account_recovery_tokens WHERE token_hash_sha256 = :token_hash'
);
$consumedTokenRemaining->execute(['token_hash' => $thirdHash]);
$check(
    $prunedConsumed === 1
        && (int) $database->query('SELECT COUNT(*) FROM account_recovery_tokens')->fetchColumn()
            === $tokensBeforePrune - 1
        && (int) $consumedTokenRemaining->fetchColumn() === 0,
    'bounded prune prioritizes and deletes exactly one consumed token'
);
$developmentStillPresent = $database->prepare(
    'SELECT COUNT(*) FROM account_recovery_tokens '
    . 'WHERE token_hash_sha256 = :token_hash AND used_at_utc IS NULL '
    . 'AND expires_at_utc > :now_utc'
);
$developmentStillPresent->execute([
    'token_hash' => $developmentHash,
    'now_utc' => gmdate('Y-m-d\TH:i:s\Z', $pruneNow),
]);
$check(
    (int) $developmentStillPresent->fetchColumn() === 1,
    'pruning preserves an unconsumed, unexpired recovery token'
);
$prunedExpired = $service->pruneExpiredOrConsumedTokens($pruneNow, 2);
$expiredAfterPrune = $database->prepare(
    'SELECT COUNT(*) FROM account_recovery_tokens '
    . 'WHERE used_at_utc IS NULL AND expires_at_utc <= :now_utc'
);
$expiredAfterPrune->execute(['now_utc' => gmdate('Y-m-d\TH:i:s\Z', $pruneNow)]);
$check(
    $prunedExpired === 2
        && (int) $expiredAfterPrune->fetchColumn() === $expiredCountBeforePrune - 2
        && (int) $database->query('SELECT COUNT(*) FROM account_recovery_tokens')->fetchColumn()
            === $tokensBeforePrune - 3,
    'expired-token pruning obeys the requested batch bound exactly'
);
$check(
    $database->query('SELECT id, reset_code, reset_expiry FROM users ORDER BY id')->fetchAll()
        === $legacyRecoveryBeforePrune,
    'token pruning never changes legacy reset-code and reset-expiry values'
);
$invalidPruneBoundsRejected = 0;
foreach ([0, 1001] as $invalidMaximum) {
    try {
        $service->pruneExpiredOrConsumedTokens($pruneNow, $invalidMaximum);
    } catch (RuntimeException) {
        $invalidPruneBoundsRejected++;
    }
}
$check(
    $invalidPruneBoundsRejected === 2,
    'token pruning rejects zero and over-maximum batch sizes before SQLite mutation'
);

if ($previousEnvironment === false) {
    putenv('PAGEFLOW_ENV');
} else {
    putenv('PAGEFLOW_ENV=' . $previousEnvironment);
}

$check(
    $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'],
    'Phase 3B disposable database retains SQLite integrity'
);
$check(
    $database->query('PRAGMA foreign_key_check')->fetchAll() === [],
    'Phase 3B disposable database retains all foreign-key bindings'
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
echo 'Phase 3B recovery unit checks passed: ' . count($passes) . " assertions.\n";
