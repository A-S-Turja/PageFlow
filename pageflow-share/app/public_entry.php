<?php

declare(strict_types=1);

use PageFlow\Http\Redirect;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\UI\PageChrome;

/**
 * Execute one allow-listed legacy route while keeping its implementation
 * outside the public document root.
 */
function pageflow_run_legacy_route(string $route): void
{
    $routePolicies = [
        'about.php' => 'public',
        'admin.php' => 'admin',
        'admin_attendence.php' => 'admin',
        'admin_authors.php' => 'admin',
        'admin_books.php' => 'admin',
        'admin_branches.php' => 'admin',
        'admin_list.php' => 'admin',
        'admin_messages.php' => 'admin',
        'admin_news.php' => 'admin',
        'admin_news_edit.php' => 'admin',
        'admin_password.php' => 'public',
        'authors.php' => 'public',
        'book.php' => 'public',
        'books.php' => 'public',
        'contact.php' => 'public',
        'delete_news.php' => 'admin',
        'delete_user.php' => 'admin',
        'edit_author.php' => 'admin',
        'forgot_password.php' => 'public',
        'index.php' => 'public',
        'languages.php' => 'public',
        'lend.php' => 'admin',
        'login.php' => 'guest',
        'logout.php' => 'public',
        'news.php' => 'public',
        'profile.php' => 'authenticated',
        'profile_update.php' => 'authenticated',
        'receipt.php' => 'authenticated',
        'register.php' => 'guest',
        'sales.php' => 'admin',
        'statement.php' => 'authenticated',
        'update_profile.php' => 'authenticated',
        'update_user.php' => 'admin',
        'users.php' => 'admin',
    ];

    if (!array_key_exists($route, $routePolicies)) {
        http_response_code(404);
        echo 'Not Found';
        return;
    }

    $projectRoot = dirname(__DIR__);
    $publicRoot = $projectRoot . '/public';
    $implementation = $projectRoot . '/' . $route;

    if (!is_file($implementation) || is_link($implementation) || !is_dir($publicRoot)) {
        http_response_code(404);
        echo 'Not Found';
        return;
    }

    if (!defined('PAGEFLOW_PROJECT_ROOT')) {
        define('PAGEFLOW_PROJECT_ROOT', $projectRoot);
    }
    if (!defined('PAGEFLOW_PUBLIC_ROOT')) {
        define('PAGEFLOW_PUBLIC_ROOT', $publicRoot);
    }

    if (!chdir($publicRoot)) {
        http_response_code(500);
        echo 'The application is temporarily unavailable.';
        return;
    }

    set_include_path($projectRoot . PATH_SEPARATOR . get_include_path());

    require_once $projectRoot . '/app/bootstrap.php';

    $currentUser = pageflow_auth()->reloadCurrentUser();
    $policy = $routePolicies[$route];
    $requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if ($policy === 'guest' && $currentUser !== null) {
        Redirect::toLocal('index.php', $requestMethod === 'POST' ? 303 : 302);
    }

    if (in_array($policy, ['authenticated', 'admin'], true) && $currentUser === null) {
        Redirect::toLocal('login.php', $requestMethod === 'POST' ? 303 : 302);
    }

    if ($policy === 'admin'
        && !AuthorizationPolicy::hasRole($currentUser ?? [], AuthorizationPolicy::ADMIN_ROLE)
    ) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Forbidden';
        return;
    }

    $pageflowCurrentUser = $currentUser;
    PageChrome::begin($route, $currentUser);
    require $implementation;
}
