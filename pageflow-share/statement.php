<?php

declare(strict_types=1);

use PageFlow\User\PrivateAccountViewRepository;

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/User/PrivateAccountViewRepository.php';

header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($requestMethod !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Method Not Allowed';
    return;
}

$pageflowCurrentUser = pageflow_auth()->requireUser();
$userId = (int) $pageflowCurrentUser['id'];
$repository = new PrivateAccountViewRepository($db);
$profile = $repository->profile($userId);

if (!is_array($profile)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Statement not found.';
    return;
}

$purchases = $repository->purchases($userId);
$loans = $repository->loans($userId);
$attendance = $repository->attendance($userId);
$amounts = $repository->amounts($userId);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Account Statement - PageFlow</title>
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        .statement { max-width:1040px; margin:40px auto; background:#fff; border-radius:18px; box-shadow:0 4px 22px #0001; padding:34px; }
        .brand { text-align:center; color:#ff3366; }
        .identity { text-align:center; color:#555; margin-bottom:30px; }
        h2 { margin-top:32px; padding-left:10px; border-left:5px solid #ff3366; color:#333; }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; margin-bottom:24px; }
        th, td { padding:10px 12px; border-bottom:1px solid #e6e6e6; text-align:left; vertical-align:top; }
        th { background:#ff3366; color:#fff; }
        .empty { color:#777; text-align:center; font-style:italic; }
        .actions { display:flex; justify-content:center; gap:12px; margin-top:28px; }
        .button { border:0; border-radius:8px; background:#ff3366; color:#fff; padding:11px 24px; font:inherit; text-decoration:none; cursor:pointer; }
        @media print { body { background:#fff; } .statement { margin:0; max-width:none; box-shadow:none; } .actions { display:none; } }
    </style>
</head>
<body>
    <main class="statement">
        <header>
            <h1 class="brand">PageFlow Account Statement</h1>
            <div class="identity">
                <strong><?= e($profile['name'] ?? '') ?></strong>
                &middot; <?= e($profile['email'] ?? '') ?>
                &middot; ID <?= e($profile['unique_id'] ?? '') ?>
            </div>
        </header>

        <section aria-labelledby="purchase-heading">
            <h2 id="purchase-heading">Purchase history</h2>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Book</th><th>Branch</th><th>Date</th><th>Method</th><th>Payment</th></tr></thead>
                    <tbody>
                    <?php if ($purchases === []): ?>
                        <tr><td colspan="5" class="empty">No purchase history found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($purchases as $purchase): ?>
                            <tr>
                                <td><?= e($purchase['title'] ?? 'Unavailable') ?></td>
                                <td><?= e($purchase['branch'] ?? '') ?></td>
                                <td><?= e($purchase['time'] ?? '') ?></td>
                                <td><?= e($purchase['method'] ?? '') ?></td>
                                <td>$<?= e(number_format((float) ($purchase['payment_total'] ?? 0), 2)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section aria-labelledby="loan-heading">
            <h2 id="loan-heading">Lending history</h2>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Book</th><th>Branch</th><th>Received</th><th>Due</th><th>Returned</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php if ($loans === []): ?>
                        <tr><td colspan="6" class="empty">No lending history found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($loans as $loan): ?>
                            <tr>
                                <td><?= e($loan['title'] ?? 'Unavailable') ?></td>
                                <td><?= e($loan['branch'] ?? '') ?></td>
                                <td><?= e($loan['received_time'] ?? '') ?></td>
                                <td><?= e($loan['return_time'] ?? '') ?></td>
                                <td><?= e($loan['returned_time'] ?? '') ?></td>
                                <td><?= e($loan['status'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section aria-labelledby="attendance-heading">
            <h2 id="attendance-heading">Branch attendance</h2>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Branch</th><th>Date</th><th>Entry</th><th>Exit</th></tr></thead>
                    <tbody>
                    <?php if ($attendance === []): ?>
                        <tr><td colspan="4" class="empty">No attendance found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($attendance as $visit): ?>
                            <tr>
                                <td><?= e($visit['branch_name'] ?? 'Unavailable') ?></td>
                                <td><?= e($visit['date'] ?? '') ?></td>
                                <td><?= e($visit['entry_time'] ?? '') ?></td>
                                <td><?= e($visit['leave_time'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section aria-labelledby="amount-heading">
            <h2 id="amount-heading">Account amounts</h2>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Change</th><th>Reason</th><th>Date</th><th>Balance</th></tr></thead>
                    <tbody>
                    <?php if ($amounts === []): ?>
                        <tr><td colspan="4" class="empty">No amount history found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($amounts as $amount): ?>
                            <?php $change = (float) ($amount['change'] ?? 0); ?>
                            <tr>
                                <td><?= $change >= 0 ? '+' : '-' ?>$<?= e(number_format(abs($change), 2)) ?></td>
                                <td><?= e($amount['reason'] ?? '') ?></td>
                                <td><?= e($amount['date'] ?? '') ?></td>
                                <td>$<?= e(number_format((float) ($amount['final_amount'] ?? 0), 2)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="actions">
            <a class="button" href="profile.php">Back to profile</a>
            <button class="button" type="button" onclick="window.print()">Print statement</button>
        </div>
    </main>
</body>
</html>
