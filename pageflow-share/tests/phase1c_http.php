<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$baseUrl = rtrim((string) getenv('PAGEFLOW_BASE_URL'), '/');
$testDatabase = (string) getenv('PAGEFLOW_TEST_DB');
$testLog = (string) getenv('PAGEFLOW_TEST_LOG');
$testSessionPath = (string) getenv('PAGEFLOW_TEST_SESSION_PATH');
$userSessionId = (string) getenv('PAGEFLOW_USER_SESSION_ID');
$adminSessionId = (string) getenv('PAGEFLOW_ADMIN_SESSION_ID');

if ($baseUrl === ''
    || $testDatabase === ''
    || $testLog === ''
    || $testSessionPath === ''
    || !preg_match('/^[A-Za-z0-9,-]+$/', $userSessionId)
    || !preg_match('/^[A-Za-z0-9,-]+$/', $adminSessionId)
    || $userSessionId === $adminSessionId
) {
    fwrite(
        STDERR,
        "Set PAGEFLOW_BASE_URL, PAGEFLOW_TEST_DB, PAGEFLOW_TEST_LOG, "
        . "PAGEFLOW_TEST_SESSION_PATH, PAGEFLOW_USER_SESSION_ID, and PAGEFLOW_ADMIN_SESSION_ID.\n"
    );
    exit(2);
}

$activeDatabase = realpath($root . '/db/nn_library.sqlite');
$canonicalTestDatabase = realpath($testDatabase);
$canonicalSessionPath = realpath($testSessionPath);
$localConfiguration = require $root . '/config/pageflow.local.php';
$activePrivateDatabase = realpath((string) ($localConfiguration['database_path'] ?? ''));
$activePrivateSessionPath = realpath((string) ($localConfiguration['session_path'] ?? ''));
$activePrivateLog = realpath((string) ($localConfiguration['error_log_path'] ?? ''));
$canonicalTestLog = is_file($testLog) ? realpath($testLog) : false;
$verifiedRecoveryDatabase = realpath('/home/shezad/PageFlow-backups/nn_library-20260717T061303Z.sqlite');
if ($activeDatabase === false
    || $canonicalTestDatabase === false
    || $canonicalTestDatabase === $activeDatabase
    || !is_file($canonicalTestDatabase)
    || is_link($testDatabase)
    || str_starts_with($canonicalTestDatabase, $root . '/')
    || ($activePrivateDatabase !== false && $canonicalTestDatabase === $activePrivateDatabase)
    || ($verifiedRecoveryDatabase !== false && $canonicalTestDatabase === $verifiedRecoveryDatabase)
    || $canonicalSessionPath === false
    || !is_dir($canonicalSessionPath)
    || is_link($testSessionPath)
    || str_starts_with($canonicalSessionPath, $root . '/')
    || ($activePrivateSessionPath !== false && $canonicalSessionPath === $activePrivateSessionPath)
    || ((fileperms($canonicalSessionPath) ?: 0) & 0777) !== 0700
    || ($activePrivateLog !== false && $canonicalTestLog === $activePrivateLog)
) {
    fwrite(STDERR, "Refusing a missing, linked, repository, observation, or non-private test fixture.\n");
    exit(2);
}

$database = new PDO('sqlite:' . $canonicalTestDatabase);
$database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$accountStatusColumn = (int) $database->query(
    "SELECT COUNT(*) FROM pragma_table_info('users') WHERE name = 'account_status'"
)->fetchColumn() === 1;
if (!$accountStatusColumn) {
    fwrite(STDERR, "The compatibility database must have the Phase 2A account-status migration.\n");
    exit(2);
}

$user = $database->query(
    "SELECT id, name, role, unique_id, account_status FROM users AS u "
    . "WHERE role = 'user' AND account_status = 'active' "
    . "AND COALESCE(rating, 800) = 800 "
    . "AND NOT EXISTS (SELECT 1 FROM buy WHERE buy.user_id = u.id) "
    . "AND NOT EXISTS (SELECT 1 FROM lend WHERE lend.user_id = u.id) "
    . "AND NOT EXISTS (SELECT 1 FROM news WHERE news.admin_id = u.id) "
    . "ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$admin = $database->query(
    "SELECT id, name, role, unique_id, account_status FROM users "
    . "WHERE role = 'admin' AND account_status = 'active' ORDER BY id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if (!is_array($user) || !is_array($admin)) {
    fwrite(STDERR, "The compatibility database needs one active user and administrator.\n");
    exit(2);
}

$forgeSession = static function (string $sessionId, array $account) use ($canonicalSessionPath): void {
    ini_set('session.use_strict_mode', '0');
    ini_set('session.use_cookies', '0');
    session_save_path($canonicalSessionPath);
    session_name('PAGEFLOWSESSID');
    session_id($sessionId);
    if (!session_start()) {
        throw new RuntimeException('Could not create the compatibility test session.');
    }
    $_SESSION = [
        '_pageflow_authenticated_user' => [
            'id' => (int) $account['id'],
            'role' => (string) $account['role'],
            'account_status' => (string) $account['account_status'],
        ],
        'user_id' => (int) $account['id'],
        'role' => (string) $account['role'],
        'name' => (string) $account['name'],
        'unique_id' => (string) $account['unique_id'],
        'account_status' => (string) $account['account_status'],
    ];
    session_write_close();
    session_id('');

    $sessionFile = $canonicalSessionPath . '/sess_' . $sessionId;
    if (!is_file($sessionFile) || is_link($sessionFile)) {
        throw new RuntimeException('Compatibility session file was not created safely.');
    }
    chmod($sessionFile, 0600);
};
$forgeSession($userSessionId, $user);
$forgeSession($adminSessionId, $admin);

$failures = [];
$passes = [];
$check = static function (bool $condition, string $description) use (&$failures, &$passes): void {
    if ($condition) {
        $passes[] = $description;
        return;
    }

    $failures[] = $description;
};

$request = static function (string $url, ?string $sessionId = null): array {
    $headers = ['Connection: close'];
    if ($sessionId !== null) {
        $headers[] = 'Cookie: PAGEFLOWSESSID=' . $sessionId;
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'timeout' => 30,
            'header' => implode("\r\n", $headers),
        ],
    ]);
    $content = file_get_contents($url, false, $context);
    $responseHeaders = isset($http_response_header) && is_array($http_response_header)
        ? $http_response_header
        : [];
    $status = 0;
    $location = null;
    $contentType = null;
    foreach ($responseHeaders as $header) {
        if ($status === 0 && preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $header, $matches)) {
            $status = (int) $matches[1];
        } elseif (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, strlen('Location:')));
        } elseif (stripos($header, 'Content-Type:') === 0) {
            $contentType = trim(substr($header, strlen('Content-Type:')));
        }
    }

    return [
        'status' => $status,
        'body' => $content === false ? '' : $content,
        'headers' => $responseHeaders,
        'location' => $location,
        'content_type' => $contentType,
    ];
};

$manifest = static function (string $databasePath) use ($root): array {
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, $root . '/tests/db_logical_manifest.php', $databasePath],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start database manifest process.');
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        throw new RuntimeException('Database manifest failed: ' . trim($stderr));
    }

    return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
};

$databaseBefore = $manifest($canonicalTestDatabase);
$fileHashBefore = hash_file('sha256', $canonicalTestDatabase);
$logSizeBefore = is_file($testLog) ? filesize($testLog) : 0;

$rootResponse = $request($baseUrl . '/');
$check($rootResponse['status'] === 200, 'GET / is served by public/index.php');
$check(str_contains($rootResponse['body'], 'PageFlow'), 'GET / renders the application');

$assetResponse = $request($baseUrl . '/assets/about/ariful.jpg');
$check($assetResponse['status'] === 200, 'existing static image is served from public/assets');
$check(
    is_string($assetResponse['content_type'])
        && str_starts_with(strtolower($assetResponse['content_type']), 'image/jpeg'),
    'existing static image has an image content type'
);
$check(strlen($assetResponse['body']) > 100, 'existing static image streams non-empty bytes');

$sensitivePaths = [
    '/db/nn_library.sqlite',
    '/private-probe.sqlite3',
    '/db.sqlite',
    '/db/schema.sql',
    '/.env',
    '/.git/config',
    '/backups/nn_library.backup',
    '/logs/pageflow-error.log',
    '/config/pageflow.local.php',
    '/config/pageflow.example.php',
    '/uploads/private-original.jpg',
    '/storage/logs/pageflow-error.log',
    '/.DS_Store',
    '/assets/.DS_Store',
    '/app/public_entry.php',
    '/includes/db_connect.php',
    '/tests/phase1c_http.php',
    '/docs/pageflow-phase-1c-storage-boundary.md',
];
$privateByteMarkers = [
    'SQLite format 3',
    '<?php',
    'CREATE TABLE',
    "'database_path'",
    'PAGEFLOW_REQUEST_ID',
    $root,
    $canonicalTestDatabase,
];
foreach ($sensitivePaths as $path) {
    $response = $request($baseUrl . $path);
    $check(
        in_array($response['status'], [403, 404], true),
        "direct private-file request {$path} returns 403 or 404"
    );
    $leakedMarker = null;
    foreach ($privateByteMarkers as $marker) {
        if ($marker !== '' && str_contains($response['body'], $marker)) {
            $leakedMarker = $marker;
            break;
        }
    }
    $check($leakedMarker === null, "direct private-file request {$path} streams no private bytes");
}

$routes = [
    ['anonymous', 'about.php', null, 200, 'served', null],
    ['anonymous', 'admin_password.php', null, 410, 'intentionally quarantined', null],
    ['anonymous', 'authors.php', null, 200, 'served', null],
    ['anonymous', 'book.php', null, 302, 'redirected', 'books.php'],
    ['anonymous', 'books.php', null, 200, 'served', null],
    ['anonymous', 'contact.php', null, 200, 'served', null],
    ['admin', 'delete_news.php', $adminSessionId, 200, 'served legacy placeholder', null],
    ['anonymous', 'forgot_password.php', null, 503, 'temporarily unavailable', null],
    ['anonymous', 'index.php', null, 200, 'served', null],
    ['anonymous', 'languages.php', null, 200, 'served legacy placeholder', null],
    ['anonymous', 'login.php', null, 200, 'served', null],
    ['anonymous', 'news.php', null, 200, 'served', null],
    ['user', 'receipt.php', $userSessionId, 404, 'owner-scoped missing receipt', null],
    ['anonymous', 'register.php', null, 200, 'served', null],
    ['user', 'profile.php', $userSessionId, 200, 'served', null],
    ['user', 'profile_update.php', $userSessionId, 200, 'served', null],
    ['user', 'statement.php', $userSessionId, 200, 'served', null],
    ['user', 'update_profile.php', $userSessionId, 302, 'redirected compatibility route', 'profile_update.php'],
    ['admin', 'admin.php', $adminSessionId, 200, 'served', null],
    ['admin', 'admin_attendence.php', $adminSessionId, 200, 'served legacy route', null],
    ['admin', 'admin_authors.php', $adminSessionId, 200, 'served', null],
    ['admin', 'admin_books.php', $adminSessionId, 200, 'served', null],
    ['admin', 'admin_branches.php', $adminSessionId, 200, 'served', null],
    ['admin', 'admin_list.php', $adminSessionId, 200, 'served', null],
    ['admin', 'admin_messages.php', $adminSessionId, 200, 'served', null],
    ['admin', 'admin_news.php', $adminSessionId, 200, 'served', null],
    ['admin', 'admin_news_edit.php', $adminSessionId, 200, 'served validation response', null],
    ['admin', 'delete_user.php', $adminSessionId, 302, 'redirected', 'users.php?msg=invalid'],
    ['admin', 'edit_author.php', $adminSessionId, 200, 'served validation response', null],
    ['admin', 'lend.php', $adminSessionId, 200, 'served', null],
    ['admin', 'sales.php', $adminSessionId, 200, 'served', null],
    ['admin', 'update_user.php', $adminSessionId, 200, 'served validation response', null],
    ['admin', 'users.php', $adminSessionId, 200, 'served', null],
    ['user', 'logout.php', $userSessionId, 405, 'POST-only', null],
];

$testedRoutes = [];
foreach ($routes as [$context, $route, $sessionId, $expectedStatus, $classification, $location]) {
    $testedRoutes[] = $route;
    $response = $request($baseUrl . '/' . $route, $sessionId);
    $check(
        $response['status'] === $expectedStatus,
        "{$context} GET {$route} returns {$expectedStatus} ({$classification})"
    );
    if ($location !== null) {
        $check(
            $response['location'] === $location,
            "{$context} GET {$route} preserves redirect target {$location}"
        );
    }
    $check(
        preg_match('/Warning|Fatal error|Stack trace|Uncaught\s+/i', $response['body']) !== 1,
        "{$context} GET {$route} exposes no warning, fatal, or stack output"
    );
    $check(
        !str_contains($response['body'], $root)
            && !str_contains($response['body'], $canonicalTestDatabase),
        "{$context} GET {$route} exposes no private filesystem path"
    );
    printf(
        "ROUTE: context=%s path=%s status=%d classification=%s%s\n",
        $context,
        $route,
        $response['status'],
        $classification,
        $response['location'] === null ? '' : ' location=' . $response['location']
    );
}

sort($testedRoutes);
$expectedRoutes = array_map('basename', glob($root . '/*.php') ?: []);
sort($expectedRoutes);
$check($testedRoutes === $expectedRoutes, 'route matrix covers every compatibility PHP route exactly once');

$databaseAfter = $manifest($canonicalTestDatabase);
$logicalKeys = [
    'user_version',
    'integrity_check',
    'foreign_key_check',
    'schema',
    'tables',
    'aggregate_logical_manifest_sha256',
];
foreach ($logicalKeys as $key) {
    $check($databaseAfter[$key] === $databaseBefore[$key], "GET matrix preserves test database {$key}");
}

$fileHashAfter = hash_file('sha256', $canonicalTestDatabase);
printf("TEST_DB_FILE_SHA256_BEFORE=%s\n", $fileHashBefore);
printf("TEST_DB_FILE_SHA256_AFTER=%s\n", $fileHashAfter);
printf(
    "TEST_DB_LOGICAL_SHA256=%s\n",
    $databaseAfter['aggregate_logical_manifest_sha256']
);

clearstatcache(true, $testLog);
$logSizeAfter = is_file($testLog) ? filesize($testLog) : 0;
$check($logSizeAfter === $logSizeBefore, 'HTTP compatibility sweep adds no private warning/error log entry');

foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}

if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}

echo 'Phase 1C HTTP checks passed: ' . count($passes) . " assertions.\n";
