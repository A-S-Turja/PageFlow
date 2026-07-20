<?php

declare(strict_types=1);

use PageFlow\Http\SessionManager;
use PageFlow\Security\Auth;
use PageFlow\Support\Autoloader;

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

umask(0077);
$fixtureId = bin2hex(random_bytes(10));
$databasePath = sys_get_temp_dir() . '/pageflow-phase3a-auth-' . $fixtureId . '.sqlite';
$sessionPath = sys_get_temp_dir() . '/pageflow-phase3a-auth-sessions-' . $fixtureId;
if (file_exists($databasePath)
    || !mkdir($sessionPath, 0700)
    || !chmod($sessionPath, 0700)
) {
    throw new RuntimeException('Unable to create isolated Phase 3A Auth fixtures.');
}
register_shutdown_function(static function () use ($databasePath, $sessionPath): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (is_dir($sessionPath) && !is_link($sessionPath)) {
        $entries = scandir($sessionPath);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $path = $sessionPath . DIRECTORY_SEPARATOR . $entry;
                    if (is_file($path) && !is_link($path)) {
                        unlink($path);
                    }
                }
            }
        }
        rmdir($sessionPath);
    }
    foreach ([$databasePath, $databasePath . '-journal', $databasePath . '-wal', $databasePath . '-shm'] as $path) {
        if (is_file($path) && !is_link($path)) {
            unlink($path);
        }
    }
});

putenv('PAGEFLOW_SESSION_PATH=' . $sessionPath);
putenv('PAGEFLOW_ENV=production');
putenv('PAGEFLOW_DEBUG=0');
$_SERVER['HTTPS'] = 'off';
$_SERVER['SERVER_PORT'] = '80';

require_once $root . '/app/config.php';
require_once $root . '/app/Support/Autoloader.php';
Autoloader::register();

final class Phase3aAuthRacePdo extends PDO
{
    /** @var list<string> */
    public array $preparedQueries = [];
    public bool $raceTriggered = false;

    /** @var array{id: int, replacement: string}|null */
    private ?array $scheduledRace = null;

    public function schedulePasswordRace(int $userId, string $replacementHash): void
    {
        $this->scheduledRace = ['id' => $userId, 'replacement' => $replacementHash];
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->preparedQueries[] = $query;
        if ($this->scheduledRace !== null
            && preg_match('/^\s*UPDATE\s+users\s+SET\s+password\s*=\s*:replacement\b/i', $query) === 1
        ) {
            $race = $this->scheduledRace;
            $this->scheduledRace = null;
            $concurrentUpdate = parent::prepare(
                'UPDATE users SET password = :replacement WHERE id = :id'
            );
            if (!$concurrentUpdate instanceof PDOStatement
                || !$concurrentUpdate->execute([
                    'replacement' => $race['replacement'],
                    'id' => $race['id'],
                ])
                || $concurrentUpdate->rowCount() !== 1
            ) {
                throw new RuntimeException('Unable to simulate the credential rehash race.');
            }
            $this->raceTriggered = true;
        }

        return parent::prepare($query, $options);
    }
}

$database = new Phase3aAuthRacePdo('sqlite:' . $databasePath, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
if (!chmod($databasePath, 0600)) {
    throw new RuntimeException('Unable to make the disposable Auth database private.');
}
$database->exec('PRAGMA foreign_keys = ON');
$database->exec(
    <<<'SQL'
CREATE TABLE users (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL,
    username TEXT NOT NULL,
    email TEXT NOT NULL,
    phone TEXT,
    address TEXT,
    photo TEXT,
    password TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('user', 'admin')),
    unique_id TEXT NOT NULL,
    account_status TEXT NOT NULL CHECK (account_status IN ('active', 'disabled', 'locked')),
    auth_version INTEGER NOT NULL CHECK (auth_version BETWEEN 1 AND 2147483647)
);
SQL
);

$legacyPassword = 'Legacy rehash passphrase!';
$racePassword = 'Race rehash passphrase!';
$currentPassword = 'Current account passphrase!';
$ambiguousHash = password_hash('Ambiguous passphrase!', PASSWORD_BCRYPT, ['cost' => 4]);
$legacyHash = password_hash($legacyPassword, PASSWORD_BCRYPT, ['cost' => 4]);
$raceHash = password_hash($racePassword, PASSWORD_BCRYPT, ['cost' => 4]);
$currentHash = password_hash($currentPassword, PASSWORD_DEFAULT);
$concurrentHash = password_hash('Concurrent replacement passphrase!', PASSWORD_BCRYPT, ['cost' => 4]);
if (!is_string($ambiguousHash)
    || !is_string($legacyHash)
    || !is_string($raceHash)
    || !is_string($currentHash)
    || !is_string($concurrentHash)
) {
    throw new RuntimeException('Unable to create disposable credential fixtures.');
}

$insert = $database->prepare(
    'INSERT INTO users '
    . '(id, name, username, email, phone, address, photo, password, role, unique_id, '
    . 'account_status, auth_version) VALUES '
    . '(:id, :name, :username, :email, NULL, NULL, NULL, :password, :role, :unique_id, '
    . ':account_status, :auth_version)'
);
$fixtures = [
    [1, 'Ambiguous One', 'ambiguous-one', 'Ambiguous@Example.test', $ambiguousHash, 'user', 'AUTH-1', 'active', 1],
    [2, 'Ambiguous Two', 'ambiguous-two', ' ambiguous@example.TEST ', $ambiguousHash, 'user', 'AUTH-2', 'active', 1],
    [3, 'Legacy Rehash', 'legacy-rehash', 'legacy@example.test', $legacyHash, 'user', 'AUTH-3', 'active', 7],
    [4, 'Race Rehash', 'race-rehash', 'race@example.test', $raceHash, 'user', 'AUTH-4', 'active', 8],
    [5, 'Version Check', 'version-check', 'version@example.test', $currentHash, 'user', 'AUTH-5', 'active', 11],
    [6, 'Exact Increment', 'exact-increment', 'increment@example.test', $currentHash, 'user', 'AUTH-6', 'active', 20],
    [7, 'Skipped Increment', 'skipped-increment', 'skipped@example.test', $currentHash, 'user', 'AUTH-7', 'active', 30],
];
foreach ($fixtures as $fixture) {
    $insert->execute([
        'id' => $fixture[0],
        'name' => $fixture[1],
        'username' => $fixture[2],
        'email' => $fixture[3],
        'password' => $fixture[4],
        'role' => $fixture[5],
        'unique_id' => $fixture[6],
        'account_status' => $fixture[7],
        'auth_version' => $fixture[8],
    ]);
}

$freshSession = static function (): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        SessionManager::destroy();
    }
    SessionManager::start();
    $_SESSION = [];
    SessionManager::start();
};
$seedAuthenticatedSession = static function (int $userId, int $authVersion): void {
    $_SESSION['_pageflow_authenticated_user'] = [
        'id' => $userId,
        'role' => 'user',
        'account_status' => 'active',
        'auth_version' => $authVersion,
    ];
    $_SESSION['user_id'] = $userId;
    $_SESSION['role'] = 'user';
    $_SESSION['name'] = 'Fixture User';
    $_SESSION['unique_id'] = 'AUTH-' . $userId;
    $_SESSION['account_status'] = 'active';
};
$hasAuthentication = static function (): bool {
    return isset($_SESSION['_pageflow_authenticated_user'])
        || isset($_SESSION['user_id'])
        || isset($_SESSION['role'])
        || isset($_SESSION['account_status']);
};

$auth = new Auth($database);

$freshSession();
$ambiguousAttempt = $auth->attempt('  AMBIGUOUS@example.test  ', 'Ambiguous passphrase!');
$check(!$ambiguousAttempt, 'normalized identity matching more than one legacy row fails closed');
$ambiguousMatches = $database->prepare(
    'SELECT COUNT(*) FROM users WHERE LOWER(TRIM(username)) = :identity '
    . 'OR LOWER(TRIM(email)) = :identity'
);
$ambiguousMatches->execute(['identity' => 'ambiguous@example.test']);
$check(
    (int) $ambiguousMatches->fetchColumn() === 2,
    'ambiguity fixture proves case-and-whitespace normalization resolves two accounts'
);
$check(!$hasAuthentication(), 'ambiguous normalized identity establishes no session identity');

$freshSession();
$legacyAttempt = $auth->attempt('  LEGACY@EXAMPLE.TEST ', $legacyPassword);
$storedLegacyReplacement = $database->query(
    'SELECT password FROM users WHERE id = 3'
)->fetchColumn();
$check($legacyAttempt, 'valid legacy-hash account authenticates through normalized identity lookup');
$check(
    is_string($storedLegacyReplacement)
        && !hash_equals($legacyHash, $storedLegacyReplacement)
        && password_verify($legacyPassword, $storedLegacyReplacement)
        && !password_needs_rehash($storedLegacyReplacement, PASSWORD_DEFAULT),
    'successful authentication upgrades the legacy hash to the current password policy'
);
$rehashUsesCompareAndSwap = false;
foreach ($database->preparedQueries as $preparedQuery) {
    if (preg_match(
        '/UPDATE\s+users\s+SET\s+password\s*=\s*:replacement\s+'
        . 'WHERE\s+id\s*=\s*:id\s+AND\s+password\s*=\s*:observed/i',
        $preparedQuery
    ) === 1) {
        $rehashUsesCompareAndSwap = true;
        break;
    }
}
$check($rehashUsesCompareAndSwap, 'successful legacy rehash uses the observed hash as a compare-and-swap guard');
$check(
    ($_SESSION['_pageflow_authenticated_user']['id'] ?? null) === 3
        && ($_SESSION['_pageflow_authenticated_user']['auth_version'] ?? null) === 7,
    'successful legacy rehash establishes the unchanged account auth_version'
);

$freshSession();
$database->schedulePasswordRace(4, $concurrentHash);
$raceAttempt = $auth->attempt('race-rehash', $racePassword);
$raceStoredHash = $database->query('SELECT password FROM users WHERE id = 4')->fetchColumn();
$check($database->raceTriggered, 'rehash race fixture changes the credential after verification and before CAS');
$check(!$raceAttempt, 'failed rehash compare-and-swap fails the login attempt');
$check(
    is_string($raceStoredHash) && hash_equals($concurrentHash, $raceStoredHash),
    'failed rehash CAS never overwrites the concurrently changed credential'
);
$check(!$hasAuthentication(), 'rehash CAS failure establishes no authenticated session');

$freshSession();
$versionAttempt = $auth->attempt('VERSION@EXAMPLE.TEST', $currentPassword);
$versionSessionId = session_id();
$database->exec('UPDATE users SET auth_version = 12 WHERE id = 5');
$reloadedAfterVersionChange = $auth->reloadCurrentUser();
$check($versionAttempt, 'auth-version fixture begins with a valid authenticated session');
$check($reloadedAfterVersionChange === null, 'auth_version mismatch invalidates the existing session');
$check(
    !$hasAuthentication() && session_id() !== $versionSessionId,
    'auth_version mismatch clears compatibility identity and rotates the session ID'
);

$freshSession();
$seedAuthenticatedSession(6, 20);
$incrementSessionId = session_id();
$database->exec('UPDATE users SET auth_version = 21 WHERE id = 6');
$exactIncrementAccepted = $auth->refreshAfterCredentialChange(6);
$check($exactIncrementAccepted, 'credential-change refresh accepts exactly auth_version N+1');
$check(
    ($_SESSION['_pageflow_authenticated_user']['id'] ?? null) === 6
        && ($_SESSION['_pageflow_authenticated_user']['auth_version'] ?? null) === 21
        && ($_SESSION['user_id'] ?? null) === 6,
    'accepted N+1 refresh writes the new version into private and compatibility identity'
);
$check(
    session_id() !== $incrementSessionId,
    'accepted N+1 refresh rotates the initiating browser session'
);

$freshSession();
$seedAuthenticatedSession(7, 30);
$skippedSessionId = session_id();
$database->exec('UPDATE users SET auth_version = 32 WHERE id = 7');
$skippedIncrementAccepted = $auth->refreshAfterCredentialChange(7);
$check(!$skippedIncrementAccepted, 'credential-change refresh rejects auth_version N+2');
$check(
    !$hasAuthentication() && session_id() !== $skippedSessionId,
    'rejected N+2 refresh clears authentication and rotates the session ID'
);

$check(
    $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'],
    'disposable Auth database retains SQLite integrity'
);
$check(
    $database->query('PRAGMA foreign_key_check')->fetchAll() === [],
    'disposable Auth database retains foreign-key integrity'
);
$check(
    (fileperms($databasePath) & 0777) === 0600
        && (fileperms($sessionPath) & 0777) === 0700,
    'disposable database and session fixtures remain private'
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
echo 'Phase 3A Auth unit checks passed: ' . count($passes) . " assertions.\n";
