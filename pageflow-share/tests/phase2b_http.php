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
    || isset($baseParts['user'], $baseParts['pass'])
    || isset($baseParts['query'])
    || isset($baseParts['fragment'])
    || $testDatabase === ''
    || $testLog === ''
    || $testSessionPath === ''
    || $mutationOptIn !== 'phase2b-fixture'
) {
    fwrite(
        STDERR,
        "Set a local 127.0.0.1 PAGEFLOW_BASE_URL and private PAGEFLOW_TEST_DB, "
        . "PAGEFLOW_TEST_LOG, PAGEFLOW_TEST_SESSION_PATH, and "
        . "PAGEFLOW_TEST_DB_MUTABLE=phase2b-fixture.\n"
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
    fwrite(STDERR, "Refusing an active, recovery, observation, repository, linked, or non-private fixture.\n");
    exit(2);
}

$database = new PDO('sqlite:' . $canonicalTestDatabase);
$database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$database->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$database->exec('PRAGMA busy_timeout = 5000');

$hasAccountStatus = (int) $database->query(
    "SELECT COUNT(*) FROM pragma_table_info('users') WHERE name = 'account_status'"
)->fetchColumn() === 1;
$hasMigrationLedger = (int) $database->query(
    "SELECT COUNT(*) FROM sqlite_schema WHERE type = 'table' AND name = 'schema_migrations'"
)->fetchColumn() === 1;
$integrityBefore = $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
if (!$hasAccountStatus || !$hasMigrationLedger || $integrityBefore !== ['ok']) {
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

$tables = array_map(
    'strval',
    $database->query(
        "SELECT name FROM sqlite_schema WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
    )->fetchAll(PDO::FETCH_COLUMN)
);
$requiredTables = ['users', 'branches', 'books', 'buy', 'lend', 'amounts', 'messages', 'news', 'news_comments', 'news_reacts'];
foreach ($requiredTables as $table) {
    if (!in_array($table, $tables, true)) {
        fwrite(STDERR, "The Phase 2B fixture is missing required table {$table}.\n");
        exit(2);
    }
}

$tableRows = static function (PDO $connection, string $table): array {
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
        throw new RuntimeException('Unsafe fixture table identifier.');
    }
    return $connection->query('SELECT * FROM "' . $table . '" ORDER BY rowid')->fetchAll();
};
$tableCounts = static function (PDO $connection) use ($tables): array {
    $counts = [];
    foreach ($tables as $table) {
        $counts[$table] = (int) $connection->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn();
    }
    return $counts;
};

$initialRows = [];
foreach ($tables as $table) {
    $initialRows[$table] = $tableRows($database, $table);
}
$initialCounts = $tableCounts($database);
$initialLedger = $tableRows($database, 'schema_migrations');
$initialForeignKeys = $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
$initialLogSize = is_file($testLog) ? filesize($testLog) : 0;
if (!is_int($initialLogSize)) {
    $initialLogSize = 0;
}

$suffix = substr(hash('sha256', $canonicalTestDatabase . ':phase2b'), 0, 12);
$password = 'Phase2B-current-' . $suffix;
$newPassword = 'Phase2B-updated-' . $suffix;
$passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
if (!is_string($passwordHash)) {
    throw new RuntimeException('Could not hash the disposable account password.');
}

$userColumns = array_map(
    'strval',
    $database->query("SELECT name FROM pragma_table_info('users') ORDER BY cid")->fetchAll(PDO::FETCH_COLUMN)
);
foreach (['name', 'username', 'email', 'password', 'role', 'unique_id', 'account_status'] as $column) {
    if (!in_array($column, $userColumns, true)) {
        fwrite(STDERR, "The Phase 2B fixture users table lacks {$column}.\n");
        exit(2);
    }
}

$insertUser = static function (PDO $connection, array $columns, array $values): int {
    $names = array_keys($values);
    foreach ($names as $name) {
        if (!in_array($name, $columns, true)) {
            unset($values[$name]);
        }
    }
    $names = array_keys($values);
    $statement = $connection->prepare(
        'INSERT INTO users ("' . implode('", "', $names) . '") VALUES ('
        . implode(', ', array_fill(0, count($names), '?')) . ')'
    );
    $statement->execute(array_values($values));
    return (int) $connection->lastInsertId();
};

$testUsername = 'phase2b_user_' . $suffix;
$otherUsername = 'phase2b_other_' . $suffix;
$duplicateCheck = $database->prepare('SELECT COUNT(*) FROM users WHERE username IN (?, ?)');
$duplicateCheck->execute([$testUsername, $otherUsername]);
$existingTestUsers = (int) $duplicateCheck->fetchColumn();
$duplicateCheck->closeCursor();
unset($duplicateCheck);
if ($existingTestUsers !== 0) {
    fwrite(STDERR, "Refusing a reused Phase 2B fixture; create a fresh disposable copy.\n");
    exit(2);
}

$common = [
    'photo' => null,
    'phone' => '555-0100',
    'address' => 'Original test address',
    'password' => $passwordHash,
    'role' => 'user',
    'account_status' => 'active',
    'rating' => 800,
];
$userId = $insertUser($database, $userColumns, $common + [
    'name' => 'Phase Two B Owner',
    'username' => $testUsername,
    'email' => $testUsername . '@example.test',
    'unique_id' => 'P2BO' . strtoupper($suffix),
]);
$otherUserId = $insertUser($database, $userColumns, $common + [
    'name' => 'Phase Two B Other',
    'username' => $otherUsername,
    'email' => $otherUsername . '@example.test',
    'unique_id' => 'P2BX' . strtoupper($suffix),
]);

$branch = $database->query('SELECT name FROM branches WHERE name IS NOT NULL AND name <> "" ORDER BY id LIMIT 1')->fetchColumn();
$book = $database->query('SELECT id, title FROM books ORDER BY id LIMIT 1')->fetch();
$newsRows = $database->query('SELECT id, title FROM news ORDER BY id LIMIT 2')->fetchAll();
if (!is_string($branch) || $branch === '' || !is_array($book) || count($newsRows) < 2) {
    fwrite(STDERR, "The disposable fixture needs a branch, a book, and two news resources.\n");
    exit(2);
}
$bookId = (int) $book['id'];
$newsId = (int) $newsRows[0]['id'];
$otherNewsId = (int) $newsRows[1]['id'];

$ownPayment = 'P2B-OWN-' . strtoupper($suffix);
$foreignPayment = 'P2B-OTHER-' . strtoupper($suffix);
$insertBuy = $database->prepare(
    'INSERT INTO buy (user_id, branch, time, books, method, payment_total, payment_id) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
);
$insertBuy->execute([$userId, $branch, '2026-07-17 00:00:00', $bookId, 'test', 12.34, $ownPayment]);
$ownBuyId = (int) $database->lastInsertId();
$insertBuy->execute([$otherUserId, $branch, '2026-07-17 00:01:00', $bookId, 'test', 56.78, $foreignPayment]);
$foreignBuyId = (int) $database->lastInsertId();

$foreignMessageMarker = 'private-other-message-' . $suffix;
$foreignMessage = $database->prepare(
    'INSERT INTO messages (user_id, user_name, branch, message) VALUES (?, ?, ?, ?)'
);
$foreignMessage->execute([$otherUserId, 'Phase Two B Other', $branch, $foreignMessageMarker]);
$foreignMessageId = (int) $database->lastInsertId();

$foreignReaction = $database->prepare(
    'INSERT INTO news_reacts (news_id, user_id, react_type) VALUES (?, ?, ?)'
);
$foreignReaction->execute([$newsId, $otherUserId, 'down']);
$foreignReactionId = (int) $database->lastInsertId();

$fixtureForeignKeys = $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
$check($fixtureForeignKeys === $initialForeignKeys, 'test setup introduces no foreign-key violation change');

$fetchUser = static function (PDO $connection, int $id): array {
    $statement = $connection->prepare('SELECT * FROM users WHERE id = ?');
    $statement->execute([$id]);
    $row = $statement->fetch();
    if (!is_array($row)) {
        throw new RuntimeException('Disposable test account disappeared.');
    }
    return $row;
};

$forgeSession = static function (string $sessionId, array $user) use ($canonicalSessionPath): void {
    ini_set('session.use_strict_mode', '0');
    ini_set('session.use_cookies', '0');
    session_save_path($canonicalSessionPath);
    session_name('PAGEFLOWSESSID');
    session_id($sessionId);
    if (!session_start()) {
        throw new RuntimeException('Could not create a Phase 2B fixture session.');
    }
    $_SESSION = [
        '_pageflow_authenticated_user' => [
            'id' => (int) $user['id'],
            'role' => (string) $user['role'],
            'account_status' => (string) $user['account_status'],
        ],
        'user_id' => (int) $user['id'],
        'role' => (string) $user['role'],
        'name' => (string) $user['name'],
        'unique_id' => (string) $user['unique_id'],
        'account_status' => (string) $user['account_status'],
    ];
    session_write_close();
    session_id('');
    $sessionFile = $canonicalSessionPath . '/sess_' . $sessionId;
    if (!is_file($sessionFile) || is_link($sessionFile)) {
        throw new RuntimeException('Fixture session was not created safely.');
    }
    chmod($sessionFile, 0600);
};

$userSessionId = 'p2bu' . substr(hash('sha256', $suffix . ':user'), 0, 28);
$otherSessionId = 'p2bx' . substr(hash('sha256', $suffix . ':other'), 0, 28);
$forgeSession($userSessionId, $fetchUser($database, $userId));
$forgeSession($otherSessionId, $fetchUser($database, $otherUserId));
$userCookies = ['PAGEFLOWSESSID' => $userSessionId];
$otherCookies = ['PAGEFLOWSESSID' => $otherSessionId];
$anonymousCookies = [];

/** @return array{status:int,body:string,headers:array<string,list<string>>,location:?string,allow:?string} */
$request = static function (
    array &$cookies,
    string $path,
    string $method = 'GET',
    array $fields = []
) use ($baseUrl): array {
    if (!str_starts_with($path, '/')) {
        throw new InvalidArgumentException('HTTP test paths must be root-relative.');
    }
    $headers = ['Connection: close'];
    if ($cookies !== []) {
        $pairs = [];
        foreach ($cookies as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }
        $headers[] = 'Cookie: ' . implode('; ', $pairs);
    }
    $method = strtoupper($method);
    $options = [
        'method' => $method,
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
        'timeout' => 30,
    ];
    if ($method !== 'GET' && $fields !== []) {
        $options['content'] = http_build_query($fields);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $options['header'] = implode("\r\n", $headers);
    $content = file_get_contents($baseUrl . $path, false, stream_context_create(['http' => $options]));
    $lines = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : [];
    $status = 0;
    $parsed = [];
    foreach ($lines as $line) {
        if ($status === 0 && preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $line, $matches) === 1) {
            $status = (int) $matches[1];
            continue;
        }
        if (!str_contains($line, ':')) {
            continue;
        }
        [$name, $value] = explode(':', $line, 2);
        $name = strtolower(trim($name));
        $value = trim($value);
        $parsed[$name] ??= [];
        $parsed[$name][] = $value;
        if ($name === 'set-cookie' && preg_match('/^([^=;]+)=([^;]*)/', $value, $cookie) === 1) {
            if ($cookie[2] === '' || stripos($value, 'Max-Age=0') !== false) {
                unset($cookies[rawurldecode($cookie[1])]);
            } else {
                $cookies[rawurldecode($cookie[1])] = rawurldecode($cookie[2]);
            }
        }
    }
    return [
        'status' => $status,
        'body' => $content === false ? '' : $content,
        'headers' => $parsed,
        'location' => $parsed['location'][0] ?? null,
        'allow' => $parsed['allow'][0] ?? null,
    ];
};

$inputValue = static function (string $html, string $field): ?string {
    if (preg_match_all('/<input\b[^>]*>/i', $html, $inputs) !== 1 && ($inputs[0] ?? []) === []) {
        return null;
    }
    foreach ($inputs[0] as $input) {
        if (preg_match('/\bname=["\']([^"\']+)["\']/i', $input, $name) !== 1
            || html_entity_decode($name[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $field
        ) {
            continue;
        }
        if (preg_match('/\bvalue=["\']([^"\']*)["\']/i', $input, $value) !== 1) {
            return '';
        }
        return html_entity_decode($value[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return null;
};
$formToken = static function (string $html, string $action) use ($inputValue): ?string {
    preg_match_all('/<form\b[^>]*>(.*?)<\/form>/is', $html, $forms);
    foreach ($forms[1] ?? [] as $form) {
        if ($inputValue($form, 'action') === $action) {
            return $inputValue($form, '_token');
        }
    }
    return null;
};

$rowCount = static function (PDO $connection, string $table, string $where = '1=1', array $values = []): int {
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
        throw new RuntimeException('Unsafe count table.');
    }
    $statement = $connection->prepare('SELECT COUNT(*) FROM "' . $table . '" WHERE ' . $where);
    $statement->execute($values);
    return (int) $statement->fetchColumn();
};
$controlled = static function (array $response) use ($root, $canonicalTestDatabase): bool {
    return $response['status'] > 0
        && preg_match('/Warning|Fatal error|Stack trace|Uncaught\s+/i', $response['body']) !== 1
        && !str_contains($response['body'], $root)
        && !str_contains($response['body'], $canonicalTestDatabase);
};

// Central authorization and method boundaries.
$anonymousProfile = $request($anonymousCookies, '/profile.php');
$check($anonymousProfile['status'] === 302 && $anonymousProfile['location'] === 'login.php', 'anonymous profile request redirects to login');
$anonymousReceipt = $request($anonymousCookies, '/receipt.php?payment_id=' . rawurlencode($ownPayment));
$check($anonymousReceipt['status'] === 302 && $anonymousReceipt['location'] === 'login.php', 'anonymous receipt request redirects without disclosing existence');

$messagesBeforeAnonymous = $rowCount($database, 'messages');
$anonymousContact = $request($anonymousCookies, '/contact.php', 'POST', [
    'action' => 'contact.send', 'branch' => $branch, 'message' => 'anonymous probe',
]);
$check($anonymousContact['status'] === 403 && $controlled($anonymousContact), 'anonymous contact mutation is denied with a controlled 403');
$check($rowCount($database, 'messages') === $messagesBeforeAnonymous, 'anonymous contact denial writes no message');
$commentsBeforeAnonymous = $rowCount($database, 'news_comments');
$anonymousNews = $request($anonymousCookies, '/news.php', 'POST', [
    'action' => 'news.comment', 'news_id' => $newsId, 'comment' => 'anonymous probe',
]);
$check($anonymousNews['status'] === 403 && $controlled($anonymousNews), 'anonymous news mutation is denied with a controlled 403');
$check($rowCount($database, 'news_comments') === $commentsBeforeAnonymous, 'anonymous news denial writes no comment');

$userBeforeProfileGet = $fetchUser($database, $userId);
$profileGet = $request($userCookies, '/profile.php');
$check($profileGet['status'] === 200 && $controlled($profileGet), 'authenticated profile GET renders cleanly');
$check(isset($profileGet['headers']['cache-control']) && str_contains(implode(',', $profileGet['headers']['cache-control']), 'no-store'), 'profile GET sends no-store');
$check($fetchUser($database, $userId) === $userBeforeProfileGet, 'profile GET is byte-for-byte read-only for the account');
$profilePost = $request($userCookies, '/profile.php', 'POST', ['name' => 'must not write']);
$check($profilePost['status'] === 405 && $profilePost['allow'] === 'GET', 'profile POST returns 405 with Allow: GET');
$check($fetchUser($database, $userId) === $userBeforeProfileGet, 'profile POST compatibility denial writes nothing');
$statementPost = $request($userCookies, '/statement.php', 'POST', ['amount' => '999999']);
$check($statementPost['status'] === 405 && $statementPost['allow'] === 'GET', 'statement POST returns 405 with Allow: GET');

// Profile and password actions: separate tokens, separate fields, PRG, replay rejection.
$editor = $request($userCookies, '/profile_update.php');
$profileToken = $formToken($editor['body'], 'profile');
$passwordToken = $formToken($editor['body'], 'password');
$check($editor['status'] === 200 && $controlled($editor), 'profile editor GET renders cleanly');
$check(is_string($profileToken) && strlen($profileToken) === 43, 'profile form exposes a high-entropy action token');
$check(is_string($passwordToken) && strlen($passwordToken) === 43 && $passwordToken !== $profileToken, 'password form uses a different action token');
$check(!str_contains($editor['body'], $password) && !str_contains($editor['body'], $passwordHash), 'profile editor exposes no current password or password hash');

$missingProfileToken = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'profile', 'name' => 'No token', 'phone' => '', 'address' => '',
]);
$check($missingProfileToken['status'] === 403, 'profile action rejects a missing CSRF token');
$check($fetchUser($database, $userId) === $userBeforeProfileGet, 'missing profile token writes no account field');
$wrongProfileToken = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'profile', '_token' => $passwordToken, 'name' => 'Wrong token', 'phone' => '', 'address' => '',
]);
$check($wrongProfileToken['status'] === 403, 'profile action rejects a password-intent token');

$invalidProfile = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'profile', '_token' => $profileToken, 'name' => '', 'phone' => '555-0199', 'address' => '<script>old-input-probe</script>',
]);
$check($invalidProfile['status'] === 303 && $invalidProfile['location'] === 'profile_update.php', 'invalid profile input follows 303 PRG');
$replayedInvalidProfile = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'profile', '_token' => $profileToken, 'name' => 'Replay', 'phone' => '', 'address' => '',
]);
$check($replayedInvalidProfile['status'] === 403, 'profile validation token cannot be replayed');
$invalidProfilePage = $request($userCookies, '/profile_update.php');
$check(str_contains($invalidProfilePage['body'], '555-0199'), 'profile PRG preserves a safe non-secret field');
$check(!str_contains($invalidProfilePage['body'], '<script>old-input-probe</script>') && str_contains($invalidProfilePage['body'], '&lt;script&gt;old-input-probe&lt;/script&gt;'), 'profile PRG escapes preserved markup');

$profileToken = $formToken($invalidProfilePage['body'], 'profile');
$profilePayload = '<img src=x onerror=phase2b-profile>';
$beforeProfileWrite = $fetchUser($database, $userId);
$validProfile = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'profile', '_token' => $profileToken, 'name' => $profilePayload, 'phone' => '555-0200', 'address' => 'Updated address',
    'password' => 'must-be-ignored', 'role' => 'admin', 'account_status' => 'disabled',
]);
$check($validProfile['status'] === 303 && $validProfile['location'] === 'profile_update.php', 'valid profile update follows 303 PRG');
$afterProfileWrite = $fetchUser($database, $userId);
$check(
    $afterProfileWrite['name'] === $profilePayload
        && $afterProfileWrite['phone'] === '555-0200'
        && $afterProfileWrite['address'] === 'Updated address',
    'profile action updates exactly name, phone, and address'
);
$unchangedProfileKeys = array_diff(array_keys($beforeProfileWrite), ['name', 'phone', 'address']);
$profileIsolation = true;
foreach ($unchangedProfileKeys as $key) {
    $profileIsolation = $profileIsolation && $afterProfileWrite[$key] === $beforeProfileWrite[$key];
}
$check($profileIsolation, 'profile action preserves password, role, status, rating, media, and account identity');
$profileReplay = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'profile', '_token' => $profileToken, 'name' => 'second mutation', 'phone' => '', 'address' => '',
]);
$check($profileReplay['status'] === 403 && $fetchUser($database, $userId) === $afterProfileWrite, 'successful profile token replay is rejected without a second write');
$escapedProfile = $request($userCookies, '/profile.php');
$check(!str_contains($escapedProfile['body'], $profilePayload) && str_contains($escapedProfile['body'], '&lt;img src=x onerror=phase2b-profile&gt;'), 'stored profile markup is escaped on output');
$check($fetchUser($database, $userId) === $afterProfileWrite, 'profile rendering remains read-only after an update');

$editor = $request($userCookies, '/profile_update.php');
$passwordToken = $formToken($editor['body'], 'password');
$beforeInvalidPassword = $fetchUser($database, $userId);
$invalidPassword = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'password', '_token' => $passwordToken,
    'current_password' => $password, 'new_password' => $newPassword, 'confirm_password' => $newPassword . '-mismatch',
    'name' => '', 'phone' => '', 'address' => '',
]);
$check($invalidPassword['status'] === 303 && $invalidPassword['location'] === 'profile_update.php', 'invalid password action follows 303 PRG');
$check($fetchUser($database, $userId) === $beforeInvalidPassword, 'invalid password action preserves every profile and password field');
$passwordReplay = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'password', '_token' => $passwordToken,
    'current_password' => $password, 'new_password' => $newPassword, 'confirm_password' => $newPassword,
]);
$check($passwordReplay['status'] === 403, 'password validation token cannot be replayed');
$passwordErrorPage = $request($userCookies, '/profile_update.php');
$check(!str_contains($passwordErrorPage['body'], $password) && !str_contains($passwordErrorPage['body'], $newPassword), 'password PRG never reflects submitted secrets');

$passwordToken = $formToken($passwordErrorPage['body'], 'password');
$beforePasswordWrite = $fetchUser($database, $userId);
$validPassword = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'password', '_token' => $passwordToken,
    'current_password' => $password, 'new_password' => $newPassword, 'confirm_password' => $newPassword,
    'name' => '', 'phone' => '', 'address' => '', 'role' => 'admin',
]);
$check($validPassword['status'] === 303 && $validPassword['location'] === 'profile_update.php', 'valid password update follows 303 PRG');
$afterPasswordWrite = $fetchUser($database, $userId);
$check(password_verify($newPassword, (string) $afterPasswordWrite['password']), 'password action stores a verifiable replacement hash');
$passwordIsolation = true;
foreach (array_diff(array_keys($beforePasswordWrite), ['password']) as $key) {
    $passwordIsolation = $passwordIsolation && $afterPasswordWrite[$key] === $beforePasswordWrite[$key];
}
$check($passwordIsolation, 'password action preserves every non-password profile field');
$validPasswordReplay = $request($userCookies, '/profile_update.php', 'POST', [
    'action' => 'password', '_token' => $passwordToken,
    'current_password' => $password, 'new_password' => 'Another-password-123', 'confirm_password' => 'Another-password-123',
]);
$check($validPasswordReplay['status'] === 403 && $fetchUser($database, $userId) === $afterPasswordWrite, 'successful password token replay cannot change the replacement hash');

$amountsBeforeObsolete = $rowCount($database, 'amounts');
$obsoleteGet = $request($userCookies, '/update_profile.php?amount=999999&update_profile=1');
$check($obsoleteGet['status'] === 302 && $obsoleteGet['location'] === 'profile_update.php', 'obsolete profile GET redirects to the canonical editor');
$obsoletePost = $request($userCookies, '/update_profile.php', 'POST', ['amount' => '999999', 'update_profile' => '1']);
$check($obsoletePost['status'] === 405 && $obsoletePost['allow'] === 'GET', 'obsolete profile POST is a non-writing 405');
$check($rowCount($database, 'amounts') === $amountsBeforeObsolete, 'obsolete self-credit probes create no amount row');

// Receipt ownership and uniform non-enumeration behavior.
$ownReceipt = $request($userCookies, '/receipt.php?payment_id=' . rawurlencode($ownPayment));
$check($ownReceipt['status'] === 200 && $controlled($ownReceipt), 'owner can render their receipt');
$check(str_contains($ownReceipt['body'], $ownPayment) && str_contains($ownReceipt['body'], (string) $book['title']), 'owned receipt renders its reference and book');
$check(!str_contains($ownReceipt['body'], $passwordHash) && !str_contains($ownReceipt['body'], $newPassword), 'receipt filters authentication secrets');
$foreignReceipt = $request($userCookies, '/receipt.php?payment_id=' . rawurlencode($foreignPayment));
$missingReceipt = $request($userCookies, '/receipt.php');
$malformedReceipt = $request($userCookies, '/receipt.php?payment_id%5B0%5D=invalid');
$check($foreignReceipt['status'] === 404 && $missingReceipt['status'] === 404 && $malformedReceipt['status'] === 404, 'foreign, missing, and malformed receipt references all return 404');
$check($foreignReceipt['body'] === $missingReceipt['body'] && $missingReceipt['body'] === $malformedReceipt['body'], 'receipt denial bodies are uniform and non-enumerating');
$check(!str_contains($foreignReceipt['body'], $foreignPayment), 'foreign receipt denial leaks no payment reference');
$otherOwnReceipt = $request($otherCookies, '/receipt.php?payment_id=' . rawurlencode($foreignPayment));
$check($otherOwnReceipt['status'] === 200, 'the actual owner can render the same receipt');
$receiptPost = $request($userCookies, '/receipt.php', 'POST', ['payment_id' => $ownPayment]);
$check($receiptPost['status'] === 405 && $receiptPost['allow'] === 'GET', 'receipt POST returns 405 with Allow: GET');

// Contact ownership, validation, escaping, and duplicate-token rejection.
$contactPage = $request($userCookies, '/contact.php');
$contactToken = $formToken($contactPage['body'], 'contact.send');
$check($contactPage['status'] === 200 && is_string($contactToken) && strlen($contactToken) === 43, 'authenticated contact page exposes its action token');
$check(!str_contains($contactPage['body'], $foreignMessageMarker), 'contact inbox does not expose another user message');
$messagesBeforeInvalid = $rowCount($database, 'messages');
$invalidContact = $request($userCookies, '/contact.php', 'POST', [
    'action' => 'contact.send', '_token' => $contactToken, 'branch' => 'not-a-real-branch',
    'message' => '<script>contact-validation-probe</script>',
]);
$check($invalidContact['status'] === 303 && $invalidContact['location'] === 'contact.php', 'invalid contact input follows 303 PRG');
$check($rowCount($database, 'messages') === $messagesBeforeInvalid, 'invalid contact input creates no message');
$contactErrorPage = $request($userCookies, '/contact.php');
$check(!str_contains($contactErrorPage['body'], '<script>contact-validation-probe</script>') && str_contains($contactErrorPage['body'], '&lt;script&gt;contact-validation-probe&lt;/script&gt;'), 'contact PRG escapes preserved message input');

$contactToken = $formToken($contactErrorPage['body'], 'contact.send');
$contactPayload = '<img src=x onerror=phase2b-contact>';
$messagesBeforeValid = $rowCount($database, 'messages');
$validContact = $request($userCookies, '/contact.php', 'POST', [
    'action' => 'contact.send', '_token' => $contactToken, 'branch' => $branch, 'message' => $contactPayload,
    'user_id' => $otherUserId, 'user_name' => 'Forged Other', 'admin_id' => $otherUserId,
]);
$check($validContact['status'] === 303 && $validContact['location'] === 'contact.php', 'valid contact submission follows 303 PRG');
$contactRow = $database->query('SELECT * FROM messages ORDER BY id DESC LIMIT 1')->fetch();
$check(is_array($contactRow) && (int) $contactRow['user_id'] === $userId && $contactRow['user_name'] === $afterPasswordWrite['name'], 'contact ownership and display name come from the reloaded account');
$check(is_array($contactRow) && $contactRow['branch'] === $branch && $contactRow['message'] === $contactPayload, 'contact stores the exact validated branch and message');
$contactMessageId = is_array($contactRow) ? (int) $contactRow['id'] : 0;
$validContactReplay = $request($userCookies, '/contact.php', 'POST', [
    'action' => 'contact.send', '_token' => $contactToken, 'branch' => $branch, 'message' => 'duplicate',
]);
$check($validContactReplay['status'] === 403 && $rowCount($database, 'messages') === $messagesBeforeValid + 1, 'successful contact token replay creates no duplicate');
$contactInbox = $request($userCookies, '/contact.php');
$check(!str_contains($contactInbox['body'], $contactPayload) && str_contains($contactInbox['body'], '&lt;img src=x onerror=phase2b-contact&gt;'), 'contact inbox escapes stored message markup');
$check(!str_contains($contactInbox['body'], $foreignMessageMarker), 'contact inbox remains owner-scoped after mutation');
$otherInbox = $request($otherCookies, '/contact.php');
$check(str_contains($otherInbox['body'], $foreignMessageMarker) && !str_contains($otherInbox['body'], 'phase2b-contact'), 'second user sees only their own contact message');

// News comment/reply ownership, escaping, reaction replacement, and replay behavior.
$newsPage = $request($userCookies, '/news.php?id=' . $newsId);
$commentToken = $formToken($newsPage['body'], 'news.comment');
$reactionToken = $formToken($newsPage['body'], 'news.react');
$check($newsPage['status'] === 200 && is_string($commentToken) && is_string($reactionToken), 'news detail exposes separate comment and reaction tokens');
$check($commentToken !== $reactionToken, 'news comment and reaction tokens are action-separated');
$commentPayload = '<svg onload=phase2b-news>';
$commentsBeforeValid = $rowCount($database, 'news_comments');
$validComment = $request($userCookies, '/news.php', 'POST', [
    'action' => 'news.comment', '_token' => $commentToken, 'news_id' => $newsId, 'comment' => $commentPayload,
]);
$check($validComment['status'] === 303 && $validComment['location'] === 'news.php?id=' . $newsId, 'valid news comment follows resource-local 303 PRG');
$commentRow = $database->query('SELECT * FROM news_comments ORDER BY id DESC LIMIT 1')->fetch();
$check(is_array($commentRow) && (int) $commentRow['news_id'] === $newsId && (int) $commentRow['user_id'] === $userId && $commentRow['comment'] === $commentPayload, 'news comment ownership comes from the authenticated account');
$topCommentId = is_array($commentRow) ? (int) $commentRow['id'] : 0;
$commentReplay = $request($userCookies, '/news.php', 'POST', [
    'action' => 'news.comment', '_token' => $commentToken, 'news_id' => $newsId, 'comment' => 'duplicate',
]);
$check($commentReplay['status'] === 403 && $rowCount($database, 'news_comments') === $commentsBeforeValid + 1, 'successful comment token replay creates no duplicate');
$newsAfterComment = $request($userCookies, '/news.php?id=' . $newsId);
$check(!str_contains($newsAfterComment['body'], $commentPayload) && str_contains($newsAfterComment['body'], '&lt;svg onload=phase2b-news&gt;'), 'news detail escapes stored comment markup');

$commentToken = $formToken($newsAfterComment['body'], 'news.comment');
$validReply = $request($userCookies, '/news.php', 'POST', [
    'action' => 'news.comment', '_token' => $commentToken, 'news_id' => $newsId,
    'parent_id' => $topCommentId, 'comment' => 'valid reply ' . $suffix,
]);
$check($validReply['status'] === 303, 'reply to a top-level comment follows 303 PRG');
$replyRow = $database->query('SELECT * FROM news_comments ORDER BY id DESC LIMIT 1')->fetch();
$check(is_array($replyRow) && (int) $replyRow['parent_id'] === $topCommentId && (int) $replyRow['user_id'] === $userId, 'reply is bound to its parent and authenticated owner');
$replyId = is_array($replyRow) ? (int) $replyRow['id'] : 0;

$otherNewsPage = $request($userCookies, '/news.php?id=' . $otherNewsId);
$otherNewsToken = $formToken($otherNewsPage['body'], 'news.comment');
$commentsBeforeCrossNews = $rowCount($database, 'news_comments');
$crossNewsReply = $request($userCookies, '/news.php', 'POST', [
    'action' => 'news.comment', '_token' => $otherNewsToken, 'news_id' => $otherNewsId,
    'parent_id' => $topCommentId, 'comment' => 'cross-resource reply',
]);
$check($crossNewsReply['status'] === 303 && $rowCount($database, 'news_comments') === $commentsBeforeCrossNews, 'reply cannot cross from one news resource to another');
$otherNewsPage = $request($userCookies, '/news.php?id=' . $newsId);
$nestedToken = $formToken($otherNewsPage['body'], 'news.comment');
$commentsBeforeNested = $rowCount($database, 'news_comments');
$nestedReply = $request($userCookies, '/news.php', 'POST', [
    'action' => 'news.comment', '_token' => $nestedToken, 'news_id' => $newsId,
    'parent_id' => $replyId, 'comment' => 'nested reply',
]);
$check($nestedReply['status'] === 303 && $rowCount($database, 'news_comments') === $commentsBeforeNested, 'reply cannot target another reply');

$newsPage = $request($userCookies, '/news.php?id=' . $newsId);
$reactionToken = $formToken($newsPage['body'], 'news.react');
$upReaction = $request($userCookies, '/news.php', 'POST', [
    'action' => 'news.react', '_token' => $reactionToken, 'news_id' => $newsId,
    'react_type' => 'up', 'user_id' => $otherUserId,
]);
$check($upReaction['status'] === 303, 'valid up reaction follows 303 PRG');
$reactionQuery = $database->prepare('SELECT react_type FROM news_reacts WHERE news_id = ? AND user_id = ?');
$reactionQuery->execute([$newsId, $userId]);
$check($reactionQuery->fetchAll(PDO::FETCH_COLUMN) === ['up'], 'reaction is unique and owned by the authenticated user');
$reactionReplay = $request($userCookies, '/news.php', 'POST', [
    'action' => 'news.react', '_token' => $reactionToken, 'news_id' => $newsId, 'react_type' => 'down',
]);
$reactionQuery->execute([$newsId, $userId]);
$check($reactionReplay['status'] === 403 && $reactionQuery->fetchAll(PDO::FETCH_COLUMN) === ['up'], 'reaction token replay cannot alter the existing reaction');

$newsPage = $request($userCookies, '/news.php?id=' . $newsId);
$reactionToken = $formToken($newsPage['body'], 'news.react');
$downReaction = $request($userCookies, '/news.php', 'POST', [
    'action' => 'news.react', '_token' => $reactionToken, 'news_id' => $newsId, 'react_type' => 'down',
]);
$reactionQuery->execute([$newsId, $userId]);
$check($downReaction['status'] === 303 && $reactionQuery->fetchAll(PDO::FETCH_COLUMN) === ['down'], 'reaction replacement leaves exactly one down reaction');
$foreignReactionQuery = $database->prepare('SELECT react_type FROM news_reacts WHERE id = ? AND user_id = ?');
$foreignReactionQuery->execute([$foreignReactionId, $otherUserId]);
$foreignReactionState = $foreignReactionQuery->fetchColumn();
$foreignReactionQuery->closeCursor();
$check($foreignReactionState === 'down', 'reaction replacement preserves another user reaction');

$newsPage = $request($userCookies, '/news.php?id=' . $newsId);
$reactionToken = $formToken($newsPage['body'], 'news.react');
$removeReaction = $request($userCookies, '/news.php', 'POST', [
    'action' => 'news.react', '_token' => $reactionToken, 'news_id' => $newsId, 'react_type' => 'remove',
]);
$check($removeReaction['status'] === 303 && $rowCount($database, 'news_reacts', 'news_id = ? AND user_id = ?', [$newsId, $userId]) === 0, 'reaction removal deletes only the authenticated tuple');
$foreignReactionQuery->execute([$foreignReactionId, $otherUserId]);
$foreignReactionState = $foreignReactionQuery->fetchColumn();
$foreignReactionQuery->closeCursor();
$check($foreignReactionState === 'down', 'reaction removal still preserves another user reaction');

// Obsolete standalone book mutation paths are inert.
$buyBeforeBook = $rowCount($database, 'buy');
$lendBeforeBook = $rowCount($database, 'lend');
$booksBeforeBook = $rowCount($database, 'books');
$bookDeleteGet = $request($userCookies, '/book.php?id=' . $bookId . '&delete=1');
$check($bookDeleteGet['status'] === 302 && $bookDeleteGet['location'] === 'books.php', 'legacy book delete GET redirects without mutation');
foreach (['buy', 'lend', 'delete'] as $legacyAction) {
    $legacyPost = $request($userCookies, '/book.php', 'POST', ['action' => $legacyAction, 'book_id' => $bookId]);
    $check($legacyPost['status'] === 405 && $legacyPost['allow'] === 'GET', "legacy book {$legacyAction} POST returns non-writing 405");
}
$check(
    $rowCount($database, 'buy') === $buyBeforeBook
        && $rowCount($database, 'lend') === $lendBeforeBook
        && $rowCount($database, 'books') === $booksBeforeBook,
    'legacy book delete, buy, and lend probes change no catalogue or transaction row'
);

// Database-backed account status is reloaded on every protected request.
$disable = $database->prepare("UPDATE users SET account_status = 'disabled' WHERE id = ?");
$disable->execute([$userId]);
$disabledProfile = $request($userCookies, '/profile.php');
$check($disabledProfile['status'] === 302 && $disabledProfile['location'] === 'login.php', 'account-status change is enforced on the next protected request');
$check(!str_contains($disabledProfile['body'], $profilePayload), 'disabled-account denial renders no private profile content');

// Final audit: legacy rows and all unrelated tables are preserved exactly.
$finalIntegrity = $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
$finalForeignKeys = $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
$finalLedger = $tableRows($database, 'schema_migrations');
$check($finalIntegrity === ['ok'], 'disposable database integrity_check remains ok');
$check($finalForeignKeys === $initialForeignKeys, 'Phase 2B run introduces no foreign-key violation change');
$check($finalLedger === $initialLedger, 'Phase 2B run leaves the migration ledger unchanged');

$touchedTables = ['users', 'buy', 'messages', 'news_comments', 'news_reacts'];
foreach ($tables as $table) {
    if (in_array($table, $touchedTables, true)) {
        $initialById = [];
        foreach ($initialRows[$table] as $row) {
            if (array_key_exists('id', $row)) {
                $initialById[(int) $row['id']] = $row;
            }
        }
        $preserved = true;
        foreach ($initialById as $id => $expected) {
            $statement = $database->prepare('SELECT * FROM "' . $table . '" WHERE id = ?');
            $statement->execute([$id]);
            $preserved = $preserved && $statement->fetch() === $expected;
        }
        $check($preserved, "Phase 2B preserves every pre-existing {$table} row byte-for-byte");
        continue;
    }
    $check($tableRows($database, $table) === $initialRows[$table], "Phase 2B leaves unrelated {$table} rows unchanged");
}

$check($rowCount($database, 'users') === ($initialCounts['users'] ?? 0) + 2, 'fixture retains exactly two documented test accounts');
$check($rowCount($database, 'buy') === ($initialCounts['buy'] ?? 0) + 2, 'fixture retains exactly two documented receipt rows');
$check($rowCount($database, 'messages') === ($initialCounts['messages'] ?? 0) + 2, 'fixture retains one owner and one foreign contact row');
$check($rowCount($database, 'news_comments') === ($initialCounts['news_comments'] ?? 0) + 2, 'fixture retains exactly one comment and one valid reply');
$check($rowCount($database, 'news_reacts') === ($initialCounts['news_reacts'] ?? 0) + 1, 'fixture retains only the documented foreign reaction row');
$check($ownBuyId > 0 && $foreignBuyId > 0 && $foreignMessageId > 0 && $contactMessageId > 0, 'all retained test-owned fixture identifiers were recorded');

clearstatcache(true, $testLog);
$finalLogSize = is_file($testLog) ? filesize($testLog) : 0;
$check(is_int($finalLogSize) && $finalLogSize === $initialLogSize, 'Phase 2B HTTP run adds no production error-log entry');

echo "TEST-ONLY: retained Phase 2B fixture rows in {$canonicalTestDatabase}\n";
foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}
if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}
echo 'Phase 2B HTTP checks passed: ' . count($passes) . " assertions.\n";
