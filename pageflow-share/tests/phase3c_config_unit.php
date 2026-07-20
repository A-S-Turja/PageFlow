<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/config.php';
require_once $root . '/app/Security/RateLimiter.php';
require_once $root . '/app/Security/RateLimiterFactory.php';
require_once $root . '/app/Http/ClientIdentity.php';

use PageFlow\Http\ClientIdentity;
use PageFlow\Security\RateLimiter;
use PageFlow\Security\RateLimiterFactory;

$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
    } else {
        $failures[] = $description;
    }
};

$fixtureRoot = sys_get_temp_dir() . '/pageflow-phase3c-config-' . bin2hex(random_bytes(10));
if (!mkdir($fixtureRoot, 0700) || !chmod($fixtureRoot, 0700)) {
    throw new RuntimeException('Could not create the private Phase 3C configuration fixture.');
}
$cleanup = static function (string $directory) use (&$cleanup): void {
    if (!is_dir($directory) || is_link($directory)) {
        if (is_link($directory)) {
            unlink($directory);
        }
        return;
    }
    $entries = scandir($directory);
    if (!is_array($entries)) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $directory . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            $cleanup($path);
        } elseif (is_file($path) || is_link($path)) {
            unlink($path);
        }
    }
    rmdir($directory);
};
register_shutdown_function($cleanup, $fixtureRoot);

$writeSecret = static function (
    string $path,
    string $contents,
    int $permissions = 0600
): string {
    if (file_put_contents($path, $contents) !== strlen($contents)
        || !chmod($path, $permissions)
    ) {
        throw new RuntimeException('Could not prepare a Phase 3C secret fixture.');
    }
    return $path;
};

$binarySecret = '';
$overrideSecret = '';
foreach (range(0, 63) as $byte) {
    $binarySecret .= chr($byte);
    $overrideSecret .= chr($byte + 64);
}
$binaryPath = $writeSecret($fixtureRoot . '/binary.key', $binarySecret);
$overridePath = $writeSecret($fixtureRoot . '/override.key', $overrideSecret);
$shortPath = $writeSecret($fixtureRoot . '/short.key', substr($binarySecret, 0, 31));
$weakPath = $writeSecret($fixtureRoot . '/weak.key', str_repeat('a', 64));
$oversizePath = $writeSecret(
    $fixtureRoot . '/oversize.key',
    str_repeat($binarySecret, 65)
);
$newlinePath = $writeSecret(
    $fixtureRoot . '/newline.key',
    'PageFlow-rate-limit-secret-material-with-diversity' . "\n"
);
$permissivePath = $writeSecret($fixtureRoot . '/permissive.key', $binarySecret, 0644);

$insecureParent = $fixtureRoot . '/insecure-parent';
if (!mkdir($insecureParent, 0755) || !chmod($insecureParent, 0755)) {
    throw new RuntimeException('Could not create the non-private parent fixture.');
}
$insecureParentPath = $writeSecret($insecureParent . '/secret.key', $binarySecret);
$linkedPath = $fixtureRoot . '/linked.key';
if (!symlink($binaryPath, $linkedPath)) {
    throw new RuntimeException('Could not create the linked secret fixture.');
}

$migration = file_get_contents($root . '/database/migrations/20260717122000_abuse_media.sql');
if (!is_string($migration)) {
    throw new RuntimeException('The Phase 3C migration is unavailable.');
}
$newDatabase = static function () use ($migration): PDO {
    $database = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $database->exec('PRAGMA foreign_keys = ON');
    $database->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
    $database->exec($migration);
    return $database;
};

$binaryDatabase = $newDatabase();
$binaryLimiter = RateLimiterFactory::fromSecretFile($binaryDatabase, $binaryPath);
$binaryDecision = $binaryLimiter->consume('login', 'Client-Subject', 100);
$storedBinaryKey = $binaryDatabase->query(
    "SELECT bucket_key_sha256 FROM rate_limit_buckets WHERE scope = 'login' LIMIT 1"
)->fetchColumn();
$check(
    $binaryLimiter instanceof RateLimiter
        && $binaryDecision['allowed']
        && $storedBinaryKey === hash_hmac('sha256', "login\0client-subject", $binarySecret),
    'factory reads exact 32+ byte binary key material without trimming internal control bytes'
);
$check(
    is_string($storedBinaryKey)
        && !str_contains($storedBinaryKey, $binarySecret)
        && preg_match('/^[0-9a-f]{64}$/D', $storedBinaryKey) === 1,
    'factory passes the secret only into opaque HMAC bucket derivation'
);

$rejected = static function (string $path) use ($newDatabase): bool {
    try {
        RateLimiterFactory::fromSecretFile($newDatabase(), $path);
    } catch (RuntimeException) {
        return true;
    }
    return false;
};
foreach ([
    [$shortPath, 'shorter than 32 bytes'],
    [$weakPath, 'low-diversity'],
    [$oversizePath, 'oversized'],
    [$newlinePath, 'trailing-newline ambiguous'],
    [$permissivePath, 'not mode 0600'],
    [$insecureParentPath, 'without an immediate mode-0700 parent'],
    [$linkedPath, 'a symbolic link'],
    ['relative-secret.key', 'a relative path'],
    [$fixtureRoot . '/./binary.key', 'a non-canonical path'],
    [$fixtureRoot . '/missing.key', 'a missing file'],
] as [$path, $description]) {
    $check($rejected($path), 'factory rejects ' . $description . ' secret file');
}

$runtimeConfiguration = $fixtureRoot . '/pageflow-test-config.php';
$configurationContents = "<?php\nreturn " . var_export([
    'rate_limit_secret_path' => $binaryPath,
], true) . ";\n";
if (file_put_contents($runtimeConfiguration, $configurationContents) !== strlen($configurationContents)
    || !chmod($runtimeConfiguration, 0600)
) {
    throw new RuntimeException('Could not prepare the runtime configuration fixture.');
}
putenv('PAGEFLOW_CONFIG_PATH=' . $runtimeConfiguration);
putenv('PAGEFLOW_RATE_LIMIT_SECRET_PATH');

$configuredDatabase = $newDatabase();
$configuredLimiter = RateLimiterFactory::fromRuntime($configuredDatabase);
$configuredLimiter->consume('recovery', 'same-client', 200);
$configuredKey = $configuredDatabase->query(
    "SELECT bucket_key_sha256 FROM rate_limit_buckets WHERE scope = 'recovery' LIMIT 1"
)->fetchColumn();
$check(
    $configuredKey === hash_hmac('sha256', "recovery\0same-client", $binarySecret),
    'runtime factory resolves the machine-local configuration secret path'
);

putenv('PAGEFLOW_RATE_LIMIT_SECRET_PATH=' . $overridePath);
$overrideDatabase = $newDatabase();
$overrideLimiter = RateLimiterFactory::fromRuntime($overrideDatabase);
$overrideLimiter->consume('recovery', 'same-client', 200);
$overrideKey = $overrideDatabase->query(
    "SELECT bucket_key_sha256 FROM rate_limit_buckets WHERE scope = 'recovery' LIMIT 1"
)->fetchColumn();
$check(
    $overrideKey === hash_hmac('sha256', "recovery\0same-client", $overrideSecret)
        && $overrideKey !== $configuredKey,
    'PAGEFLOW_RATE_LIMIT_SECRET_PATH takes precedence over the configured path'
);

putenv('PAGEFLOW_RATE_LIMIT_SECRET_PATH=relative-secret.key');
$invalidOverrideRejected = false;
try {
    RateLimiterFactory::fromRuntime($newDatabase());
} catch (RuntimeException) {
    $invalidOverrideRejected = true;
}
$check(
    $invalidOverrideRejected,
    'an invalid environment override fails closed instead of falling back to configuration'
);
putenv('PAGEFLOW_RATE_LIMIT_SECRET_PATH');
putenv('PAGEFLOW_CONFIG_PATH');

$check(
    ClientIdentity::fromServer(['REMOTE_ADDR' => '203.0.113.7'])
        === 'remote-ipv4:203.0.113.7',
    'client identity accepts and namespaces a validated IPv4 server peer'
);
$check(
    ClientIdentity::fromServer(['REMOTE_ADDR' => '2001:0DB8:0:0:0:0:0:1'])
        === 'remote-ipv6:2001:db8::1',
    'client identity canonicalizes and namespaces a validated IPv6 server peer'
);
$plainIdentity = ClientIdentity::fromServer(['REMOTE_ADDR' => '198.51.100.22']);
$forwardedIdentity = ClientIdentity::fromServer([
    'REMOTE_ADDR' => '198.51.100.22',
    'HTTP_FORWARDED' => 'for=203.0.113.200',
    'HTTP_X_FORWARDED_FOR' => '203.0.113.201',
    'HTTP_CF_CONNECTING_IP' => '203.0.113.202',
]);
$check(
    $forwardedIdentity === $plainIdentity,
    'client identity ignores all forwarded and vendor client-address headers'
);

foreach ([
    [['HTTP_X_FORWARDED_FOR' => '203.0.113.9'], 'a forwarded-only address'],
    [['REMOTE_ADDR' => '203.0.113.7, 198.51.100.2'], 'a comma-separated address chain'],
    [['REMOTE_ADDR' => '203.0.113.7:443'], 'an address with a port'],
    [['REMOTE_ADDR' => ' 203.0.113.7'], 'an address with surrounding whitespace'],
    [['REMOTE_ADDR' => "203.0.113.7\0ignored"], 'an address containing a null byte'],
] as [$invalidServer, $description]) {
    $identityRejected = false;
    try {
        ClientIdentity::fromServer($invalidServer);
    } catch (RuntimeException) {
        $identityRejected = true;
    }
    $check($identityRejected, 'client identity rejects ' . $description);
}

$bootstrap = file_get_contents($root . '/app/bootstrap.php');
$example = file_get_contents($root . '/config/pageflow.example.php');
$check(
    is_string($bootstrap)
        && str_contains($bootstrap, 'function pageflow_rate_limiter()')
        && substr_count($bootstrap, 'RateLimiterFactory::fromRuntime(pageflow_database())') === 1,
    'bootstrap exposes one lazy central rate-limiter accessor'
);
$check(
    is_string($example)
        && str_contains($example, "'rate_limit_secret_path'")
        && !str_contains($example, "'rate_limit_secret' =>"),
    'example configuration names only a private key file and embeds no key material'
);

$check(
    $binaryDatabase->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok']
        && $configuredDatabase->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok']
        && $overrideDatabase->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'],
    'configuration unit fixtures retain SQLite integrity'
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
echo 'Phase 3C configuration checks passed: ' . count($passes) . " assertions.\n";
