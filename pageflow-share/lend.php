<?php

declare(strict_types=1);

use PageFlow\Admin\AdminOperationRejected;
use PageFlow\Admin\OperationsAdminService;
use PageFlow\Http\Redirect;
use PageFlow\Security\AuthenticationRequired;
use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;

require_once __DIR__ . '/app/bootstrap.php';

header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Method Not Allowed';
    return;
}

$forbidden = static function (): never {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Forbidden';
    exit;
};
$badRequest = static function (): never {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Bad Request';
    exit;
};
$positiveId = static function (mixed $value) use ($badRequest): int {
    $validated = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 2147483647]]
    );
    if ($validated === false) {
        $badRequest();
    }

    return (int) $validated;
};

try {
    $administrator = pageflow_auth()->requireRole(AuthorizationPolicy::ADMIN_ROLE);
} catch (AuthenticationRequired) {
    if ($method === 'GET') {
        Redirect::toLocal('login.php', 302);
    }
    $forbidden();
} catch (AuthorizationDenied) {
    $forbidden();
}

$service = new OperationsAdminService($db);
if ($method === 'POST') {
    $action = $_POST['action'] ?? null;
    if (!is_string($action) || !in_array($action, ['lend.create', 'lend.update'], true)) {
        $badRequest();
    }
    $lendId = null;
    $intent = 'admin.lend.create';
    if ($action === 'lend.update') {
        $lendId = $positiveId($_POST['lend_id'] ?? null);
        $intent = 'admin.lend.update:' . $lendId;
    }
    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, $intent)) {
        $forbidden();
    }
    Csrf::rotate();

    try {
        if ($action === 'lend.create') {
            $createdId = $service->createLend($administrator, $_POST);
            Flash::add('success', 'Lending record #' . $createdId . ' was created.');
        } else {
            $service->updateLend($administrator, (int) $lendId, $_POST);
            Flash::add('success', 'The lending record was updated.');
        }
    } catch (AdminOperationRejected $exception) {
        Flash::add('error', $exception->getMessage());
    } catch (AuthorizationDenied) {
        $forbidden();
    }

    Redirect::afterPost('lend.php');
}

$users = $service->activeUsers();
$branches = $service->branches();
$bookChoices = $service->bookChoices();
$lends = $service->lends();
$editLend = null;
if (array_key_exists('edit', $_GET)) {
    $editId = $positiveId($_GET['edit']);
    foreach ($lends as $lend) {
        if ((int) $lend['id'] === $editId) {
            $editLend = $lend;
            break;
        }
    }
    if ($editLend === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Not Found';
        return;
    }
}
$messages = Flash::pull();
$formRecord = $editLend ?? [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lending Administration - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        header, footer { background:#222; color:#fff; padding:22px; text-align:center; }
        main { max-width:1100px; margin:32px auto; padding:0 18px; }
        .panel { background:#fff; border-radius:14px; padding:24px; margin-bottom:24px; box-shadow:0 2px 10px #0001; }
        .grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:12px; }
        label { display:block; font-weight:700; }
        input, select { box-sizing:border-box; width:100%; margin-top:6px; padding:9px; font:inherit; }
        button, .button { display:inline-block; border:0; border-radius:8px; padding:10px 18px; background:#c82757; color:#fff; text-decoration:none; font:inherit; font-weight:700; cursor:pointer; }
        .secondary { background:#58606b; }
        .notice { padding:12px 16px; border-radius:8px; margin-bottom:12px; background:#e9f8ee; color:#135c2d; }
        .notice.error { background:#fff0f0; color:#8b1111; }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; }
        th, td { border-bottom:1px solid #ddd; padding:10px; text-align:left; }
        th { background:#f1f2f4; }
    </style>
</head>
<body>
<header><h1>PageFlow Lending Administration</h1></header>
<main>
    <?php foreach ($messages as $message): ?>
        <div class="notice <?= $message['type'] === 'error' ? 'error' : '' ?>"><?= e($message['message']) ?></div>
    <?php endforeach; ?>
    <section class="panel">
        <h2><?= $editLend === null ? 'Create lending record' : 'Edit lending record #' . e($editLend['id']) ?></h2>
        <form method="post">
            <input type="hidden" name="action" value="<?= $editLend === null ? 'lend.create' : 'lend.update' ?>">
            <?php if ($editLend === null): ?>
                <?= Csrf::field('admin.lend.create') ?>
            <?php else: ?>
                <input type="hidden" name="lend_id" value="<?= e_attr($editLend['id']) ?>">
                <?= Csrf::field('admin.lend.update:' . (int) $editLend['id']) ?>
            <?php endif; ?>
            <div class="grid">
                <label>User
                    <select name="user_id" required>
                        <option value="">Select user</option>
                        <?php foreach ($users as $user): ?>
                            <option value="<?= e_attr($user['id']) ?>" <?= (int) ($formRecord['user_id'] ?? 0) === (int) $user['id'] ? 'selected' : '' ?>><?= e($user['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Branch
                    <select name="branch_id" required>
                        <option value="">Select branch</option>
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?= e_attr($branch['id']) ?>" <?= (int) ($formRecord['branch_id'] ?? 0) === (int) $branch['id'] ? 'selected' : '' ?>><?= e($branch['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Book
                    <select name="book_id" required>
                        <option value="">Select book</option>
                        <?php foreach ($bookChoices as $book): ?>
                            <option value="<?= e_attr($book['id']) ?>" <?= (int) ($formRecord['book_id'] ?? 0) === (int) $book['id'] ? 'selected' : '' ?>><?= e($book['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Received date
                    <input type="date" name="received_time" required value="<?= e_attr($formRecord['received_time'] ?? '') ?>">
                </label>
                <label>Return date
                    <input type="date" name="return_time" value="<?= e_attr($formRecord['return_time'] ?? '') ?>">
                </label>
                <label>Status
                    <select name="status" required>
                        <?php foreach (['lent' => 'Lent', 'returned' => 'Returned', 'overdue' => 'Overdue'] as $value => $label): ?>
                            <option value="<?= e_attr($value) ?>" <?= ($formRecord['status'] ?? 'lent') === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <p>
                <button type="submit"><?= $editLend === null ? 'Create record' : 'Save record' ?></button>
                <?php if ($editLend !== null): ?><a class="button secondary" href="lend.php">Cancel</a><?php endif; ?>
            </p>
        </form>
    </section>
    <section class="panel">
        <h2>Lending records</h2>
        <div class="table-wrap">
            <table>
                <thead><tr><th>ID</th><th>User</th><th>Branch</th><th>Book</th><th>Dates</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php if ($lends === []): ?>
                    <tr><td colspan="7">No lending records found.</td></tr>
                <?php else: ?>
                    <?php foreach ($lends as $lend): ?>
                        <tr>
                            <td><?= e($lend['id']) ?></td>
                            <td><?= e($lend['user_name'] ?? 'Unknown') ?></td>
                            <td><?= e($lend['branch_name'] ?? 'Unknown') ?></td>
                            <td><?= e($lend['book_title'] ?? 'Unknown') ?></td>
                            <td><?= e($lend['received_time'] ?? '') ?> &ndash; <?= e($lend['return_time'] ?? '') ?></td>
                            <td><?= e($lend['status'] ?? '') ?></td>
                            <td><a class="button secondary" href="lend.php?edit=<?= e_attr($lend['id']) ?>">Edit</a></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <p><a class="button secondary" href="admin.php">Back to dashboard</a></p>
</main>
<footer>&copy; <?= e(date('Y')) ?> PageFlow</footer>
</body>
</html>
