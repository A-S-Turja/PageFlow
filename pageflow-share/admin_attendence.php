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
    if (!is_string($action) || !in_array($action, [
        'attendance.create',
        'attendance.update',
        'attendance.delete',
    ], true)) {
        $badRequest();
    }
    $attendanceId = null;
    $intent = 'admin.attendance.create';
    if ($action !== 'attendance.create') {
        $attendanceId = $positiveId($_POST['attendance_id'] ?? null);
        $intent = $action === 'attendance.update'
            ? 'admin.attendance.update:' . $attendanceId
            : 'admin.attendance.delete:' . $attendanceId;
    }
    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, $intent)) {
        $forbidden();
    }
    Csrf::rotate();

    try {
        if ($action === 'attendance.create') {
            $createdId = $service->createAttendance($administrator, $_POST);
            Flash::add('success', 'Attendance record #' . $createdId . ' was created.');
        } elseif ($action === 'attendance.update') {
            $service->updateAttendance($administrator, (int) $attendanceId, $_POST);
            Flash::add('success', 'The attendance record was updated.');
        } else {
            $service->deleteAttendance($administrator, (int) $attendanceId);
            Flash::add('success', 'The attendance record was deleted.');
        }
    } catch (AdminOperationRejected $exception) {
        Flash::add('error', $exception->getMessage());
    } catch (AuthorizationDenied) {
        $forbidden();
    }
    Redirect::afterPost('admin_attendence.php');
}

$users = $service->activeUsers();
$branches = $service->branches();
$search = $_GET['search'] ?? '';
$branchSearch = $_GET['branch'] ?? '';
$dateSearch = $_GET['date'] ?? '';
try {
    $entries = $service->attendance($search, $branchSearch, $dateSearch);
} catch (AdminOperationRejected) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Bad Request';
    return;
}
$search = is_string($search) && strlen($search) <= 160 ? trim($search) : '';
$branchSearch = is_string($branchSearch) ? $branchSearch : '';
$dateSearch = is_string($dateSearch) ? $dateSearch : '';
$messages = Flash::pull();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Attendance Administration - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        header, footer { background:#222; color:#fff; padding:22px; text-align:center; }
        main { max-width:1150px; margin:32px auto; padding:0 18px; }
        .panel { background:#fff; border-radius:14px; padding:24px; margin-bottom:24px; box-shadow:0 2px 10px #0001; }
        .grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(175px,1fr)); gap:12px; }
        label { display:block; font-weight:700; }
        input, select { box-sizing:border-box; width:100%; margin-top:6px; padding:9px; font:inherit; }
        button, .button { display:inline-block; border:0; border-radius:8px; padding:10px 18px; background:#c82757; color:#fff; text-decoration:none; font:inherit; font-weight:700; cursor:pointer; }
        .secondary { background:#58606b; }
        .danger { background:#a61b2b; }
        .notice { padding:12px 16px; border-radius:8px; margin-bottom:12px; background:#e9f8ee; color:#135c2d; }
        .notice.error { background:#fff0f0; color:#8b1111; }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; }
        th, td { border-bottom:1px solid #ddd; padding:10px; text-align:left; vertical-align:top; }
        th { background:#f1f2f4; }
        details { min-width:260px; }
        details form { margin-top:10px; }
        .actions { display:flex; flex-wrap:wrap; gap:8px; align-items:end; }
        .actions form { margin:0; }
    </style>
</head>
<body>
<header><h1>PageFlow Attendance Administration</h1></header>
<main>
    <?php foreach ($messages as $message): ?>
        <div class="notice <?= $message['type'] === 'error' ? 'error' : '' ?>"><?= e($message['message']) ?></div>
    <?php endforeach; ?>
    <section class="panel">
        <h2>Add attendance</h2>
        <form method="post">
            <input type="hidden" name="action" value="attendance.create">
            <?= Csrf::field('admin.attendance.create') ?>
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
                <label>Date <input type="date" name="date" value="<?= e_attr(date('Y-m-d')) ?>" required></label>
                <label>Entry time <input type="time" name="entry_time" step="1" required></label>
                <label>Leave time <input type="time" name="leave_time" step="1"></label>
            </div>
            <p><button type="submit">Add attendance</button></p>
        </form>
    </section>
    <section class="panel">
        <h2>Attendance records</h2>
        <form method="get" class="actions">
            <label>User ID or name <input type="search" name="search" maxlength="160" value="<?= e_attr($search) ?>"></label>
            <label>Branch
                <select name="branch">
                    <option value="">All branches</option>
                    <?php foreach ($branches as $branch): ?>
                        <option value="<?= e_attr($branch['id']) ?>" <?= $branchSearch === (string) $branch['id'] ? 'selected' : '' ?>><?= e($branch['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Date <input type="date" name="date" value="<?= e_attr($dateSearch) ?>"></label>
            <button type="submit">Search</button>
            <a class="button secondary" href="admin_attendence.php">Clear</a>
        </form>
        <div class="table-wrap">
            <table>
                <thead><tr><th>ID</th><th>User</th><th>Branch</th><th>Date</th><th>Entry</th><th>Leave</th><th>Actions</th></tr></thead>
                <tbody>
                <?php if ($entries === []): ?>
                    <tr><td colspan="7">No attendance records found.</td></tr>
                <?php else: ?>
                    <?php foreach ($entries as $entry): ?>
                        <tr>
                            <td><?= e($entry['id']) ?></td>
                            <td><?= e($entry['user_name'] ?? 'Unknown') ?> (#<?= e($entry['user_id']) ?>)</td>
                            <td><?= e($entry['branch_name'] ?? 'Unknown') ?></td>
                            <td><?= e($entry['date']) ?></td>
                            <td><?= e($entry['entry_time']) ?></td>
                            <td><?= e($entry['leave_time'] ?? '') ?></td>
                            <td>
                                <details>
                                    <summary>Edit</summary>
                                    <form method="post">
                                        <input type="hidden" name="action" value="attendance.update">
                                        <input type="hidden" name="attendance_id" value="<?= e_attr($entry['id']) ?>">
                                        <?= Csrf::field('admin.attendance.update:' . (int) $entry['id']) ?>
                                        <label>User
                                            <select name="user_id" required>
                                                <?php foreach ($users as $user): ?>
                                                    <option value="<?= e_attr($user['id']) ?>" <?= (int) $entry['user_id'] === (int) $user['id'] ? 'selected' : '' ?>><?= e($user['name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <label>Branch
                                            <select name="branch_id" required>
                                                <?php foreach ($branches as $branch): ?>
                                                    <option value="<?= e_attr($branch['id']) ?>" <?= (int) $entry['branch_id'] === (int) $branch['id'] ? 'selected' : '' ?>><?= e($branch['name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <label>Date <input type="date" name="date" value="<?= e_attr($entry['date']) ?>" required></label>
                                        <label>Entry <input type="time" name="entry_time" step="1" value="<?= e_attr($entry['entry_time']) ?>" required></label>
                                        <label>Leave <input type="time" name="leave_time" step="1" value="<?= e_attr($entry['leave_time'] ?? '') ?>"></label>
                                        <p><button type="submit">Save</button></p>
                                    </form>
                                </details>
                                <form method="post">
                                    <input type="hidden" name="action" value="attendance.delete">
                                    <input type="hidden" name="attendance_id" value="<?= e_attr($entry['id']) ?>">
                                    <?= Csrf::field('admin.attendance.delete:' . (int) $entry['id']) ?>
                                    <button type="submit" class="danger">Delete</button>
                                </form>
                            </td>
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
