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

// This legacy endpoint never changes state on GET. Its former delete links are inert.
if ($requestMethod === 'GET') {
    Redirect::toLocal('users.php?notice=status-actions-require-post', 302);
}

$action = $_POST['action'] ?? null;
$desiredStatus = is_string($action) ? match ($action) {
    'account.disable' => 'disabled',
    'account.enable' => 'active',
    default => null,
} : null;
$validatedId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$userId = is_int($validatedId) ? $validatedId : 0;
if ($desiredStatus === null || $userId < 1) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Bad Request';
    exit;
}

$intent = $action === 'account.disable'
    ? 'admin.account.disable:' . $userId
    : 'admin.account.enable:' . $userId;
$token = $_POST['_token'] ?? null;
if (!is_string($token) || !Csrf::validate($token, $intent)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Forbidden';
    exit;
}

Csrf::rotate();
try {
    $service = new AccountAdminService($db);
    $service->setOrdinaryUserStatus($administrator, $userId, $desiredStatus);
    Flash::add(
        'success',
        $desiredStatus === 'disabled'
            ? 'The user account was disabled. Its records were preserved.'
            : 'The user account was enabled.'
    );
} catch (AdminActionRejected $exception) {
    Flash::add('error', $exception->getMessage());
} catch (AuthorizationDenied) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Forbidden';
    exit;
}

Redirect::afterPost('users.php');
