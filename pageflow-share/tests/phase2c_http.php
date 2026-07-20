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
    || isset($baseParts['user']) || isset($baseParts['pass'])
    || isset($baseParts['query']) || isset($baseParts['fragment'])
    || $testDatabase === '' || $testLog === '' || $testSessionPath === ''
    || $mutationOptIn !== 'phase2c-fixture'
) {
    fwrite(
        STDERR,
        "Set local PAGEFLOW_BASE_URL on 127.0.0.1, PAGEFLOW_TEST_DB, PAGEFLOW_TEST_LOG, "
        . "PAGEFLOW_TEST_SESSION_PATH, and PAGEFLOW_TEST_DB_MUTABLE=phase2c-fixture.\n"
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
$canonicalLogDirectory = realpath(dirname($testLog));
$databasePermissions = is_file($testDatabase) ? fileperms($testDatabase) : false;

if ($canonicalTestDatabase === false
    || !is_file($canonicalTestDatabase) || is_link($testDatabase)
    || !is_writable($canonicalTestDatabase)
    || str_starts_with($canonicalTestDatabase, $root . '/')
    || $canonicalTestDatabase === $canonicalRepositoryDatabase
    || $canonicalTestDatabase === $verifiedRecoveryDatabase
    || ($configuredActiveDatabase !== false && $canonicalTestDatabase === $configuredActiveDatabase)
    || $databasePermissions === false || (($databasePermissions & 0777) !== 0600)
    || $canonicalSessionPath === false || !is_dir($canonicalSessionPath) || is_link($testSessionPath)
    || str_starts_with($canonicalSessionPath, $root . '/')
    || ($configuredActiveSessionPath !== false && $canonicalSessionPath === $configuredActiveSessionPath)
    || ((fileperms($canonicalSessionPath) ?: 0) & 0777) !== 0700
    || $canonicalLogDirectory === false || str_starts_with($canonicalLogDirectory, $root . '/')
    || ($configuredActiveLog !== false && $canonicalTestLog === $configuredActiveLog)
) {
    fwrite(STDERR, "Refusing a linked, repository, recovery, active, non-private, or missing fixture.\n");
    exit(2);
}

$database = new PDO('sqlite:' . $canonicalTestDatabase, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$database->exec('PRAGMA busy_timeout = 5000');

$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
        return;
    }
    $failures[] = $description;
};

$quoteIdentifier = static function (string $identifier): string {
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
        throw new RuntimeException('Unsafe fixture identifier.');
    }
    return '"' . $identifier . '"';
};

$tables = $database->query(
    "SELECT name FROM sqlite_schema WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
)->fetchAll(PDO::FETCH_COLUMN);
$requiredTables = [
    'amounts', 'audit_events', 'authors', 'book_branches', 'books', 'branches',
    'branch_entries', 'buy', 'lend', 'messages', 'news', 'news_comments',
    'news_reacts', 'schema_migrations', 'users',
];
foreach ($requiredTables as $table) {
    if (!in_array($table, $tables, true)) {
        fwrite(STDERR, "The Phase 2C fixture is missing required table {$table}.\n");
        exit(2);
    }
}

$auditColumns = array_map(
    static fn (array $row): string => (string) $row['name'],
    $database->query('PRAGMA table_info(audit_events)')->fetchAll()
);
$auditIndexes = array_map(
    static fn (array $row): string => (string) $row['name'],
    $database->query('PRAGMA index_list(audit_events)')->fetchAll()
);
sort($auditIndexes, SORT_STRING);
$ledger = $database->query(
    'SELECT migration_id, filename, checksum_sha256 FROM schema_migrations ORDER BY migration_id'
)->fetchAll(PDO::FETCH_NUM);
$integrityBefore = $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
$foreignKeysBefore = $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
$userVersionBefore = (int) $database->query('PRAGMA user_version')->fetchColumn();
if ($auditColumns !== [
    'id', 'occurred_at_utc', 'actor_user_id', 'action', 'resource_type', 'resource_id', 'metadata_json',
] || $auditIndexes !== [
    'audit_events_action_time_idx', 'audit_events_actor_time_idx', 'audit_events_resource_idx',
] || (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() !== 0
    || count($ledger) !== 2
    || ($ledger[1][0] ?? null) !== '20260717110500'
    || ($ledger[1][1] ?? null) !== '20260717110500_audit_events.sql'
    || $integrityBefore !== ['ok']
) {
    fwrite(STDERR, "The disposable database must be a fresh, exactly migrated Phase 2C fixture.\n");
    exit(2);
}

$rowsForTable = static function (PDO $connection, string $table) use ($quoteIdentifier): array {
    $rows = $connection->query('SELECT * FROM ' . $quoteIdentifier($table))->fetchAll(PDO::FETCH_ASSOC);
    $encoded = array_map(
        static fn (array $row): string => json_encode(
            $row,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION
        ),
        $rows
    );
    sort($encoded, SORT_STRING);
    return $encoded;
};

$originalRows = [];
foreach ($tables as $table) {
    $originalRows[(string) $table] = $rowsForTable($database, (string) $table);
}

$databaseDigest = static function (PDO $connection) use ($tables, $rowsForTable): string {
    $manifest = [];
    foreach ($tables as $table) {
        $manifest[(string) $table] = $rowsForTable($connection, (string) $table);
    }
    return hash('sha256', json_encode(
        $manifest,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    ));
};

$rowCount = static function (PDO $connection, string $table, string $where = '', array $parameters = []) use ($quoteIdentifier): int {
    $sql = 'SELECT COUNT(*) FROM ' . $quoteIdentifier($table) . ($where === '' ? '' : ' WHERE ' . $where);
    $statement = $connection->prepare($sql);
    $statement->execute($parameters);
    $count = (int) $statement->fetchColumn();
    $statement->closeCursor();
    return $count;
};

$initialLogSize = is_file($testLog) ? filesize($testLog) : 0;
if (!is_int($initialLogSize)) {
    $initialLogSize = 0;
}

/**
 * @param array<string, string> $cookies
 * @param array<string, mixed> $fields
 * @param list<string> $extraHeaders
 * @return array{status:int,body:string,headers:array<string,list<string>>,location:?string,allow:?string}
 */
$request = static function (
    array &$cookies,
    string $path,
    string $method = 'GET',
    array $fields = [],
    array $extraHeaders = []
) use ($baseUrl): array {
    if (!str_starts_with($path, '/')) {
        throw new InvalidArgumentException('HTTP test paths must be root-relative.');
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
    $method = strtoupper($method);
    $options = [
        'method' => $method,
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
        'timeout' => 30,
    ];
    if ($method === 'POST') {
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
        ? $http_response_header : [];
    $status = 0;
    $parsed = [];
    foreach ($responseLines as $line) {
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
        if ($name !== 'set-cookie') {
            continue;
        }
        $pair = explode(';', $value, 2)[0];
        if (!str_contains($pair, '=')) {
            continue;
        }
        [$cookieName, $cookieValue] = explode('=', $pair, 2);
        $cookieName = rawurldecode(trim($cookieName));
        $cookieValue = rawurldecode(trim($cookieValue));
        if ($cookieValue === '' || strtolower($cookieValue) === 'deleted'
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
        'headers' => $parsed,
        'location' => $parsed['location'][0] ?? null,
        'allow' => $parsed['allow'][0] ?? null,
    ];
};

$controlled = static function (array $response) use ($root, $canonicalTestDatabase): bool {
    return $response['status'] > 0
        && preg_match('/Warning|Fatal error|Stack trace|Uncaught\s+/i', $response['body']) !== 1
        && !str_contains($response['body'], $root)
        && !str_contains($response['body'], $canonicalTestDatabase);
};

$firstToken = static function (string $html): ?string {
    if (preg_match(
        '/<input\b(?=[^>]*\bname=["\']_token["\'])(?=[^>]*\bvalue=["\']([^"\']+)["\'])[^>]*>/i',
        $html,
        $matches
    ) !== 1) {
        return null;
    }
    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
};

$hiddenInputValue = static function (string $html, string $name): ?string {
    $quotedName = preg_quote($name, '/');
    if (preg_match(
        '/<input\b(?=[^>]*\bname=["\']' . $quotedName . '["\'])'
        . '(?=[^>]*\bvalue=["\']([^"\']*)["\'])[^>]*>/i',
        $html,
        $matches
    ) !== 1) {
        return null;
    }
    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
};

$renderedFormToken = static function (
    string $html,
    string $action,
    ?string $resourceField = null,
    int|string|null $resourceId = null
) use ($hiddenInputValue): ?string {
    if (preg_match_all('/<form\b[^>]*>(.*?)<\/form>/is', $html, $forms) === false) {
        return null;
    }
    foreach ($forms[1] as $form) {
        if ($hiddenInputValue($form, 'action') !== $action) {
            continue;
        }
        if ($resourceField !== null
            && $hiddenInputValue($form, $resourceField) !== (string) $resourceId
        ) {
            continue;
        }
        $token = $hiddenInputValue($form, '_token');
        if (is_string($token) && strlen($token) === 43) {
            return $token;
        }
    }
    return null;
};

$csrfForIntent = static function (array $cookies, string $intent) use ($canonicalSessionPath): string {
    $sessionId = $cookies['PAGEFLOWSESSID'] ?? null;
    if (!is_string($sessionId) || preg_match('/^[A-Za-z0-9,-]{16,128}$/D', $sessionId) !== 1) {
        throw new RuntimeException('The administrator session cookie is unavailable.');
    }
    $sessionFile = $canonicalSessionPath . '/sess_' . $sessionId;
    $serialized = is_file($sessionFile) && !is_link($sessionFile)
        ? file_get_contents($sessionFile) : false;
    if (!is_string($serialized)
        || preg_match('/_pageflow_csrf_secret\|s:\d+:"([A-Za-z0-9_-]+)";/', $serialized, $matches) !== 1
    ) {
        throw new RuntimeException('The fixture CSRF secret is unavailable.');
    }
    $encoded = $matches[1];
    $padding = (4 - strlen($encoded) % 4) % 4;
    $secret = base64_decode(strtr($encoded, '-_', '+/') . str_repeat('=', $padding), true);
    if (!is_string($secret) || strlen($secret) !== 32) {
        throw new RuntimeException('The fixture CSRF secret is invalid.');
    }
    return rtrim(strtr(base64_encode(hash_hmac('sha256', $intent, $secret, true)), '+/', '-_'), '=');
};

$tokenFromRenderedForm = static function (
    array &$cookies,
    string $path,
    string $action,
    string $intent,
    ?string $resourceField,
    int|string|null $resourceId,
    string $description
) use ($request, $renderedFormToken, $csrfForIntent, $controlled, $check): string {
    $page = $request($cookies, $path);
    $token = $renderedFormToken($page['body'], $action, $resourceField, $resourceId);
    $expected = $csrfForIntent($cookies, $intent);
    $check(
        $page['status'] === 200
            && $controlled($page)
            && is_string($token)
            && hash_equals($expected, $token),
        $description . ' renders the exact hidden action, resource, and bound CSRF token'
    );
    return is_string($token) ? $token : '';
};

$auditId = static function (PDO $connection): int {
    $statement = $connection->query('SELECT COALESCE(MAX(id), 0) FROM audit_events');
    $id = (int) $statement->fetchColumn();
    $statement->closeCursor();
    return $id;
};

$assertAudit = static function (
    int $afterId,
    int $actorId,
    string $action,
    string $resourceType,
    int|string $resourceId,
    string $description
) use ($database, $check): void {
    $statement = $database->prepare('SELECT * FROM audit_events WHERE id > :id ORDER BY id');
    $statement->execute(['id' => $afterId]);
    $events = $statement->fetchAll();
    $statement->closeCursor();
    $event = $events[0] ?? null;
    $validMetadata = false;
    if (is_array($event)) {
        try {
            $metadata = json_decode((string) $event['metadata_json'], true, 16, JSON_THROW_ON_ERROR);
            $validMetadata = is_array($metadata);
        } catch (JsonException) {
            $validMetadata = false;
        }
    }
    $check(
        count($events) === 1
            && is_array($event)
            && (int) $event['actor_user_id'] === $actorId
            && $event['action'] === $action
            && $event['resource_type'] === $resourceType
            && $event['resource_id'] === (string) $resourceId
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', (string) $event['occurred_at_utc']) === 1
            && $validMetadata,
        $description . ' creates exactly one correct UTC audit event'
    );
};

$assertNoWrite = static function (string $beforeDigest, int $beforeAudit, string $description) use (
    $database,
    $databaseDigest,
    $auditId,
    $check
): void {
    $check(
        hash_equals($beforeDigest, $databaseDigest($database)) && $auditId($database) === $beforeAudit,
        $description . ' is atomic and creates no resource or audit write'
    );
};

$checkResponse = static function (
    array $response,
    int $status,
    ?string $location,
    string $description
) use ($check, $controlled): void {
    $check(
        $response['status'] === $status
            && ($location === null || $response['location'] === $location)
            && $controlled($response),
        $description
    );
};

// Test-only identities and a pending message are deliberately retained in the
// disposable fixture. No cleanup DELETE is used by this acceptance suite.
$suffix = bin2hex(random_bytes(7));
$password = 'PhaseTwoC-' . bin2hex(random_bytes(12)) . '-passphrase';
$passwordHash = password_hash($password, PASSWORD_DEFAULT);
if (!is_string($passwordHash)) {
    throw new RuntimeException('Could not hash the Phase 2C fixture password.');
}
$fixtureIdBase = 1700000000 + random_int(0, 900000) * 10;
$accounts = [
    'user' => [
        'id' => $fixtureIdBase,
        'name' => 'Phase 2C User',
        'username' => 'p2cuser' . $suffix,
        'email' => 'p2cuser' . $suffix . '@example.invalid',
        'role' => 'user',
        'unique_id' => 'P2CU' . strtoupper($suffix),
    ],
    'admin' => [
        'id' => $fixtureIdBase + 1,
        'name' => 'Phase 2C Admin',
        'username' => 'p2cadmin' . $suffix,
        'email' => 'p2cadmin' . $suffix . '@example.invalid',
        'role' => 'admin',
        'unique_id' => 'P2CA' . strtoupper($suffix),
    ],
    'other_admin' => [
        'id' => $fixtureIdBase + 2,
        'name' => 'Phase 2C Other Admin',
        'username' => 'p2cother' . $suffix,
        'email' => 'p2cother' . $suffix . '@example.invalid',
        'role' => 'admin',
        'unique_id' => 'P2CO' . strtoupper($suffix),
    ],
];

$branchStatement = $database->query('SELECT id, name FROM branches ORDER BY id LIMIT 1');
$branch = $branchStatement->fetch();
$branchStatement->closeCursor();
if (!is_array($branch) || (int) $branch['id'] < 1 || !is_string($branch['name'])) {
    fwrite(STDERR, "The disposable fixture must contain at least one branch.\n");
    exit(2);
}
$branchId = (int) $branch['id'];
$branchName = (string) $branch['name'];

$database->beginTransaction();
try {
    $insertUser = $database->prepare(
        'INSERT INTO users '
        . '(id, name, username, photo, email, phone, address, password, role, unique_id, account_status, rating) '
        . 'VALUES (:id, :name, :username, :photo, :email, :phone, :address, :password, :role, :unique_id, :status, :rating)'
    );
    foreach ($accounts as $account) {
        $insertUser->execute([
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
            'status' => 'active',
            'rating' => 800,
        ]);
    }
    $insertMessage = $database->prepare(
        'INSERT INTO messages (user_id, user_name, branch, message, replied, read) '
        . 'VALUES (:user_id, :user_name, :branch, :message, 0, 0)'
    );
    $messageMarker = 'phase2c-pending-' . $suffix;
    $insertMessage->execute([
        'user_id' => $accounts['user']['id'],
        'user_name' => $accounts['user']['name'],
        'branch' => $branchName,
        'message' => $messageMarker,
    ]);
    $messageId = (int) $database->lastInsertId();
    $database->commit();
    $insertUser->closeCursor();
    $insertMessage->closeCursor();
} catch (Throwable $exception) {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
    throw $exception;
}

$check(
    $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM) === $foreignKeysBefore,
    'test identity/message setup introduces no foreign-key violation change'
);

$login = static function (array $account) use (
    $request,
    $firstToken,
    $password,
    $check,
    $controlled
): array {
    $cookies = [];
    $page = $request($cookies, '/login.php');
    $token = $firstToken($page['body']);
    $response = $request($cookies, '/login.php', 'POST', [
        '_token' => (string) $token,
        'username' => $account['email'],
        'password' => $password,
    ]);
    $check(
        $page['status'] === 200
            && is_string($token) && strlen($token) === 43
            && $response['status'] === 303
            && $response['location'] === 'index.php'
            && isset($cookies['PAGEFLOWSESSID'])
            && $controlled($response),
        'test-only ' . $account['role'] . ' identity authenticates through the public login contract'
    );
    return $cookies;
};

$userCookies = $login($accounts['user']);
$adminCookies = $login($accounts['admin']);
$otherAdminCookies = $login($accounts['other_admin']);

$administratorGetRoutes = [
    '/admin.php' => 'administrator dashboard',
    '/admin_attendence.php' => 'attendance administration',
    '/admin_authors.php' => 'author administration',
    '/admin_books.php' => 'book administration',
    '/admin_list.php' => 'administrator listing',
    '/admin_messages.php' => 'message administration',
    '/admin_news.php' => 'news administration',
    '/lend.php' => 'lending administration',
    '/sales.php' => 'sales administration',
    '/update_user.php?id=' . $accounts['user']['id'] => 'account editor',
    '/users.php' => 'user administration',
];
$administratorGetDigest = $databaseDigest($database);
$administratorGetAudit = $auditId($database);
$administratorPages = [];
foreach ($administratorGetRoutes as $path => $label) {
    $page = $request($adminCookies, $path);
    $checkResponse($page, 200, null, 'authenticated administrator GET succeeds for ' . $label);
    $administratorPages[$path] = $page['body'];
}
$assertNoWrite(
    $administratorGetDigest,
    $administratorGetAudit,
    'authenticated administrator GET route matrix'
);

$bookIdStatement = $database->query('SELECT id FROM books ORDER BY id');
$fixtureBookIds = array_map('intval', $bookIdStatement->fetchAll(PDO::FETCH_COLUMN));
$bookIdStatement->closeCursor();
$renderedBookIds = [];
preg_match_all(
    '/href=["\']admin_books\.php\?edit=(\d+)["\']/i',
    $administratorPages['/admin_books.php'],
    $renderedBookMatches
);
$renderedBookIds = array_map('intval', $renderedBookMatches[1]);
sort($renderedBookIds, SORT_NUMERIC);
$check(
    $renderedBookIds === $fixtureBookIds,
    'administrator catalogue GET renders the complete deterministic fixture book set'
);

$selectBookIds = static function (string $html, string $name): array {
    $quotedName = preg_quote($name, '/');
    if (preg_match(
        '/<select\b(?=[^>]*\bname=["\']' . $quotedName . '["\'])[^>]*>(.*?)<\/select>/is',
        $html,
        $matches
    ) !== 1) {
        return [];
    }
    preg_match_all('/<option\b[^>]*\bvalue=["\'](\d+)["\'][^>]*>/i', $matches[1], $options);
    $ids = array_map('intval', $options[1]);
    sort($ids, SORT_NUMERIC);
    return $ids;
};
$check(
    $selectBookIds($administratorPages['/lend.php'], 'book_id') === $fixtureBookIds,
    'lending form renders the complete deterministic fixture book choices'
);
$check(
    $selectBookIds($administratorPages['/sales.php'], 'book_ids[]') === $fixtureBookIds,
    'sales form renders the complete deterministic fixture book choices'
);

// Public-boundary authorization and method policy. These requests must not
// reach route-local mutations, regardless of supplied fields.
$adminPolicyPaths = [
    '/admin.php', '/admin_attendence.php', '/admin_authors.php', '/admin_books.php',
    '/admin_branches.php', '/admin_list.php', '/admin_messages.php', '/admin_news.php',
    '/admin_news_edit.php?news_id=1', '/delete_news.php', '/delete_user.php?id=' . $accounts['user']['id'],
    '/edit_author.php?id=1', '/lend.php', '/sales.php',
    '/update_user.php?id=' . $accounts['user']['id'], '/users.php',
];
$policyDigest = $databaseDigest($database);
$policyAudit = $auditId($database);
foreach ($adminPolicyPaths as $path) {
    $anonymousCookies = [];
    $anonymousGet = $request($anonymousCookies, $path);
    $checkResponse($anonymousGet, 302, 'login.php', 'anonymous GET is redirected before ' . $path);

    $anonymousPostCookies = [];
    $anonymousPost = $request($anonymousPostCookies, $path, 'POST', ['action' => 'forbidden.probe']);
    $checkResponse($anonymousPost, 303, 'login.php', 'anonymous POST uses 303 login redirect before ' . $path);

    $userGet = $request($userCookies, $path);
    $checkResponse($userGet, 403, null, 'ordinary user GET is denied before ' . $path);
    $userPost = $request($userCookies, $path, 'POST', ['action' => 'forbidden.probe']);
    $checkResponse($userPost, 403, null, 'ordinary user POST is denied before ' . $path);
}
$assertNoWrite($policyDigest, $policyAudit, 'anonymous/user administrator route-policy matrix');

$getOnlyRoutes = ['/users.php', '/admin_list.php'];
foreach ($getOnlyRoutes as $path) {
    $response = $request($adminCookies, $path, 'POST');
    $check(
        $response['status'] === 405 && $response['allow'] === 'GET' && $controlled($response),
        $path . ' rejects administrator POST with Allow: GET'
    );
}
$getPostRoutes = [
    '/admin_attendence.php', '/admin_authors.php', '/admin_books.php', '/admin_messages.php',
    '/admin_news.php', '/admin_news_edit.php', '/delete_user.php', '/edit_author.php',
    '/lend.php', '/sales.php', '/update_user.php',
];
foreach ($getPostRoutes as $path) {
    $response = $request($adminCookies, $path, 'PUT');
    $check(
        $response['status'] === 405 && $response['allow'] === 'GET, POST' && $controlled($response),
        $path . ' rejects unknown methods with Allow: GET, POST'
    );
}

$shimDigest = $databaseDigest($database);
$shimAudit = $auditId($database);
$branchShim = $request($adminCookies, '/admin_branches.php?delete=1&delete_all=1');
$newsShim = $request($adminCookies, '/delete_news.php?id=1&delete_all=1');
$branchShimPost = $request($adminCookies, '/admin_branches.php', 'POST', ['delete_all' => '1']);
$newsShimPost = $request($adminCookies, '/delete_news.php', 'POST', ['id' => '1']);
$checkResponse($branchShim, 302, 'admin_attendence.php', 'legacy branch route is an inert compatibility redirect');
$checkResponse($newsShim, 302, 'admin_news.php', 'legacy delete-news route is an inert compatibility redirect');
$check(
    $branchShimPost['status'] === 405 && $branchShimPost['allow'] === 'GET'
        && $newsShimPost['status'] === 405 && $newsShimPost['allow'] === 'GET',
    'compatibility shims reject every mutation method with Allow: GET'
);
$assertNoWrite($shimDigest, $shimAudit, 'compatibility shim probes');

// Every mutable route rejects unknown actions before dispatch and rejects a
// malformed CSRF token before validation or SQL.
$invalidContracts = [
    ['/admin_attendence.php', 'attendance.create', []],
    ['/admin_authors.php', 'author.create', []],
    ['/admin_books.php', 'book.create', []],
    ['/admin_messages.php', 'message.reply', ['msg_id' => $messageId]],
    ['/admin_news.php', 'news.create', []],
    ['/admin_news_edit.php', 'news.update', ['news_id' => 1]],
    ['/delete_user.php', 'account.disable', ['id' => $accounts['user']['id']]],
    ['/edit_author.php', 'author.update', ['author_id' => 1]],
    ['/lend.php', 'lend.create', []],
    ['/sales.php', 'sale.create', []],
    ['/update_user.php', 'account.update', ['id' => $accounts['user']['id']]],
];
foreach ($invalidContracts as [$path, $validAction, $ids]) {
    $before = $databaseDigest($database);
    $beforeAudit = $auditId($database);
    $unknown = $request($adminCookies, $path, 'POST', ['action' => 'unknown.action'] + $ids);
    $checkResponse($unknown, 400, null, $path . ' rejects an unknown action');
    $assertNoWrite($before, $beforeAudit, $path . ' unknown-action rejection');

    $before = $databaseDigest($database);
    $beforeAudit = $auditId($database);
    $badToken = $request($adminCookies, $path, 'POST', [
        'action' => $validAction,
        '_token' => str_repeat('x', 43),
    ] + $ids);
    $checkResponse($badToken, 403, null, $path . ' rejects invalid CSRF');
    $assertNoWrite($before, $beforeAudit, $path . ' invalid-CSRF rejection');
}

// Account update: only approved public fields may change, and the administrator
// identity is server-reloaded for the audit event.
$userBeforeStatement = $database->prepare('SELECT * FROM users WHERE id = ?');
$userBeforeStatement->execute([$accounts['user']['id']]);
$userBeforeUpdate = $userBeforeStatement->fetch();
$userBeforeStatement->closeCursor();
$accountUpdateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/update_user.php?id=' . $accounts['user']['id'],
    'account.update',
    'admin.account.update:' . $accounts['user']['id'],
    'id',
    $accounts['user']['id'],
    'account update form'
);
$auditBefore = $auditId($database);
$accountUpdate = $request($adminCookies, '/update_user.php', 'POST', [
    'action' => 'account.update',
    'id' => $accounts['user']['id'],
    '_token' => $accountUpdateToken,
    'name' => 'Phase 2C Updated User',
    'username' => 'p2cupdated' . $suffix,
    'email' => 'p2cupdated' . $suffix . '@example.invalid',
    'phone' => '+880-1700-' . substr($suffix, 0, 6),
    'address' => 'Phase 2C private fixture address',
]);
$checkResponse(
    $accountUpdate,
    303,
    'update_user.php?id=' . $accounts['user']['id'],
    'administrator account update uses 303 PRG'
);
$updatedUserStatement = $database->prepare('SELECT * FROM users WHERE id = ?');
$updatedUserStatement->execute([$accounts['user']['id']]);
$updatedUser = $updatedUserStatement->fetch();
$updatedUserStatement->closeCursor();
$check(
    is_array($userBeforeUpdate) && is_array($updatedUser)
        && $updatedUser['name'] === 'Phase 2C Updated User'
        && $updatedUser['username'] === 'p2cupdated' . $suffix
        && $updatedUser['email'] === 'p2cupdated' . $suffix . '@example.invalid'
        && $updatedUser['phone'] === '+880-1700-' . substr($suffix, 0, 6)
        && $updatedUser['address'] === 'Phase 2C private fixture address'
        && $updatedUser['password'] === $userBeforeUpdate['password']
        && $updatedUser['role'] === 'user'
        && $updatedUser['account_status'] === 'active'
        && $updatedUser['unique_id'] === $userBeforeUpdate['unique_id']
        && $updatedUser['photo'] === $userBeforeUpdate['photo']
        && (int) $updatedUser['rating'] === (int) $userBeforeUpdate['rating'],
    'administrator account update changes only allow-listed public fields'
);
$assertAudit(
    $auditBefore,
    $accounts['admin']['id'],
    'admin.account.updated',
    'user',
    $accounts['user']['id'],
    'administrator account update'
);

$auditBefore = $auditId($database);
$disableToken = $tokenFromRenderedForm(
    $adminCookies,
    '/users.php',
    'account.disable',
    'admin.account.disable:' . $accounts['user']['id'],
    'id',
    $accounts['user']['id'],
    'account disable form'
);
$disableUser = $request($adminCookies, '/delete_user.php', 'POST', [
    'action' => 'account.disable',
    'id' => $accounts['user']['id'],
    '_token' => $disableToken,
]);
$checkResponse($disableUser, 303, 'users.php', 'administrator disables an account with 303 PRG');
$check(
    $rowCount($database, 'users', 'id = ? AND account_status = ?', [$accounts['user']['id'], 'disabled']) === 1,
    'account disable preserves the user row and records disabled status'
);
$assertAudit(
    $auditBefore,
    $accounts['admin']['id'],
    'admin.account.disabled',
    'user',
    $accounts['user']['id'],
    'administrator account disable'
);

$replayDigest = $databaseDigest($database);
$replayAudit = $auditId($database);
$disableReplay = $request($adminCookies, '/delete_user.php', 'POST', [
    'action' => 'account.disable', 'id' => $accounts['user']['id'], '_token' => $disableToken,
]);
$checkResponse($disableReplay, 403, null, 'rotated account-status token cannot be replayed');
$assertNoWrite($replayDigest, $replayAudit, 'account-status token replay');

$auditBefore = $auditId($database);
$enableToken = $tokenFromRenderedForm(
    $adminCookies,
    '/users.php',
    'account.enable',
    'admin.account.enable:' . $accounts['user']['id'],
    'id',
    $accounts['user']['id'],
    'account enable form'
);
$enableUser = $request($adminCookies, '/delete_user.php', 'POST', [
    'action' => 'account.enable',
    'id' => $accounts['user']['id'],
    '_token' => $enableToken,
]);
$checkResponse($enableUser, 303, 'users.php', 'administrator enables an account with 303 PRG');
$check(
    $rowCount($database, 'users', 'id = ? AND account_status = ?', [$accounts['user']['id'], 'active']) === 1,
    'account enable restores active status without recreating the account'
);
$assertAudit(
    $auditBefore,
    $accounts['admin']['id'],
    'admin.account.enabled',
    'user',
    $accounts['user']['id'],
    'administrator account enable'
);

$domainDigest = $databaseDigest($database);
$domainAudit = $auditId($database);
$redundantEnable = $request($adminCookies, '/delete_user.php', 'POST', [
    'action' => 'account.enable',
    'id' => $accounts['user']['id'],
    '_token' => $csrfForIntent($adminCookies, 'admin.account.enable:' . $accounts['user']['id']),
]);
$checkResponse($redundantEnable, 303, 'users.php', 'invalid account-state transition fails through safe PRG');
$assertNoWrite($domainDigest, $domainAudit, 'invalid account-state transition');

// Message reply is resource-bound, single-use, and writes its actor from the
// fresh administrator loaded inside the transaction.
$auditBefore = $auditId($database);
$replyToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_messages.php',
    'message.reply',
    'admin.message.reply:' . $messageId,
    'msg_id',
    $messageId,
    'message reply form'
);
$replyText = 'Phase 2C administrator reply ' . $suffix;
$reply = $request($adminCookies, '/admin_messages.php', 'POST', [
    'action' => 'message.reply',
    'msg_id' => $messageId,
    '_token' => $replyToken,
    'reply' => $replyText,
    'admin_id' => $accounts['other_admin']['id'],
]);
$checkResponse($reply, 303, 'admin_messages.php', 'administrator message reply uses 303 PRG');
$messageQuery = $database->prepare('SELECT * FROM messages WHERE id = ?');
$messageQuery->execute([$messageId]);
$message = $messageQuery->fetch();
$messageQuery->closeCursor();
$check(
    is_array($message)
        && (int) $message['replied'] === 1
        && $message['replied_message'] === $replyText
        && (int) $message['admin_id'] === $accounts['admin']['id'],
    'message reply ignores a client-supplied actor and stores the authenticated administrator'
);
$assertAudit(
    $auditBefore,
    $accounts['admin']['id'],
    'admin.message.replied',
    'message',
    $messageId,
    'administrator message reply'
);
$replyDigest = $databaseDigest($database);
$replyAudit = $auditId($database);
$replyReplay = $request($adminCookies, '/admin_messages.php', 'POST', [
    'action' => 'message.reply', 'msg_id' => $messageId, '_token' => $replyToken, 'reply' => 'replay',
]);
$checkResponse($replyReplay, 403, null, 'rotated message-reply token cannot be replayed');
$assertNoWrite($replyDigest, $replyAudit, 'message-reply token replay');

// Author create/update/delete lifecycle on a test-created resource.
$authorMarker = 'Phase 2C transient author ' . $suffix;
$authorCreateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_authors.php',
    'author.create',
    'admin.author.create',
    null,
    null,
    'author create form'
);
$auditBefore = $auditId($database);
$authorCreate = $request($adminCookies, '/admin_authors.php', 'POST', [
    'action' => 'author.create',
    '_token' => $authorCreateToken,
    'name' => $authorMarker,
    'bio' => 'Transient author biography',
    'gmail' => 'author-' . $suffix . '@example.invalid',
]);
$checkResponse($authorCreate, 303, 'admin_authors.php', 'author create uses 303 PRG');
$authorQuery = $database->prepare('SELECT * FROM authors WHERE name = ?');
$authorQuery->execute([$authorMarker]);
$author = $authorQuery->fetch();
$authorQuery->closeCursor();
$authorId = is_array($author) ? (int) $author['id'] : 0;
$check(
    $authorId > 0
        && is_array($author)
        && $author['gmail'] === 'author-' . $suffix . '@example.invalid'
        && preg_match('/^AU\d{5}$/D', (string) $author['writer_id']) === 1,
    'author create assigns a server-owned identifier and local default media path'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'author.create', 'author', $authorId, 'author create');

$authorUpdateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/edit_author.php?id=' . $authorId,
    'author.update',
    'admin.author.update:' . $authorId,
    'author_id',
    $authorId,
    'author update form and authenticated administrator editor GET'
);
$auditBefore = $auditId($database);
$authorUpdate = $request($adminCookies, '/edit_author.php', 'POST', [
    'action' => 'author.update',
    'author_id' => $authorId,
    '_token' => $authorUpdateToken,
    'name' => $authorMarker . ' updated',
    'bio' => 'Updated transient author biography',
    'gmail' => 'author-updated-' . $suffix . '@example.invalid',
]);
$checkResponse($authorUpdate, 303, 'admin_authors.php', 'author update uses 303 PRG');
$check(
    $rowCount($database, 'authors', 'id = ? AND name = ? AND gmail = ?', [
        $authorId, $authorMarker . ' updated', 'author-updated-' . $suffix . '@example.invalid',
    ]) === 1,
    'author update changes only the selected author'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'author.update', 'author', $authorId, 'author update');

$authorDeleteToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_authors.php',
    'author.delete',
    'admin.author.delete:' . $authorId,
    'author_id',
    $authorId,
    'author delete form'
);
$auditBefore = $auditId($database);
$authorDelete = $request($adminCookies, '/admin_authors.php', 'POST', [
    'action' => 'author.delete',
    'author_id' => $authorId,
    '_token' => $authorDeleteToken,
]);
$checkResponse($authorDelete, 303, 'admin_authors.php', 'individual author delete uses 303 PRG');
$check($rowCount($database, 'authors', 'id = ?', [$authorId]) === 0, 'individual delete removes only the test-created author');
$assertAudit($auditBefore, $accounts['admin']['id'], 'author.delete', 'author', $authorId, 'author delete');

// A retained author is created for the book/inventory workflow.
$catalogueAuthorMarker = 'Phase 2C catalogue author ' . $suffix;
$catalogueAuthorCreateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_authors.php',
    'author.create',
    'admin.author.create',
    null,
    null,
    'catalogue author create form'
);
$auditBefore = $auditId($database);
$catalogueAuthorCreate = $request($adminCookies, '/admin_authors.php', 'POST', [
    'action' => 'author.create',
    '_token' => $catalogueAuthorCreateToken,
    'name' => $catalogueAuthorMarker,
    'bio' => 'Retained test-only author for transactional workflows',
    'gmail' => 'catalogue-author-' . $suffix . '@example.invalid',
]);
$checkResponse($catalogueAuthorCreate, 303, 'admin_authors.php', 'catalogue author create uses 303 PRG');
$authorQuery->execute([$catalogueAuthorMarker]);
$catalogueAuthor = $authorQuery->fetch();
$authorQuery->closeCursor();
$catalogueAuthorId = is_array($catalogueAuthor) ? (int) $catalogueAuthor['id'] : 0;
$check($catalogueAuthorId > 0, 'book workflow has a test-created author resource');
$assertAudit(
    $auditBefore,
    $accounts['admin']['id'],
    'author.create',
    'author',
    $catalogueAuthorId,
    'catalogue author create'
);

// News lifecycle and publisher ownership policy.
$newsMarker = 'Phase 2C transient news ' . $suffix;
$newsCreateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_news.php',
    'news.create',
    'admin.news.create',
    null,
    null,
    'news create form'
);
$auditBefore = $auditId($database);
$newsCreate = $request($adminCookies, '/admin_news.php', 'POST', [
    'action' => 'news.create',
    '_token' => $newsCreateToken,
    'title' => $newsMarker,
    'writer' => 'Phase 2C Admin',
    'content' => 'Transient news content for an individual delete test.',
]);
$check(
    $newsCreate['status'] === 303
        && is_string($newsCreate['location'])
        && str_starts_with($newsCreate['location'], 'admin_news.php?news_id=')
        && $controlled($newsCreate),
    'news create uses resource-local 303 PRG'
);
$newsQuery = $database->prepare('SELECT * FROM news WHERE title = ?');
$newsQuery->execute([$newsMarker]);
$news = $newsQuery->fetch();
$newsQuery->closeCursor();
$newsId = is_array($news) ? (int) $news['id'] : 0;
$check(
    $newsId > 0
        && is_array($news)
        && (int) $news['admin_id'] === $accounts['admin']['id']
        && preg_match('/^NNN\d{6}$/D', (string) $news['news_id']) === 1,
    'news publisher and public identifier come from server-owned state'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'news.create', 'news', $newsId, 'news create');

$newsUpdateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_news_edit.php?news_id=' . $newsId,
    'news.update',
    'admin.news.update:' . $newsId,
    'news_id',
    $newsId,
    'news update form and authenticated administrator editor GET'
);
$auditBefore = $auditId($database);
$newsUpdate = $request($adminCookies, '/admin_news_edit.php', 'POST', [
    'action' => 'news.update',
    'news_id' => $newsId,
    '_token' => $newsUpdateToken,
    'title' => $newsMarker . ' updated',
    'writer' => 'Phase 2C Admin Updated',
    'content' => 'Updated transient news content.',
]);
$checkResponse(
    $newsUpdate,
    303,
    'admin_news.php?news_id=' . $newsId,
    'news update uses resource-local 303 PRG'
);
$check(
    $rowCount($database, 'news', 'id = ? AND title = ? AND admin_id = ?', [
        $newsId, $newsMarker . ' updated', $accounts['admin']['id'],
    ]) === 1,
    'news update preserves publisher ownership'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'news.update', 'news', $newsId, 'news update');

$newsDeleteToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_news.php',
    'news.delete',
    'admin.news.delete:' . $newsId,
    'news_id',
    $newsId,
    'news delete form'
);
$auditBefore = $auditId($database);
$newsDelete = $request($adminCookies, '/admin_news.php', 'POST', [
    'action' => 'news.delete',
    'news_id' => $newsId,
    '_token' => $newsDeleteToken,
]);
$checkResponse($newsDelete, 303, 'admin_news.php', 'individual news delete uses 303 PRG');
$check($rowCount($database, 'news', 'id = ?', [$newsId]) === 0, 'individual delete removes only the test-created news item');
$assertAudit($auditBefore, $accounts['admin']['id'], 'news.delete', 'news', $newsId, 'news delete');

$foreignNewsMarker = 'Phase 2C other publisher ' . $suffix;
$foreignNewsCreateToken = $tokenFromRenderedForm(
    $otherAdminCookies,
    '/admin_news.php',
    'news.create',
    'admin.news.create',
    null,
    null,
    'second-administrator news create form'
);
$auditBefore = $auditId($database);
$foreignNewsCreate = $request($otherAdminCookies, '/admin_news.php', 'POST', [
    'action' => 'news.create',
    '_token' => $foreignNewsCreateToken,
    'title' => $foreignNewsMarker,
    'writer' => 'Phase 2C Other Admin',
    'content' => 'Ownership boundary test.',
]);
$check(
    $foreignNewsCreate['status'] === 303
        && is_string($foreignNewsCreate['location'])
        && str_starts_with($foreignNewsCreate['location'], 'admin_news.php?news_id='),
    'second administrator can publish an independently owned news item'
);
$newsQuery->execute([$foreignNewsMarker]);
$foreignNews = $newsQuery->fetch();
$newsQuery->closeCursor();
$foreignNewsId = is_array($foreignNews) ? (int) $foreignNews['id'] : 0;
$assertAudit(
    $auditBefore,
    $accounts['other_admin']['id'],
    'news.create',
    'news',
    $foreignNewsId,
    'second-administrator news create'
);

$foreignGetDigest = $databaseDigest($database);
$foreignGetAudit = $auditId($database);
$foreignEditGet = $request($adminCookies, '/admin_news_edit.php?news_id=' . $foreignNewsId);
$checkResponse($foreignEditGet, 403, null, 'non-publisher administrator cannot open another publisher news editor');
$assertNoWrite($foreignGetDigest, $foreignGetAudit, 'foreign-publisher editor denial');

$foreignWriteDigest = $databaseDigest($database);
$foreignWriteAudit = $auditId($database);
$foreignUpdate = $request($adminCookies, '/admin_news_edit.php', 'POST', [
    'action' => 'news.update',
    'news_id' => $foreignNewsId,
    '_token' => $csrfForIntent($adminCookies, 'admin.news.update:' . $foreignNewsId),
    'title' => 'forbidden overwrite',
    'writer' => 'forbidden overwrite',
    'content' => 'forbidden overwrite',
]);
$checkResponse($foreignUpdate, 403, null, 'non-publisher administrator cannot update another publisher news item');
$assertNoWrite($foreignWriteDigest, $foreignWriteAudit, 'foreign-publisher news update denial');

$foreignNewsDeleteToken = $tokenFromRenderedForm(
    $otherAdminCookies,
    '/admin_news.php',
    'news.delete',
    'admin.news.delete:' . $foreignNewsId,
    'news_id',
    $foreignNewsId,
    'second-administrator owned news delete form'
);
$auditBefore = $auditId($database);
$foreignDelete = $request($otherAdminCookies, '/admin_news.php', 'POST', [
    'action' => 'news.delete',
    'news_id' => $foreignNewsId,
    '_token' => $foreignNewsDeleteToken,
]);
$checkResponse($foreignDelete, 303, 'admin_news.php', 'publishing administrator can individually delete owned news');
$check($rowCount($database, 'news', 'id = ?', [$foreignNewsId]) === 0, 'owned news delete removes the intended test resource');
$assertAudit(
    $auditBefore,
    $accounts['other_admin']['id'],
    'news.delete',
    'news',
    $foreignNewsId,
    'second-administrator news delete'
);

// Book lifecycle on a deletable resource.
$bookPayload = static function (
    string $title,
    int $authorId,
    int $branchId,
    string $description,
    string $price,
    string $stock
): array {
    return [
        'title' => $title,
        'type' => 'new',
        'new_type' => 'Phase 2C Test Type',
        'author_id' => $authorId,
        'description' => $description,
        'price' => $price,
        'stock' => $stock,
        'branch_ids' => [(string) $branchId],
        'branch_stock' => [(string) $branchId => $stock],
        'pdf_available' => '1',
    ];
};

$transientBookTitle = 'Phase 2C transient book ' . $suffix;
$bookCreateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_books.php',
    'book.create',
    'admin.book.create',
    null,
    null,
    'book create form'
);
$auditBefore = $auditId($database);
$bookCreate = $request($adminCookies, '/admin_books.php', 'POST', [
    'action' => 'book.create',
    '_token' => $bookCreateToken,
] + $bookPayload($transientBookTitle, $catalogueAuthorId, $branchId, 'Transient book', '12.50', '3'));
$checkResponse($bookCreate, 303, 'admin_books.php', 'book create uses 303 PRG');
$bookQuery = $database->prepare('SELECT * FROM books WHERE title = ?');
$bookQuery->execute([$transientBookTitle]);
$transientBook = $bookQuery->fetch();
$bookQuery->closeCursor();
$transientBookId = is_array($transientBook) ? (int) $transientBook['id'] : 0;
$check(
    $transientBookId > 0
        && is_array($transientBook)
        && $transientBook['cover'] === ''
        && $transientBook['pdf_type'] === 'yes'
        && $rowCount($database, 'book_branches', 'book_id = ? AND branch_id = ? AND amount = ?', [
            $transientBookId, $branchId, 3,
        ]) === 1,
    'book create records server-owned cover state and validated branch inventory'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'book.create', 'book', $transientBookId, 'book create');

$bookUpdateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_books.php?edit=' . $transientBookId,
    'book.update',
    'admin.book.update:' . $transientBookId,
    'book_id',
    $transientBookId,
    'book update form and authenticated administrator editor GET'
);
$auditBefore = $auditId($database);
$bookUpdate = $request($adminCookies, '/admin_books.php', 'POST', [
    'action' => 'book.update',
    'book_id' => $transientBookId,
    '_token' => $bookUpdateToken,
] + $bookPayload($transientBookTitle . ' updated', $catalogueAuthorId, $branchId, 'Updated book', '15.75', '4'));
$checkResponse($bookUpdate, 303, 'admin_books.php', 'book update uses 303 PRG');
$check(
    $rowCount($database, 'books', 'id = ? AND title = ? AND price = ?', [
        $transientBookId, $transientBookTitle . ' updated', 15.75,
    ]) === 1
        && $rowCount($database, 'book_branches', 'book_id = ? AND branch_id = ? AND amount = ?', [
            $transientBookId, $branchId, 4,
        ]) === 1,
    'book update atomically replaces only the selected inventory tuple'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'book.update', 'book', $transientBookId, 'book update');

$bookDeleteToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_books.php',
    'book.delete',
    'admin.book.delete:' . $transientBookId,
    'book_id',
    $transientBookId,
    'book delete form'
);
$auditBefore = $auditId($database);
$bookDelete = $request($adminCookies, '/admin_books.php', 'POST', [
    'action' => 'book.delete',
    'book_id' => $transientBookId,
    '_token' => $bookDeleteToken,
]);
$checkResponse($bookDelete, 303, 'admin_books.php', 'individual book delete uses 303 PRG');
$check(
    $rowCount($database, 'books', 'id = ?', [$transientBookId]) === 0
        && $rowCount($database, 'book_branches', 'book_id = ?', [$transientBookId]) === 0,
    'individual book delete removes only the test book and its inventory rows'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'book.delete', 'book', $transientBookId, 'book delete');

// Retained book used by lending and sale workflows.
$workflowBookTitle = 'Phase 2C workflow book ' . $suffix;
$workflowBookCreateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_books.php',
    'book.create',
    'admin.book.create',
    null,
    null,
    'workflow book create form'
);
$auditBefore = $auditId($database);
$workflowBookCreate = $request($adminCookies, '/admin_books.php', 'POST', [
    'action' => 'book.create',
    '_token' => $workflowBookCreateToken,
] + $bookPayload($workflowBookTitle, $catalogueAuthorId, $branchId, 'Retained workflow book', '21.40', '8'));
$checkResponse($workflowBookCreate, 303, 'admin_books.php', 'workflow book create uses 303 PRG');
$bookQuery->execute([$workflowBookTitle]);
$workflowBook = $bookQuery->fetch();
$bookQuery->closeCursor();
$workflowBookId = is_array($workflowBook) ? (int) $workflowBook['id'] : 0;
$check($workflowBookId > 0, 'transactional workflows have a test-created book resource');
$assertAudit(
    $auditBefore,
    $accounts['admin']['id'],
    'book.create',
    'book',
    $workflowBookId,
    'workflow book create'
);

// Lending create/update lifecycle.
$lendCreateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/lend.php',
    'lend.create',
    'admin.lend.create',
    null,
    null,
    'lending create form'
);
$auditBefore = $auditId($database);
$lendCreate = $request($adminCookies, '/lend.php', 'POST', [
    'action' => 'lend.create',
    '_token' => $lendCreateToken,
    'user_id' => $accounts['user']['id'],
    'branch_id' => $branchId,
    'book_id' => $workflowBookId,
    'received_time' => '2026-07-17',
    'return_time' => '2026-07-31',
    'status' => 'lent',
]);
$checkResponse($lendCreate, 303, 'lend.php', 'lending create uses 303 PRG');
$lendQuery = $database->prepare(
    'SELECT * FROM lend WHERE user_id = ? AND branch_id = ? AND book_id = ? ORDER BY id DESC LIMIT 1'
);
$lendQuery->execute([$accounts['user']['id'], $branchId, $workflowBookId]);
$lend = $lendQuery->fetch();
$lendQuery->closeCursor();
$lendId = is_array($lend) ? (int) $lend['id'] : 0;
$check(
    $lendId > 0
        && is_array($lend)
        && $lend['received_time'] === '2026-07-17'
        && $lend['return_time'] === '2026-07-31'
        && $lend['status'] === 'lent',
    'lending create binds the selected active user, branch and book'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'lend.create', 'lend', $lendId, 'lending create');

$lendUpdateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/lend.php?edit=' . $lendId,
    'lend.update',
    'admin.lend.update:' . $lendId,
    'lend_id',
    $lendId,
    'lending update form and authenticated administrator editor GET'
);
$auditBefore = $auditId($database);
$lendUpdate = $request($adminCookies, '/lend.php', 'POST', [
    'action' => 'lend.update',
    'lend_id' => $lendId,
    '_token' => $lendUpdateToken,
    'user_id' => $accounts['user']['id'],
    'branch_id' => $branchId,
    'book_id' => $workflowBookId,
    'received_time' => '2026-07-17',
    'return_time' => '2026-07-29',
    'status' => 'returned',
]);
$checkResponse($lendUpdate, 303, 'lend.php', 'lending update uses 303 PRG');
$check(
    $rowCount($database, 'lend', 'id = ? AND return_time = ? AND status = ?', [
        $lendId, '2026-07-29', 'returned',
    ]) === 1,
    'lending update changes only the selected test record'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'lend.update', 'lend', $lendId, 'lending update');

// Sales total and actor are calculated server-side from selected resources.
$paymentId = 'P2C-' . strtoupper($suffix);
$saleCreateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/sales.php',
    'sale.create',
    'admin.sale.create',
    null,
    null,
    'sale create form'
);
$auditBefore = $auditId($database);
$saleCreate = $request($adminCookies, '/sales.php', 'POST', [
    'action' => 'sale.create',
    '_token' => $saleCreateToken,
    'user_id' => $accounts['user']['id'],
    'branch_id' => $branchId,
    'book_ids' => [(string) $workflowBookId],
    'method' => 'test-card',
    'payment_id' => $paymentId,
    'payment_total' => '0.01',
    'date' => '2026-07-17',
    'time' => '11:35:00',
    'admin_id' => $accounts['other_admin']['id'],
]);
$checkResponse($saleCreate, 303, 'sales.php', 'sale create uses 303 PRG');
$saleQuery = $database->prepare('SELECT * FROM buy WHERE payment_id = ? ORDER BY id');
$saleQuery->execute([$paymentId]);
$sales = $saleQuery->fetchAll();
$saleQuery->closeCursor();
$check(
    count($sales) === 1
        && (int) $sales[0]['user_id'] === $accounts['user']['id']
        && (int) $sales[0]['branch_id'] === $branchId
        && (string) $sales[0]['books'] === (string) $workflowBookId
        && abs((float) $sales[0]['payment_total'] - 21.40) < 0.0001,
    'sale ignores client total/actor fields and recalculates payment from the selected book'
);
$assertAudit($auditBefore, $accounts['admin']['id'], 'sale.create', 'sale', $paymentId, 'sale create');

// Attendance create/update/delete lifecycle and preserved reward side effect.
$ratingBeforeAttendance = (int) $database->query(
    'SELECT rating FROM users WHERE id = ' . (int) $accounts['user']['id']
)->fetchColumn();
$attendanceCreateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_attendence.php',
    'attendance.create',
    'admin.attendance.create',
    null,
    null,
    'attendance create form'
);
$auditBefore = $auditId($database);
$attendanceCreate = $request($adminCookies, '/admin_attendence.php', 'POST', [
    'action' => 'attendance.create',
    '_token' => $attendanceCreateToken,
    'user_id' => $accounts['user']['id'],
    'branch_id' => $branchId,
    'date' => '2026-07-17',
    'entry_time' => '09:10:00',
    'leave_time' => '17:05:00',
]);
$checkResponse($attendanceCreate, 303, 'admin_attendence.php', 'attendance create uses 303 PRG');
$attendanceQuery = $database->prepare(
    'SELECT * FROM branch_entries WHERE user_id = ? AND branch_id = ? AND date = ? '
    . 'ORDER BY id DESC LIMIT 1'
);
$attendanceQuery->execute([$accounts['user']['id'], $branchId, '2026-07-17']);
$attendance = $attendanceQuery->fetch();
$attendanceQuery->closeCursor();
$attendanceId = is_array($attendance) ? (int) $attendance['id'] : 0;
$ratingAfterAttendance = (int) $database->query(
    'SELECT rating FROM users WHERE id = ' . (int) $accounts['user']['id']
)->fetchColumn();
$check(
    $attendanceId > 0
        && is_array($attendance)
        && $attendance['entry_time'] === '09:10:00'
        && $ratingAfterAttendance === $ratingBeforeAttendance + 2,
    'attendance create records the test resource and reward in one transaction'
);
$assertAudit(
    $auditBefore,
    $accounts['admin']['id'],
    'attendance.create',
    'attendance',
    $attendanceId,
    'attendance create'
);

$attendanceUpdateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_attendence.php',
    'attendance.update',
    'admin.attendance.update:' . $attendanceId,
    'attendance_id',
    $attendanceId,
    'attendance update form'
);
$auditBefore = $auditId($database);
$attendanceUpdate = $request($adminCookies, '/admin_attendence.php', 'POST', [
    'action' => 'attendance.update',
    'attendance_id' => $attendanceId,
    '_token' => $attendanceUpdateToken,
    'user_id' => $accounts['user']['id'],
    'branch_id' => $branchId,
    'date' => '2026-07-18',
    'entry_time' => '10:00:00',
    'leave_time' => '18:00:00',
]);
$checkResponse($attendanceUpdate, 303, 'admin_attendence.php', 'attendance update uses 303 PRG');
$check(
    $rowCount($database, 'branch_entries', 'id = ? AND date = ? AND entry_time = ? AND leave_time = ?', [
        $attendanceId, '2026-07-18', '10:00:00', '18:00:00',
    ]) === 1,
    'attendance update changes only the selected test record'
);
$assertAudit(
    $auditBefore,
    $accounts['admin']['id'],
    'attendance.update',
    'attendance',
    $attendanceId,
    'attendance update'
);

$attendanceDeleteToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_attendence.php',
    'attendance.delete',
    'admin.attendance.delete:' . $attendanceId,
    'attendance_id',
    $attendanceId,
    'attendance delete form'
);
$auditBefore = $auditId($database);
$attendanceDelete = $request($adminCookies, '/admin_attendence.php', 'POST', [
    'action' => 'attendance.delete',
    'attendance_id' => $attendanceId,
    '_token' => $attendanceDeleteToken,
]);
$checkResponse($attendanceDelete, 303, 'admin_attendence.php', 'individual attendance delete uses 303 PRG');
$check(
    $rowCount($database, 'branch_entries', 'id = ?', [$attendanceId]) === 0
        && (int) $database->query(
            'SELECT rating FROM users WHERE id = ' . (int) $accounts['user']['id']
        )->fetchColumn() === $ratingAfterAttendance,
    'individual attendance delete removes only the test entry without reversing historical reward'
);
$assertAudit(
    $auditBefore,
    $accounts['admin']['id'],
    'attendance.delete',
    'attendance',
    $attendanceId,
    'attendance delete'
);

// Domain failures happen inside the transaction and therefore roll back both
// resource and audit writes. The workflow book now has history and cannot be
// deleted; its author remains referenced.
$historyBookDigest = $databaseDigest($database);
$historyBookAudit = $auditId($database);
$historyBookDeleteToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_books.php',
    'book.delete',
    'admin.book.delete:' . $workflowBookId,
    'book_id',
    $workflowBookId,
    'history-protected book delete form'
);
$historyBookDelete = $request($adminCookies, '/admin_books.php', 'POST', [
    'action' => 'book.delete',
    'book_id' => $workflowBookId,
    '_token' => $historyBookDeleteToken,
]);
$checkResponse($historyBookDelete, 303, 'admin_books.php', 'book with lending/sales history fails through safe PRG');
$assertNoWrite($historyBookDigest, $historyBookAudit, 'book-history delete rejection');

$referencedAuthorDigest = $databaseDigest($database);
$referencedAuthorAudit = $auditId($database);
$referencedAuthorDelete = $request($adminCookies, '/admin_authors.php', 'POST', [
    'action' => 'author.delete',
    'author_id' => $catalogueAuthorId,
    '_token' => $csrfForIntent($adminCookies, 'admin.author.delete:' . $catalogueAuthorId),
]);
$checkResponse($referencedAuthorDelete, 303, 'admin_authors.php', 'referenced author delete fails through safe PRG');
$assertNoWrite($referencedAuthorDigest, $referencedAuthorAudit, 'referenced-author delete rejection');

$missingLendDigest = $databaseDigest($database);
$missingLendAudit = $auditId($database);
$missingLendId = 2147483647;
$missingLendUpdate = $request($adminCookies, '/lend.php', 'POST', [
    'action' => 'lend.update',
    'lend_id' => $missingLendId,
    '_token' => $csrfForIntent($adminCookies, 'admin.lend.update:' . $missingLendId),
    'user_id' => $accounts['user']['id'],
    'branch_id' => $branchId,
    'book_id' => $workflowBookId,
    'received_time' => '2026-07-17',
    'return_time' => '2026-07-20',
    'status' => 'lent',
]);
$checkResponse($missingLendUpdate, 303, 'lend.php', 'missing lending resource fails through safe PRG');
$assertNoWrite($missingLendDigest, $missingLendAudit, 'missing-lending update rejection');

$invalidBookDigest = $databaseDigest($database);
$invalidBookAudit = $auditId($database);
$invalidBookCreateToken = $tokenFromRenderedForm(
    $adminCookies,
    '/admin_books.php',
    'book.create',
    'admin.book.create',
    null,
    null,
    'invalid-resource book create form'
);
$invalidBook = $request($adminCookies, '/admin_books.php', 'POST', [
    'action' => 'book.create',
    '_token' => $invalidBookCreateToken,
] + $bookPayload('Invalid author probe ' . $suffix, 2147483647, $branchId, 'invalid', '1.00', '1'));
$checkResponse($invalidBook, 303, 'admin_books.php', 'invalid book resource fails through safe PRG');
$assertNoWrite($invalidBookDigest, $invalidBookAudit, 'invalid-book resource rejection');

// Final database, audit, preservation, and log invariants.
$events = $database->query('SELECT * FROM audit_events ORDER BY id')->fetchAll();
$check(count($events) === 23, 'Phase 2C HTTP workflow retains exactly 23 successful audit events');
$check(
    $rowCount(
        $database,
        'audit_events',
        "metadata_json LIKE '%password%' OR metadata_json LIKE '%secret%' "
        . "OR metadata_json LIKE '%token%' OR metadata_json LIKE '%credential%' OR metadata_json LIKE '%hash%'"
    ) === 0,
    'audit metadata contains no credential, token, hash, password, or secret key material'
);
$check(
    $rowCount($database, 'audit_events', 'actor_user_id = ?', [$accounts['admin']['id']]) === 21
        && $rowCount($database, 'audit_events', 'actor_user_id = ?', [$accounts['other_admin']['id']]) === 2,
    'audit actor distribution matches the two authenticated administrator workflows'
);

$finalIntegrity = $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
$finalForeignKeys = $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
$finalUserVersion = (int) $database->query('PRAGMA user_version')->fetchColumn();
$finalLedger = $database->query(
    'SELECT migration_id, filename, checksum_sha256 FROM schema_migrations ORDER BY migration_id'
)->fetchAll(PDO::FETCH_NUM);
$check($finalIntegrity === ['ok'], 'disposable Phase 2C database integrity_check remains ok');
$check($finalForeignKeys === $foreignKeysBefore, 'Phase 2C HTTP run introduces no foreign-key violation change');
$check($finalUserVersion === $userVersionBefore, 'Phase 2C HTTP run leaves PRAGMA user_version unchanged');
$check($finalLedger === $ledger, 'Phase 2C HTTP run leaves the ordered migration ledger unchanged');

foreach ($originalRows as $table => $beforeRows) {
    $afterCounts = array_count_values($rowsForTable($database, $table));
    $preserved = true;
    foreach ($beforeRows as $row) {
        if (($afterCounts[$row] ?? 0) < 1) {
            $preserved = false;
            break;
        }
        $afterCounts[$row]--;
    }
    $check($preserved, 'Phase 2C preserves every pre-existing ' . $table . ' row byte-for-byte');
}

$check(
    $rowCount($database, 'users', 'id IN (?, ?, ?)', [
        $accounts['user']['id'], $accounts['admin']['id'], $accounts['other_admin']['id'],
    ]) === 3
        && $rowCount($database, 'messages', 'id = ?', [$messageId]) === 1
        && $rowCount($database, 'authors', 'id = ?', [$catalogueAuthorId]) === 1
        && $rowCount($database, 'books', 'id = ?', [$workflowBookId]) === 1
        && $rowCount($database, 'lend', 'id = ?', [$lendId]) === 1
        && $rowCount($database, 'buy', 'payment_id = ?', [$paymentId]) === 1,
    'documented test-only account, message, catalogue, lending, and sale fixtures are retained'
);

$finalLogSize = is_file($testLog) ? filesize($testLog) : 0;
$check(is_int($finalLogSize) && $finalLogSize === $initialLogSize, 'Phase 2C HTTP run adds no production error-log entry');

echo "TEST-ONLY: retained Phase 2C fixture rows in {$canonicalTestDatabase}\n";
foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}
if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}
echo 'Phase 2C HTTP checks passed: ' . count($passes) . " assertions.\n";
