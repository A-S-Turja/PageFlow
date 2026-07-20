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
    if (($_POST['action'] ?? null) !== 'sale.create') {
        $badRequest();
    }
    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, 'admin.sale.create')) {
        $forbidden();
    }
    Csrf::rotate();

    try {
        $paymentId = $service->createSale($administrator, $_POST);
        Flash::add('success', 'Sale ' . $paymentId . ' was recorded.');
    } catch (AdminOperationRejected $exception) {
        Flash::add('error', $exception->getMessage());
    } catch (AuthorizationDenied) {
        $forbidden();
    }
    Redirect::afterPost('sales.php');
}

$users = $service->activeUsers();
$branches = $service->branches();
$bookChoices = $service->bookChoices();
$sales = $service->sales();
$messages = Flash::pull();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sales Administration - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        header, footer { background:#222; color:#fff; padding:22px; text-align:center; }
        main { max-width:1100px; margin:32px auto; padding:0 18px; }
        .panel { background:#fff; border-radius:14px; padding:24px; margin-bottom:24px; box-shadow:0 2px 10px #0001; }
        .grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:12px; }
        label { display:block; font-weight:700; }
        input, select { box-sizing:border-box; width:100%; margin-top:6px; padding:9px; font:inherit; }
        select[multiple] { min-height:150px; }
        button, .button { display:inline-block; border:0; border-radius:8px; padding:10px 18px; background:#c82757; color:#fff; text-decoration:none; font:inherit; font-weight:700; cursor:pointer; }
        .secondary { background:#58606b; }
        .notice { padding:12px 16px; border-radius:8px; margin-bottom:12px; background:#e9f8ee; color:#135c2d; }
        .notice.error { background:#fff0f0; color:#8b1111; }
        .hint { color:#666; }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; }
        th, td { border-bottom:1px solid #ddd; padding:10px; text-align:left; }
        th { background:#f1f2f4; }
    </style>
</head>
<body>
<header><h1>PageFlow Sales Administration</h1></header>
<main>
    <?php foreach ($messages as $message): ?>
        <div class="notice <?= $message['type'] === 'error' ? 'error' : '' ?>"><?= e($message['message']) ?></div>
    <?php endforeach; ?>
    <section class="panel">
        <h2>Record a sale</h2>
        <p class="hint">The payment total is recalculated from current server-side book prices.</p>
        <form method="post" autocomplete="off">
            <input type="hidden" name="action" value="sale.create">
            <?= Csrf::field('admin.sale.create') ?>
            <div class="grid">
                <label>User
                    <select name="user_id" required>
                        <option value="">Select user</option>
                        <?php foreach ($users as $user): ?>
                            <option value="<?= e_attr($user['id']) ?>"><?= e($user['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Branch
                    <select name="branch_id" required>
                        <option value="">Select branch</option>
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?= e_attr($branch['id']) ?>"><?= e($branch['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Books
                    <select name="book_ids[]" id="book-select" multiple required>
                        <?php foreach ($bookChoices as $book): ?>
                            <option value="<?= e_attr($book['id']) ?>" data-price="<?= e_attr(number_format((float) ($book['price'] ?? 0), 2, '.', '')) ?>"><?= e($book['title']) ?> ($<?= e(number_format((float) ($book['price'] ?? 0), 2)) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Calculated total
                    <input type="text" id="payment-total" value="0.00" readonly>
                </label>
                <label>Payment method
                    <input type="text" name="method" maxlength="80" required>
                </label>
                <label>Payment ID
                    <input type="text" name="payment_id" maxlength="120" pattern="[A-Za-z0-9][A-Za-z0-9._:/-]{0,119}" required>
                </label>
                <label>Date
                    <input type="date" name="date" required>
                </label>
                <label>Time
                    <input type="time" name="time" required>
                </label>
            </div>
            <p><button type="submit">Record sale</button></p>
        </form>
    </section>
    <section class="panel">
        <h2>Sales history</h2>
        <div class="table-wrap">
            <table>
                <thead><tr><th>ID</th><th>User</th><th>Branch</th><th>Book</th><th>Amount</th><th>Method</th><th>Payment ID</th><th>Date / time</th></tr></thead>
                <tbody>
                <?php if ($sales === []): ?>
                    <tr><td colspan="8">No sales found.</td></tr>
                <?php else: ?>
                    <?php foreach ($sales as $sale): ?>
                        <tr>
                            <td><?= e($sale['id']) ?></td>
                            <td><?= e($sale['user_name'] ?? 'Unknown') ?></td>
                            <td><?= e($sale['branch_name'] ?? 'Unknown') ?></td>
                            <td><?= e($sale['book_title'] ?? 'Unknown') ?></td>
                            <td>$<?= e(number_format((float) ($sale['payment_total'] ?? 0), 2)) ?></td>
                            <td><?= e($sale['method'] ?? '') ?></td>
                            <td><?= e($sale['payment_id'] ?? '') ?></td>
                            <td><?= e($sale['time'] ?? '') ?></td>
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
<script>
document.addEventListener('DOMContentLoaded', function () {
    const select = document.getElementById('book-select');
    const total = document.getElementById('payment-total');
    const update = function () {
        let value = 0;
        Array.from(select.selectedOptions).forEach(function (option) {
            value += Number.parseFloat(option.dataset.price || '0') || 0;
        });
        total.value = value.toFixed(2);
    };
    select.addEventListener('change', update);
    update();
});
</script>
</body>
</html>
