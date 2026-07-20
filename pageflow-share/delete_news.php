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
    exit;
}

// Compatibility only. The resource-bound command is owned by admin_news.php.
Redirect::toLocal('admin_news.php', 302);
