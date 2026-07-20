<?php

declare(strict_types=1);

use PageFlow\Http\LocalUrl;
use PageFlow\Security\AuthorizationPolicy;

require_once __DIR__ . '/app/bootstrap.php';

// Public navigation is derived from the account row reloaded for this request,
// never from the legacy session mirrors.
$pageflowCurrentUser = pageflow_auth()->reloadCurrentUser();
$is_logged_in = is_array($pageflowCurrentUser);
$is_admin = $is_logged_in
    && AuthorizationPolicy::hasRole($pageflowCurrentUser, AuthorizationPolicy::ADMIN_ROLE);
$profile_photo = LocalUrl::withFallback(
    $is_logged_in ? ($pageflowCurrentUser['photo'] ?? null) : null,
    'assets/default-profile.png'
);

// Fetch counters
$user_count = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
$book_count = $db->query("SELECT COUNT(*) FROM books")->fetchColumn();
$sale_count = $db->query("SELECT COUNT(*) FROM buy")->fetchColumn();
$news_count = $db->query("SELECT COUNT(*) FROM news")->fetchColumn();
$writer_count = $db->query("SELECT COUNT(*) FROM authors")->fetchColumn();
$stmt = $db->query("SELECT COUNT(*) FROM books WHERE pdf_type = 'yes' OR pdf_type = 'both'");
$pdf_count = $stmt->fetchColumn();
$type_counts = $db->query("SELECT type, COUNT(*) as cnt FROM books GROUP BY type ORDER BY cnt DESC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PageFlow</title>
</head>
<body>
<section class="pf-home-hero" aria-labelledby="page-title">
    <div class="pf-hero-copy">
        <p class="pf-eyebrow">Welcome to your community library</p>
        <h1 id="page-title">Every great journey begins with a book.</h1>
        <p class="pf-lead">Discover timeless classics, new voices, and practical knowledge. Borrow with ease, follow your reading history, and stay connected with every branch.</p>
        <div class="pf-hero-actions">
            <a class="pf-button pf-button-primary" href="books.php">Browse our shelves</a>
            <?php if ($is_logged_in): ?>
                <a class="pf-button pf-button-ghost" href="profile.php">Open my dashboard</a>
            <?php else: ?>
                <a class="pf-button pf-button-ghost" href="register.php">Get a library account</a>
            <?php endif; ?>
        </div>
        <p class="pf-hero-note"><span aria-hidden="true">●</span> Open to readers, learners, and curious minds</p>
    </div>
    <div class="pf-hero-art" aria-hidden="true">
        <div class="pf-reading-room">
            <div class="pf-room-sun"></div>
            <div class="pf-room-arch">
                <div class="pf-shelf pf-shelf-one">
                    <i></i><i></i><i></i><i></i><i></i>
                </div>
                <div class="pf-shelf pf-shelf-two">
                    <i></i><i></i><i></i><i></i><i></i><i></i>
                </div>
                <div class="pf-shelf pf-shelf-three">
                    <i></i><i></i><i></i><i></i>
                </div>
            </div>
            <div class="pf-open-book"><span></span></div>
            <div class="pf-library-seal">PAGEFLOW<small>LIBRARY</small></div>
        </div>
    </div>
</section>

<section class="pf-section" aria-labelledby="library-at-glance">
    <div class="pf-section-heading">
        <div>
            <p class="pf-eyebrow">At a glance</p>
            <h2 id="library-at-glance">A living library, ready to explore</h2>
            <p>Quick paths to the collections and activity that matter most.</p>
        </div>
    </div>
    <div class="pf-stat-grid">
        <?php if ($is_admin): ?>
            <a class="pf-stat-card" href="users.php"><span class="pf-stat-value"><?= e((int) $user_count) ?></span><span class="pf-stat-label">Registered readers</span></a>
        <?php else: ?>
            <div class="pf-stat-card"><span class="pf-stat-value"><?= e((int) $user_count) ?></span><span class="pf-stat-label">Registered readers</span></div>
        <?php endif; ?>
        <a class="pf-stat-card" href="books.php"><span class="pf-stat-value"><?= e((int) $book_count) ?></span><span class="pf-stat-label">Books available</span></a>
        <?php if ($is_admin): ?>
            <a class="pf-stat-card" href="sales.php"><span class="pf-stat-value"><?= e((int) $sale_count) ?></span><span class="pf-stat-label">Recorded sales</span></a>
        <?php else: ?>
            <div class="pf-stat-card"><span class="pf-stat-value"><?= e((int) $sale_count) ?></span><span class="pf-stat-label">Recorded sales</span></div>
        <?php endif; ?>
        <a class="pf-stat-card" href="news.php"><span class="pf-stat-value"><?= e((int) $news_count) ?></span><span class="pf-stat-label">Library stories</span></a>
        <a class="pf-stat-card" href="authors.php"><span class="pf-stat-value"><?= e((int) $writer_count) ?></span><span class="pf-stat-label">Featured authors</span></a>
        <a class="pf-stat-card" href="books.php?pdf=1"><span class="pf-stat-value"><?= e((int) $pdf_count) ?></span><span class="pf-stat-label">Digital reads</span></a>
    </div>
</section>

<?php if ($type_counts !== []): ?>
<section class="pf-section" aria-labelledby="browse-by-genre">
    <div class="pf-section-heading">
        <div>
            <p class="pf-eyebrow">Browse your way</p>
            <h2 id="browse-by-genre">Explore by category</h2>
            <p>Start with a familiar genre or follow your curiosity somewhere new.</p>
        </div>
        <a href="books.php">See all books</a>
    </div>
    <div class="pf-chip-grid">
        <?php foreach ($type_counts as $type): ?>
            <?php $typeName = trim((string) ($type['type'] ?? '')); ?>
            <?php if ($typeName !== ''): ?>
                <a class="pf-category-chip" href="books.php?type=<?= rawurlencode($typeName) ?>">
                    <span><?= e($typeName) ?></span><strong><?= e((int) ($type['cnt'] ?? 0)) ?></strong>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<section class="pf-section">
    <div class="panel" style="display:grid;grid-template-columns:minmax(0,1fr) auto;gap:1.5rem;align-items:center;background:linear-gradient(135deg,#ffffff,#effaf7)!important;">
        <div>
            <p class="pf-eyebrow">More than a catalogue</p>
            <h2 style="margin:.25rem 0 .5rem;">Keep every part of your reading life in flow.</h2>
            <p style="margin:0;">Track loans, review statements, read library updates, and message your branch without losing your place.</p>
        </div>
        <a class="pf-button pf-button-primary" href="<?= $is_logged_in ? 'profile.php' : 'about.php' ?>"><?= $is_logged_in ? 'Visit my dashboard' : 'Learn about PageFlow' ?></a>
    </div>
</section>
</body>
</html>
