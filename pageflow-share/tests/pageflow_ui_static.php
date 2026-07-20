<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$failures = [];
$passes = [];
$check = static function (bool $condition, string $description) use (&$failures, &$passes): void {
    if ($condition) {
        $passes[] = $description;
    } else {
        $failures[] = $description;
    }
};

$chromePath = $root . '/app/UI/PageChrome.php';
$cssPath = $root . '/public/assets/pageflow.css';
$jsPath = $root . '/public/assets/pageflow.js';
$entry = file_get_contents($root . '/app/public_entry.php') ?: '';
$chrome = file_get_contents($chromePath) ?: '';
$css = file_get_contents($cssPath) ?: '';
$js = file_get_contents($jsPath) ?: '';

$check(is_file($chromePath), 'shared PageFlow page chrome exists');
$check(is_file($cssPath) && strlen($css) > 20000, 'shared PageFlow design system stylesheet exists');
$check(is_file($jsPath) && strlen($js) > 1000, 'progressive navigation and table enhancement script exists');
$check(str_contains($entry, 'PageChrome::begin($route, $currentUser)'), 'every HTML compatibility route enters the shared PageFlow shell');
$check(str_contains($chrome, 'assets/pageflow.css'), 'shared shell injects the PageFlow stylesheet');
$check(str_contains($chrome, 'assets/pageflow.js'), 'shared shell injects progressive JavaScript');
$check(str_contains($chrome, 'pf-skip-link'), 'shared shell includes a skip link');
$check(str_contains($chrome, 'aria-label="Primary navigation"'), 'shared shell labels primary navigation');
$check(str_contains($chrome, 'Csrf::field(\'account.logout\')'), 'shared shell retains protected sign out');
$check(str_contains($css, '@media (prefers-reduced-motion: reduce)'), 'design system respects reduced-motion preference');
$check(str_contains($css, ':focus-visible'), 'design system provides visible keyboard focus');
$check(str_contains($css, '@media (max-width: 560px)'), 'design system includes compact mobile layouts');
$check(str_contains($css, '@media print'), 'design system includes print treatment');
$check(str_contains($js, "event.key === 'Escape'"), 'mobile navigation can be closed from the keyboard');
$check(str_contains($js, 'noopener') && str_contains($js, 'noreferrer'), 'external new-window links receive isolation attributes');

$activeSources = '';
foreach (glob($root . '/*.php') ?: [] as $file) {
    $activeSources .= file_get_contents($file) ?: '';
}
$check(!str_contains($activeSources, 'NOVEL NEST'), 'active PHP routes no longer render the former product name');

$index = file_get_contents($root . '/index.php') ?: '';
$login = file_get_contents($root . '/login.php') ?: '';
$register = file_get_contents($root . '/register.php') ?: '';
$books = file_get_contents($root . '/books.php') ?: '';
$authors = file_get_contents($root . '/authors.php') ?: '';
$admin = file_get_contents($root . '/admin.php') ?: '';
$check(str_contains($index, 'pf-home-hero') && str_contains($index, 'pf-stat-grid'), 'home page uses the PageFlow hero and metric system');
$check(str_contains($login, '<label for="login-identity">') && str_contains($login, '<label for="login-password">'), 'sign-in fields have programmatic labels');
$check(substr_count($register, '<label for=') >= 7, 'registration fields have programmatic labels');
$check(str_contains($books, 'LIMIT {$perPage} OFFSET {$offset}'), 'catalogue uses bounded pagination');
$check(str_contains($books, 'pf-catalogue-grid') && str_contains($books, 'pf-book-detail-layout'), 'catalogue list and detail use PageFlow components');
$check(str_contains($authors, 'COUNT(books.id) AS book_count'), 'author directory avoids per-author count queries');
$check(str_contains($authors, 'pf-authors-grid') && str_contains($authors, 'pf-author-profile'), 'author list and profile use PageFlow components');
$check(str_contains($admin, 'pf-admin-grid') && str_contains($admin, 'pf-admin-tile'), 'administrator landing page uses the PageFlow workspace design');

require_once $root . '/app/Support/Autoloader.php';
\PageFlow\Support\Autoloader::register();
ob_start();
\PageFlow\UI\PageChrome::begin('about.php', null);
echo '<!doctype html><html><head><title>NOVEL NEST</title></head><body><main><h1>NOVEL NEST</h1></main></body></html>';
ob_end_flush();
$rendered = ob_get_clean();
$check(is_string($rendered) && substr_count($rendered, 'id="main-content"') === 1, 'shared shell creates one main-content target');
$check(is_string($rendered) && substr_count($rendered, '<main') === 1, 'shared shell does not create nested main landmarks');
$check(is_string($rendered) && str_contains($rendered, 'pageflow-route-about'), 'shared shell adds route-aware styling class');
$check(is_string($rendered) && !str_contains($rendered, 'NOVEL NEST'), 'shared shell normalizes legacy product branding');

foreach ($passes as $pass) {
    echo "PASS: {$pass}\n";
}
if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    exit(1);
}
echo 'PageFlow UI static checks passed: ' . count($passes) . " assertions.\n";
