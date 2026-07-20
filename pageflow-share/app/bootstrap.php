<?php

declare(strict_types=1);

if (defined('PAGEFLOW_BOOTSTRAPPED')) {
    return;
}

define('PAGEFLOW_BOOTSTRAPPED', true);

require_once __DIR__ . '/Support/Autoloader.php';
\PageFlow\Support\Autoloader::register();

require_once __DIR__ . '/config.php';
require_once dirname(__DIR__) . '/includes/error_handler.php';
require_once __DIR__ . '/Http/SessionManager.php';
require_once __DIR__ . '/Http/SecurityHeaders.php';
require_once __DIR__ . '/Http/LocalUrl.php';
require_once __DIR__ . '/Http/Redirect.php';
require_once __DIR__ . '/Support/Escape.php';
require_once __DIR__ . '/Validation/ErrorBag.php';
require_once __DIR__ . '/Support/Flash.php';
require_once __DIR__ . '/Security/Csrf.php';
require_once __DIR__ . '/Security/AuthorizationPolicy.php';
require_once __DIR__ . '/Security/Auth.php';
require_once __DIR__ . '/Security/RateLimiter.php';
require_once __DIR__ . '/Security/RateLimiterFactory.php';
require_once __DIR__ . '/Http/ClientIdentity.php';

$pageflowTimezone = getenv('PAGEFLOW_TIMEZONE');
$pageflowTimezone = is_string($pageflowTimezone) && $pageflowTimezone !== ''
    ? $pageflowTimezone
    : 'UTC';
if (!in_array($pageflowTimezone, timezone_identifiers_list(), true)) {
    throw new RuntimeException('The application timezone is invalid.');
}
date_default_timezone_set($pageflowTimezone);

\PageFlow\Http\SecurityHeaders::send();
\PageFlow\Http\SessionManager::start();

require_once dirname(__DIR__) . '/includes/db_connect.php';

function pageflow_auth(): \PageFlow\Security\Auth
{
    static $authentication;
    $authentication ??= new \PageFlow\Security\Auth(pageflow_database());

    return $authentication;
}

function pageflow_rate_limiter(): \PageFlow\Security\RateLimiter
{
    static $rateLimiter;
    $rateLimiter ??= \PageFlow\Security\RateLimiterFactory::fromRuntime(pageflow_database());

    return $rateLimiter;
}
