<?php

declare(strict_types=1);

use PageFlow\Admin\AccountAdminService;
use PageFlow\Http\Redirect;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;

require_once __DIR__ . '/app/bootstrap.php';

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($requestMethod !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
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

$search = is_string($_GET['search'] ?? null) ? $_GET['search'] : '';
$status = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
$requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$page = is_int($requestedPage) ? $requestedPage : 1;
$service = new AccountAdminService($db);
$listing = $service->ordinaryUsers($search, $status, $page);
$flashMessages = Flash::pull();
$normalizedSearch = strlen(trim($search)) <= 200 ? trim($search) : '';
$normalizedStatus = in_array($status, ['active', 'disabled', 'locked'], true) ? $status : '';

$pageUrl = static function (int $targetPage) use ($normalizedSearch, $normalizedStatus): string {
    return 'users.php?' . http_build_query(array_filter([
        'search' => $normalizedSearch,
        'status' => $normalizedStatus,
        'page' => $targetPage,
    ], static fn (mixed $value): bool => $value !== ''));
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>User accounts - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        header { background:#222; color:#fff; padding:22px; }
        header div { max-width:1100px; margin:auto; display:flex; justify-content:space-between; align-items:center; }
        header a, .button { display:inline-block; border:0; border-radius:7px; padding:8px 14px; background:#ff3366; color:#fff; text-decoration:none; font:inherit; cursor:pointer; }
        main { max-width:1100px; margin:32px auto; padding:0 18px; }
        .panel { background:#fff; border-radius:14px; padding:24px; box-shadow:0 2px 10px #0001; overflow-x:auto; }
        .filters { display:flex; flex-wrap:wrap; gap:10px; margin-bottom:18px; }
        input, select { padding:9px; border:1px solid #aaa; border-radius:6px; font:inherit; }
        table { width:100%; border-collapse:collapse; }
        th, td { padding:10px; border-bottom:1px solid #ddd; text-align:left; vertical-align:middle; }
        th { background:#f0f3f5; }
        .actions { display:flex; gap:7px; align-items:center; flex-wrap:wrap; }
        .actions form { margin:0; }
        .secondary { background:#2274a5; }
        .safe { background:#287a43; }
        .muted { color:#666; }
        .notice { padding:11px 14px; margin:0 0 14px; border-radius:7px; background:#e8f5ed; color:#145d30; }
        .error { background:#fff0f1; color:#8d1524; }
        .pagination { display:flex; justify-content:center; gap:7px; margin-top:20px; }
        .pagination a { padding:7px 11px; border-radius:6px; color:#222; background:#eee; text-decoration:none; }
        .pagination .current { background:#ff3366; color:#fff; }
    </style>
</head>
<body>
<header>
    <div><strong>PageFlow account administration</strong><a href="admin.php">Dashboard</a></div>
</header>
<main>
    <?php foreach ($flashMessages as $message): ?>
        <div class="notice<?= $message['type'] === 'error' ? ' error' : '' ?>" role="status">
            <?= e($message['message']) ?>
        </div>
    <?php endforeach; ?>
    <?php if (($_GET['notice'] ?? null) === 'status-actions-require-post'): ?>
        <div class="notice" role="status">Account status changes must be submitted from the reviewed controls below.</div>
    <?php endif; ?>

    <section class="panel" aria-labelledby="users-heading">
        <h1 id="users-heading">Ordinary user accounts</h1>
        <p class="muted"><?= e($listing['total']) ?> matching account<?= $listing['total'] === 1 ? '' : 's' ?>. Administrator accounts are listed separately and cannot be changed here.</p>

        <form class="filters" method="get" action="users.php">
            <label>Search <input type="search" name="search" maxlength="200" value="<?= e_attr($normalizedSearch) ?>"></label>
            <label>Status
                <select name="status">
                    <option value="">All statuses</option>
                    <?php foreach (['active' => 'Active', 'disabled' => 'Disabled', 'locked' => 'Locked'] as $value => $label): ?>
                        <option value="<?= e_attr($value) ?>"<?= $normalizedStatus === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="button secondary" type="submit">Filter</button>
        </form>

        <?php if ($listing['rows'] === []): ?>
            <p>No user accounts match this filter.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Name</th><th>Username</th><th>Email</th><th>User ID</th><th>Rating</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($listing['rows'] as $user): ?>
                    <?php $targetId = (int) $user['id']; $accountStatus = (string) $user['account_status']; ?>
                    <tr>
                        <td><?= e($user['name'] ?? '') ?></td>
                        <td><?= e($user['username'] ?? '') ?></td>
                        <td><?= e($user['email'] ?? '') ?></td>
                        <td><?= e($user['unique_id'] ?? $targetId) ?></td>
                        <td><?= e($user['rating'] ?? 800) ?></td>
                        <td><?= e(ucfirst($accountStatus)) ?></td>
                        <td class="actions">
                            <a class="button secondary" href="update_user.php?id=<?= e_attr($targetId) ?>">Edit</a>
                            <?php if ($accountStatus === 'active'): ?>
                                <form method="post" action="delete_user.php">
                                    <input type="hidden" name="action" value="account.disable">
                                    <input type="hidden" name="id" value="<?= e_attr($targetId) ?>">
                                    <?= Csrf::field('admin.account.disable:' . $targetId) ?>
                                    <button class="button" type="submit">Disable</button>
                                </form>
                            <?php elseif ($accountStatus === 'disabled'): ?>
                                <form method="post" action="delete_user.php">
                                    <input type="hidden" name="action" value="account.enable">
                                    <input type="hidden" name="id" value="<?= e_attr($targetId) ?>">
                                    <?= Csrf::field('admin.account.enable:' . $targetId) ?>
                                    <button class="button safe" type="submit">Enable</button>
                                </form>
                            <?php else: ?>
                                <span class="muted">Locked</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if ($listing['pages'] > 1): ?>
            <nav class="pagination" aria-label="User account pages">
                <?php for ($number = 1; $number <= $listing['pages']; $number++): ?>
                    <a href="<?= e_attr($pageUrl($number)) ?>"<?= $number === $listing['page'] ? ' class="current" aria-current="page"' : '' ?>><?= e($number) ?></a>
                <?php endfor; ?>
            </nav>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
