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
$paymentId = $_GET['payment_id'] ?? null;
$paymentIdIsValid = is_string($paymentId)
    && $paymentId !== ''
    && strlen($paymentId) <= 200
    && !str_contains($paymentId, "\0")
    && preg_match('/[\x00-\x1f\x7f]/', $paymentId) !== 1;

$receipt = null;
if ($paymentIdIsValid) {
    $repository = new PrivateAccountViewRepository($db);
    $receipt = $repository->receipt((int) $pageflowCurrentUser['id'], $paymentId);
}

if (!is_array($receipt)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Receipt not found.';
    return;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Payment Receipt - PageFlow</title>
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        .receipt { max-width:540px; margin:40px auto; padding:32px; background:#fff; border-radius:16px; box-shadow:0 2px 10px #0001; }
        h1 { margin-top:0; text-align:center; color:#ff3366; }
        dl { display:grid; grid-template-columns:145px 1fr; gap:10px 16px; margin:28px 0; }
        dt { font-weight:700; }
        dd { margin:0; overflow-wrap:anywhere; }
        .actions { display:flex; justify-content:center; gap:12px; flex-wrap:wrap; }
        .button { border:0; border-radius:8px; background:#ff3366; color:#fff; padding:11px 24px; font:inherit; text-decoration:none; cursor:pointer; }
        @media print { body { background:#fff; } .receipt { margin:0 auto; box-shadow:none; } .actions { display:none; } }
    </style>
</head>
<body>
    <main class="receipt">
        <h1>PageFlow Payment Receipt</h1>
        <dl>
            <dt>Name</dt><dd><?= e($receipt['user_name'] ?? '') ?></dd>
            <dt>Email</dt><dd><?= e($receipt['email'] ?? '') ?></dd>
            <dt>User ID</dt><dd><?= e($receipt['unique_id'] ?? '') ?></dd>
            <dt>Book</dt><dd><?= e($receipt['title'] ?? 'Unavailable') ?></dd>
            <dt>Branch</dt><dd><?= e($receipt['branch'] ?? '') ?></dd>
            <dt>Date</dt><dd><?= e($receipt['time'] ?? '') ?></dd>
            <dt>Payment ID</dt><dd><?= e($receipt['payment_id'] ?? '') ?></dd>
            <dt>Amount</dt><dd>$<?= e(number_format((float) ($receipt['payment_total'] ?? 0), 2)) ?></dd>
            <dt>Method</dt><dd><?= e($receipt['method'] ?? '') ?></dd>
        </dl>
        <div class="actions">
            <a class="button" href="profile.php">Back to profile</a>
            <button class="button" type="button" onclick="window.print()">Print receipt</button>
        </div>
    </main>
</body>
</html>
