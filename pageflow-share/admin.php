<?php

declare(strict_types=1);

include_once 'includes/db_connect.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? null) !== 'admin') {
    header('Location: index.php');
    exit;
}

$dashboardCounts = [
    'readers' => (int) $db->query("SELECT COUNT(*) FROM users WHERE role = 'user'")->fetchColumn(),
    'books' => (int) $db->query('SELECT COUNT(*) FROM books')->fetchColumn(),
    'authors' => (int) $db->query('SELECT COUNT(*) FROM authors')->fetchColumn(),
    'loans' => (int) $db->query('SELECT COUNT(*) FROM lend')->fetchColumn(),
];

$adminSections = [
    ['users.php', 'Readers', 'Manage accounts, status, profiles, and access.', 'readers', 'people'],
    ['admin_list.php', 'Administrators', 'Review administrator accounts and responsibilities.', null, 'shield'],
    ['admin_books.php', 'Books & inventory', 'Maintain catalogue records and branch availability.', 'books', 'book'],
    ['admin_authors.php', 'Authors', 'Update author profiles and catalogue relationships.', 'authors', 'pen'],
    ['admin_branches.php', 'Branch activity', 'Review attendance and branch-entry records.', null, 'branch'],
    ['lend.php', 'Loans', 'Manage borrowing records, status, and due activity.', 'loans', 'loan'],
    ['sales.php', 'Sales', 'Review purchase records and transaction history.', null, 'sale'],
    ['admin_news.php', 'News', 'Publish updates and moderate library stories.', null, 'news'],
    ['admin_messages.php', 'Messages', 'Read conversations and respond to readers.', null, 'message'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Admin dashboard</title></head>
<body>
<section class="pf-admin-hero" aria-labelledby="admin-title">
    <div><p class="pf-eyebrow">PageFlow administration</p><h1 id="admin-title">Keep the library moving clearly.</h1><p>Manage the catalogue, readers, branch activity, circulation, stories, and conversations from one consistent workspace.</p></div>
    <a class="pf-button pf-button-ghost" href="index.php">View public site</a>
</section>

<section class="pf-section" aria-labelledby="admin-overview-title">
    <div class="pf-section-heading"><div><p class="pf-eyebrow">Overview</p><h2 id="admin-overview-title">Today’s library workspace</h2><p>Open a section to review records and complete administrative tasks.</p></div></div>
    <div class="pf-admin-grid">
        <?php foreach ($adminSections as [$href, $title, $description, $countKey, $icon]): ?>
            <a class="pf-admin-tile" href="<?= e_attr($href) ?>">
                <span class="pf-admin-icon" data-icon="<?= e_attr($icon) ?>" aria-hidden="true"></span>
                <span class="pf-admin-tile-copy">
                    <span class="pf-admin-tile-top"><strong><?= e($title) ?></strong><?php if ($countKey !== null): ?><span class="badge"><?= e($dashboardCounts[$countKey]) ?></span><?php endif; ?></span>
                    <span><?= e($description) ?></span>
                </span>
                <span class="pf-admin-arrow" aria-hidden="true">→</span>
            </a>
        <?php endforeach; ?>
    </div>
</section>

<section class="pf-section">
    <div class="panel pf-admin-note">
        <div><p class="pf-eyebrow">Administration standard</p><h2 style="margin:.25rem 0 .5rem;">Every important action stays deliberate.</h2><p style="margin:0;">PageFlow requires current administrator access, protected forms, and explicit actions for changes that affect library data.</p></div>
        <a class="pf-button pf-button-soft" href="admin_messages.php">Open message center</a>
    </div>
</section>
</body>
</html>
