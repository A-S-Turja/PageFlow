<?php

declare(strict_types=1);

use PageFlow\Http\Redirect;

require_once __DIR__ . '/app/bootstrap.php';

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

// This legacy route is retained as a navigation-only compatibility path. It
// never processes or forwards form data and cannot mutate account records.
$pageflowCurrentUser = pageflow_auth()->requireUser();
Redirect::toLocal('profile_update.php', 302);
