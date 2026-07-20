<?php
// logout.php - PageFlow User Logout
use PageFlow\Http\Redirect;
use PageFlow\Security\Csrf;

require_once __DIR__ . '/app/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Method Not Allowed';
    exit;
}

$token = $_POST['_token'] ?? null;
if (!is_string($token) || !Csrf::validate($token, 'account.logout')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Forbidden';
    exit;
}

pageflow_auth()->logout();
Redirect::afterPost('index.php');
