<?php

declare(strict_types=1);

use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Support\Autoloader;
use PageFlow\Validation\ErrorBag;
use PageFlow\Validation\ProfileUpdateValidator;
use PageFlow\Community\ContactService;
use PageFlow\Community\NewsService;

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

require_once $root . '/app/Support/Autoloader.php';
Autoloader::register();

$includedBefore = get_included_files();
foreach ([
    'Unrelated\\Validation\\ErrorBag',
    'PageFlow\\..\\Validation\\ErrorBag',
    'PageFlow\\/tmp/Probe',
    'PageFlow\\Validation\\..\\ErrorBag',
    "PageFlow\\Validation\\ErrorBag\0Probe",
] as $unsafeClass) {
    Autoloader::load($unsafeClass);
}
$includedAfter = get_included_files();
$check($includedAfter === $includedBefore, 'autoloader ignores foreign and traversal-shaped class names');
$check(class_exists(ErrorBag::class), 'autoloader resolves a valid PageFlow class path');
$check(class_exists(AuthorizationPolicy::class), 'autoloader resolves another valid namespaced component');
$check(!class_exists('PageFlow\\Validation\\DefinitelyMissing', true), 'autoloader fails closed for a missing class file');

$validProfile = ProfileUpdateValidator::profile([
    'name' => '  Reader Name  ',
    'phone' => '  555-0133  ',
    'address' => '  Reader Address  ',
]);
$check(!$validProfile['errors']->any(), 'profile validator accepts bounded scalar UTF-8 text');
$check(
    $validProfile['values'] === [
        'name' => 'Reader Name',
        'phone' => '555-0133',
        'address' => 'Reader Address',
    ],
    'profile validator trims only public profile text'
);
$invalidProfile = ProfileUpdateValidator::profile([
    'name' => ['array-is-invalid'],
    'phone' => "invalid\0phone",
    'address' => "invalid-\xC3",
    'photo_url' => 'https://untrusted.invalid/profile.jpg',
]);
$check(
    $invalidProfile['errors']->has('name')
        && $invalidProfile['errors']->has('phone')
        && $invalidProfile['errors']->has('address')
        && $invalidProfile['errors']->has('photo'),
    'profile validator rejects arrays, NUL, invalid UTF-8, and remote media input'
);
$boundedProfile = ProfileUpdateValidator::profile([
    'name' => str_repeat('n', 121),
    'phone' => str_repeat('p', 51),
    'address' => str_repeat('a', 501),
]);
$check(
    $boundedProfile['errors']->has('name')
        && $boundedProfile['errors']->has('phone')
        && $boundedProfile['errors']->has('address')
        && $boundedProfile['values'] === ['name' => '', 'phone' => '', 'address' => ''],
    'profile validator bounds every persisted and flashed profile value'
);
$uploadProfile = ProfileUpdateValidator::profile(
    ['name' => 'Reader', 'phone' => '', 'address' => ''],
    ['photo' => ['error' => ['nested' => UPLOAD_ERR_OK]]]
);
$check($uploadProfile['errors']->has('photo'), 'profile validator detects a nested upload attempt');
$noUploadProfile = ProfileUpdateValidator::profile(
    ['name' => 'Reader', 'phone' => '', 'address' => ''],
    ['photo' => ['error' => UPLOAD_ERR_NO_FILE]]
);
$check(!$noUploadProfile['errors']->has('photo'), 'profile validator tolerates an explicit no-file upload state');

$spacedPassword = ' 1234567890 ';
$validPassword = ProfileUpdateValidator::password([
    'current_password' => ' current secret ',
    'new_password' => $spacedPassword,
    'confirm_password' => $spacedPassword,
]);
$check(!$validPassword['errors']->any(), 'password validator accepts an exact 12-byte secret');
$check(
    $validPassword['values']['new_password'] === $spacedPassword
        && $validPassword['values']['current_password'] === ' current secret ',
    'password validator never trims secret bytes'
);
$shortPassword = ProfileUpdateValidator::password([
    'current_password' => null,
    'new_password' => str_repeat('x', 11),
    'confirm_password' => ['not-scalar'],
]);
$check(
    $shortPassword['errors']->has('current_password')
        && $shortPassword['errors']->has('new_password')
        && $shortPassword['errors']->has('confirm_password'),
    'password validator rejects null, short, and array-shaped secrets'
);
$longPassword = ProfileUpdateValidator::password([
    'current_password' => "current\0secret",
    'new_password' => str_repeat('x', 73),
    'confirm_password' => str_repeat('x', 73),
]);
$check(
    $longPassword['errors']->has('current_password')
        && $longPassword['errors']->has('new_password')
        && $longPassword['errors']->has('confirm_password'),
    'password validator rejects NUL and bcrypt-truncated values'
);

$memory = new PDO('sqlite::memory:');
$memory->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$memory->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$memory->exec(<<<'SQL'
CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, role TEXT, account_status TEXT);
CREATE TABLE branches (id INTEGER PRIMARY KEY, name TEXT, address TEXT, phone TEXT, email TEXT);
CREATE TABLE messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, user_name TEXT, branch TEXT,
    message TEXT, replied_message TEXT, replied INTEGER DEFAULT 0,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE news (
    id INTEGER PRIMARY KEY, news_id TEXT, title TEXT, content TEXT, date TEXT,
    writer TEXT, admin_id INTEGER
);
CREATE TABLE news_comments (
    id INTEGER PRIMARY KEY AUTOINCREMENT, news_id INTEGER, user_id INTEGER,
    comment TEXT, parent_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE news_reacts (
    id INTEGER PRIMARY KEY AUTOINCREMENT, news_id INTEGER, user_id INTEGER, react_type TEXT
);
INSERT INTO users VALUES (1, 'Database Owner', 'user', 'active');
INSERT INTO users VALUES (2, 'Other Owner', 'user', 'active');
INSERT INTO users VALUES (3, 'Disabled Owner', 'user', 'disabled');
INSERT INTO branches VALUES (1, 'Central', 'One Library Way', '555-0100', 'central@example.test');
INSERT INTO news VALUES (10, 'N10', 'First', 'Body', '2026-07-17', 'Admin', 2);
INSERT INTO news VALUES (11, 'N11', 'Second', 'Body', '2026-07-17', 'Admin', 2);
SQL);

$contactService = new ContactService($memory);
$invalidContact = $contactService->send(['id' => 1], 'Missing branch', ['array']);
$check($invalidContact->has('message'), 'contact service rejects an array-shaped message');
$invalidBranch = $contactService->send(['id' => 1], 'Missing branch', 'Valid message');
$check($invalidBranch->has('branch'), 'contact service requires an exact database-backed branch');
$validContact = $contactService->send(['id' => 1, 'name' => 'Forged Name'], 'Central', 'Owner message');
$contactRow = $memory->query('SELECT user_id, user_name, branch, message FROM messages')->fetch();
$check(
    !$validContact->any()
        && $contactRow === [
            'user_id' => 1,
            'user_name' => 'Database Owner',
            'branch' => 'Central',
            'message' => 'Owner message',
        ],
    'contact service reloads ownership and name instead of trusting request identity'
);
$check(count($contactService->inboxFor(1)) === 1 && $contactService->inboxFor(2) === [], 'contact inbox is scoped to the requested owner ID');

$newsService = new NewsService($memory);
$firstCommentErrors = $newsService->addComment(['id' => 1], 10, 'Top-level comment', null);
$topCommentId = (int) $memory->lastInsertId();
$check(!$firstCommentErrors->any() && $topCommentId > 0, 'news service accepts an owned top-level comment');
$crossParent = $newsService->addComment(['id' => 1], 11, 'Cross article reply', $topCommentId);
$check($crossParent->has('parent_id'), 'news service rejects a parent from another article');
$replyErrors = $newsService->addComment(['id' => 1], 10, 'Reply', $topCommentId);
$replyId = (int) $memory->lastInsertId();
$nestedReply = $newsService->addComment(['id' => 1], 10, 'Nested reply', $replyId);
$check(!$replyErrors->any() && $nestedReply->has('parent_id'), 'news service permits one reply level and rejects nested replies');
$invalidReaction = $newsService->react(['id' => 1], 10, 'laugh');
$check($invalidReaction->has('react_type'), 'news service enforces its reaction allowlist');
$memory->exec("INSERT INTO news_reacts (news_id, user_id, react_type) VALUES (10, 2, 'down')");
$newsService->react(['id' => 1], 10, 'up');
$newsService->react(['id' => 1], 10, 'down');
$ownedReactions = $memory->query('SELECT user_id, react_type FROM news_reacts WHERE news_id = 10 ORDER BY user_id')->fetchAll();
$check(
    $ownedReactions === [
        ['user_id' => 1, 'react_type' => 'down'],
        ['user_id' => 2, 'react_type' => 'down'],
    ],
    'reaction replacement collapses only the current user tuple'
);
$newsService->react(['id' => 1], 10, 'remove');
$remainingReactions = $memory->query('SELECT user_id, react_type FROM news_reacts WHERE news_id = 10')->fetchAll();
$check($remainingReactions === [['user_id' => 2, 'react_type' => 'down']], 'reaction removal preserves another owner tuple');

$owner = ['id' => 71, 'role' => 'user', 'account_status' => 'active'];
$other = ['id' => 72, 'role' => 'user', 'account_status' => 'active'];
$disabled = ['id' => 71, 'role' => 'user', 'account_status' => 'disabled'];
$check(AuthorizationPolicy::ownsOrHasRole($owner, 71), 'active account owns its own resource');
$check(!AuthorizationPolicy::ownsOrHasRole($owner, 72), 'active account cannot claim another user resource');
$check(!AuthorizationPolicy::ownsOrHasRole($other, 71), 'ownership is symmetric and ID-specific');
$check(!AuthorizationPolicy::ownsOrHasRole($disabled, 71), 'database-disabled account owns no protected resource');

/**
 * Run session-sensitive CSRF and flash checks in a fresh PHP process.
 *
 * @return array{exit: int, stdout: string, stderr: string, json: mixed}
 */
$runProbe = static function (string $probe) use ($root): array {
    $bootstrap = <<<'PHP'
umask(0077);
$sessionPath = sys_get_temp_dir() . '/pageflow-phase2b-unit-' . bin2hex(random_bytes(10));
if (!mkdir($sessionPath, 0700) && !is_dir($sessionPath)) {
    throw new RuntimeException('Could not create the private unit-test session directory.');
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
        [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the Phase 2B unit probe.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    return [
        'exit' => $exit,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'json' => $exit === 0 ? json_decode($stdout, true, 512, JSON_THROW_ON_ERROR) : null,
    ];
};

$probe = $runProbe(<<<'PHP'
\PageFlow\Http\SessionManager::start(300, 600, 1000);
$profile = \PageFlow\Security\Csrf::token('account.profile.update');
$password = \PageFlow\Security\Csrf::token('account.password.update');
$contact = \PageFlow\Security\Csrf::token('community.contact.send');
$comment = \PageFlow\Security\Csrf::token('community.news.comment:41');
$reaction = \PageFlow\Security\Csrf::token('community.news.react:41');
$crossIntentRejected = !\PageFlow\Security\Csrf::validate($profile, 'account.password.update')
    && !\PageFlow\Security\Csrf::validate($comment, 'community.news.react:41')
    && !\PageFlow\Security\Csrf::validate($comment, 'community.news.comment:42');

$errors = new \PageFlow\Validation\ErrorBag(['name' => 'Name is required.']);
\PageFlow\Support\Flash::putForm($errors, [
    'action' => 'password',
    'name' => 'Preserved Name',
    'phone' => '555-0102',
    'address' => 'Preserved Address',
    'current_password' => 'never-retain-current',
    'new_password' => 'never-retain-new',
    'confirm_password' => 'never-retain-confirmation',
    '_token' => 'never-retain-token',
    'nested' => [
        'api_secret' => 'never-retain-secret',
        'csrf_token' => 'never-retain-nested-token',
        'safe' => 'retained',
    ],
]);
$form = \PageFlow\Support\Flash::pullForm();

\PageFlow\Security\Csrf::rotate();
echo json_encode([
    'tokens_distinct' => count(array_unique([$profile, $password, $contact, $comment, $reaction])) === 5,
    'cross_intent_rejected' => $crossIntentRejected,
    'profile_replay_rejected' => !\PageFlow\Security\Csrf::validate($profile, 'account.profile.update'),
    'password_replay_rejected' => !\PageFlow\Security\Csrf::validate($password, 'account.password.update'),
    'contact_replay_rejected' => !\PageFlow\Security\Csrf::validate($contact, 'community.contact.send'),
    'comment_replay_rejected' => !\PageFlow\Security\Csrf::validate($comment, 'community.news.comment:41'),
    'reaction_replay_rejected' => !\PageFlow\Security\Csrf::validate($reaction, 'community.news.react:41'),
    'form_input' => $form['input'],
    'form_errors' => $form['errors']->all(),
], JSON_THROW_ON_ERROR);
PHP);

$check($probe['exit'] === 0 && $probe['stderr'] === '', 'Phase 2B session probe completes without warning output');
$result = is_array($probe['json']) ? $probe['json'] : [];
$check(($result['tokens_distinct'] ?? null) === true, 'each Phase 2B mutation intent has a distinct CSRF token');
$check(($result['cross_intent_rejected'] ?? null) === true, 'CSRF tokens are bound to both action and resource');
foreach (['profile', 'password', 'contact', 'comment', 'reaction'] as $action) {
    $check(($result[$action . '_replay_rejected'] ?? null) === true, "{$action} token replay fails after rotation");
}

$input = is_array($result['form_input'] ?? null) ? $result['form_input'] : [];
$encodedInput = json_encode($input, JSON_THROW_ON_ERROR);
$check(
    ($input['name'] ?? null) === 'Preserved Name'
        && ($input['phone'] ?? null) === '555-0102'
        && ($input['address'] ?? null) === 'Preserved Address',
    'profile validation preserves non-secret profile fields through PRG'
);
$check(($input['action'] ?? null) === 'password', 'profile action discriminator survives PRG safely');
$check(($input['nested']['safe'] ?? null) === 'retained', 'nested non-secret form state survives PRG');
$check(
    !str_contains($encodedInput, 'never-retain')
        && !array_key_exists('current_password', $input)
        && !array_key_exists('new_password', $input)
        && !array_key_exists('confirm_password', $input),
    'current, new, confirmation, token, and nested secret values never enter flash state'
);
$check(
    ($result['form_errors']['name'][0] ?? null) === 'Name is required.',
    'validation errors survive exactly one PRG request'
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

echo 'Phase 2B unit checks passed: ' . count($passes) . " assertions.\n";
