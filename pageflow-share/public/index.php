<?php

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($requestPath) || !in_array(rawurldecode($requestPath), ['/', '/index.php'], true)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    echo 'Not Found';
    exit;
}

require dirname(__DIR__) . '/app/public_entry.php';
pageflow_run_legacy_route('index.php');
