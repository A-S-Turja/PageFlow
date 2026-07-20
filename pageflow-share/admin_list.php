<?php

declare(strict_types=1);

use PageFlow\Admin\AccountAdminService;
use PageFlow\Http\Redirect;
use PageFlow\Security\AuthorizationPolicy;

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
$normalizedSearch = strlen(trim($search)) <= 200 ? trim($search) : '';
$administrators = (new AccountAdminService($db))->administrators($search);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Administrators - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        header { background:#222; color:#fff; padding:22px; }
        header div { max-width:900px; margin:auto; display:flex; justify-content:space-between; align-items:center; }
        header a { color:#fff; }
        main { max-width:900px; margin:32px auto; padding:0 18px; }
        .panel { background:#fff; border-radius:14px; padding:24px; box-shadow:0 2px 10px #0001; overflow-x:auto; }
        form { display:flex; gap:9px; margin:0 0 20px; }
        input { flex:1; padding:9px; border:1px solid #aaa; border-radius:6px; font:inherit; }
        button { border:0; border-radius:7px; padding:9px 16px; background:#2274a5; color:#fff; font:inherit; }
        table { width:100%; border-collapse:collapse; }
        th, td { padding:10px; border-bottom:1px solid #ddd; text-align:left; }
        th { background:#f0f3f5; }
        .muted { color:#666; }
    </style>
</head>
<body>
<header><div><strong>PageFlow administrator directory</strong><a href="admin.php">Dashboard</a></div></header>
<main>
    <section class="panel" aria-labelledby="administrators-heading">
        <h1 id="administrators-heading">Administrators</h1>
        <p class="muted">This is a read-only directory. Administrator privileges cannot be edited through the ordinary-user tools.</p>
        <form method="get" action="admin_list.php">
            <label class="muted" for="search">Search</label>
            <input id="search" type="search" name="search" maxlength="200" value="<?= e_attr($normalizedSearch) ?>" placeholder="Name, email, or numeric ID">
            <button type="submit">Search</button>
        </form>
        <?php if ($administrators === []): ?>
            <p>No administrators match this search.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Name</th><th>Email</th><th>Admin ID</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($administrators as $admin): ?>
                    <tr>
                        <td><?= e($admin['name'] ?? '') ?></td>
                        <td><?= e($admin['email'] ?? '') ?></td>
                        <td><?= e($admin['unique_id'] ?? $admin['id'] ?? '') ?></td>
                        <td><?= e(ucfirst((string) ($admin['account_status'] ?? ''))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
