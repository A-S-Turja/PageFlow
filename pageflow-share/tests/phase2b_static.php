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

$withoutComments = static function (string $source): string {
    $result = '';
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $result .= is_array($token) ? $token[1] : $token;
    }

    return $result;
};

$hasSqlWrite = static function (string $source) use ($withoutComments): bool {
    return preg_match(
        '/\b(?:INSERT\s+INTO|UPDATE\s+[A-Za-z_][A-Za-z0-9_]*\s+SET|DELETE\s+FROM|REPLACE\s+INTO)\b/i',
        $withoutComments($source)
    ) === 1;
};

$required = [
    'app/Support/Autoloader.php',
    'app/User/ProfileUpdateService.php',
    'app/User/PrivateAccountViewRepository.php',
    'app/Validation/ProfileUpdateValidator.php',
    'app/Community/ContactService.php',
    'app/Community/NewsService.php',
    'profile.php',
    'profile_update.php',
    'update_profile.php',
    'statement.php',
    'receipt.php',
    'contact.php',
    'news.php',
    'book.php',
];
foreach ($required as $path) {
    $check(is_file($root . '/' . $path), "Phase 2B target exists: {$path}");
}

$autoloader = $read('app/Support/Autoloader.php');
$bootstrap = $read('app/bootstrap.php');
$check(str_contains($bootstrap, 'Autoloader::register()'), 'bootstrap registers the PageFlow autoloader');
$check(str_contains($autoloader, "private const PREFIX = 'PageFlow\\\\'"), 'autoloader is restricted to the PageFlow namespace');
$check(
    str_contains($autoloader, "preg_match(")
        && str_contains($autoloader, "[A-Za-z_][A-Za-z0-9_]*")
        && str_contains($autoloader, "str_replace('\\\\', '/', \$relative)"),
    'autoloader accepts only conventional namespace segments'
);
$check(str_contains($autoloader, '!is_link($path)'), 'autoloader refuses a symlink class file');
$check(!str_contains($autoloader, 'eval('), 'autoloader never evaluates caller-controlled source');

$profile = $read('profile.php');
$check(str_contains($profile, 'REQUEST_METHOD'), 'profile has an explicit method boundary');
$check(str_contains($profile, "header('Allow: GET')"), 'profile advertises GET as its only method');
$check(str_contains($profile, 'http_response_code(405)'), 'profile rejects non-GET requests');
$check(str_contains($profile, 'Cache-Control: no-store'), 'profile response is private and non-cacheable');
$check(!$hasSqlWrite($profile), 'profile is read-only and contains no SQL mutation');
$check(!str_contains($profile, 'calculate_user_rating'), 'profile GET no longer recalculates or persists rating');

$statement = $read('statement.php');
$check(str_contains($statement, "header('Allow: GET')"), 'statement advertises GET as its only method');
$check(str_contains($statement, 'http_response_code(405)'), 'statement rejects non-GET requests');
$check(str_contains($statement, 'Cache-Control: no-store'), 'statement response is private and non-cacheable');
$check(!$hasSqlWrite($statement), 'statement is read-only and contains no SQL mutation');

$profileUpdate = $read('profile_update.php');
$profileService = $read('app/User/ProfileUpdateService.php');
$profileValidator = $read('app/Validation/ProfileUpdateValidator.php');
$check(str_contains($profileUpdate, "'profile'") && str_contains($profileUpdate, "'password'"), 'profile editor separates profile and password actions');
$check(str_contains($profileUpdate, "'account.profile.update'"), 'profile action uses a dedicated CSRF intent');
$check(str_contains($profileUpdate, "'account.password.update'"), 'password action uses a dedicated CSRF intent');
$check(str_contains($profileUpdate, 'Csrf::requireValid') || str_contains($profileUpdate, 'Csrf::validate'), 'profile editor validates CSRF before mutation');
$check(str_contains($profileUpdate, 'Csrf::rotate()'), 'profile editor rotates CSRF state after accepted mutation');
$check(str_contains($profileUpdate, 'Flash::putForm'), 'profile validation survives through PRG');
$check(str_contains($profileUpdate, 'Redirect::afterPost'), 'profile editor uses POST/Redirect/GET');
$check(
    preg_match('/UPDATE\s+users\s+SET\s+name\s*=.*phone\s*=.*address\s*=/is', $profileService) === 1,
    'profile action updates only the intended public profile fields'
);
$check(
    preg_match('/UPDATE\s+users\s+SET\s+password\s*=/is', $profileService) === 1,
    'password action has a separate password-only update'
);
$check(!str_contains($profileUpdate, 'move_uploaded_file'), 'profile editor keeps unsafe uploads quarantined');
$check(!str_contains($profileUpdate, 'photo_url'), 'profile editor rejects arbitrary remote profile-image URLs');
$check(str_contains($profileValidator, 'strlen($newPassword) < 12'), 'password validation enforces the Phase 2B minimum length');
$check(str_contains($profileValidator, 'strlen($newPassword) > 72'), 'password validation stays within bcrypt-safe input length');
$check(str_contains($profileService, 'password_verify'), 'password action verifies the current password');
$check(str_contains($profileValidator, 'uploadAttempted'), 'profile validator rejects every attempted upload');

$obsoleteProfile = $read('update_profile.php');
$check(!$hasSqlWrite($obsoleteProfile), 'obsolete profile route contains no SQL mutation or self-credit path');
$check(str_contains($obsoleteProfile, 'profile_update.php'), 'obsolete profile route directs users to the canonical editor');
$check(str_contains($obsoleteProfile, "header('Allow: GET')"), 'obsolete profile route advertises GET only');
$check(str_contains($obsoleteProfile, 'http_response_code(405)'), 'obsolete profile route rejects every mutation method');

$receipt = $read('receipt.php');
$privateViews = $read('app/User/PrivateAccountViewRepository.php');
$check(str_contains($receipt, "header('Allow: GET')"), 'receipt advertises GET as its only method');
$check(str_contains($receipt, 'http_response_code(405)'), 'receipt rejects non-GET methods');
$check(
    preg_match('/WHERE\s+buy\.payment_id\s*=.*buy\.user_id\s*=/is', $privateViews) === 1,
    'receipt lookup binds the payment reference to the authenticated owner'
);
$check(str_contains($receipt, 'Receipt not found.'), 'receipt uses a uniform not-found response');
$check(str_contains($receipt, 'http_response_code(404)'), 'missing or foreign receipts return 404');
$check(str_contains($receipt, 'Cache-Control: no-store'), 'receipt response is private and non-cacheable');

$contact = $read('contact.php');
$contactService = $read('app/Community/ContactService.php');
$check(str_contains($contact, "'contact.send'"), 'contact mutation has an explicit action');
$check(str_contains($contact, "'community.contact.send'"), 'contact mutation uses its dedicated CSRF intent');
$check(str_contains($contact, 'Csrf::requireValid') || str_contains($contact, 'Csrf::validate'), 'contact mutation validates CSRF');
$check(str_contains($contact, 'Csrf::rotate()'), 'contact mutation rejects duplicate token replay');
$check(str_contains($contact, 'Redirect::afterPost'), 'contact mutation uses POST/Redirect/GET');
$check(str_contains($contactService, 'FROM branches WHERE name = :name'), 'contact accepts only a database-backed branch');
$check(
    preg_match('/INSERT\s+INTO\s+messages\s*\(\s*user_id/is', $contactService) === 1,
    'contact persists the reloaded account ID as message ownership'
);
$check(
    preg_match('/WHERE\s+user_id\s*=\s*:?[A-Za-z_]/i', $contactService) === 1,
    'contact inbox is scoped by the current user ID'
);
$check(!str_contains($contact, 'replied_message ='), 'public contact route exposes no administrator reply mutation');

$news = $read('news.php');
$newsService = $read('app/Community/NewsService.php');
$check(str_contains($news, "'news.comment'"), 'news comments have an explicit action');
$check(str_contains($news, "'news.react'"), 'news reactions have an explicit action');
$check(str_contains($news, "'community.news.comment:'"), 'news comments use a resource-bound CSRF intent');
$check(str_contains($news, "'community.news.react:'"), 'news reactions use a resource-bound CSRF intent');
$check(str_contains($news, 'Csrf::rotate()'), 'news mutations rotate CSRF state after success');
$check(str_contains($news, 'Redirect::afterPost'), 'news mutations use POST/Redirect/GET');
$check(
    preg_match('/parent_id.*news_id|news_id.*parent_id/is', $news) === 1,
    'news reply validation binds the parent comment to the selected news item'
);
$check(
    preg_match('/DELETE\s+FROM\s+news_reacts\s+WHERE\s+news_id\s*=.*user_id\s*=/is', $newsService) === 1,
    'reaction replacement deletes only the current user resource tuple'
);
$check(str_contains($newsService, 'BEGIN IMMEDIATE'), 'community writes are serialized in explicit transactions');
$check(str_contains($newsService, "REACTION_TYPES = ['up', 'down', 'remove']"), 'reaction service uses a closed state allowlist');

$book = $read('book.php');
$check(!$hasSqlWrite($book), 'obsolete standalone book route performs no buy, lend, or delete write');
$check(str_contains($book, 'books.php'), 'obsolete standalone book route redirects every GET to the catalogue');
$check(str_contains($book, "header('Allow: GET')"), 'obsolete standalone book route advertises GET only');
$check(str_contains($book, 'http_response_code(405)'), 'obsolete standalone book route rejects POST and other methods');

$deleteNews = $read('delete_news.php');
$check(!$hasSqlWrite($deleteNews), 'obsolete delete-news compatibility route remains non-writing');

foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}

if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}

echo 'Phase 2B static checks passed: ' . count($passes) . " assertions.\n";
