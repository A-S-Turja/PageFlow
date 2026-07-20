<?php

declare(strict_types=1);

use PageFlow\Http\LocalUrl;
use PageFlow\Http\SecurityHeaders;
use PageFlow\Security\Auth;
use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Support\Escape;
use PageFlow\Validation\ErrorBag;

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

$throws = static function (callable $operation, string $class): bool {
    try {
        $operation();
    } catch (Throwable $exception) {
        return $exception instanceof $class;
    }

    return false;
};

require_once $root . '/app/Http/LocalUrl.php';
require_once $root . '/app/Http/SecurityHeaders.php';
require_once $root . '/app/Support/Escape.php';
require_once $root . '/app/Validation/ErrorBag.php';
require_once $root . '/app/Security/AuthorizationPolicy.php';
require_once $root . '/app/Security/Auth.php';

$htmlPayload = '<script data-probe="value">&\'unsafe\'</script>';
$escapedPayload = Escape::html($htmlPayload);
$check(
    $escapedPayload === '&lt;script data-probe=&quot;value&quot;&gt;&amp;&apos;unsafe&apos;&lt;/script&gt;',
    'HTML text escaping encodes markup, quotes, and ampersands'
);
$check(e($htmlPayload) === $escapedPayload, 'global HTML escape helper uses contextual encoder');
$check(e_attr($htmlPayload) === $escapedPayload, 'attribute escape helper encodes quoted attributes');
$check(
    Escape::html("invalid-\xC3") === "invalid-\u{FFFD}",
    'invalid UTF-8 is substituted instead of dropping or exposing bytes'
);
$json = Escape::jsonForHtml(['payload' => '</script><img src=x onerror="probe">&\'']);
$check(
    !str_contains($json, '</script>')
        && !str_contains($json, '<img')
        && str_contains($json, '\\u003C/script\\u003E'),
    'JSON embedded in HTML hex-escapes script-breaking markup'
);

$validLocalUrls = [
    'index.php',
    '/books.php?id=7#details',
    'profile.php?tab=history',
    '?page=2',
    '#top',
];
foreach ($validLocalUrls as $url) {
    $check(LocalUrl::isValid($url), "local URL accepts {$url}");
}

$invalidLocalUrls = [
    '',
    '//untrusted.invalid/path',
    'https://untrusted.invalid/path',
    'javascript:alert(1)',
    '%6a%61%76%61%73%63%72%69%70%74%3aalert(1)',
    '%2f%2funtrusted.invalid/path',
    '/safe/%2e%2e/private',
    "index.php\r\nLocation: https://untrusted.invalid",
    'index.php%0d%0aLocation%3aevil',
    'dir\\route.php',
];
$deeplyEncodedScheme = 'javascript:alert(1)';
for ($iteration = 0; $iteration < 6; $iteration++) {
    $deeplyEncodedScheme = rawurlencode($deeplyEncodedScheme);
}
$invalidLocalUrls[] = $deeplyEncodedScheme;
foreach ($invalidLocalUrls as $url) {
    $check(!LocalUrl::isValid($url), 'local URL rejects unsafe input ' . json_encode($url));
}
$check(
    LocalUrl::withFallback('https://untrusted.invalid', 'index.php') === 'index.php',
    'unsafe return URL falls back to a known local route'
);
$check(
    $throws(static fn (): string => LocalUrl::require('//untrusted.invalid'), InvalidArgumentException::class),
    'requiring an external URL fails closed'
);

$dummyHash = (new ReflectionClass(Auth::class))->getConstant('DUMMY_PASSWORD_HASH');
$dummyInfo = is_string($dummyHash) ? password_get_info($dummyHash) : [];
$check(
    is_string($dummyHash)
        && ($dummyInfo['algoName'] ?? null) === 'bcrypt'
        && ($dummyInfo['options']['cost'] ?? null) === 12,
    'absent-account password verification uses the current bcrypt work factor'
);

$headers = SecurityHeaders::baseline();
$check(($headers['X-Content-Type-Options'] ?? null) === 'nosniff', 'nosniff header is configured');
$check(($headers['X-Frame-Options'] ?? null) === 'DENY', 'framing is denied');
$check(
    str_contains((string) ($headers['Content-Security-Policy-Report-Only'] ?? ''), "frame-ancestors 'none'"),
    'CSP reporting policy denies framing'
);
$check(
    str_contains((string) ($headers['Content-Security-Policy-Report-Only'] ?? ''), "form-action 'self'"),
    'CSP reporting policy restricts form targets'
);

$errors = new ErrorBag();
$errors->add('email', 'A valid email is required.')->add('email', 'Use a normalized address.');
$errors->add('password', 'The passwords must match.');
$check($errors->any(), 'error bag reports validation failures');
$check($errors->count() === 3, 'error bag counts every validation message');
$check($errors->first('email') === 'A valid email is required.', 'error bag preserves first field error');
$check(count($errors->get('email')) === 2, 'error bag preserves multiple field errors');
$check(
    $throws(
        static fn (): ErrorBag => (new ErrorBag())->add('../field', 'unsafe'),
        InvalidArgumentException::class
    ),
    'error bag rejects unsafe field identifiers'
);

$activeUser = ['id' => 41, 'role' => 'user', 'account_status' => 'active'];
$activeAdmin = ['id' => 42, 'role' => 'admin', 'account_status' => 'active'];
$disabledAdmin = ['id' => 43, 'role' => 'admin', 'account_status' => 'disabled'];
$check(AuthorizationPolicy::hasRole($activeUser, 'user'), 'active user satisfies user role');
$check(!AuthorizationPolicy::hasRole($activeUser, 'admin'), 'ordinary user does not satisfy admin role');
$check(AuthorizationPolicy::hasRole($activeAdmin, 'admin'), 'active administrator satisfies admin role');
$check(!AuthorizationPolicy::hasRole($disabledAdmin, 'admin'), 'disabled administrator satisfies no role');
$check(AuthorizationPolicy::ownsOrHasRole($activeUser, 41), 'active user owns their resource');
$check(!AuthorizationPolicy::ownsOrHasRole($activeUser, 99), 'active user cannot claim another resource');
$check(AuthorizationPolicy::ownsOrHasRole($activeAdmin, 99), 'explicit admin policy can authorize another resource');
$check(
    $throws(
        static fn (): null => AuthorizationPolicy::requireRole($activeUser, 'admin'),
        AuthorizationDenied::class
    ),
    'role requirement fails closed for an ordinary user'
);

/**
 * Run session-sensitive checks in a fresh process so PHP's process-global
 * session INI state cannot make assertions order-dependent.
 *
 * @return array{exit: int, stdout: string, stderr: string, json: mixed}
 */
$runProbe = static function (string $probe) use ($root): array {
    $bootstrap = <<<'PHP'
umask(0077);
$sessionPath = sys_get_temp_dir() . '/pageflow-phase2a-unit-' . bin2hex(random_bytes(10));
if (!mkdir($sessionPath, 0700) && !is_dir($sessionPath)) {
    throw new RuntimeException('Could not create the private test session directory.');
}
putenv('PAGEFLOW_SESSION_PATH=' . $sessionPath);
require_once __ROOT__ . '/app/config.php';
require_once __ROOT__ . '/app/Support/Escape.php';
require_once __ROOT__ . '/app/Validation/ErrorBag.php';
require_once __ROOT__ . '/app/Support/Flash.php';
require_once __ROOT__ . '/app/Security/Csrf.php';
require_once __ROOT__ . '/app/Http/SessionManager.php';
PHP;
    $code = str_replace('__ROOT__', var_export($root, true), $bootstrap) . "\n" . $probe;
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=1', '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        [
            'PAGEFLOW_ENV' => 'production',
            'PAGEFLOW_DEBUG' => '0',
        ]
    );
    if (!is_resource($process)) {
        return ['exit' => -1, 'stdout' => '', 'stderr' => 'probe could not start', 'json' => null];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    try {
        $decoded = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        $decoded = null;
    }

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'json' => $decoded];
};

$basicSessionProbe = $runProbe(<<<'PHP'
$_SERVER['HTTPS'] = 'off';
$_SERVER['SERVER_PORT'] = '80';
\PageFlow\Http\SessionManager::start(60, 120, 1000);
$initialId = session_id();
$cookie = session_get_cookie_params();
$token = \PageFlow\Security\Csrf::token('account.login');
$wrongIntent = \PageFlow\Security\Csrf::validate($token, 'account.logout');
$field = \PageFlow\Security\Csrf::field('account.login');

$errors = (new \PageFlow\Validation\ErrorBag())->add('email', 'Invalid email.');
\PageFlow\Support\Flash::putForm($errors, [
    'email' => 'person@example.invalid',
    'password' => 'raw-login-password',
    'nested' => ['csrf_token' => 'raw-request-token', 'safe' => 'retained'],
]);
$form = \PageFlow\Support\Flash::pullForm();
\PageFlow\Support\Flash::add('success', 'Saved.');
$firstMessages = \PageFlow\Support\Flash::pull();
$secondMessages = \PageFlow\Support\Flash::pull();

\PageFlow\Http\SessionManager::regenerateForAuthentication(1010);
$authenticationId = session_id();
$authenticationState = $_SESSION['_pageflow_session'];
$oldTokenStillValid = \PageFlow\Security\Csrf::validate($token, 'account.login');
\PageFlow\Security\Csrf::rotate();
$oldTokenAfterRotation = \PageFlow\Security\Csrf::validate($token, 'account.login');
$newToken = \PageFlow\Security\Csrf::token('account.login');
\PageFlow\Http\SessionManager::regenerateForPrivilegeChange(1020);
$privilegeId = session_id();
$privilegeState = $_SESSION['_pageflow_session'];

echo json_encode([
    'cookie' => $cookie,
    'name' => session_name(),
    'strict' => ini_get('session.use_strict_mode'),
    'only_cookies' => ini_get('session.use_only_cookies'),
    'trans_sid' => ini_get('session.use_trans_sid'),
    'initial_id' => $initialId,
    'authentication_id' => $authenticationId,
    'privilege_id' => $privilegeId,
    'authentication_state' => $authenticationState,
    'privilege_state' => $privilegeState,
    'token_length' => strlen($token),
    'token_valid' => \PageFlow\Security\Csrf::validate($newToken, 'account.login'),
    'wrong_intent' => $wrongIntent,
    'old_token_before_rotation' => $oldTokenStillValid,
    'old_token_after_rotation' => $oldTokenAfterRotation,
    'field' => $field,
    'form_errors' => $form['errors']->all(),
    'form_input' => $form['input'],
    'first_messages' => $firstMessages,
    'second_messages' => $secondMessages,
], JSON_THROW_ON_ERROR);
PHP);

$check($basicSessionProbe['exit'] === 0, 'strict-session component probe exits successfully');
$check($basicSessionProbe['stderr'] === '', 'strict-session component probe emits no diagnostics');
$basic = is_array($basicSessionProbe['json']) ? $basicSessionProbe['json'] : [];
$cookie = is_array($basic['cookie'] ?? null) ? $basic['cookie'] : [];
$check(($basic['name'] ?? null) === 'PAGEFLOWSESSID', 'application uses its own session cookie name');
$check(($basic['strict'] ?? null) === '1', 'PHP strict session mode is enabled');
$check(($basic['only_cookies'] ?? null) === '1', 'session identifiers are accepted only from cookies');
$check(($basic['trans_sid'] ?? null) === '0', 'transparent session IDs are disabled');
$check(($cookie['httponly'] ?? null) === true, 'session cookie is HttpOnly');
$check(($cookie['samesite'] ?? null) === 'Lax', 'session cookie uses SameSite=Lax');
$check(($cookie['secure'] ?? null) === false, 'HTTP development cookie is not incorrectly marked Secure');
$check(($cookie['lifetime'] ?? null) === 120, 'session cookie has the explicit absolute lifetime');
$check(($cookie['path'] ?? null) === '/', 'session cookie is scoped to the application root');
$check(
    is_string($basic['initial_id'] ?? null)
        && ($basic['authentication_id'] ?? null) !== $basic['initial_id'],
    'successful-authentication regeneration changes the session ID'
);
$check(
    ($basic['privilege_id'] ?? null) !== ($basic['authentication_id'] ?? null),
    'privilege-change regeneration changes the session ID'
);
$check(
    ($basic['authentication_state']['started_at'] ?? null) === 1010,
    'authentication regeneration resets the absolute lifetime origin'
);
$check(
    ($basic['privilege_state']['started_at'] ?? null) === 1010
        && ($basic['privilege_state']['last_seen_at'] ?? null) === 1020,
    'privilege regeneration preserves the absolute lifetime origin'
);
$check(($basic['token_length'] ?? null) === 43, 'CSRF token has a fixed high-entropy representation');
$check(($basic['token_valid'] ?? null) === true, 'valid intent-bound CSRF token passes');
$check(($basic['wrong_intent'] ?? null) === false, 'CSRF token cannot be reused for another intent');
$check(($basic['old_token_before_rotation'] ?? null) === true, 'session ID rotation alone preserves form continuity');
$check(($basic['old_token_after_rotation'] ?? null) === false, 'explicit CSRF rotation invalidates old tokens');
$check(
    is_string($basic['field'] ?? null)
        && str_contains($basic['field'], 'name="_token"')
        && !str_contains($basic['field'], '<script'),
    'CSRF helper renders a hidden escaped token field'
);
$formInput = is_array($basic['form_input'] ?? null) ? $basic['form_input'] : [];
$check(!array_key_exists('password', $formInput), 'PRG form state never flashes a password');
$check(
    !isset($formInput['nested']['csrf_token']) && ($formInput['nested']['safe'] ?? null) === 'retained',
    'PRG form state recursively removes request tokens while retaining safe input'
);
$check(
    ($basic['form_errors']['email'][0] ?? null) === 'Invalid email.',
    'PRG form state preserves validation errors for one request'
);
$check(count((array) ($basic['first_messages'] ?? [])) === 1, 'flash message is available on the next request');
$check(($basic['second_messages'] ?? null) === [], 'flash message is consumed exactly once');

$httpsProbe = $runProbe(<<<'PHP'
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PORT'] = '443';
\PageFlow\Http\SessionManager::start(60, 120, 2000);
echo json_encode([
    'detected' => \PageFlow\Http\SessionManager::isHttps(),
    'secure' => session_get_cookie_params()['secure'],
], JSON_THROW_ON_ERROR);
PHP);
$check($httpsProbe['exit'] === 0 && $httpsProbe['stderr'] === '', 'HTTPS cookie probe is clean');
$https = is_array($httpsProbe['json']) ? $httpsProbe['json'] : [];
$check(($https['detected'] ?? null) === true, 'HTTPS request is detected');
$check(($https['secure'] ?? null) === true, 'HTTPS session cookie is marked Secure');

$idleProbe = $runProbe(<<<'PHP'
\PageFlow\Http\SessionManager::start(60, 300, 3000);
$firstId = session_id();
$_SESSION['user_id'] = 77;
\PageFlow\Http\SessionManager::start(60, 300, 3059);
$beforeBoundaryId = session_id();
$beforeBoundaryUser = $_SESSION['user_id'] ?? null;
\PageFlow\Http\SessionManager::start(60, 300, 3119);
echo json_encode([
    'first_id' => $firstId,
    'before_boundary_id' => $beforeBoundaryId,
    'before_boundary_user' => $beforeBoundaryUser,
    'expired_id' => session_id(),
    'expired_user' => $_SESSION['user_id'] ?? null,
    'timed_out' => \PageFlow\Http\SessionManager::timedOut(),
], JSON_THROW_ON_ERROR);
PHP);
$check($idleProbe['exit'] === 0 && $idleProbe['stderr'] === '', 'idle-timeout probe is clean');
$idle = is_array($idleProbe['json']) ? $idleProbe['json'] : [];
$check(
    ($idle['first_id'] ?? null) === ($idle['before_boundary_id'] ?? null)
        && ($idle['before_boundary_user'] ?? null) === 77,
    'session remains authenticated just inside the idle boundary'
);
$check(
    ($idle['expired_id'] ?? null) !== ($idle['before_boundary_id'] ?? null)
        && ($idle['expired_user'] ?? null) === null
        && ($idle['timed_out'] ?? null) === true,
    'idle timeout rotates to an anonymous session and clears identity'
);

$absoluteProbe = $runProbe(<<<'PHP'
\PageFlow\Http\SessionManager::start(90, 120, 4000);
$firstId = session_id();
$_SESSION['user_id'] = 88;
\PageFlow\Http\SessionManager::start(90, 120, 4080);
\PageFlow\Http\SessionManager::start(90, 120, 4120);
echo json_encode([
    'first_id' => $firstId,
    'expired_id' => session_id(),
    'expired_user' => $_SESSION['user_id'] ?? null,
    'timed_out' => \PageFlow\Http\SessionManager::timedOut(),
], JSON_THROW_ON_ERROR);
PHP);
$check($absoluteProbe['exit'] === 0 && $absoluteProbe['stderr'] === '', 'absolute-timeout probe is clean');
$absolute = is_array($absoluteProbe['json']) ? $absoluteProbe['json'] : [];
$check(
    ($absolute['expired_id'] ?? null) !== ($absolute['first_id'] ?? null)
        && ($absolute['expired_user'] ?? null) === null
        && ($absolute['timed_out'] ?? null) === true,
    'absolute timeout expires an active session despite recent activity'
);

$invalidLifetimeProbe = $runProbe(<<<'PHP'
$rejected = false;
try {
    \PageFlow\Http\SessionManager::start(59, 120, 5000);
} catch (RuntimeException) {
    $rejected = true;
}
echo json_encode(['rejected' => $rejected], JSON_THROW_ON_ERROR);
PHP);
$check(
    $invalidLifetimeProbe['exit'] === 0
        && $invalidLifetimeProbe['stderr'] === ''
        && ($invalidLifetimeProbe['json']['rejected'] ?? null) === true,
    'invalid session lifetime configuration fails closed'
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

echo 'Phase 2A unit checks passed: ' . count($passes) . " assertions.\n";
