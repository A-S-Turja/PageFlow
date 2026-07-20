<?php

declare(strict_types=1);

use PageFlow\Http\LocalUrl;
use PageFlow\Security\Csrf;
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
    echo 'Profile not found.';
    return;
}

$purchases = $repository->purchases($userId);
$loans = $repository->loans($userId);
$attendance = $repository->attendance($userId);
$amounts = $repository->amounts($userId);
$profilePhoto = LocalUrl::withFallback($profile['photo'] ?? null, 'assets/default-profile.png');
$rating = max(0, (int) ($profile['rating'] ?? 800));

$ratingTitle = static function (int $value, string $role): string {
    $title = match (true) {
        $value >= 4000 => 'Tourist',
        $value >= 3000 => 'Legendary Grandmaster',
        $value >= 2600 => 'International Grandmaster',
        $value >= 2400 => 'Grandmaster',
        $value >= 2300 => 'International Master',
        $value >= 2100 => 'Master',
        $value >= 1900 => 'Candidate Master',
        $value >= 1600 => 'Expert',
        $value >= 1400 => 'Specialist',
        $value >= 1200 => 'Pupil',
        default => 'Newbie',
    };

    return ($role === 'admin' ? 'Admin' : 'User') . ' ' . $title;
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>My Profile - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        .top { padding:32px 20px; text-align:center; color:#fff; background:linear-gradient(90deg,#ff3366,#ffb347); }
        .top h1 { margin:0 0 6px; }
        .nav { display:flex; justify-content:center; gap:12px; flex-wrap:wrap; margin:24px; }
        .button { border:0; border-radius:24px; background:#ff3366; color:#fff; padding:10px 24px; font:inherit; font-weight:700; text-decoration:none; cursor:pointer; }
        .button.secondary { background:#228be6; }
        .button.dark { background:#333; }
        .layout { max-width:1120px; margin:0 auto 48px; padding:0 20px; }
        .card { background:#fff; border-radius:16px; box-shadow:0 2px 10px #0001; padding:24px; margin-bottom:24px; }
        .identity { display:grid; grid-template-columns:auto 1fr; gap:22px; align-items:center; }
        .photo { width:110px; height:110px; border-radius:50%; object-fit:cover; background:#eee; border:4px solid #fff; box-shadow:0 3px 16px #0002; }
        .identity h2 { margin:0 0 8px; color:#ff3366; }
        .metadata { display:grid; grid-template-columns:130px 1fr; gap:8px 16px; margin-top:18px; }
        .metadata dt { font-weight:700; color:#b51f4a; }
        .metadata dd { margin:0; overflow-wrap:anywhere; }
        .rating { color:#228be6; font-weight:700; }
        h3 { color:#ff3366; }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; }
        th, td { padding:10px; text-align:left; border-bottom:1px solid #e8e8e8; vertical-align:top; }
        th { color:#9b173d; }
        .empty { text-align:center; color:#777; font-style:italic; }
        .inline { display:inline; }
        @media (max-width:620px) { .identity { grid-template-columns:1fr; text-align:center; } .photo { margin:auto; } .metadata { grid-template-columns:1fr; } }
    </style>
</head>
<body>
    <header class="top">
        <h1>My Profile</h1>
        <div>Your PageFlow account and activity</div>
    </header>

    <nav class="nav" aria-label="Profile navigation">
        <a class="button" href="index.php">&larr; Home</a>
        <a class="button secondary" href="profile_update.php">Update profile</a>
        <a class="button dark" href="statement.php" target="_blank" rel="noopener">Print statement</a>
        <form class="inline" method="post" action="logout.php">
            <?= Csrf::field('account.logout') ?>
            <button class="button dark" type="submit">Logout</button>
        </form>
    </nav>

    <main class="layout">
        <section class="card identity" aria-labelledby="identity-heading">
            <img class="photo" src="<?= e_attr($profilePhoto) ?>" alt="Profile photo">
            <div>
                <h2 id="identity-heading"><?= e($profile['name'] ?? '') ?></h2>
                <div class="rating">
                    Rating <?= e($rating) ?> &middot;
                    <?= e($ratingTitle($rating, (string) ($profile['role'] ?? 'user'))) ?>
                </div>
                <dl class="metadata">
                    <dt>Account ID</dt><dd><?= e($profile['unique_id'] ?? '') ?></dd>
                    <dt>Role</dt><dd><?= e($profile['role'] ?? '') ?></dd>
                    <dt>Username</dt><dd><?= e($profile['username'] ?? '') ?></dd>
                    <dt>Email</dt><dd><?= e($profile['email'] ?? '') ?></dd>
                    <dt>Phone</dt><dd><?= e($profile['phone'] ?? '') ?></dd>
                    <dt>Address</dt><dd><?= e($profile['address'] ?? '') ?></dd>
                </dl>
            </div>
        </section>

        <section class="card" aria-labelledby="loans-heading">
            <h3 id="loans-heading">My lending history</h3>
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

        <section class="card" aria-labelledby="purchases-heading">
            <h3 id="purchases-heading">My purchases and receipts</h3>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Book</th><th>Branch</th><th>Date</th><th>Method</th><th>Payment</th><th>Receipt</th></tr></thead>
                    <tbody>
                    <?php if ($purchases === []): ?>
                        <tr><td colspan="6" class="empty">No purchase history found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($purchases as $purchase): ?>
                            <?php
                            $paymentId = is_string($purchase['payment_id'] ?? null)
                                ? $purchase['payment_id']
                                : '';
                            $receiptUrl = LocalUrl::withFallback(
                                'receipt.php?payment_id=' . rawurlencode($paymentId),
                                'profile.php'
                            );
                            ?>
                            <tr>
                                <td><?= e($purchase['title'] ?? 'Unavailable') ?></td>
                                <td><?= e($purchase['branch'] ?? '') ?></td>
                                <td><?= e($purchase['time'] ?? '') ?></td>
                                <td><?= e($purchase['method'] ?? '') ?></td>
                                <td>$<?= e(number_format((float) ($purchase['payment_total'] ?? 0), 2)) ?></td>
                                <td>
                                    <?php if ($paymentId !== '' && $receiptUrl !== 'profile.php'): ?>
                                        <a href="<?= e_attr($receiptUrl) ?>" target="_blank" rel="noopener">View</a>
                                    <?php else: ?>
                                        Unavailable
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card" aria-labelledby="attendance-heading">
            <h3 id="attendance-heading">My branch attendance</h3>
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

        <section class="card" aria-labelledby="amounts-heading">
            <h3 id="amounts-heading">My account amounts</h3>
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
    </main>
</body>
</html>
