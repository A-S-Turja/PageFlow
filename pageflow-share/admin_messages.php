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

$service = new AccountAdminService($db);
if ($requestMethod === 'POST') {
    $validatedId = filter_var($_POST['msg_id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    $messageId = is_int($validatedId) ? $validatedId : 0;
    if (($_POST['action'] ?? null) !== 'message.reply' || $messageId < 1) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Bad Request';
        exit;
    }

    $token = $_POST['_token'] ?? null;
    $intent = 'admin.message.reply:' . $messageId;
    if (!is_string($token) || !Csrf::validate($token, $intent)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Forbidden';
        exit;
    }

    Csrf::rotate();
    try {
        $service->replyToMessage($administrator, $messageId, $_POST['reply'] ?? null);
        Flash::add('success', 'The reply was sent and recorded.');
    } catch (AdminActionRejected $exception) {
        Flash::add('error', $exception->getMessage());
    } catch (AuthorizationDenied) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Forbidden';
        exit;
    }

    Redirect::afterPost('admin_messages.php');
}

$search = is_string($_GET['search'] ?? null) ? $_GET['search'] : '';
$filter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : 'all';
if ($filter === 'not_replied') {
    $filter = 'pending';
}
$validatedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$page = is_int($validatedPage) ? $validatedPage : 1;
$listing = $service->messages($search, $filter, $page);
$flashMessages = Flash::pull();
$normalizedSearch = strlen(trim($search)) <= 200 ? trim($search) : '';
$normalizedFilter = in_array($filter, ['all', 'replied', 'pending'], true) ? $filter : 'all';
$pageUrl = static function (int $targetPage) use ($normalizedSearch, $normalizedFilter): string {
    return 'admin_messages.php?' . http_build_query(array_filter([
        'search' => $normalizedSearch,
        'filter' => $normalizedFilter === 'all' ? '' : $normalizedFilter,
        'page' => $targetPage,
    ], static fn (mixed $value): bool => $value !== ''));
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>User messages - PageFlow administration</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        header { background:#222; color:#fff; padding:22px; }
        header div { max-width:1120px; margin:auto; display:flex; justify-content:space-between; align-items:center; }
        header a { color:#fff; }
        main { max-width:1120px; margin:32px auto; padding:0 18px; }
        .panel { background:#fff; border-radius:14px; padding:24px; box-shadow:0 2px 10px #0001; overflow-x:auto; }
        .filters { display:flex; flex-wrap:wrap; gap:9px; align-items:center; margin-bottom:18px; }
        input, textarea, select { box-sizing:border-box; padding:9px; border:1px solid #aaa; border-radius:6px; font:inherit; }
        textarea { width:100%; min-width:220px; resize:vertical; }
        button, .button { border:0; border-radius:7px; padding:8px 14px; background:#2274a5; color:#fff; text-decoration:none; font:inherit; cursor:pointer; }
        table { width:100%; border-collapse:collapse; }
        th, td { padding:10px; border-bottom:1px solid #ddd; text-align:left; vertical-align:top; }
        th { background:#f0f3f5; }
        td p { margin:0; white-space:pre-wrap; overflow-wrap:anywhere; }
        .notice, .error { padding:11px 14px; margin:0 0 14px; border-radius:7px; background:#e8f5ed; color:#145d30; }
        .error { background:#fff0f1; color:#8d1524; }
        .muted { color:#666; }
        .pagination { display:flex; justify-content:center; gap:7px; margin-top:20px; }
        .pagination a { padding:7px 11px; border-radius:6px; color:#222; background:#eee; text-decoration:none; }
        .pagination .current { background:#ff3366; color:#fff; }
    </style>
</head>
<body>
<header><div><strong>PageFlow user messages</strong><a href="admin.php">Dashboard</a></div></header>
<main>
    <?php foreach ($flashMessages as $message): ?>
        <div class="<?= $message['type'] === 'error' ? 'error' : 'notice' ?>" role="status"><?= e($message['message']) ?></div>
    <?php endforeach; ?>

    <section class="panel" aria-labelledby="messages-heading">
        <h1 id="messages-heading">Branch messages</h1>
        <p class="muted"><?= e($listing['total']) ?> matching message<?= $listing['total'] === 1 ? '' : 's' ?>.</p>
        <form class="filters" method="get" action="admin_messages.php">
            <label for="search">Search</label>
            <input id="search" type="search" name="search" maxlength="200" value="<?= e_attr($normalizedSearch) ?>">
            <label for="filter">Status</label>
            <select id="filter" name="filter">
                <?php foreach (['all' => 'All', 'pending' => 'Pending', 'replied' => 'Replied'] as $value => $label): ?>
                    <option value="<?= e_attr($value) ?>"<?= $normalizedFilter === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit">Filter</button>
        </form>

        <?php if ($listing['rows'] === []): ?>
            <p>No messages match this filter.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>User</th><th>Branch</th><th>Message</th><th>Reply/status</th><th>Date</th></tr></thead>
                <tbody>
                <?php foreach ($listing['rows'] as $message): ?>
                    <?php $messageId = (int) $message['id']; $isReplied = (int) $message['replied'] === 1; ?>
                    <tr>
                        <td><?= e($message['user_name'] ?? 'Unknown') ?></td>
                        <td><?= e($message['branch'] ?? '') ?></td>
                        <td><p><?= e($message['message'] ?? '') ?></p></td>
                        <td>
                            <?php if ($isReplied): ?>
                                <strong>Replied</strong>
                                <p><?= e($message['replied_message'] ?? '') ?></p>
                            <?php else: ?>
                                <form method="post" action="admin_messages.php">
                                    <input type="hidden" name="action" value="message.reply">
                                    <input type="hidden" name="msg_id" value="<?= e_attr($messageId) ?>">
                                    <?= Csrf::field('admin.message.reply:' . $messageId) ?>
                                    <label for="reply-<?= e_attr($messageId) ?>">Reply</label>
                                    <textarea id="reply-<?= e_attr($messageId) ?>" name="reply" rows="3" maxlength="<?= e_attr(AccountAdminService::MAX_REPLY_BYTES) ?>" required></textarea>
                                    <button type="submit">Send reply</button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <td><?= e($message['created_at'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if ($listing['pages'] > 1): ?>
            <nav class="pagination" aria-label="Message pages">
                <?php for ($number = 1; $number <= $listing['pages']; $number++): ?>
                    <a href="<?= e_attr($pageUrl($number)) ?>"<?= $number === $listing['page'] ? ' class="current" aria-current="page"' : '' ?>><?= e($number) ?></a>
                <?php endfor; ?>
            </nav>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
