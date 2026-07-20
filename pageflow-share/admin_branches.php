<?php

declare(strict_types=1);

use PageFlow\Http\Redirect;

require_once __DIR__ . '/app/bootstrap.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Method Not Allowed';
    return;
}

// The duplicate legacy attendance writer is retained only as a navigation
// compatibility path. All attendance administration now has one canonical
// authorization, CSRF, transaction, and audit boundary.
Redirect::toLocal('admin_attendence.php', 302);
