<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$baseUrl = rtrim((string) getenv('PAGEFLOW_BASE_URL'), '/');
$testDatabase = (string) getenv('PAGEFLOW_TEST_DB');
$testLog = (string) getenv('PAGEFLOW_TEST_LOG');
$testSessionPath = (string) getenv('PAGEFLOW_TEST_SESSION_PATH');
$mutationOptIn = (string) getenv('PAGEFLOW_TEST_DB_MUTABLE');

$baseParts = parse_url($baseUrl);
if (!is_array($baseParts)
    || ($baseParts['scheme'] ?? null) !== 'http'
    || ($baseParts['host'] ?? null) !== '127.0.0.1'
    || isset($baseParts['user'])
    || isset($baseParts['pass'])
    || isset($baseParts['query'])
    || isset($baseParts['fragment'])
    || $testDatabase === ''
    || $testLog === ''
    || $testSessionPath === ''
    || $mutationOptIn !== 'phase2a-fixture'
) {
    fwrite(
        STDERR,
        "Set PAGEFLOW_BASE_URL to local HTTP on 127.0.0.1 and set PAGEFLOW_TEST_DB, "
        . "PAGEFLOW_TEST_LOG, PAGEFLOW_TEST_SESSION_PATH, and "
        . "PAGEFLOW_TEST_DB_MUTABLE=phase2a-fixture.\n"
    );
    exit(2);
}

$canonicalTestDatabase = realpath($testDatabase);
$canonicalSessionPath = realpath($testSessionPath);
$canonicalRepositoryDatabase = realpath($root . '/db/nn_library.sqlite');
$verifiedRecoveryDatabase = realpath('/home/shezad/PageFlow-backups/nn_library-20260717T061303Z.sqlite');
$localConfiguration = require $root . '/config/pageflow.local.php';
$configuredActiveDatabase = realpath((string) ($localConfiguration['database_path'] ?? ''));
$configuredActiveSessionPath = realpath((string) ($localConfiguration['session_path'] ?? ''));
$configuredActiveLog = realpath((string) ($localConfiguration['error_log_path'] ?? ''));
$canonicalTestLog = is_file($testLog) ? realpath($testLog) : false;
$canonicalTestLogDirectory = realpath(dirname($testLog));

if ($canonicalTestDatabase === false
    || !is_file($canonicalTestDatabase)
    || is_link($testDatabase)
    || !is_writable($canonicalTestDatabase)
    || str_starts_with($canonicalTestDatabase, $root . '/')
    || $canonicalTestDatabase === $canonicalRepositoryDatabase
    || $canonicalTestDatabase === $verifiedRecoveryDatabase
    || ($configuredActiveDatabase !== false && $canonicalTestDatabase === $configuredActiveDatabase)
    || $canonicalSessionPath === false
    || !is_dir($canonicalSessionPath)
    || is_link($testSessionPath)
    || str_starts_with($canonicalSessionPath, $root . '/')
    || ($configuredActiveSessionPath !== false && $canonicalSessionPath === $configuredActiveSessionPath)
    || ((fileperms($canonicalSessionPath) ?: 0) & 0777) !== 0700
    || $canonicalTestLogDirectory === false
    || str_starts_with($canonicalTestLogDirectory, $root . '/')
    || ($configuredActiveLog !== false && $canonicalTestLog === $configuredActiveLog)
) {
    fwrite(
        STDERR,
        "Refusing an unapproved, linked, repository, recovery, active, non-private, or missing test fixture.\n"
    );
    exit(2);
}

$database = new PDO('sqlite:' . $canonicalTestDatabase);
$database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$database->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$database->exec('PRAGMA busy_timeout = 5000');

$userColumns = $database->query('PRAGMA table_info(users)')->fetchAll();
$userColumnNames = array_map(static fn (array $column): string => (string) $column['name'], $userColumns);
$ledgerExists = (int) $database->query(
    "SELECT COUNT(*) FROM sqlite_schema WHERE type = 'table' AND name = 'schema_migrations'"
)->fetchColumn() === 1;
$integrityBefore = $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('account_status', $userColumnNames, true)
    || !$ledgerExists
    || $integrityBefore !== ['ok']
) {
    fwrite(STDERR, "The disposable database must have the verified Phase 2A migration applied.\n");
    exit(2);
}

$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
        return;
    }

    $failures[] = $description;
};

$tableCounts = static function (PDO $connection): array {
    $tables = $connection->query(
        "SELECT name FROM sqlite_schema WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
    )->fetchAll(PDO::FETCH_COLUMN);
    $counts = [];
    foreach ($tables as $table) {
        $name = (string) $table;
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1) {
            throw new RuntimeException('Unsafe table identifier in test fixture.');
        }
        $counts[$name] = (int) $connection->query(
            'SELECT COUNT(*) FROM "' . $name . '"'
        )->fetchColumn();
    }

    return $counts;
};

$initialCounts = $tableCounts($database);
$initialUsers = $database->query('SELECT * FROM users ORDER BY id')->fetchAll();
$initialLedger = $database->query('SELECT * FROM schema_migrations ORDER BY migration_id')->fetchAll();
$initialForeignKeyCheck = $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
$initialLogSize = is_file($testLog) ? filesize($testLog) : 0;
if (!is_int($initialLogSize)) {
    $initialLogSize = 0;
}

/**
 * Make a local request without following redirects and maintain a small cookie
 * jar. Set-Cookie lines remain available for cookie-attribute assertions.
 *
 * @param array<string, string> $cookies
 * @param array<string, scalar> $fields
 * @return array{status: int, body: string, headers: array<string, list<string>>, location: ?string, allow: ?string, set_cookies: list<string>}
 */
$request = static function (
    array &$cookies,
    string $path,
    string $method = 'GET',
    array $fields = [],
    array $extraHeaders = []
) use ($baseUrl): array {
    if (!str_starts_with($path, '/')) {
        throw new InvalidArgumentException('Test request paths must be root-relative.');
    }

    $headers = ['Connection: close'];
    if ($cookies !== []) {
        $pairs = [];
        foreach ($cookies as $name => $value) {
            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }
        $headers[] = 'Cookie: ' . implode('; ', $pairs);
    }
    foreach ($extraHeaders as $header) {
        $headers[] = $header;
    }

    $options = [
        'method' => strtoupper($method),
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
        'timeout' => 30,
    ];
    if ($options['method'] === 'POST') {
        $options['content'] = http_build_query($fields);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $options['header'] = implode("\r\n", $headers);

    $content = file_get_contents(
        $baseUrl . $path,
        false,
        stream_context_create(['http' => $options])
    );
    $responseLines = isset($http_response_header) && is_array($http_response_header)
        ? $http_response_header
        : [];
    $status = 0;
    $parsedHeaders = [];
    $setCookies = [];
    foreach ($responseLines as $line) {
        if ($status === 0 && preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $line, $matches) === 1) {
            $status = (int) $matches[1];
            continue;
        }
        if (!str_contains($line, ':')) {
            continue;
        }
        [$name, $value] = explode(':', $line, 2);
        $lowerName = strtolower(trim($name));
        $value = trim($value);
        $parsedHeaders[$lowerName] ??= [];
        $parsedHeaders[$lowerName][] = $value;
        if ($lowerName !== 'set-cookie') {
            continue;
        }

        $setCookies[] = $value;
        $cookiePair = explode(';', $value, 2)[0];
        if (!str_contains($cookiePair, '=')) {
            continue;
        }
        [$cookieName, $cookieValue] = explode('=', $cookiePair, 2);
        $cookieName = rawurldecode(trim($cookieName));
        $cookieValue = rawurldecode(trim($cookieValue));
        if ($cookieValue === ''
            || strtolower($cookieValue) === 'deleted'
            || preg_match('/(?:^|;)\s*Max-Age=0(?:;|$)/i', $value) === 1
        ) {
            unset($cookies[$cookieName]);
        } else {
            $cookies[$cookieName] = $cookieValue;
        }
    }

    return [
        'status' => $status,
        'body' => $content === false ? '' : $content,
        'headers' => $parsedHeaders,
        'location' => $parsedHeaders['location'][0] ?? null,
        'allow' => $parsedHeaders['allow'][0] ?? null,
        'set_cookies' => $setCookies,
    ];
};

$tokenFromHtml = static function (string $html, ?string $formAction = null): ?string {
    $scope = $html;
    if ($formAction !== null) {
        $action = preg_quote($formAction, '/');
        if (preg_match(
            '/<form\b(?=[^>]*\baction=["\']' . $action . '["\'])[^>]*>(.*?)<\/form>/is',
            $html,
            $formMatch
        ) !== 1) {
            return null;
        }
        $scope = $formMatch[1];
    }

    if (preg_match(
        '/<input\b(?=[^>]*\bname=["\']_token["\'])(?=[^>]*\bvalue=["\']([^"\']+)["\'])[^>]*>/i',
        $scope,
        $matches
    ) !== 1) {
        return null;
    }

    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
};

$controlled = static function (array $response) use ($root, $canonicalTestDatabase): bool {
    return $response['status'] > 0
        && preg_match('/Warning|Fatal error|Stack trace|Uncaught\s+/i', $response['body']) !== 1
        && !str_contains($response['body'], $root)
        && !str_contains($response['body'], $canonicalTestDatabase);
};

$cookieValue = static fn (array $cookies): ?string => $cookies['PAGEFLOWSESSID'] ?? null;

/**
 * Forge a deliberately stale but syntactically valid test session in the
 * server's disposable session store. The next request must reload SQLite and
 * correct or reject this state.
 *
 * @param array<string, mixed> $values
 */
$forgeSession = static function (string $sessionId, array $values) use ($canonicalSessionPath): string {
    if (session_status() === PHP_SESSION_ACTIVE) {
        throw new RuntimeException('The HTTP test unexpectedly owns an active session.');
    }
    if (preg_match('/^[a-f0-9]{32}$/D', $sessionId) !== 1) {
        throw new InvalidArgumentException('The forged test session ID is invalid.');
    }

    ini_set('session.use_strict_mode', '0');
    ini_set('session.use_cookies', '0');
    ini_set('session.use_only_cookies', '1');
    session_save_path($canonicalSessionPath);
    session_name('PAGEFLOWSESSID');
    session_id($sessionId);
    if (!session_start()) {
        throw new RuntimeException('Could not create the stale-role test session.');
    }
    $_SESSION = $values;
    session_write_close();
    session_id('');

    $sessionFile = $canonicalSessionPath . '/sess_' . $sessionId;
    if (!is_file($sessionFile) || is_link($sessionFile)) {
        throw new RuntimeException('The stale-role session file was not created safely.');
    }
    chmod($sessionFile, 0600);

    return $sessionId;
};

// Insert explicitly named test-only accounts. They are retained in the
// disposable fixture after the run; the script performs no cleanup or DELETE.
$suffix = bin2hex(random_bytes(7));
$password = 'PhaseTwoA-' . bin2hex(random_bytes(12)) . '-passphrase';
$passwordHash = password_hash($password, PASSWORD_DEFAULT);
if (!is_string($passwordHash)) {
    throw new RuntimeException('Could not hash the disposable account password.');
}
$fixtureIdBase = 1500000000 + (random_int(0, 1000000) * 10);
$accounts = [
    'user' => [
        'id' => $fixtureIdBase,
        'name' => 'Phase 2A User',
        'username' => 'p2auser' . $suffix,
        'email' => 'p2auser' . $suffix . '@example.invalid',
        'role' => 'user',
        'status' => 'active',
        'unique_id' => 'P2AU' . strtoupper($suffix),
    ],
    'admin' => [
        'id' => $fixtureIdBase + 1,
        'name' => 'Phase 2A Admin',
        'username' => 'p2aadmin' . $suffix,
        'email' => 'p2aadmin' . $suffix . '@example.invalid',
        'role' => 'admin',
        'status' => 'active',
        'unique_id' => 'P2AA' . strtoupper($suffix),
    ],
    'disabled' => [
        'id' => $fixtureIdBase + 2,
        'name' => 'Phase 2A Disabled',
        'username' => 'p2adisabled' . $suffix,
        'email' => 'p2adisabled' . $suffix . '@example.invalid',
        'role' => 'user',
        'status' => 'disabled',
        'unique_id' => 'P2AD' . strtoupper($suffix),
    ],
];

$database->beginTransaction();
try {
    $insertAccount = $database->prepare(
        'INSERT INTO users '
        . '(id, name, username, photo, email, phone, address, password, role, unique_id, account_status) '
        . 'VALUES (:id, :name, :username, :photo, :email, :phone, :address, :password, :role, :unique_id, :status)'
    );
    foreach ($accounts as &$account) {
        $insertAccount->execute([
            'id' => $account['id'],
            'name' => $account['name'],
            'username' => $account['username'],
            'photo' => 'assets/profiles/1.jpg',
            'email' => $account['email'],
            'phone' => '',
            'address' => '',
            'password' => $passwordHash,
            'role' => $account['role'],
            'unique_id' => $account['unique_id'],
            'status' => $account['status'],
        ]);
    }
    unset($account);
    $database->commit();
} catch (Throwable $exception) {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
    throw $exception;
}

$check(
    (int) $database->query('PRAGMA foreign_keys')->fetchColumn() === 0,
    'test connection confirms Phase 2A did not globally enable foreign keys'
);

// Cookie contract, login CSRF, validation PRG, and session fixation.
$userCookies = ['PAGEFLOWSESSID' => 'feedfacefeedfacefeedfacefeedface'];
$loginPage = $request($userCookies, '/login.php');
$issuedAnonymousId = $cookieValue($userCookies);
$loginToken = $tokenFromHtml($loginPage['body']);
$check($loginPage['status'] === 200 && $controlled($loginPage), 'anonymous GET login is controlled');
$check(
    is_string($issuedAnonymousId)
        && $issuedAnonymousId !== 'feedfacefeedfacefeedfacefeedface',
    'strict mode rejects an attacker-supplied fixation ID'
);
$check(is_string($loginToken) && strlen($loginToken) === 43, 'login page renders a CSRF token');
$initialCookieHeader = implode('; ', $loginPage['set_cookies']);
$check(str_contains($initialCookieHeader, 'HttpOnly'), 'HTTP response marks session cookie HttpOnly');
$check(str_contains($initialCookieHeader, 'SameSite=Lax'), 'HTTP response marks session cookie SameSite=Lax');
$check(
    preg_match('/(?:^|;)\s*path=\/(?:;|$)/i', $initialCookieHeader) === 1,
    'HTTP response scopes session cookie to root'
);
$check(
    preg_match('/Max-Age=[1-9][0-9]*/', $initialCookieHeader) === 1,
    'HTTP response gives the session cookie an explicit positive lifetime'
);
$check(
    preg_match('/(?:^|;)\s*Secure(?:;|$)/i', $initialCookieHeader) !== 1,
    'localhost HTTP session cookie is not incorrectly marked Secure'
);

$missingLoginCookies = [];
$missingLoginCsrf = $request($missingLoginCookies, '/login.php', 'POST', [
    'username' => $accounts['user']['username'],
    'password' => $password,
]);
$check($missingLoginCsrf['status'] === 403 && $controlled($missingLoginCsrf), 'login rejects missing CSRF');
$invalidLoginCookies = [];
$invalidLoginCsrf = $request($invalidLoginCookies, '/login.php', 'POST', [
    '_token' => str_repeat('x', 43),
    'username' => $accounts['user']['username'],
    'password' => $password,
]);
$check($invalidLoginCsrf['status'] === 403 && $controlled($invalidLoginCsrf), 'login rejects invalid CSRF');

$validationCookies = [];
$validationGet = $request($validationCookies, '/login.php');
$validationToken = $tokenFromHtml($validationGet['body']);
$rawLoginPassword = 'raw-login-' . bin2hex(random_bytes(9));
$validationPost = $request($validationCookies, '/login.php', 'POST', [
    '_token' => (string) $validationToken,
    'username' => '',
    'password' => $rawLoginPassword,
]);
$validationFollow = $request($validationCookies, '/login.php');
$check(
    $validationPost['status'] === 303 && $validationPost['location'] === 'login.php',
    'invalid login uses 303 POST/Redirect/GET'
);
$check(
    $validationFollow['status'] === 200
        && !str_contains($validationFollow['body'], $rawLoginPassword),
    'login validation response never reflects the password'
);

$oversizedIdentity = 'oversized-login-' . str_repeat($suffix, 24);
$oversizedLogin = $request($validationCookies, '/login.php', 'POST', [
    '_token' => (string) $tokenFromHtml($validationFollow['body']),
    'username' => $oversizedIdentity,
    'password' => $rawLoginPassword,
]);
$oversizedLoginFollow = $request($validationCookies, '/login.php');
$check(
    $oversizedLogin['status'] === 303
        && $oversizedLogin['location'] === 'login.php'
        && !str_contains($oversizedLoginFollow['body'], $oversizedIdentity),
    'oversized login identity is rejected without persisting it in flash state'
);

$loginPost = $request($userCookies, '/login.php', 'POST', [
    '_token' => (string) $loginToken,
    'username' => $accounts['user']['username'],
    'password' => $password,
]);
$authenticatedUserId = $cookieValue($userCookies);
$check(
    $loginPost['status'] === 303 && $loginPost['location'] === 'index.php',
    'valid login uses 303 POST/Redirect/GET'
);
$check(
    is_string($authenticatedUserId) && $authenticatedUserId !== $issuedAnonymousId,
    'successful login regenerates the session ID'
);

// Administrator and disabled-account login behavior.
$adminCookies = [];
$adminLoginGet = $request($adminCookies, '/login.php');
$adminPreLoginId = $cookieValue($adminCookies);
$adminLoginPost = $request($adminCookies, '/login.php', 'POST', [
    '_token' => (string) $tokenFromHtml($adminLoginGet['body']),
    'username' => $accounts['admin']['email'],
    'password' => $password,
]);
$check(
    $adminLoginPost['status'] === 303
        && $adminLoginPost['location'] === 'index.php'
        && $cookieValue($adminCookies) !== $adminPreLoginId,
    'administrator login by email succeeds and regenerates the session ID'
);

$disabledCookies = [];
$disabledGet = $request($disabledCookies, '/login.php');
$disabledPost = $request($disabledCookies, '/login.php', 'POST', [
    '_token' => (string) $tokenFromHtml($disabledGet['body']),
    'username' => $accounts['disabled']['username'],
    'password' => $password,
]);
$disabledFollow = $request($disabledCookies, '/login.php');
$check(
    $disabledPost['status'] === 303 && $disabledPost['location'] === 'login.php',
    'disabled account cannot authenticate'
);
$check(
    str_contains($disabledFollow['body'], 'Invalid username/email or password.')
        && !str_contains(strtolower($disabledFollow['body']), 'account is disabled')
        && !str_contains(strtolower($disabledFollow['body']), 'disabled account')
        && !str_contains($disabledFollow['body'], $password),
    'disabled-account login fails generically without credential reflection'
);

// Anonymous/user/admin route-policy matrix. Route-specific invalid-resource
// pages may render 200, but authorization statuses must be exact.
$bookId = (int) $database->query('SELECT id FROM books ORDER BY id LIMIT 1')->fetchColumn();
$publicRoutes = [
    '/about.php' => 200,
    '/authors.php' => 200,
    '/book.php?id=' . $bookId => 302,
    '/books.php' => 200,
    '/contact.php' => 200,
    '/index.php' => 200,
    '/languages.php' => 200,
    '/news.php' => 200,
];
$protectedRoutes = [
    '/profile.php' => 200,
    '/profile_update.php' => 200,
    '/receipt.php' => 404,
    '/statement.php' => 200,
    '/update_profile.php' => 302,
];
$adminRoutes = [
    '/admin.php',
    '/admin_attendence.php',
    '/admin_authors.php',
    '/admin_books.php',
    '/admin_branches.php',
    '/admin_list.php',
    '/admin_messages.php',
    '/admin_news.php',
    '/admin_news_edit.php',
    '/delete_news.php',
    '/delete_user.php',
    '/edit_author.php',
    '/lend.php',
    '/sales.php',
    '/update_user.php',
    '/users.php',
];

$anonymousCookies = [];
foreach ($publicRoutes as $path => $expectedStatus) {
    $response = $request($anonymousCookies, $path);
    $check($response['status'] === $expectedStatus && $controlled($response), "anonymous GET {$path} is public");
}
foreach (['/login.php', '/register.php'] as $path) {
    $response = $request($anonymousCookies, $path);
    $check($response['status'] === 200 && $controlled($response), "anonymous GET {$path} is guest-accessible");
}
foreach ($protectedRoutes as $path => $_expectedStatus) {
    $response = $request($anonymousCookies, $path);
    $check(
        $response['status'] === 302 && $response['location'] === 'login.php' && $controlled($response),
        "anonymous GET {$path} redirects to login"
    );
}
foreach ($adminRoutes as $path) {
    $response = $request($anonymousCookies, $path);
    $check(
        $response['status'] === 302 && $response['location'] === 'login.php' && $controlled($response),
        "anonymous GET {$path} redirects to login"
    );
}

foreach ($publicRoutes as $path => $expectedStatus) {
    $response = $request($userCookies, $path);
    $check($response['status'] === $expectedStatus && $controlled($response), "user GET {$path} remains public");
}
foreach (['/login.php', '/register.php'] as $path) {
    $response = $request($userCookies, $path);
    $check(
        $response['status'] === 302 && $response['location'] === 'index.php',
        "authenticated user GET {$path} redirects away from guest route"
    );
}
foreach ($protectedRoutes as $path => $expectedStatus) {
    $response = $request($userCookies, $path);
    $check(
        $response['status'] === $expectedStatus && $controlled($response),
        "user GET {$path} is authenticated"
    );
}
foreach ($adminRoutes as $path) {
    $response = $request($userCookies, $path);
    $check($response['status'] === 403 && $controlled($response), "user GET {$path} is denied by admin policy");
}

foreach ($publicRoutes as $path => $expectedStatus) {
    $response = $request($adminCookies, $path);
    $check($response['status'] === $expectedStatus && $controlled($response), "admin GET {$path} remains public");
}
foreach (['/login.php', '/register.php'] as $path) {
    $response = $request($adminCookies, $path);
    $check(
        $response['status'] === 302 && $response['location'] === 'index.php',
        "authenticated admin GET {$path} redirects away from guest route"
    );
}
foreach ($protectedRoutes as $path => $expectedStatus) {
    $response = $request($adminCookies, $path);
    $check(
        $response['status'] === $expectedStatus && $controlled($response),
        "admin GET {$path} is authenticated"
    );
}
foreach ($adminRoutes as $path) {
    $response = $request($adminCookies, $path);
    $expected = $path === '/delete_user.php' ? 302 : 200;
    $check($response['status'] === $expected && $controlled($response), "admin GET {$path} passes central admin policy");
}

$quarantined = [
    '/admin_password.php' => 410,
    '/forgot_password.php' => 503,
];
foreach ($quarantined as $path => $expectedStatus) {
    foreach (['anonymous' => &$anonymousCookies, 'user' => &$userCookies, 'admin' => &$adminCookies] as $context => &$cookies) {
        $response = $request($cookies, $path);
        $check(
            $response['status'] === $expectedStatus && $controlled($response),
            "{$context} GET {$path} preserves quarantine status {$expectedStatus}"
        );
    }
    unset($cookies);
}

// A stale session claim cannot grant admin. The database role is reloaded and
// the privilege mismatch rotates the ID before the 403 response.
$staleRoleId = $forgeSession(bin2hex(random_bytes(16)), [
    '_pageflow_authenticated_user' => [
        'id' => $accounts['user']['id'],
        'role' => 'admin',
        'account_status' => 'active',
    ],
    'user_id' => $accounts['user']['id'],
    'role' => 'admin',
    'name' => $accounts['user']['name'],
    'account_status' => 'active',
]);
$staleRoleCookies = ['PAGEFLOWSESSID' => $staleRoleId];
$staleRoleResponse = $request($staleRoleCookies, '/admin.php');
$check($staleRoleResponse['status'] === 403, 'stale admin role is rejected after SQLite reload');
$check(
    $cookieValue($staleRoleCookies) !== $staleRoleId,
    'stale role correction regenerates the session ID'
);
$staleRoleProfile = $request($staleRoleCookies, '/profile.php');
$check($staleRoleProfile['status'] === 200, 'stale role is corrected to the active database user');

// Legacy display mirrors alone are not an authentication credential. Existing
// sessions without the private authentication marker must reauthenticate.
$legacyMirrorId = $forgeSession(bin2hex(random_bytes(16)), [
    'user_id' => $accounts['user']['id'],
    'role' => 'admin',
    'name' => $accounts['user']['name'],
    'account_status' => 'active',
]);
$legacyMirrorCookies = ['PAGEFLOWSESSID' => $legacyMirrorId];
$legacyMirrorResponse = $request($legacyMirrorCookies, '/profile.php');
$check(
    $legacyMirrorResponse['status'] === 302
        && $legacyMirrorResponse['location'] === 'login.php',
    'legacy session mirrors alone cannot establish authentication'
);
$check(
    $cookieValue($legacyMirrorCookies) !== $legacyMirrorId,
    'rejected legacy-only identity rotates the session ID'
);

// A forged session for a disabled account is invalidated on the first protected
// request and cannot be used again.
$disabledSessionId = $forgeSession(bin2hex(random_bytes(16)), [
    '_pageflow_authenticated_user' => [
        'id' => $accounts['disabled']['id'],
        'role' => 'user',
        'account_status' => 'active',
    ],
    'user_id' => $accounts['disabled']['id'],
    'role' => 'user',
    'name' => $accounts['disabled']['name'],
    'account_status' => 'active',
]);
$disabledSessionCookies = ['PAGEFLOWSESSID' => $disabledSessionId];
$disabledProfile = $request($disabledSessionCookies, '/profile.php');
$check(
    $disabledProfile['status'] === 302 && $disabledProfile['location'] === 'login.php',
    'protected request rejects a newly disabled account'
);
$check(
    $cookieValue($disabledSessionCookies) !== $disabledSessionId,
    'disabled-account invalidation regenerates the session ID'
);

// Registration CSRF, server-side validation, escaping, role containment, PRG,
// and duplicate-submission behavior.
$registrationCountBefore = (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn();
$adminCountBeforeRegistration = (int) $database->query(
    "SELECT COUNT(*) FROM users WHERE role = 'admin'"
)->fetchColumn();

$missingRegisterCookies = [];
$missingRegister = $request($missingRegisterCookies, '/register.php', 'POST', [
    'name' => 'Missing Token',
    'username' => 'p2amissing' . $suffix,
    'email' => 'p2amissing' . $suffix . '@example.invalid',
    'password' => $password,
    'confirm' => $password,
]);
$check($missingRegister['status'] === 403 && $controlled($missingRegister), 'registration rejects missing CSRF');

$invalidRegisterCookies = [];
$invalidRegister = $request($invalidRegisterCookies, '/register.php', 'POST', [
    '_token' => str_repeat('y', 43),
    'name' => 'Invalid Token',
    'username' => 'p2ainvalidtoken' . $suffix,
    'email' => 'p2ainvalidtoken' . $suffix . '@example.invalid',
    'password' => $password,
    'confirm' => $password,
]);
$check($invalidRegister['status'] === 403 && $controlled($invalidRegister), 'registration rejects invalid CSRF');

$registerCookies = [];
$registerGet = $request($registerCookies, '/register.php');
$registerToken = $tokenFromHtml($registerGet['body']);
$unsafeName = 'Probe"><svg data-p2a="' . $suffix . '">';
$rawRegisterPassword = 'raw-register-' . bin2hex(random_bytes(9));
$badRegistrationUsername = 'p2abad' . $suffix;
$badRegistration = $request($registerCookies, '/register.php', 'POST', [
    '_token' => (string) $registerToken,
    'name' => $unsafeName,
    'username' => $badRegistrationUsername,
    'email' => 'not-an-email',
    'phone' => str_repeat('7', 41),
    'address' => '',
    'password' => $rawRegisterPassword,
    'confirm' => $rawRegisterPassword . '-mismatch',
]);
$badRegistrationFollow = $request($registerCookies, '/register.php');
$badRegistrationCount = $database->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
$badRegistrationCount->execute([$badRegistrationUsername]);
$badRegistrationRows = (int) $badRegistrationCount->fetchColumn();
$badRegistrationCount->closeCursor();
$check(
    $badRegistration['status'] === 303 && $badRegistration['location'] === 'register.php',
    'registration validation failure uses 303 POST/Redirect/GET'
);
$check($badRegistrationRows === 0, 'invalid registration creates no account');
$check(
    str_contains($badRegistrationFollow['body'], 'Probe&quot;&gt;&lt;svg')
        && !str_contains($badRegistrationFollow['body'], $unsafeName),
    'registration old input is escaped in attribute context'
);
$check(
    !str_contains($badRegistrationFollow['body'], $rawRegisterPassword),
    'registration PRG never reflects password or confirmation values'
);

$bcryptTruncatedUsername = 'p2alongpassword' . $suffix;
$bcryptTruncatedPassword = str_repeat('p', 73);
$bcryptTruncated = $request($registerCookies, '/register.php', 'POST', [
    '_token' => (string) $tokenFromHtml($badRegistrationFollow['body']),
    'name' => 'Rejected Long Password',
    'username' => $bcryptTruncatedUsername,
    'email' => $bcryptTruncatedUsername . '@example.invalid',
    'password' => $bcryptTruncatedPassword,
    'confirm' => $bcryptTruncatedPassword,
]);
$bcryptTruncatedFollow = $request($registerCookies, '/register.php');
$bcryptTruncatedLookup = $database->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
$bcryptTruncatedLookup->execute([$bcryptTruncatedUsername]);
$bcryptTruncatedRows = (int) $bcryptTruncatedLookup->fetchColumn();
$bcryptTruncatedLookup->closeCursor();
$check(
    $bcryptTruncated['status'] === 303
        && $bcryptTruncated['location'] === 'register.php'
        && $bcryptTruncatedRows === 0
        && str_contains($bcryptTruncatedFollow['body'], '8 and 72 bytes'),
    'registration rejects passwords that bcrypt would truncate'
);

$nullPasswordUsername = 'p2anullpassword' . $suffix;
$nullPassword = "PageFlow\0Password";
$nullPasswordResponse = $request($registerCookies, '/register.php', 'POST', [
    '_token' => (string) $tokenFromHtml($bcryptTruncatedFollow['body']),
    'name' => 'Rejected Null Password',
    'username' => $nullPasswordUsername,
    'email' => $nullPasswordUsername . '@example.invalid',
    'password' => $nullPassword,
    'confirm' => $nullPassword,
]);
$nullPasswordFollow = $request($registerCookies, '/register.php');
$nullPasswordLookup = $database->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
$nullPasswordLookup->execute([$nullPasswordUsername]);
$nullPasswordRows = (int) $nullPasswordLookup->fetchColumn();
$nullPasswordLookup->closeCursor();
$check(
    $nullPasswordResponse['status'] === 303
        && $nullPasswordResponse['location'] === 'register.php'
        && $nullPasswordRows === 0
        && !str_contains($nullPasswordFollow['body'], $nullPassword),
    'registration rejects null-containing passwords without a server error'
);

$registerToken = $tokenFromHtml($nullPasswordFollow['body']);
$registeredUsername = 'p2aregistered' . $suffix;
$registeredEmail = $registeredUsername . '@example.invalid';
$successfulRegistration = $request($registerCookies, '/register.php', 'POST', [
    '_token' => (string) $registerToken,
    'name' => 'Phase 2A Registered User',
    'username' => $registeredUsername,
    'email' => $registeredEmail,
    'phone' => '',
    'address' => '',
    'password' => $password,
    'confirm' => $password,
    'role' => 'admin',
    'is_admin' => '1',
    'admin_pass' => 'untrusted-client-value',
]);
$check(
    $successfulRegistration['status'] === 303 && $successfulRegistration['location'] === 'login.php',
    'valid registration uses 303 POST/Redirect/GET'
);
$registeredLookup = $database->prepare(
    'SELECT id, role, account_status FROM users WHERE username = :username'
);
$registeredLookup->execute(['username' => $registeredUsername]);
$registeredAccount = $registeredLookup->fetch();
$registeredLookup->closeCursor();
$check(
    is_array($registeredAccount)
        && ($registeredAccount['role'] ?? null) === 'user'
        && ($registeredAccount['account_status'] ?? null) === 'active',
    'role-manipulation registration creates only an active ordinary user'
);
$check(
    (int) $database->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn()
        === $adminCountBeforeRegistration,
    'role-manipulation registration creates no administrator'
);
$registrationLanding = $request($registerCookies, '/login.php');
$check(
    $registrationLanding['status'] === 200 && !str_contains($registrationLanding['body'], $password),
    'registration success lands on login without reflecting the password'
);

// The same valid POST data is intentionally submitted again. It must produce a
// controlled PRG validation result and never duplicate the account.
$duplicateRegistration = $request($registerCookies, '/register.php', 'POST', [
    '_token' => (string) $registerToken,
    'name' => 'Phase 2A Registered User',
    'username' => $registeredUsername,
    'email' => $registeredEmail,
    'phone' => '',
    'address' => '',
    'password' => $password,
    'confirm' => $password,
]);
$check(
    $duplicateRegistration['status'] === 303
        && $duplicateRegistration['location'] === 'register.php',
    'duplicate registration receives a controlled 303 PRG response'
);
$duplicateCount = $database->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
$duplicateCount->execute([$registeredUsername]);
$duplicateRows = (int) $duplicateCount->fetchColumn();
$duplicateCount->closeCursor();
$check($duplicateRows === 1, 'duplicate submission creates exactly one account');
$duplicateFollow = $request($registerCookies, '/register.php');
$duplicateRefresh = $request($registerCookies, '/register.php');
$duplicateCount->execute([$registeredUsername]);
$duplicateRowsAfterRefresh = (int) $duplicateCount->fetchColumn();
$duplicateCount->closeCursor();
$check(
    $duplicateFollow['status'] === 200
        && $duplicateRefresh['status'] === 200
        && $duplicateRowsAfterRefresh === 1,
    'refreshing PRG destination cannot repeat registration'
);
$check(
    !str_contains($duplicateFollow['body'], $canonicalTestDatabase)
        && preg_match('/SQLSTATE|UNIQUE constraint|Stack trace/i', $duplicateFollow['body']) !== 1,
    'duplicate registration exposes no database error'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn() === $registrationCountBefore + 1,
    'registration boundary inserts only the one expected test account'
);

// Logout is POST-only, rejects invalid CSRF without changing auth, then expires
// the application cookie on a valid request.
$logoutGet = $request($userCookies, '/logout.php');
$check(
    $logoutGet['status'] === 405 && strtoupper((string) $logoutGet['allow']) === 'POST',
    'GET logout returns 405 with Allow: POST'
);
$stillAuthenticated = $request($userCookies, '/profile.php');
$check($stillAuthenticated['status'] === 200, 'GET logout does not end the authenticated session');
$invalidLogout = $request($userCookies, '/logout.php', 'POST', [
    '_token' => str_repeat('z', 43),
]);
$check($invalidLogout['status'] === 403, 'logout rejects invalid CSRF');
$stillAuthenticated = $request($userCookies, '/profile.php');
$check($stillAuthenticated['status'] === 200, 'invalid logout CSRF leaves authentication intact');

$logoutPage = $request($userCookies, '/index.php');
$logoutToken = $tokenFromHtml($logoutPage['body'], 'logout.php');
$sessionBeforeLogout = $cookieValue($userCookies);
$validLogout = $request($userCookies, '/logout.php', 'POST', [
    '_token' => (string) $logoutToken,
]);
$expiredCookieHeaders = implode('; ', $validLogout['set_cookies']);
$check(
    $validLogout['status'] === 303 && $validLogout['location'] === 'index.php',
    'valid logout uses 303 POST/Redirect/GET'
);
$check(
    str_contains($expiredCookieHeaders, 'PAGEFLOWSESSID=')
        && (str_contains($expiredCookieHeaders, 'Max-Age=0')
            || preg_match('/expires=[^;]*1970/i', $expiredCookieHeaders) === 1),
    'valid logout sends an expired application cookie'
);
$check(
    $sessionBeforeLogout !== null && $cookieValue($userCookies) === null,
    'valid logout removes the application cookie from the client'
);
$afterLogout = $request($userCookies, '/profile.php');
$check(
    $afterLogout['status'] === 302 && $afterLogout['location'] === 'login.php',
    'logged-out session cannot access a protected route'
);

// Representative responses carry the centralized browser-security baseline.
foreach (['x-content-type-options', 'x-frame-options', 'referrer-policy', 'permissions-policy'] as $name) {
    $check(isset($loginPage['headers'][$name]), "HTTP response carries {$name}");
}
$check(
    isset($loginPage['headers']['content-security-policy-report-only']),
    'HTTP response carries the compatibility CSP reporting policy'
);

// Final fixture audit: only four named user rows were added (three direct test
// identities plus one public registration); legacy rows, migrations, unrelated
// tables, and known hashes remain untouched.
$finalCounts = $tableCounts($database);
$finalIntegrity = $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
$finalForeignKeyCheck = $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
$finalLedger = $database->query('SELECT * FROM schema_migrations ORDER BY migration_id')->fetchAll();
$existingIds = array_map(static fn (array $user): int => (int) $user['id'], $initialUsers);
$existingUsersAfter = [];
if ($existingIds !== []) {
    $placeholders = implode(',', array_fill(0, count($existingIds), '?'));
    $statement = $database->prepare('SELECT * FROM users WHERE id IN (' . $placeholders . ') ORDER BY id');
    $statement->execute($existingIds);
    $existingUsersAfter = $statement->fetchAll();
}

$check($finalIntegrity === ['ok'], 'disposable database integrity_check remains ok');
$check($finalForeignKeyCheck === $initialForeignKeyCheck, 'test run introduces no foreign-key violation change');
$check($finalLedger === $initialLedger, 'HTTP test does not alter the migration ledger');
$check($existingUsersAfter === $initialUsers, 'HTTP test leaves every pre-existing account byte-for-byte unchanged');
foreach ($initialCounts as $table => $count) {
    if ($table === 'users') {
        continue;
    }
    $check(($finalCounts[$table] ?? null) === $count, "HTTP test leaves {$table} row count unchanged");
}
$check(
    ($finalCounts['users'] ?? null) === ($initialCounts['users'] ?? 0) + 4,
    'HTTP test retains exactly four explicitly documented test-only accounts'
);
foreach ($accounts as $context => $account) {
    $lookup = $database->prepare('SELECT role, account_status, password FROM users WHERE id = ?');
    $lookup->execute([$account['id']]);
    $actual = $lookup->fetch();
    $check(
        is_array($actual)
            && $actual['role'] === $account['role']
            && $actual['account_status'] === $account['status']
            && $actual['password'] === $passwordHash,
        "{$context} test fixture role, status, and password hash remain unchanged"
    );
}

clearstatcache(true, $testLog);
$finalLogSize = is_file($testLog) ? filesize($testLog) : 0;
$check(is_int($finalLogSize) && $finalLogSize === $initialLogSize, 'HTTP run adds no production error-log entry');

echo "TEST-ONLY: retained three direct fixture accounts and one registered account in "
    . $canonicalTestDatabase . "\n";
foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}

if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}

echo 'Phase 2A HTTP checks passed: ' . count($passes) . " assertions.\n";
