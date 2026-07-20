<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$passes = [];
$failures = [];

$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
        return;
    }

    $failures[] = $description;
};

$read = static function (string $relativePath) use ($root): string {
    $contents = file_get_contents($root . '/' . $relativePath);
    if ($contents === false) {
        throw new RuntimeException('Unable to read test target: ' . $relativePath);
    }

    return $contents;
};

$requiredComponents = [
    'app/bootstrap.php',
    'app/Http/LocalUrl.php',
    'app/Http/Redirect.php',
    'app/Http/SecurityHeaders.php',
    'app/Http/SessionManager.php',
    'app/Security/Auth.php',
    'app/Security/AuthorizationPolicy.php',
    'app/Security/Csrf.php',
    'app/Support/Escape.php',
    'app/Support/Flash.php',
    'app/Validation/ErrorBag.php',
];
foreach ($requiredComponents as $path) {
    $check(is_file($root . '/' . $path), "central component exists: {$path}");
}

$bootstrap = $read('app/bootstrap.php');
$check(str_contains($bootstrap, "define('PAGEFLOW_BOOTSTRAPPED', true)"), 'bootstrap is guarded against duplicate execution');
$check(str_contains($bootstrap, 'SecurityHeaders::send()'), 'bootstrap sends central security headers');
$check(str_contains($bootstrap, 'SessionManager::start()'), 'bootstrap initializes the strict session');
$check(str_contains($bootstrap, "includes/db_connect.php"), 'bootstrap opens the configured PDO connection centrally');
$check(str_contains($bootstrap, 'function pageflow_auth()'), 'bootstrap exposes one central authentication service');

$entry = $read('app/public_entry.php');
$check(str_contains($entry, "app/bootstrap.php"), 'every public route passes through the central bootstrap');
$check(str_contains($entry, 'reloadCurrentUser()'), 'route policy reloads authenticated state from SQLite');
$check(str_contains($entry, "['authenticated', 'admin']"), 'route policy distinguishes protected routes');
$check(str_contains($entry, 'AuthorizationPolicy::hasRole'), 'administrator routes use explicit role policy');
$check(str_contains($entry, "http_response_code(403)"), 'role denial returns a controlled 403');

$routePolicies = [
    'about.php' => 'public',
    'admin.php' => 'admin',
    'admin_attendence.php' => 'admin',
    'admin_authors.php' => 'admin',
    'admin_books.php' => 'admin',
    'admin_branches.php' => 'admin',
    'admin_list.php' => 'admin',
    'admin_messages.php' => 'admin',
    'admin_news.php' => 'admin',
    'admin_news_edit.php' => 'admin',
    'admin_password.php' => 'public',
    'authors.php' => 'public',
    'book.php' => 'public',
    'books.php' => 'public',
    'contact.php' => 'public',
    'delete_news.php' => 'admin',
    'delete_user.php' => 'admin',
    'edit_author.php' => 'admin',
    'forgot_password.php' => 'public',
    'index.php' => 'public',
    'languages.php' => 'public',
    'lend.php' => 'admin',
    'login.php' => 'guest',
    'logout.php' => 'public',
    'news.php' => 'public',
    'profile.php' => 'authenticated',
    'profile_update.php' => 'authenticated',
    'receipt.php' => 'authenticated',
    'register.php' => 'guest',
    'sales.php' => 'admin',
    'statement.php' => 'authenticated',
    'update_profile.php' => 'authenticated',
    'update_user.php' => 'admin',
    'users.php' => 'admin',
];
foreach ($routePolicies as $route => $policy) {
    $check(
        str_contains($entry, var_export($route, true) . ' => ' . var_export($policy, true)),
        "central route policy classifies {$route} as {$policy}"
    );
}

$applicationFiles = array_merge(
    glob($root . '/*.php') ?: [],
    glob($root . '/includes/*.php') ?: []
);
$appIterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS)
);
foreach ($appIterator as $fileInfo) {
    if ($fileInfo->isFile() && strtolower($fileInfo->getExtension()) === 'php') {
        $applicationFiles[] = $fileInfo->getPathname();
    }
}
$applicationFiles = array_values(array_unique($applicationFiles));
sort($applicationFiles);

$rawSessionStarts = [];
$rawSessionDestroys = [];
$foreignKeyEnablers = [];
foreach ($applicationFiles as $file) {
    $source = file_get_contents($file) ?: '';
    $relative = substr($file, strlen($root) + 1);
    if ($relative !== 'app/Http/SessionManager.php'
        && preg_match('/\bsession_start\s*\(/', $source) === 1
    ) {
        $rawSessionStarts[] = $relative;
    }
    if ($relative !== 'app/Http/SessionManager.php'
        && preg_match('/\bsession_destroy\s*\(/', $source) === 1
    ) {
        $rawSessionDestroys[] = $relative;
    }
    if (preg_match('/PRAGMA\s+foreign_keys\s*=\s*(?:ON|1)/i', $source) === 1) {
        $foreignKeyEnablers[] = $relative;
    }
}
$check($rawSessionStarts === [], 'legacy routes contain no session_start outside SessionManager');
$check($rawSessionDestroys === [], 'legacy routes contain no session_destroy outside SessionManager');
$check(
    array_values(array_diff(
        $foreignKeyEnablers,
        ['app/Account/AccountProvisioningService.php']
    )) === [],
    'SQLite foreign keys are never enabled globally outside a bounded service connection'
);

$session = $read('app/Http/SessionManager.php');
foreach ([
    "session.use_strict_mode', '1'" => 'strict mode',
    "session.use_only_cookies', '1'" => 'cookie-only identifiers',
    "session.use_trans_sid', '0'" => 'disabled transparent IDs',
    "session.cookie_httponly', '1'" => 'HttpOnly cookies',
    "session.cookie_samesite', 'Lax'" => 'SameSite=Lax cookies',
] as $needle => $description) {
    $check(str_contains($session, $needle), "SessionManager configures {$description}");
}
$check(str_contains($session, "private const COOKIE_NAME = 'PAGEFLOWSESSID'"), 'session cookie has an application-specific name');
$check(str_contains($session, "'secure' => self::isHttps()"), 'Secure cookie flag follows HTTPS detection');
$check(str_contains($session, "'lifetime' => \$absoluteLifetime"), 'cookie carries an explicit absolute lifetime');
$check(str_contains($session, 'DEFAULT_IDLE_LIFETIME'), 'session has an explicit idle lifetime');
$check(str_contains($session, 'DEFAULT_ABSOLUTE_LIFETIME'), 'session has an explicit absolute lifetime');
$check(str_contains($session, 'session_regenerate_id(true)'), 'session rotation destroys the predecessor ID');
$check(str_contains($session, 'setcookie($cookieName'), 'logout expiration uses the configured session cookie');
$check(str_contains($session, "'expires' => time() -"), 'logout sends an expired session cookie');
$check(str_contains($session, 'pageflow_path_is_in_repository'), 'session storage rejects repository paths');
$check(str_contains($session, "(\$permissions & 0777) !== 0700"), 'session storage requires private directory permissions');
$check(
    preg_match('/if \(\$sessionPath === null\) \{\s*throw new RuntimeException/s', $session) === 1,
    'missing private session storage fails closed'
);

$auth = $read('app/Security/Auth.php');
$check(str_contains($auth, 'account_status'), 'authentication queries and stores account status');
$check(str_contains($auth, 'AuthorizationPolicy::isActive'), 'authentication rejects inactive accounts');
$check(str_contains($auth, 'reloadCurrentUser'), 'authentication exposes database-backed user reload');
$check(str_contains($auth, 'WHERE id = :id LIMIT 1'), 'protected requests reload the account by database ID');
$check(str_contains($auth, 'regenerateForAuthentication'), 'successful login regenerates the session ID');
$check(str_contains($auth, 'regenerateForPrivilegeChange'), 'role/status invalidation regenerates the session ID');
$check(str_contains($auth, 'Csrf::rotate()'), 'authentication boundaries rotate CSRF secrets');
$check(!str_contains($auth, "\$_SESSION['admin_id']"), 'authorization does not activate the dormant admin_id session path');
$check(
    !str_contains($auth, "\$_SESSION[self::SESSION_KEY]['id'] ?? \$_SESSION['user_id']"),
    'legacy session mirrors cannot establish authenticated identity'
);
$dummyHashPattern = '/DUMMY_PASSWORD_HASH\s*=\s*[\'\"](\$2[ayb]\$12\$[^\'\"]+)[\'\"]/';
$check(
    preg_match($dummyHashPattern, $auth, $dummyHashMatch) === 1
        && password_verify('pageflow-non-account-dummy', $dummyHashMatch[1]),
    'dummy password hash uses the current bcrypt work factor'
);

$csrf = $read('app/Security/Csrf.php');
$check(str_contains($csrf, 'random_bytes(32)'), 'CSRF secret uses cryptographic randomness');
$check(str_contains($csrf, "hash_hmac('sha256'"), 'CSRF token is bound to its intent');
$check(str_contains($csrf, 'hash_equals'), 'CSRF validation uses constant-time comparison');
$check(str_contains($csrf, 'requireValid'), 'CSRF component provides fail-closed validation');

$login = $read('login.php');
$register = $read('register.php');
$provisioning = $read('app/Account/AccountProvisioningService.php');
$identityNormalizer = $read('app/Account/IdentityNormalizer.php');
$logout = $read('logout.php');
foreach ([
    'login.php' => [$login, 'account.login'],
    'register.php' => [$register, 'account.register'],
    'logout.php' => [$logout, 'account.logout'],
] as $route => [$source, $intent]) {
    $check(
        str_contains($source, 'Csrf::validate') || str_contains($source, 'Csrf::requireValid'),
        "{$route} validates CSRF on mutation"
    );
    $check(str_contains($source, "'{$intent}'"), "{$route} uses the route-specific CSRF intent");
    $check(str_contains($source, 'REQUEST_METHOD'), "{$route} has an explicit request-method boundary");
}
$check(str_contains($login, 'pageflow_auth()->attempt'), 'login delegates credential checks to central authentication');
$check(str_contains($login, "Csrf::field('account.login')"), 'login form renders a login-intent CSRF field');
$check(str_contains($login, 'Redirect::afterPost'), 'login uses POST/Redirect/GET');
$check(str_contains($login, 'Flash::putForm'), 'login validation survives through PRG');
$check(!str_contains($login, 'SELECT * FROM users'), 'login route contains no parallel authentication query');
$check(!str_contains($login, 'session_start'), 'login route does not initialize a parallel session');

$check(
    str_contains($register, 'registerPublicUser')
        && str_contains($provisioning, "insertAccount('user', 'NNU'")
        && !str_contains($register, "\$_POST['role']"),
    'public registration fixes every new role to user'
);
$check(str_contains($register, "Csrf::field('account.register')"), 'registration form renders a registration-intent CSRF field');
$check(str_contains($register, 'Redirect::afterPost'), 'registration uses POST/Redirect/GET');
$check(str_contains($register, 'Flash::putForm'), 'registration validation survives through PRG');
$check(
    str_contains($identityNormalizer, 'FILTER_VALIDATE_EMAIL'),
    'registration validates normalized email syntax on the server'
);
$check(
    str_contains($identityNormalizer, 'hash_equals($password, $confirmation)'),
    'registration validates password confirmation on the server'
);
$check(
    str_contains($identityNormalizer, 'MAX_PASSWORD_BYTES = 72')
        && str_contains($identityNormalizer, 'str_contains($password, "\\0")'),
    'registration rejects bcrypt-truncated and null-containing passwords'
);
$check(str_contains($register, 'catch (Throwable $e)'), 'registration contains password-hashing failures');
$check(str_contains($register, '$boundedOldInput'), 'registration bounds values persisted through PRG');
$check(str_contains($login, '$identityIsBounded'), 'login bounds identity persisted through PRG');
$check(!str_contains($register, 'session_start'), 'registration relies on the central session');

$check(str_contains($logout, "http_response_code(405)"), 'logout rejects non-POST requests with 405');
$check(str_contains($logout, "header('Allow: POST')"), 'logout advertises POST as its only method');
$check(str_contains($logout, 'pageflow_auth()->logout()'), 'logout delegates cookie and session destruction centrally');
$check(str_contains($logout, 'Redirect::afterPost'), 'logout uses POST/Redirect/GET');
$check(!str_contains($logout, 'session_start'), 'logout relies on the central session');

$logoutLinks = [];
$logoutForms = [];
foreach (glob($root . '/*.php') ?: [] as $file) {
    $source = file_get_contents($file) ?: '';
    if (preg_match('/href\s*=\s*["\']logout\.php(?:[?#][^"\']*)?["\']/i', $source) === 1) {
        $logoutLinks[] = basename($file);
    }
    if (preg_match('/<form\b[^>]*action\s*=\s*["\']logout\.php["\'][^>]*>/i', $source) === 1) {
        $logoutForms[] = basename($file);
    }
}
$check($logoutLinks === [], 'application renders no state-changing logout link');
$requiredLogoutForms = ['profile.php'];
$pageChrome = file_get_contents($root . '/app/UI/PageChrome.php') ?: '';
$check(
    array_diff($requiredLogoutForms, $logoutForms) === []
        && str_contains($pageChrome, 'method="post" action="logout.php"')
        && str_contains($pageChrome, "Csrf::field('account.logout')"),
    'shared authenticated layout exposes a CSRF-protected POST logout form'
);

$migrationPath = 'database/migrations/20260717075420_account_status.sql';
$check(is_file($root . '/' . $migrationPath), 'ordered account-status migration exists');
$migration = $read($migrationPath);
$migrationWithoutComments = preg_replace('/^\s*--.*$/m', '', $migration) ?? $migration;
$check(
    preg_match('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+schema_migrations/i', $migrationWithoutComments) === 1,
    'migration adds an idempotence ledger'
);
$check(
    preg_match('/ALTER\s+TABLE\s+users\s+ADD\s+COLUMN\s+account_status/is', $migrationWithoutComments) === 1,
    'migration adds account_status without rebuilding users'
);
$check(
    preg_match('/account_status\s+TEXT\s+NOT\s+NULL\s+DEFAULT\s+[\'\"]active[\'\"]/i', $migrationWithoutComments) === 1,
    'all existing accounts resolve to active after migration'
);
$check(
    preg_match('/\b(?:UPDATE|DELETE|DROP|REPLACE)\b/i', $migrationWithoutComments) !== 1,
    'Phase 2A migration contains no record rewrite or destructive SQL'
);
$check(
    preg_match('/PRAGMA\s+foreign_keys\s*=\s*(?:ON|1)/i', $migrationWithoutComments) !== 1,
    'Phase 2A migration does not enable foreign keys globally'
);

$runner = $read('bin/pageflow-migrate.php');
$check(str_contains($runner, "PHP_SAPI !== 'cli'"), 'migration runner refuses web execution');
$check(str_contains($runner, 'BEGIN IMMEDIATE'), 'migration runner obtains an explicit SQLite write lock');
$check(str_contains($runner, 'expect-sha256'), 'migration runner requires the approved pre-migration fingerprint');
$check(str_contains($runner, 'BACKUP_VERIFIED_WRITES_QUIESCED'), 'migration runner requires backup and writer-quiescence attestation');
$check(str_contains($runner, 'hash_equals'), 'migration runner compares fingerprints and checksums safely');
$check(str_contains($runner, "query_only"), 'migration planning and verification use read-only SQLite mode');

$exampleConfig = $read('config/pageflow.example.php');
$check(str_contains($exampleConfig, "'session_path'"), 'example configuration documents private session storage');
$check(!str_contains($exampleConfig, '/home/'), 'example session configuration has no machine-specific home path');

foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}

if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}

echo 'Phase 2A static checks passed: ' . count($passes) . " assertions.\n";
