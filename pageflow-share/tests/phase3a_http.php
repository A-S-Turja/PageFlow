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
    || $mutationOptIn !== 'phase3a-fixture'
) {
    fwrite(
        STDERR,
        "Set local PAGEFLOW_BASE_URL on 127.0.0.1, PAGEFLOW_TEST_DB, PAGEFLOW_TEST_LOG, "
        . "PAGEFLOW_TEST_SESSION_PATH, and PAGEFLOW_TEST_DB_MUTABLE=phase3a-fixture.\n"
    );
    exit(2);
}

$canonicalTestDatabase = realpath($testDatabase);
$canonicalSessionPath = realpath($testSessionPath);
$canonicalRepositoryDatabase = realpath($root . '/db/nn_library.sqlite');
$verifiedRecoveryDatabase = realpath(
    '/home/shezad/PageFlow-backups/nn_library-20260717T061303Z.sqlite'
);
$localConfiguration = require $root . '/config/pageflow.local.php';
$configuredActiveDatabase = realpath((string) ($localConfiguration['database_path'] ?? ''));
$configuredActiveSessionPath = realpath((string) ($localConfiguration['session_path'] ?? ''));
$configuredActiveLog = realpath((string) ($localConfiguration['error_log_path'] ?? ''));
$canonicalTestLog = is_file($testLog) ? realpath($testLog) : false;
$canonicalLogDirectory = realpath(dirname($testLog));
$databasePermissions = is_file($testDatabase) ? fileperms($testDatabase) : false;

if ($canonicalTestDatabase === false
    || !is_file($canonicalTestDatabase)
    || is_link($testDatabase)
    || !is_writable($canonicalTestDatabase)
    || str_starts_with($canonicalTestDatabase, $root . '/')
    || $canonicalTestDatabase === $canonicalRepositoryDatabase
    || $canonicalTestDatabase === $verifiedRecoveryDatabase
    || ($configuredActiveDatabase !== false && $canonicalTestDatabase === $configuredActiveDatabase)
    || $databasePermissions === false
    || (($databasePermissions & 0777) !== 0600)
    || $canonicalSessionPath === false
    || !is_dir($canonicalSessionPath)
    || is_link($testSessionPath)
    || str_starts_with($canonicalSessionPath, $root . '/')
    || ($configuredActiveSessionPath !== false && $canonicalSessionPath === $configuredActiveSessionPath)
    || ((fileperms($canonicalSessionPath) ?: 0) & 0777) !== 0700
    || $canonicalLogDirectory === false
    || str_starts_with($canonicalLogDirectory, $root . '/')
    || (is_file($testLog) && is_link($testLog))
    || ($configuredActiveLog !== false && $canonicalTestLog === $configuredActiveLog)
) {
    fwrite(
        STDERR,
        "Refusing a linked, repository, recovery, active, non-private, or missing fixture.\n"
    );
    exit(2);
}

$database = new PDO('sqlite:' . $canonicalTestDatabase, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$database->exec('PRAGMA busy_timeout = 5000');
$database->exec('PRAGMA foreign_keys = ON');

$tables = $database->query(
    "SELECT name FROM sqlite_schema WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
)->fetchAll(PDO::FETCH_COLUMN);
$requiredTables = [
    'account_identity_claims',
    'admin_invitations',
    'audit_events',
    'schema_migrations',
    'users',
];
$userColumns = array_map(
    static fn (array $column): string => (string) $column['name'],
    $database->query('PRAGMA table_info(users)')->fetchAll()
);
$migrationPath = $root . '/database/migrations/20260717120000_identity_admin_invitations.sql';
$migrationChecksum = hash_file('sha256', $migrationPath);
$migrationStatement = $database->prepare(
    'SELECT filename, checksum_sha256 FROM schema_migrations WHERE migration_id = :migration_id'
);
$migrationStatement->execute(['migration_id' => '20260717120000']);
$migrationLedgerRow = $migrationStatement->fetch();
$migrationStatement->closeCursor();
$integrityBefore = $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);

if (array_diff($requiredTables, $tables) !== []
    || !in_array('account_status', $userColumns, true)
    || !in_array('auth_version', $userColumns, true)
    || !is_string($migrationChecksum)
    || !is_array($migrationLedgerRow)
    || ($migrationLedgerRow['filename'] ?? null)
        !== '20260717120000_identity_admin_invitations.sql'
    || ($migrationLedgerRow['checksum_sha256'] ?? null) !== $migrationChecksum
    || $integrityBefore !== ['ok']
    || (int) $database->query('PRAGMA foreign_keys')->fetchColumn() !== 1
) {
    fwrite(
        STDERR,
        "The disposable database must have the verified Phase 3A migration applied.\n"
    );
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

$rowCount = static function (
    PDO $connection,
    string $table,
    string $where = '',
    array $parameters = []
): int {
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
        throw new RuntimeException('Unsafe fixture table identifier.');
    }
    $statement = $connection->prepare(
        'SELECT COUNT(*) FROM "' . $table . '"' . ($where === '' ? '' : ' WHERE ' . $where)
    );
    $statement->execute($parameters);
    $count = (int) $statement->fetchColumn();
    $statement->closeCursor();
    return $count;
};

$userById = static function (PDO $connection, int $userId): ?array {
    $statement = $connection->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $userId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    $statement->closeCursor();
    return is_array($row) ? $row : null;
};

$initialUsers = [];
foreach ($database->query('SELECT * FROM users ORDER BY id')->fetchAll() as $row) {
    $initialUsers[(int) $row['id']] = $row;
}
$initialUserCount = count($initialUsers);
$initialClaimCount = $rowCount($database, 'account_identity_claims');
$initialInvitationCount = $rowCount($database, 'admin_invitations');
$initialLedger = $database->query(
    'SELECT * FROM schema_migrations ORDER BY migration_id'
)->fetchAll();
$initialForeignKeyCheck = $database->query(
    'PRAGMA foreign_key_check'
)->fetchAll(PDO::FETCH_NUM);
$initialUserVersion = (int) $database->query('PRAGMA user_version')->fetchColumn();
$initialLogSize = is_file($testLog) ? filesize($testLog) : 0;
if (!is_int($initialLogSize)) {
    $initialLogSize = 0;
}

/**
 * Make a local request without following redirects and maintain an isolated
 * cookie jar for each simulated browser.
 *
 * @param array<string, string> $cookies
 * @param array<string, scalar> $fields
 * @param list<string> $extraHeaders
 * @return array{status:int,body:string,headers:array<string,list<string>>,location:?string,allow:?string,set_cookies:list<string>}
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
        $name = strtolower(trim($name));
        $value = trim($value);
        $parsedHeaders[$name] ??= [];
        $parsedHeaders[$name][] = $value;
        if ($name !== 'set-cookie') {
            continue;
        }

        $setCookies[] = $value;
        $pair = explode(';', $value, 2)[0];
        if (!str_contains($pair, '=')) {
            continue;
        }
        [$cookieName, $cookieValue] = explode('=', $pair, 2);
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

$auditMaximumId = static function (PDO $connection): int {
    return (int) $connection->query('SELECT COALESCE(MAX(id), 0) FROM audit_events')->fetchColumn();
};

$assertStatusAudit = static function (
    int $afterId,
    int $administratorId,
    int $userId,
    string $action,
    string $previousStatus,
    string $newStatus,
    string $description
) use ($database, $check): void {
    $statement = $database->prepare(
        'SELECT * FROM audit_events WHERE id > :after_id ORDER BY id'
    );
    $statement->execute(['after_id' => $afterId]);
    $events = $statement->fetchAll();
    $statement->closeCursor();
    $event = $events[0] ?? null;
    $metadata = null;
    if (is_array($event)) {
        try {
            $metadata = json_decode(
                (string) $event['metadata_json'],
                true,
                16,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            $metadata = null;
        }
    }
    $check(
        count($events) === 1
            && is_array($event)
            && (int) $event['actor_user_id'] === $administratorId
            && $event['action'] === $action
            && $event['resource_type'] === 'user'
            && $event['resource_id'] === (string) $userId
            && is_array($metadata)
            && ($metadata['previous_status'] ?? null) === $previousStatus
            && ($metadata['new_status'] ?? null) === $newStatus,
        $description
    );
};

// Every generated row and session file is deliberately retained in this
// disposable fixture. This suite performs no cleanup DELETE operations.
$suffix = bin2hex(random_bytes(6));
$registeredUsername = 'p3a.user.' . $suffix;
$registeredEmail = 'p3a.user.' . $suffix . '@example.invalid';
$registeredPassword = 'P3a!' . substr($suffix, 0, 8);
$newPassword = 'N3w!' . substr($suffix, 0, 8);
$administratorUsername = 'p3a.admin.' . $suffix;
$administratorEmail = 'p3a.admin.' . $suffix . '@example.invalid';
$administratorPassword = 'Phase3A-admin-' . $suffix;
$administratorHash = password_hash($administratorPassword, PASSWORD_DEFAULT);
if (!is_string($administratorHash)
    || strlen($registeredPassword) !== 12
    || strlen($newPassword) !== 12
) {
    throw new RuntimeException('Could not prepare Phase 3A fixture credentials.');
}

$database->beginTransaction();
try {
    $insertAdministrator = $database->prepare(
        'INSERT INTO users '
        . '(name, username, photo, email, phone, address, password, role, unique_id, '
        . 'account_status, auth_version) VALUES '
        . '(:name, :username, :photo, :email, :phone, :address, :password, :role, '
        . ':unique_id, :account_status, :auth_version)'
    );
    $insertAdministrator->execute([
        'name' => 'Phase 3A HTTP Administrator',
        'username' => $administratorUsername,
        'photo' => 'assets/profiles/1.jpg',
        'email' => $administratorEmail,
        'phone' => '',
        'address' => '',
        'password' => $administratorHash,
        'role' => 'admin',
        'unique_id' => 'P3AA' . strtoupper($suffix),
        'account_status' => 'active',
        'auth_version' => 1,
    ]);
    $administratorId = (int) $database->lastInsertId();

    $insertClaim = $database->prepare(
        'INSERT INTO account_identity_claims '
        . '(identity_type, normalized_value, user_id, claimed_at_utc) '
        . 'VALUES (:identity_type, :normalized_value, :user_id, :claimed_at_utc)'
    );
    foreach (['username' => $administratorUsername, 'email' => $administratorEmail] as $type => $value) {
        $insertClaim->execute([
            'identity_type' => $type,
            'normalized_value' => $value,
            'user_id' => $administratorId,
            'claimed_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }
    $database->commit();
} catch (Throwable $exception) {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
    throw $exception;
}

$check(
    $administratorId > 0
        && $rowCount($database, 'account_identity_claims', 'user_id = :user_id', [
            'user_id' => $administratorId,
        ]) === 2
        && $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM)
            === $initialForeignKeyCheck,
    'test-only administrator setup creates two valid normalized identity claims'
);

$registrationCookies = [];
$registrationPage = $request($registrationCookies, '/register.php');
$registrationToken = $firstToken($registrationPage['body']);
$check(
    $registrationPage['status'] === 200
        && $controlled($registrationPage)
        && is_string($registrationToken)
        && strlen($registrationToken) === 43,
    'public registration renders a CSRF-protected form'
);

$usersBeforeRejectedPolicy = $rowCount($database, 'users');
$claimsBeforeRejectedPolicy = $rowCount($database, 'account_identity_claims');
$rejectedPolicy = $request($registrationCookies, '/register.php', 'POST', [
    '_token' => (string) $registrationToken,
    'name' => 'Rejected Phase 3A Account',
    'username' => 'p3a.rejected.' . $suffix,
    'email' => 'p3a.rejected.' . $suffix . '@example.invalid',
    'phone' => '',
    'address' => '',
    'password' => substr($registeredPassword, 0, 11),
    'confirm' => $registeredPassword,
]);
$checkResponse(
    $rejectedPolicy,
    303,
    'register.php',
    'an 11-byte password with a mismatched confirmation is rejected through PRG'
);
$rejectedPolicyPage = $request($registrationCookies, '/register.php');
$check(
    $rejectedPolicyPage['status'] === 200
        && $controlled($rejectedPolicyPage)
        && str_contains($rejectedPolicyPage['body'], '12')
        && str_contains($rejectedPolicyPage['body'], 'same confirmation')
        && $rowCount($database, 'users') === $usersBeforeRejectedPolicy
        && $rowCount($database, 'account_identity_claims') === $claimsBeforeRejectedPolicy,
    'password length/confirmation rejection exposes a safe message and creates no partial rows'
);

$registrationToken = $firstToken($rejectedPolicyPage['body']);
$validRegistration = $request($registrationCookies, '/register.php', 'POST', [
    '_token' => (string) $registrationToken,
    'name' => '  Phase 3A Public User  ',
    'username' => '  ' . strtoupper($registeredUsername) . '  ',
    'email' => '  ' . strtoupper($registeredEmail) . '  ',
    'phone' => '  +8801700000000  ',
    'address' => '  Private fixture address  ',
    'password' => $registeredPassword,
    'confirm' => $registeredPassword,
    // These attacker-controlled fields must never enter the service input.
    'role' => 'admin',
    'account_status' => 'disabled',
    'auth_version' => '2147483647',
    'unique_id' => 'NNA999999',
    'administrator_gate' => 'open',
    'admin_gate' => 'open',
    'gate' => 'open',
]);
$checkResponse(
    $validRegistration,
    303,
    'login.php',
    'an exact 12-byte confirmed password registers through the public route'
);

$registeredStatement = $database->prepare(
    'SELECT * FROM users WHERE username = :username LIMIT 1'
);
$registeredStatement->execute(['username' => $registeredUsername]);
$registeredUser = $registeredStatement->fetch();
$registeredStatement->closeCursor();
$registeredUserId = is_array($registeredUser) ? (int) $registeredUser['id'] : 0;
$claimsStatement = $database->prepare(
    'SELECT identity_type, normalized_value FROM account_identity_claims '
    . 'WHERE user_id = :user_id ORDER BY identity_type'
);
$claimsStatement->execute(['user_id' => $registeredUserId]);
$registeredClaims = $claimsStatement->fetchAll(PDO::FETCH_NUM);
$claimsStatement->closeCursor();
$check(
    is_array($registeredUser)
        && $registeredUser['name'] === 'Phase 3A Public User'
        && $registeredUser['username'] === $registeredUsername
        && $registeredUser['email'] === $registeredEmail
        && $registeredUser['phone'] === '+8801700000000'
        && $registeredUser['address'] === 'Private fixture address'
        && $registeredUser['role'] === 'user'
        && $registeredUser['account_status'] === 'active'
        && (int) $registeredUser['auth_version'] === 1
        && preg_match('/^NNU\d{6,9}$/D', (string) $registeredUser['unique_id']) === 1
        && password_verify($registeredPassword, (string) $registeredUser['password']),
    'public role/gate manipulation still creates one normalized active user at auth_version 1'
);
$check(
    $registeredClaims === [
        ['email', $registeredEmail],
        ['username', $registeredUsername],
    ]
        && $rowCount($database, 'users') === $usersBeforeRejectedPolicy + 1
        && $rowCount($database, 'account_identity_claims') === $claimsBeforeRejectedPolicy + 2
        && $rowCount($database, 'admin_invitations') === $initialInvitationCount,
    'public registration atomically reserves exactly two identities without creating an invitation'
);

$duplicateCookies = [];
$duplicatePage = $request($duplicateCookies, '/register.php');
$duplicateToken = $firstToken($duplicatePage['body']);
$usersBeforeDuplicate = $rowCount($database, 'users');
$claimsBeforeDuplicate = $rowCount($database, 'account_identity_claims');
$duplicateEmail = 'p3a.duplicate.' . $suffix . '@example.invalid';
$duplicateRegistration = $request($duplicateCookies, '/register.php', 'POST', [
    '_token' => (string) $duplicateToken,
    'name' => 'Duplicate Phase 3A Account',
    'username' => '  ' . strtoupper($registeredUsername) . '  ',
    'email' => strtoupper($duplicateEmail),
    'phone' => '',
    'address' => '',
    'password' => $registeredPassword,
    'confirm' => $registeredPassword,
]);
$checkResponse(
    $duplicateRegistration,
    303,
    'register.php',
    'a normalized duplicate identity is rejected through PRG'
);
$duplicateResultPage = $request($duplicateCookies, '/register.php');
$check(
    $duplicateResultPage['status'] === 200
        && $controlled($duplicateResultPage)
        && str_contains(strtolower($duplicateResultPage['body']), 'unavailable')
        && $rowCount($database, 'users') === $usersBeforeDuplicate
        && $rowCount($database, 'account_identity_claims') === $claimsBeforeDuplicate
        && $rowCount($database, 'users', 'email = :email', ['email' => $duplicateEmail]) === 0,
    'normalized duplicate rejection creates neither a user nor a partial identity claim'
);

$lowCostHash = password_hash($registeredPassword, PASSWORD_BCRYPT, ['cost' => 4]);
if (!is_string($lowCostHash)) {
    throw new RuntimeException('Could not prepare the low-cost credential fixture.');
}
$check(
    password_verify($registeredPassword, $lowCostHash)
        && password_needs_rehash($lowCostHash, PASSWORD_DEFAULT),
    'the test credential is a valid low-cost hash requiring current-policy rehash'
);
$installLowCostHash = $database->prepare(
    'UPDATE users SET password = :password WHERE id = :id AND auth_version = 1'
);
$installLowCostHash->execute([
    'password' => $lowCostHash,
    'id' => $registeredUserId,
]);
if ($installLowCostHash->rowCount() !== 1) {
    throw new RuntimeException('Could not install the low-cost credential fixture.');
}
$installLowCostHash->closeCursor();

$login = static function (
    string $identity,
    string $password,
    string $description
) use ($request, $firstToken, $check, $controlled): array {
    $cookies = [];
    $page = $request($cookies, '/login.php');
    $token = $firstToken($page['body']);
    $anonymousSession = $cookies['PAGEFLOWSESSID'] ?? null;
    $response = $request($cookies, '/login.php', 'POST', [
        '_token' => (string) $token,
        'username' => $identity,
        'password' => $password,
    ]);
    $authenticatedSession = $cookies['PAGEFLOWSESSID'] ?? null;
    $check(
        $page['status'] === 200
            && $controlled($page)
            && is_string($token)
            && strlen($token) === 43
            && $response['status'] === 303
            && $response['location'] === 'index.php'
            && $controlled($response)
            && is_string($anonymousSession)
            && is_string($authenticatedSession)
            && !hash_equals($anonymousSession, $authenticatedSession),
        $description . ' authenticates and rotates the session identifier'
    );
    return $cookies;
};

$revokedUserCookies = $login(
    '  ' . strtoupper($registeredUsername) . '  ',
    $registeredPassword,
    'normalized public identity with the low-cost hash'
);
$rehashUser = $userById($database, $registeredUserId);
$check(
    is_array($rehashUser)
        && is_string($rehashUser['password'])
        && !hash_equals($lowCostHash, $rehashUser['password'])
        && password_verify($registeredPassword, $rehashUser['password'])
        && !password_needs_rehash($rehashUser['password'], PASSWORD_DEFAULT)
        && (int) $rehashUser['auth_version'] === 1,
    'successful login replaces the observed low-cost hash through CAS without changing auth_version'
);

$administratorCookies = $login(
    $administratorEmail,
    $administratorPassword,
    'test-only administrator'
);
$usersPath = '/users.php?search=' . rawurlencode($registeredUsername);
$usersPage = $request($administratorCookies, $usersPath);
$disableToken = $renderedFormToken(
    $usersPage['body'],
    'account.disable',
    'id',
    $registeredUserId
);
$check(
    $usersPage['status'] === 200
        && $controlled($usersPage)
        && is_string($disableToken)
        && strlen($disableToken) === 43,
    'administrator listing renders a resource-bound disable action for the active user'
);

$auditBeforeDisable = $auditMaximumId($database);
$disableResponse = $request($administratorCookies, '/delete_user.php', 'POST', [
    'action' => 'account.disable',
    'id' => $registeredUserId,
    '_token' => (string) $disableToken,
]);
$checkResponse(
    $disableResponse,
    303,
    'users.php',
    'administrator disable uses a CSRF-protected POST and 303 PRG'
);
$disabledUser = $userById($database, $registeredUserId);
$check(
    is_array($disabledUser)
        && $disabledUser['account_status'] === 'disabled'
        && (int) $disabledUser['auth_version'] === 2,
    'administrator disable preserves the account and increments auth_version'
);
$assertStatusAudit(
    $auditBeforeDisable,
    $administratorId,
    $registeredUserId,
    'admin.account.disabled',
    'active',
    'disabled',
    'administrator disable creates exactly one status audit event'
);

$disabledListing = $request($administratorCookies, $usersPath);
$enableToken = $renderedFormToken(
    $disabledListing['body'],
    'account.enable',
    'id',
    $registeredUserId
);
$check(
    $disabledListing['status'] === 200
        && $controlled($disabledListing)
        && is_string($enableToken)
        && strlen($enableToken) === 43,
    'administrator listing renders a resource-bound enable action for the disabled user'
);

$auditBeforeEnable = $auditMaximumId($database);
$enableResponse = $request($administratorCookies, '/delete_user.php', 'POST', [
    'action' => 'account.enable',
    'id' => $registeredUserId,
    '_token' => (string) $enableToken,
]);
$checkResponse(
    $enableResponse,
    303,
    'users.php',
    'administrator enable uses a CSRF-protected POST and 303 PRG'
);
$enabledUser = $userById($database, $registeredUserId);
$check(
    is_array($enabledUser)
        && $enabledUser['account_status'] === 'active'
        && (int) $enabledUser['auth_version'] === 3,
    'administrator re-enable increments auth_version again instead of reviving old sessions'
);
$assertStatusAudit(
    $auditBeforeEnable,
    $administratorId,
    $registeredUserId,
    'admin.account.enabled',
    'disabled',
    'active',
    'administrator enable creates exactly one status audit event'
);

$revokedSessionBefore = $revokedUserCookies['PAGEFLOWSESSID'] ?? null;
$revokedRequest = $request($revokedUserCookies, '/profile.php');
$revokedSessionAfter = $revokedUserCookies['PAGEFLOWSESSID'] ?? null;
$check(
    $revokedRequest['status'] === 302
        && $revokedRequest['location'] === 'login.php'
        && $controlled($revokedRequest)
        && is_string($revokedSessionBefore)
        && is_string($revokedSessionAfter)
        && !hash_equals($revokedSessionBefore, $revokedSessionAfter),
    'disable then enable permanently revokes the untouched pre-disable auth_version session'
);

$initiatingCookies = $login(
    $registeredUsername,
    $registeredPassword,
    'fresh initiating user session after administrator re-enable'
);
$secondaryCookies = $login(
    $registeredEmail,
    $registeredPassword,
    'independent secondary user session after administrator re-enable'
);
$check(
    isset($initiatingCookies['PAGEFLOWSESSID'], $secondaryCookies['PAGEFLOWSESSID'])
        && !hash_equals(
            $initiatingCookies['PAGEFLOWSESSID'],
            $secondaryCookies['PAGEFLOWSESSID']
        ),
    'password-change acceptance uses two independent authenticated sessions'
);

$passwordPage = $request($initiatingCookies, '/profile_update.php');
$passwordToken = $renderedFormToken($passwordPage['body'], 'password');
$check(
    $passwordPage['status'] === 200
        && $controlled($passwordPage)
        && is_string($passwordToken)
        && strlen($passwordToken) === 43,
    'authenticated profile renders the dedicated password-change CSRF action'
);
$initiatingSessionBefore = $initiatingCookies['PAGEFLOWSESSID'] ?? null;
$passwordChange = $request($initiatingCookies, '/profile_update.php', 'POST', [
    'action' => 'password',
    '_token' => (string) $passwordToken,
    'current_password' => $registeredPassword,
    'new_password' => $newPassword,
    'confirm_password' => $newPassword,
]);
$initiatingSessionAfter = $initiatingCookies['PAGEFLOWSESSID'] ?? null;
$check(
    $passwordChange['status'] === 303
        && $passwordChange['location'] === 'profile_update.php'
        && $controlled($passwordChange)
        && is_string($initiatingSessionBefore)
        && is_string($initiatingSessionAfter)
        && !hash_equals($initiatingSessionBefore, $initiatingSessionAfter),
    'self password change uses PRG and rotates the initiating session'
);
$passwordChangedUser = $userById($database, $registeredUserId);
$check(
    is_array($passwordChangedUser)
        && (int) $passwordChangedUser['auth_version'] === 4
        && is_string($passwordChangedUser['password'])
        && password_verify($newPassword, $passwordChangedUser['password'])
        && !password_verify($registeredPassword, $passwordChangedUser['password']),
    'self password change atomically replaces the credential and increments auth_version'
);

$initiatingProfile = $request($initiatingCookies, '/profile.php');
$secondarySessionBefore = $secondaryCookies['PAGEFLOWSESSID'] ?? null;
$secondaryProfile = $request($secondaryCookies, '/profile.php');
$secondarySessionAfter = $secondaryCookies['PAGEFLOWSESSID'] ?? null;
$check(
    $initiatingProfile['status'] === 200
        && $controlled($initiatingProfile),
    'credential-change initiator remains authenticated with the refreshed auth_version'
);
$check(
    $secondaryProfile['status'] === 302
        && $secondaryProfile['location'] === 'login.php'
        && $controlled($secondaryProfile)
        && is_string($secondarySessionBefore)
        && is_string($secondarySessionAfter)
        && !hash_equals($secondarySessionBefore, $secondarySessionAfter),
    'a second session is invalidated on its first protected request after auth_version changes'
);

$existingUsersUnchanged = true;
foreach ($initialUsers as $userId => $initialUser) {
    if ($userById($database, $userId) !== $initialUser) {
        $existingUsersUnchanged = false;
        break;
    }
}
$finalLedger = $database->query(
    'SELECT * FROM schema_migrations ORDER BY migration_id'
)->fetchAll();
$finalLogSize = is_file($testLog) ? filesize($testLog) : 0;
if (!is_int($finalLogSize)) {
    $finalLogSize = 0;
}
$finalAdministrator = $userById($database, $administratorId);
$finalUser = $userById($database, $registeredUserId);

$check(
    $existingUsersUnchanged,
    'all users that predated the disposable acceptance run remain byte-for-byte unchanged logically'
);
$check(
    $rowCount($database, 'users') === $initialUserCount + 2
        && $rowCount($database, 'account_identity_claims') === $initialClaimCount + 4
        && $rowCount($database, 'admin_invitations') === $initialInvitationCount
        && is_array($finalAdministrator)
        && $finalAdministrator['role'] === 'admin'
        && $finalAdministrator['account_status'] === 'active'
        && (int) $finalAdministrator['auth_version'] === 1
        && is_array($finalUser)
        && $finalUser['role'] === 'user'
        && $finalUser['account_status'] === 'active'
        && (int) $finalUser['auth_version'] === 4,
    'final retained fixture contains only the two expected normalized accounts and four claims'
);
$check(
    $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok']
        && $database->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM)
            === $initialForeignKeyCheck,
    'fixture finishes with SQLite integrity intact and no foreign-key violation change'
);
$check(
    (int) $database->query('PRAGMA user_version')->fetchColumn() === $initialUserVersion
        && $finalLedger === $initialLedger,
    'HTTP acceptance leaves user_version and the migration ledger unchanged'
);
$check(
    $finalLogSize === $initialLogSize,
    'controlled requests add no production error-log output'
);

if ($failures !== []) {
    fwrite(
        STDERR,
        "Phase 3A HTTP acceptance failed:\n- " . implode("\n- ", $failures) . "\n"
    );
    fwrite(
        STDERR,
        "Retained disposable fixture for inspection: {$canonicalTestDatabase}\n"
    );
    exit(1);
}

fwrite(
    STDOUT,
    'Phase 3A HTTP acceptance: ' . count($passes) . " assertions passed.\n"
    . "Retained disposable fixture: {$canonicalTestDatabase}\n"
    . "Retained generated account IDs: administrator {$administratorId}, user {$registeredUserId}\n"
);
