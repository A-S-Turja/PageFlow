<?php

declare(strict_types=1);

use PageFlow\Admin\AccountAdminService;
use PageFlow\Admin\AdminActionRejected;
use PageFlow\Http\Redirect;
use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;

require_once __DIR__ . '/app/bootstrap.php';

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Method Not Allowed';
    exit;
}

$administrator = pageflow_auth()->reloadCurrentUser();
if ($administrator === null) {
    Redirect::toLocal('login.php', 302);
}
if (!AuthorizationPolicy::hasRole($administrator, AuthorizationPolicy::ADMIN_ROLE)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Forbidden';
    exit;
}

$rawId = $requestMethod === 'POST' ? ($_POST['id'] ?? null) : ($_GET['id'] ?? null);
$validatedId = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$userId = is_int($validatedId) ? $validatedId : 0;
$service = new AccountAdminService($db);

if ($requestMethod === 'POST') {
    if (($_POST['action'] ?? null) !== 'account.update' || $userId < 1) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Bad Request';
        exit;
    }

    $intent = 'admin.account.update:' . $userId;
    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, $intent)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Forbidden';
        exit;
    }

    // Accepted administrator mutation tokens are single-use even if validation fails.
    Csrf::rotate();
    try {
        $result = $service->updateOrdinaryUser($administrator, $userId, $_POST);
        if ($result['errors']->any()) {
            Flash::putForm($result['errors'], $result['values']);
        } else {
            Flash::add('success', 'The user account details were updated.');
        }
    } catch (AdminActionRejected $exception) {
        Flash::add('error', $exception->getMessage());
    } catch (AuthorizationDenied) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Forbidden';
        exit;
    }

    Redirect::afterPost('update_user.php?id=' . $userId);
}

$user = $service->ordinaryUser($userId);
if (!is_array($user)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'User account not found.';
    exit;
}

$formState = Flash::pullForm();
$messages = Flash::pull();
$errors = $formState['errors'];
$input = $formState['input'];
$value = static function (string $key) use ($input, $user): string {
    $candidate = $input[$key] ?? ($user[$key] ?? '');
    return is_string($candidate) ? $candidate : '';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit user account - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        header { background:#222; color:#fff; padding:22px; }
        header div { max-width:760px; margin:auto; display:flex; justify-content:space-between; align-items:center; }
        header a { color:#fff; }
        main { max-width:720px; margin:32px auto; padding:0 18px; }
        .panel { background:#fff; border-radius:14px; padding:28px; box-shadow:0 2px 10px #0001; }
        label { display:block; margin:13px 0 6px; font-weight:700; }
        input, textarea { box-sizing:border-box; width:100%; padding:10px; border:1px solid #aaa; border-radius:6px; font:inherit; }
        textarea { min-height:110px; resize:vertical; }
        button { margin-top:20px; padding:11px 18px; border:0; border-radius:7px; background:#ff3366; color:#fff; font:inherit; font-weight:700; cursor:pointer; }
        .notice, .error { padding:11px 14px; margin:0 0 14px; border-radius:7px; background:#e8f5ed; color:#145d30; }
        .error { background:#fff0f1; color:#8d1524; }
        .hint { color:#666; }
    </style>
</head>
<body>
<header><div><strong>PageFlow account administration</strong><a href="users.php">Back to users</a></div></header>
<main>
    <?php foreach ($messages as $message): ?>
        <div class="<?= $message['type'] === 'error' ? 'error' : 'notice' ?>" role="status"><?= e($message['message']) ?></div>
    <?php endforeach; ?>
    <?php foreach ($errors->all() as $fieldMessages): ?>
        <?php foreach ($fieldMessages as $error): ?>
            <div class="error" role="alert"><?= e($error) ?></div>
        <?php endforeach; ?>
    <?php endforeach; ?>

    <section class="panel" aria-labelledby="edit-user-heading">
        <h1 id="edit-user-heading">Edit ordinary user</h1>
        <p class="hint">Account #<?= e($userId) ?> · <?= e(ucfirst((string) $user['account_status'])) ?>. Role, status, password, identifier, rating, and image are preserved.</p>
        <form method="post" action="update_user.php">
            <input type="hidden" name="action" value="account.update">
            <input type="hidden" name="id" value="<?= e_attr($userId) ?>">
            <?= Csrf::field('admin.account.update:' . $userId) ?>

            <label for="name">Name</label>
            <input id="name" name="name" maxlength="<?= e_attr(AccountAdminService::MAX_NAME_BYTES) ?>" value="<?= e_attr($value('name')) ?>" required autocomplete="name">

            <label for="username">Username</label>
            <input id="username" name="username" minlength="3" maxlength="<?= e_attr(AccountAdminService::MAX_USERNAME_BYTES) ?>" pattern="[A-Za-z0-9][A-Za-z0-9._-]{2,79}" value="<?= e_attr($value('username')) ?>" required autocomplete="username">

            <label for="email">Email</label>
            <input id="email" type="email" name="email" maxlength="<?= e_attr(AccountAdminService::MAX_EMAIL_BYTES) ?>" value="<?= e_attr($value('email')) ?>" required autocomplete="email">

            <label for="phone">Phone</label>
            <input id="phone" name="phone" maxlength="<?= e_attr(AccountAdminService::MAX_PHONE_BYTES) ?>" value="<?= e_attr($value('phone')) ?>" autocomplete="tel">

            <label for="address">Address</label>
            <textarea id="address" name="address" maxlength="<?= e_attr(AccountAdminService::MAX_ADDRESS_BYTES) ?>" autocomplete="street-address"><?= e($value('address')) ?></textarea>

            <button type="submit">Save public details</button>
        </form>
    </section>
</main>
</body>
</html>
