<?php

declare(strict_types=1);

namespace PageFlow\UI;

use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Security\Csrf;
use PageFlow\Support\Escape;

final class PageChrome
{
    /** @var array<string, mixed>|null */
    private static ?array $currentUser = null;
    private static string $route = 'index.php';

    /**
     * Start a response buffer that applies the shared PageFlow shell to legacy HTML.
     *
     * @param array<string, mixed>|null $currentUser
     */
    public static function begin(string $route, ?array $currentUser): void
    {
        self::$route = $route;
        self::$currentUser = $currentUser;
        ob_start([self::class, 'transform']);
    }

    public static function transform(string $html): string
    {
        if ($html === '' || stripos($html, '<html') === false || stripos($html, '<body') === false) {
            return $html;
        }

        $html = str_replace(
            ['NOVEL NEST', 'Novel NEST', 'Novel Nest', 'novel nest'],
            ['PageFlow', 'PageFlow', 'PageFlow', 'PageFlow'],
            $html
        );

        $fallbackTitle = self::pageTitle(self::$route);
        if (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $html, $titleMatch) === 1) {
            $existingTitle = trim(strip_tags(html_entity_decode((string) ($titleMatch[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $title = $existingTitle !== '' ? $existingTitle : $fallbackTitle;
            if (stripos($title, 'PageFlow') === false) {
                $title .= ' · PageFlow';
            }
            $html = (string) preg_replace(
                '/<title\b[^>]*>.*?<\/title>/is',
                '<title>' . Escape::html($title) . '</title>',
                $html,
                1
            );
        } else {
            $html = (string) preg_replace(
                '/<\/head>/i',
                '<title>' . Escape::html($fallbackTitle) . ' · PageFlow</title></head>',
                $html,
                1
            );
        }

        if (stripos($html, 'name="viewport"') === false && stripos($html, "name='viewport'") === false) {
            $html = (string) preg_replace(
                '/<\/head>/i',
                '<meta name="viewport" content="width=device-width, initial-scale=1"></head>',
                $html,
                1
            );
        }

        $headAssets = <<<'HTML'
<script data-pageflow-theme>
(() => {
  try {
    const saved = localStorage.getItem('pageflow-theme');
    const theme = saved === 'dark' || saved === 'light'
      ? saved
      : (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    document.documentElement.dataset.theme = theme;
    document.documentElement.style.colorScheme = theme;
  } catch (_) {}
})();
</script>
<link rel="stylesheet" href="assets/pageflow.css?v=20260720-3" data-pageflow-design-system>
<script src="assets/pageflow.js?v=20260720" defer data-pageflow-design-system></script>
HTML;
        $html = (string) preg_replace('/<\/head>/i', $headAssets . "\n</head>", $html, 1);

        $routeClass = 'pageflow-route-' . preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo(self::$route, PATHINFO_FILENAME)));
        $roleClass = self::isAdmin() ? 'pageflow-role-admin' : (self::$currentUser !== null ? 'pageflow-role-user' : 'pageflow-role-guest');
        $bodyClasses = 'pageflow-app ' . $routeClass . ' ' . $roleClass;

        $html = (string) preg_replace_callback(
            '/<body\b([^>]*)>/i',
            static function (array $matches) use ($bodyClasses): string {
                $attributes = $matches[1] ?? '';
                if (preg_match('/\bclass=("|\')(.*?)\1/i', $attributes, $classMatch) === 1) {
                    $replacement = 'class=' . $classMatch[1] . trim($classMatch[2] . ' ' . $bodyClasses) . $classMatch[1];
                    $attributes = (string) preg_replace('/\bclass=("|\')(.*?)\1/i', $replacement, $attributes, 1);
                } else {
                    $attributes .= ' class="' . $bodyClasses . '"';
                }

                return '<body' . $attributes . '>';
            },
            $html,
            1
        );

        $hasMainLandmark = preg_match('/<main\b/i', $html) === 1;
        if ($hasMainLandmark && stripos($html, 'id="main-content"') === false && stripos($html, "id='main-content'") === false) {
            $html = (string) preg_replace('/<main\b/i', '<main id="main-content"', $html, 1);
        }

        $contentOpen = $hasMainLandmark
            ? '<div class="pf-page-shell"><div class="pf-main">'
            : '<div class="pf-page-shell"><main id="main-content" class="pf-main" tabindex="-1">';
        $contentClose = $hasMainLandmark ? '</div></div>' : '</main></div>';
        $opening = self::header() . $contentOpen;
        $html = (string) preg_replace('/<body\b[^>]*>/i', '$0' . $opening, $html, 1);

        $closing = $contentClose . self::footer();
        $html = (string) preg_replace('/<\/body>/i', $closing . '</body>', $html, 1);

        return $html;
    }

    private static function pageTitle(string $route): string
    {
        $titles = [
            'index.php' => 'Discover your next chapter',
            'about.php' => 'About',
            'login.php' => 'Sign in',
            'register.php' => 'Create account',
            'forgot_password.php' => 'Account recovery',
            'books.php' => 'Library',
            'book.php' => 'Book',
            'authors.php' => 'Authors',
            'news.php' => 'Stories & news',
            'contact.php' => 'Branches & messages',
            'profile.php' => 'My dashboard',
            'profile_update.php' => 'Account settings',
            'statement.php' => 'Account statement',
            'receipt.php' => 'Receipt',
            'admin.php' => 'Admin dashboard',
            'users.php' => 'User management',
            'admin_list.php' => 'Administrators',
            'admin_books.php' => 'Book management',
            'admin_authors.php' => 'Author management',
            'admin_branches.php' => 'Branch activity',
            'admin_attendence.php' => 'Branch activity',
            'lend.php' => 'Loan management',
            'sales.php' => 'Sales management',
            'admin_news.php' => 'News management',
            'admin_news_edit.php' => 'Edit news',
            'admin_messages.php' => 'Message center',
            'update_user.php' => 'Edit user',
            'edit_author.php' => 'Edit author',
        ];

        return $titles[$route] ?? 'PageFlow';
    }

    private static function header(): string
    {
        $route = self::$route;
        $nav = [
            ['index.php', 'Home'],
            ['books.php', 'Library'],
            ['authors.php', 'Authors'],
            ['news.php', 'News'],
            ['contact.php', 'Branches'],
        ];

        $navHtml = '';
        foreach ($nav as [$href, $label]) {
            $active = $route === $href
                || ($href === 'books.php' && $route === 'book.php')
                || ($href === 'news.php' && in_array($route, ['admin_news.php', 'admin_news_edit.php'], true));
            $navHtml .= sprintf(
                '<a class="pf-nav-link%s" href="%s"%s>%s</a>',
                $active ? ' is-active' : '',
                Escape::attribute($href),
                $active ? ' aria-current="page"' : '',
                Escape::html($label)
            );
        }

        $account = self::accountActions();

        return <<<HTML
<a class="pf-skip-link" href="#main-content">Skip to content</a>
<header class="pf-site-header" data-pageflow-header>
  <div class="pf-header-inner">
    <a class="pf-brand" href="index.php" aria-label="PageFlow home">
      <span class="pf-brand-mark" aria-hidden="true"><span></span><span></span><span></span></span>
      <span class="pf-brand-copy"><strong>PageFlow</strong><small>Library, simplified</small></span>
    </a>
    <button class="pf-menu-button" type="button" aria-expanded="false" aria-controls="pf-primary-nav">
      <span class="pf-menu-icon" aria-hidden="true"></span><span class="pf-visually-hidden">Toggle navigation</span>
    </button>
    <div class="pf-header-panel" id="pf-primary-nav">
      <nav class="pf-primary-nav" aria-label="Primary navigation">{$navHtml}</nav>
      <button class="pf-theme-toggle" type="button" aria-label="Switch to dark mode" aria-pressed="false" title="Change color theme">
        <span class="pf-theme-icon pf-theme-icon-sun" aria-hidden="true">☀</span>
        <span class="pf-theme-icon pf-theme-icon-moon" aria-hidden="true">☾</span>
      </button>
      <div class="pf-account-actions">{$account}</div>
    </div>
  </div>
</header>
HTML;
    }

    private static function accountActions(): string
    {
        if (self::$currentUser === null) {
            return '<a class="pf-button pf-button-ghost" href="login.php">Sign in</a>'
                . '<a class="pf-button pf-button-primary" href="register.php">Join PageFlow</a>';
        }

        $name = trim((string) (self::$currentUser['name'] ?? 'Reader'));
        if ($name === '') {
            $name = 'Reader';
        }
        $initial = function_exists('mb_substr') ? mb_substr($name, 0, 1) : substr($name, 0, 1);
        $dashboard = self::isAdmin()
            ? '<a class="pf-button pf-button-soft" href="admin.php">Admin</a>'
            : '';
        $token = Csrf::field('account.logout');

        return $dashboard
            . '<a class="pf-user-chip" href="profile.php"><span class="pf-avatar" aria-hidden="true">'
            . Escape::html(strtoupper($initial))
            . '</span><span><small>Signed in as</small><strong>' . Escape::html($name) . '</strong></span></a>'
            . '<form class="pf-logout-form" method="post" action="logout.php">' . $token
            . '<button class="pf-button pf-button-ghost" type="submit">Sign out</button></form>';
    }

    private static function footer(): string
    {
        $year = date('Y');

        return <<<HTML
<footer class="pf-site-footer">
  <div class="pf-footer-inner">
    <div>
      <a class="pf-brand pf-brand-footer" href="index.php"><span class="pf-brand-mark" aria-hidden="true"><span></span><span></span><span></span></span><span class="pf-brand-copy"><strong>PageFlow</strong><small>Make every page count.</small></span></a>
      <p>One calm place to discover books, manage borrowing, and stay connected with your library.</p>
    </div>
    <nav aria-label="Footer navigation">
      <a href="books.php">Browse books</a>
      <a href="authors.php">Meet authors</a>
      <a href="about.php">About</a>
      <a href="contact.php">Contact</a>
    </nav>
    <p class="pf-footer-meta">&copy; {$year} PageFlow. Built for focused reading.</p>
  </div>
</footer>
HTML;
    }

    private static function isAdmin(): bool
    {
        return self::$currentUser !== null
            && AuthorizationPolicy::hasRole(self::$currentUser, AuthorizationPolicy::ADMIN_ROLE);
    }
}
