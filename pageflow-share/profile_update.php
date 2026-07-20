<?php

declare(strict_types=1);

use PageFlow\Http\Redirect;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;
use PageFlow\User\ProfileUpdateService;
use PageFlow\Validation\ErrorBag;

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/Validation/ProfileUpdateValidator.php';
require_once __DIR__ . '/app/User/ProfileUpdateService.php';

header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Method Not Allowed';
    return;
}

$pageflowCurrentUser = pageflow_auth()->requireUser();
$userId = (int) $pageflowCurrentUser['id'];

if ($requestMethod === 'POST') {
    $action = $_POST['action'] ?? null;
    $intent = is_string($action) ? match ($action) {
        'profile' => 'account.profile.update',
        'password' => 'account.password.update',
        default => null,
    } : null;

    if ($intent === null) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Bad Request';
        return;
    }

    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, $intent)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Forbidden';
        return;
    }

    // A valid action token is single-use. Rotating before validation or a
    // database write prevents replay of both successful and rejected forms.
    Csrf::rotate();
    $service = new ProfileUpdateService($db);

    if ($action === 'profile') {
        $result = $service->updateProfile($userId, $_POST, $_FILES);
        if ($result['errors']->any()) {
            Flash::putForm($result['errors'], [
                'form' => 'profile',
                'name' => $result['input']['name'],
                'phone' => $result['input']['phone'],
                'address' => $result['input']['address'],
            ]);
        } else {
            pageflow_auth()->reloadCurrentUser();
            Flash::add('success', 'Your profile details were updated.');
        }
    } else {
        $errors = $service->changePassword($userId, $_POST);
        if ($errors->any()) {
            // Only a non-secret form discriminator is retained for PRG.
            Flash::putForm($errors, ['form' => 'password']);
        } else {
            if (!pageflow_auth()->refreshAfterCredentialChange($userId)) {
                throw new RuntimeException('The authenticated account could not be refreshed.');
            }
            Flash::add('success', 'Your password was updated.');
        }
    }

    Redirect::afterPost('profile_update.php');
}

$formState = Flash::pullForm();
$messages = Flash::pull();
$errors = $formState['errors'];
$oldInput = $formState['input'];
$oldForm = is_string($oldInput['form'] ?? null) ? $oldInput['form'] : '';

$profileValue = static function (string $field) use ($oldForm, $oldInput, $pageflowCurrentUser): string {
    $value = $oldForm === 'profile' ? ($oldInput[$field] ?? null) : null;
    if (!is_string($value)) {
        $value = is_string($pageflowCurrentUser[$field] ?? null)
            ? $pageflowCurrentUser[$field]
            : '';
    }

    return $value;
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Update Profile - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { background:#f8f8fa; margin:0; font-family:sans-serif; color:#222; }
        .top { background:linear-gradient(90deg,#ff3366,#ffb347); color:#fff; padding:32px 20px; text-align:center; }
        .top h1 { margin:0; }
        .actions { display:flex; justify-content:center; margin:24px 0; }
        .back { background:#ff3366; color:#fff; padding:10px 24px; border-radius:24px; text-decoration:none; font-weight:600; }
        .layout { max-width:960px; margin:0 auto 48px; display:grid; grid-template-columns:repeat(auto-fit,minmax(300px,1fr)); gap:24px; padding:0 20px; }
        .panel { background:#fff; border-radius:16px; box-shadow:0 2px 10px #0001; padding:26px; }
        .panel h2 { margin-top:0; color:#ff3366; }
        label { display:block; margin:14px 0 6px; font-weight:600; }
        input, textarea { width:100%; box-sizing:border-box; padding:11px; border:1px solid #ccc; border-radius:8px; font:inherit; }
        textarea { min-height:110px; resize:vertical; }
        button { width:100%; margin-top:18px; padding:12px; border:0; border-radius:8px; background:#ff3366; color:#fff; font:inherit; font-weight:700; cursor:pointer; }
        .notice, .error { max-width:920px; margin:12px auto; padding:12px 18px; border-radius:10px; box-sizing:border-box; }
        .notice { background:#e7f7ed; color:#146b35; }
        .error { background:#fff0f3; color:#9d1533; }
        .hint { color:#666; font-size:.95rem; }
    </style>
</head>
<body>
    <header class="top">
        <h1>Update Profile</h1>
        <p>Manage your contact details and account password.</p>
    </header>

    <nav class="actions" aria-label="Account navigation">
        <a class="back" href="profile.php">&larr; Back to profile</a>
    </nav>

    <?php foreach ($messages as $message): ?>
        <div class="<?= $message['type'] === 'error' ? 'error' : 'notice' ?>" role="status">
            <?= e($message['message']) ?>
        </div>
    <?php endforeach; ?>
    <?php foreach ($errors->all() as $fieldMessages): ?>
        <?php foreach ($fieldMessages as $message): ?>
            <div class="error" role="alert"><?= e($message) ?></div>
        <?php endforeach; ?>
    <?php endforeach; ?>

    <main class="layout">
        <section class="panel" aria-labelledby="profile-details-heading">
            <h2 id="profile-details-heading">Profile details</h2>
            <form method="post" action="profile_update.php">
                <?= Csrf::field('account.profile.update') ?>
                <input type="hidden" name="action" value="profile">

                <label for="profile-name">Full name</label>
                <input id="profile-name" type="text" name="name" maxlength="120" value="<?= e_attr($profileValue('name')) ?>" required autocomplete="name">

                <label for="profile-phone">Phone</label>
                <input id="profile-phone" type="tel" name="phone" maxlength="50" value="<?= e_attr($profileValue('phone')) ?>" autocomplete="tel">

                <label for="profile-address">Address</label>
                <textarea id="profile-address" name="address" maxlength="500" autocomplete="street-address"><?= e($profileValue('address')) ?></textarea>

                <p class="hint">Your existing profile image is preserved. Image changes remain unavailable.</p>
                <button type="submit">Save profile details</button>
            </form>
        </section>

        <section class="panel" aria-labelledby="password-heading">
            <h2 id="password-heading">Change password</h2>
            <form method="post" action="profile_update.php">
                <?= Csrf::field('account.password.update') ?>
                <input type="hidden" name="action" value="password">

                <label for="current-password">Current password</label>
                <input id="current-password" type="password" name="current_password" required autocomplete="current-password">

                <label for="new-password">New password</label>
                <input id="new-password" type="password" name="new_password" minlength="12" maxlength="72" required autocomplete="new-password">

                <label for="confirm-password">Confirm new password</label>
                <input id="confirm-password" type="password" name="confirm_password" minlength="12" maxlength="72" required autocomplete="new-password">

                <p class="hint">Use 12–72 bytes and choose a password different from your current one.</p>
                <button type="submit">Change password</button>
            </form>
        </section>
    </main>
</body>
</html>
