<?php

declare(strict_types=1);

use PageFlow\Http\Redirect;

require_once __DIR__ . '/app/bootstrap.php';

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($requestMethod !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Method Not Allowed';
    exit;
}

// The old detail endpoint performed inventory, lending, sales, and deletion
// writes. Those operations now fail closed here until their transactional
// workflows replace this compatibility endpoint.
Redirect::toLocal('books.php', 302);
