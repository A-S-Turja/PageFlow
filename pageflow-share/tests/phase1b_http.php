<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$testDatabase = getenv('PAGEFLOW_TEST_DB');
$baseUrl = rtrim((string) getenv('PAGEFLOW_BASE_URL'), '/');

if (!is_string($testDatabase) || $testDatabase === '' || $baseUrl === '') {
    fwrite(STDERR, "Set PAGEFLOW_TEST_DB and PAGEFLOW_BASE_URL.\n");
    exit(2);
}

$activeDatabase = realpath($root . '/db/nn_library.sqlite');
$canonicalTestDatabase = realpath($testDatabase);
if ($activeDatabase === false
    || $canonicalTestDatabase === false
    || $canonicalTestDatabase === $activeDatabase
    || !is_file($canonicalTestDatabase)
    || is_link($testDatabase)
) {
    fwrite(STDERR, "Refusing a missing, linked, or active test database.\n");
    exit(2);
}

$db = new PDO('sqlite:' . $canonicalTestDatabase);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$failures = [];
$passes = [];

$check = static function (bool $condition, string $description) use (&$failures, &$passes): void {
    if ($condition) {
        $passes[] = $description;
    } else {
        $failures[] = $description;
    }
};

$request = static function (
    string $url,
    string $method = 'GET',
    ?string $body = null,
    array $headers = []
): array {
    $options = [
        'http' => [
            'method' => $method,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'timeout' => 20,
            'header' => implode("\r\n", $headers),
        ],
    ];
    if ($body !== null) {
        $options['http']['content'] = $body;
    }
    $responseHeaders = [];
    $content = file_get_contents($url, false, stream_context_create($options));
    if (isset($http_response_header) && is_array($http_response_header)) {
        $responseHeaders = $http_response_header;
    }
    $status = 0;
    foreach ($responseHeaders as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $header, $matches)) {
            $status = (int) $matches[1];
            break;
        }
    }
    return [$status, $content === false ? '' : $content, $responseHeaders];
};

$cookieFromHeaders = static function (array $headers): ?string {
    foreach ($headers as $header) {
        if (preg_match('/^Set-Cookie:\s*(PAGEFLOWSESSID=[^;\s]+)/i', $header, $matches) === 1) {
            return $matches[1];
        }
    }

    return null;
};

$csrfFromHtml = static function (string $html): ?string {
    if (preg_match(
        '/<input\b(?=[^>]*\bname=["\']_token["\'])(?=[^>]*\bvalue=["\']([^"\']+)["\'])[^>]*>/i',
        $html,
        $matches
    ) !== 1) {
        return null;
    }

    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
};

$rowCounts = static function (PDO $connection): array {
    $tables = $connection->query(
        "SELECT name FROM sqlite_schema WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
    )->fetchAll(PDO::FETCH_COLUMN);
    $counts = [];
    foreach ($tables as $table) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $table)) {
            throw new RuntimeException('Unsafe table identifier in test fixture.');
        }
        $counts[(string) $table] = (int) $connection->query(
            'SELECT COUNT(*) FROM "' . $table . '"'
        )->fetchColumn();
    }
    return $counts;
};

$initialHash = hash_file('sha256', $canonicalTestDatabase);
$initialCounts = $rowCounts($db);
$applicationLog = $root . '/storage/logs/pageflow-error.log';
$initialLogSize = is_file($applicationLog) ? filesize($applicationLog) : 0;

$routes = [
    'index.php' => 200,
    'about.php' => 200,
    'books.php' => 200,
    'authors.php' => 200,
    'contact.php' => 200,
    'login.php' => 200,
    'register.php' => 200,
    'forgot_password.php' => 503,
    'admin_password.php' => 410,
    'news.php' => 200,
];

foreach ($routes as $route => $expectedStatus) {
    [$status, $body] = $request($baseUrl . '/' . $route);
    $check($status === $expectedStatus, "GET {$route} returns {$expectedStatus}");
    if ($route === 'index.php' || $route === 'news.php') {
        $check(!preg_match('/Warning|Fatal error|Stack trace/i', $body), "GET {$route} has no warning or fatal output");
        $check(!str_contains($body, $root), "GET {$route} exposes no repository path");
    }
}

clearstatcache(true, $canonicalTestDatabase);
$check(hash_file('sha256', $canonicalTestDatabase) === $initialHash, 'GET sweep preserves database file fingerprint');
$check($rowCounts($db) === $initialCounts, 'GET sweep preserves every table row count');
clearstatcache(true, $applicationLog);
$afterSweepLogSize = is_file($applicationLog) ? filesize($applicationLog) : 0;
$check($afterSweepLogSize === $initialLogSize, 'GET sweep adds no runtime warning or error log entry');

$token = 'phase1b_' . bin2hex(random_bytes(6));
$registerSessionStatus = 0;
[$registerSessionStatus, $registerPage, $registerHeaders] = $request($baseUrl . '/register.php');
$registerCookie = $cookieFromHeaders($registerHeaders);
$registerCsrf = $csrfFromHtml($registerPage);
$check(
    $registerSessionStatus === 200
        && is_string($registerCookie)
        && is_string($registerCsrf),
    'registration containment probe obtains a session-bound CSRF token'
);
$registrationHeaders = [
    'Content-Type: application/x-www-form-urlencoded',
    'Cookie: ' . (string) $registerCookie,
];
$adminCountBefore = (int) $db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
$registrationBody = http_build_query([
    '_token' => (string) $registerCsrf,
    'name' => 'Phase One B Test',
    'username' => $token,
    'email' => $token . '@example.invalid',
    'phone' => '',
    'address' => '',
    'password' => 'temporary-test-passphrase',
    'confirm' => 'temporary-test-passphrase',
    'role' => 'admin',
    'is_admin' => '1',
    'admin_pass' => 'untrusted-client-value',
]);
[$registrationStatus] = $request(
    $baseUrl . '/register.php',
    'POST',
    $registrationBody,
    $registrationHeaders
);
$check($registrationStatus === 303, 'role-manipulation registration request uses POST/Redirect/GET');
$insertedRoleStatement = $db->prepare('SELECT role FROM users WHERE username = ?');
$insertedRoleStatement->execute([$token]);
$check($insertedRoleStatement->fetchColumn() === 'user', 'role-manipulation registration creates only a user');
$adminCountAfter = (int) $db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
$check($adminCountAfter === $adminCountBefore, 'role-manipulation registration does not create an administrator');

$passwordRow = $db->query('SELECT id, password FROM users ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if (!$passwordRow) {
    $failures[] = 'test fixture has an account for recovery containment';
} else {
    $passwordBefore = (string) $passwordRow['password'];
    $legacyResetBody = http_build_query([
        'reset_password' => '1',
        'selected_user_id' => (string) $passwordRow['id'],
        'new_password' => 'attacker-selected-value',
        'confirm_password' => 'attacker-selected-value',
        'email' => 'existence-probe@example.invalid',
        'phone' => 'existence-probe',
    ]);
    [$recoveryStatus, $recoveryPostBody] = $request(
        $baseUrl . '/forgot_password.php',
        'POST',
        $legacyResetBody,
        ['Content-Type: application/x-www-form-urlencoded']
    );
    $passwordStatement = $db->prepare('SELECT password FROM users WHERE id = ?');
    $passwordStatement->execute([$passwordRow['id']]);
    $check($recoveryStatus === 503, 'legacy password-reset POST returns 503');
    $check($passwordStatement->fetchColumn() === $passwordBefore, 'legacy password-reset POST cannot replace a password');
    [, $recoveryGetBody] = $request($baseUrl . '/forgot_password.php');
    $check($recoveryPostBody === $recoveryGetBody, 'recovery response does not disclose account existence');
    $check(!str_contains($recoveryPostBody, 'existence-probe'), 'recovery response reflects no submitted identifier');
}

[$adminGetStatus, $adminGetBody] = $request($baseUrl . '/admin_password.php');
[$adminPostStatus, $adminPostBody] = $request(
    $baseUrl . '/admin_password.php',
    'POST',
    http_build_query(['admin_pass' => 'untrusted-client-value']),
    ['Content-Type: application/x-www-form-urlencoded']
);
$check($adminGetStatus === 410 && $adminPostStatus === 410, 'legacy administrator route is quarantined for GET and POST');
$check($adminGetBody === $adminPostBody, 'legacy administrator route has no gate-dependent response');

$uploadToken = $token . '_upload';
$boundary = 'PageFlowBoundary' . bin2hex(random_bytes(8));
$multipartFields = [
    '_token' => (string) $registerCsrf,
    'name' => 'Upload Probe',
    'username' => $uploadToken,
    'email' => $uploadToken . '@example.invalid',
    'password' => 'temporary-test-passphrase',
    'confirm' => 'temporary-test-passphrase',
];
$multipart = '';
foreach ($multipartFields as $name => $value) {
    $multipart .= "--{$boundary}\r\n";
    $multipart .= "Content-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
}
$multipart .= "--{$boundary}\r\n";
$multipart .= "Content-Disposition: form-data; name=\"photo\"; filename=\"probe.php\"\r\n";
$multipart .= "Content-Type: application/x-httpd-php\r\n\r\nnot-an-image\r\n";
$multipart .= "--{$boundary}--\r\n";
[$uploadStatus, $uploadBody] = $request(
    $baseUrl . '/register.php',
    'POST',
    $multipart,
    [
        'Content-Type: multipart/form-data; boundary=' . $boundary,
        'Cookie: ' . (string) $registerCookie,
    ]
);
$uploadFollow = $request(
    $baseUrl . '/register.php',
    'GET',
    null,
    ['Cookie: ' . (string) $registerCookie]
);
$uploadBody = $uploadFollow[1];
$uploadLookup = $db->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
$uploadLookup->execute([$uploadToken]);
$check($uploadStatus === 303, 'crafted registration upload uses a controlled PRG response');
$check(str_contains($uploadBody, 'temporarily unavailable'), 'crafted registration upload receives an unavailable message');
$check((int) $uploadLookup->fetchColumn() === 0, 'crafted registration upload creates no account');

$remoteToken = $token . '_remote';
$remoteBody = http_build_query([
    '_token' => (string) $registerCsrf,
    'name' => 'Remote Media Probe',
    'username' => $remoteToken,
    'email' => $remoteToken . '@example.invalid',
    'password' => 'temporary-test-passphrase',
    'confirm' => 'temporary-test-passphrase',
    'photo_url' => 'https://untrusted.invalid/image.jpg',
]);
[, $remoteResponse] = $request(
    $baseUrl . '/register.php',
    'POST',
    $remoteBody,
    $registrationHeaders
);
$remoteFollow = $request(
    $baseUrl . '/register.php',
    'GET',
    null,
    ['Cookie: ' . (string) $registerCookie]
);
$remoteResponse = $remoteFollow[1];
$uploadLookup->execute([$remoteToken]);
$check(str_contains($remoteResponse, 'temporarily unavailable'), 'remote media input receives an unavailable message');
$check((int) $uploadLookup->fetchColumn() === 0, 'remote media input creates no account');

echo "TEST-ONLY: emptying the books tables in disposable fixture {$canonicalTestDatabase}\n";
$db->beginTransaction();
$db->exec('DELETE FROM book_branches');
$db->exec('DELETE FROM books');
$db->commit();
$authorCountBeforeEmptyRequest = (int) $db->query('SELECT COUNT(*) FROM authors')->fetchColumn();
[$emptyStatus, $emptyBody] = $request($baseUrl . '/index.php');
$check($emptyStatus === 200, 'index renders with an empty disposable catalogue');
$check(!preg_match('/Warning|Fatal error|Stack trace/i', $emptyBody), 'empty-catalog request emits no warning or fatal output');
$check((int) $db->query('SELECT COUNT(*) FROM books')->fetchColumn() === 0, 'empty catalogue request does not seed books');
$check(
    (int) $db->query('SELECT COUNT(*) FROM authors')->fetchColumn() === $authorCountBeforeEmptyRequest,
    'empty catalogue request does not seed authors'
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

echo 'Phase 1B HTTP checks passed: ' . count($passes) . " assertions.\n";
