<?php

declare(strict_types=1);

use PageFlow\Community\ContactService;
use PageFlow\Http\Redirect;
use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;

require_once __DIR__ . '/app/bootstrap.php';

$contactService = new ContactService($db);
$contactUser = pageflow_auth()->reloadCurrentUser();
$contactRequestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$contactForbidden = static function (): never {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Forbidden';
    exit;
};

if ($contactRequestMethod === 'POST') {
    if (($_POST['action'] ?? null) !== 'contact.send') {
        http_response_code(400);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Bad Request';
        exit;
    }
    if ($contactUser === null) {
        $contactForbidden();
    }

    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, 'community.contact.send')) {
        $contactForbidden();
    }

    // Every accepted token is single-use, including validation failures.
    Csrf::rotate();

    try {
        $errors = $contactService->send(
            $contactUser,
            $_POST['branch'] ?? null,
            $_POST['message'] ?? null
        );
    } catch (AuthorizationDenied) {
        $contactForbidden();
    }

    if ($errors->any()) {
        $branchInput = is_string($_POST['branch'] ?? null)
            && strlen($_POST['branch']) <= ContactService::MAX_BRANCH_BYTES
            && !str_contains($_POST['branch'], "\0")
            ? trim($_POST['branch'])
            : '';
        $messageInput = is_string($_POST['message'] ?? null)
            && strlen($_POST['message']) <= ContactService::MAX_MESSAGE_BYTES
            && !str_contains($_POST['message'], "\0")
            ? trim($_POST['message'])
            : '';
        Flash::putForm($errors, ['branch' => $branchInput, 'message' => $messageInput]);
        Redirect::afterPost('contact.php');
    }

    Flash::add('success', 'Your message was sent to the branch team.');
    Redirect::afterPost('contact.php');
}
if ($contactRequestMethod !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Method Not Allowed';
    exit;
}

$contactForm = Flash::pullForm();
$contactMessages = Flash::pull();
$contactErrors = $contactForm['errors'];
$contactInput = $contactForm['input'];
$branches = $contactService->branches();
$inbox = $contactUser === null
    ? []
    : $contactService->inboxFor((int) $contactUser['id']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contact - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { background:#f8f8fa; margin:0; font-family:sans-serif; }
        .top { background:#222; color:#fff; }
        .top-inner { max-width:1000px; margin:auto; display:flex; align-items:center; justify-content:space-between; padding:18px 24px; }
        .brand { font-size:2rem; font-weight:700; letter-spacing:2px; }
        .home-link, .primary-button { background:#ff3366; color:#fff; border:0; border-radius:8px; padding:10px 20px; text-decoration:none; font-weight:700; cursor:pointer; }
        .container { max-width:1000px; margin:40px auto; padding:0 18px; }
        .card { background:#fff; border-radius:16px; box-shadow:0 4px 24px #0002; padding:28px; margin-bottom:28px; }
        h1, h2 { color:#222; }
        label { display:block; font-weight:700; margin:12px 0 6px; }
        select, textarea { box-sizing:border-box; width:100%; border:1px solid #aaa; border-radius:8px; padding:10px; font:inherit; }
        textarea { resize:vertical; }
        .notice, .error { border-radius:8px; padding:10px 12px; margin:0 0 12px; }
        .notice { background:#e9f8ee; color:#135c2d; }
        .error { background:#fff0f0; color:#8b1111; }
        table { width:100%; border-collapse:collapse; }
        th, td { border-bottom:1px solid #ddd; padding:10px; text-align:left; vertical-align:top; }
        th { background:#228be6; color:#fff; }
        .conversation { border:1px solid #ddd; border-radius:10px; padding:14px; margin:12px 0; }
        .reply { margin-top:10px; padding:10px; background:#eef6ff; border-radius:8px; }
        .muted { color:#666; font-size:.92rem; }
        @media (max-width:760px) { .card { padding:18px; overflow-x:auto; } }
    </style>
</head>
<body>
    <header class="top">
        <div class="top-inner">
            <div class="brand">PageFlow</div>
            <a class="home-link" href="index.php">Home</a>
        </div>
    </header>

    <main class="container">
        <section class="card">
            <h1>Contact a branch</h1>
            <?php foreach ($contactMessages as $flashMessage): ?>
                <div class="notice"><?= e($flashMessage['message']) ?></div>
            <?php endforeach; ?>
            <?php foreach ($contactErrors->all() as $fieldMessages): ?>
                <?php foreach ($fieldMessages as $errorMessage): ?>
                    <div class="error"><?= e($errorMessage) ?></div>
                <?php endforeach; ?>
            <?php endforeach; ?>

            <?php if ($contactUser !== null): ?>
                <form method="post" action="contact.php">
                    <input type="hidden" name="action" value="contact.send">
                    <?= Csrf::field('community.contact.send') ?>
                    <label for="branch">Branch</label>
                    <select name="branch" id="branch" required>
                        <option value="">Choose a branch</option>
                        <?php foreach ($branches as $branch): ?>
                            <?php $branchName = (string) ($branch['name'] ?? ''); ?>
                            <option value="<?= e_attr($branchName) ?>"<?= ($contactInput['branch'] ?? null) === $branchName ? ' selected' : '' ?>>
                                <?= e($branchName) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <label for="message">Message</label>
                    <textarea name="message" id="message" rows="5" maxlength="<?= e_attr(ContactService::MAX_MESSAGE_BYTES) ?>" required><?= e(is_string($contactInput['message'] ?? null) ? $contactInput['message'] : '') ?></textarea>
                    <p><button class="primary-button" type="submit">Send message</button></p>
                </form>
            <?php else: ?>
                <p><a href="login.php">Sign in</a> to send a message to a branch.</p>
            <?php endif; ?>
        </section>

        <?php if ($contactUser !== null): ?>
            <section class="card" aria-labelledby="inbox-heading">
                <h2 id="inbox-heading">Your messages</h2>
                <?php if ($inbox === []): ?>
                    <p>You have not sent any branch messages.</p>
                <?php endif; ?>
                <?php foreach ($inbox as $message): ?>
                    <article class="conversation">
                        <strong><?= e($message['branch'] ?? '') ?></strong>
                        <div class="muted"><?= e($message['created_at'] ?? '') ?></div>
                        <p><?= nl2br(e($message['message'] ?? '')) ?></p>
                        <?php if ((int) ($message['replied'] ?? 0) === 1 && trim((string) ($message['replied_message'] ?? '')) !== ''): ?>
                            <div class="reply">
                                <strong>Branch reply</strong>
                                <p><?= nl2br(e($message['replied_message'] ?? '')) ?></p>
                            </div>
                        <?php else: ?>
                            <div class="muted">Awaiting a branch reply.</div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <section class="card" aria-labelledby="branches-heading">
            <h2 id="branches-heading">Branch directory</h2>
            <table>
                <thead>
                    <tr><th>Branch</th><th>Address</th><th>Phone</th><th>Email</th></tr>
                </thead>
                <tbody>
                <?php foreach ($branches as $branch): ?>
                    <tr>
                        <td><?= e($branch['name'] ?? '') ?></td>
                        <td><?= e($branch['address'] ?? '') ?></td>
                        <td><?= e($branch['phone'] ?? '') ?></td>
                        <td><?= e($branch['email'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    </main>
</body>
</html>
