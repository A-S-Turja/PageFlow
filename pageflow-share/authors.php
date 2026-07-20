<?php

declare(strict_types=1);

include_once 'includes/db_connect.php';

$pageflowPublicRoot = defined('PAGEFLOW_PUBLIC_ROOT') ? PAGEFLOW_PUBLIC_ROOT : __DIR__ . '/public';

/** @param array<string,mixed> $author */
function pageflowAuthorPhoto(array $author, string $publicRoot): string
{
    $photo = trim((string) ($author['photo'] ?? ''));
    if ($photo !== '' && !str_contains($photo, '..') && is_file($publicRoot . '/' . ltrim($photo, '/'))) {
        return $photo;
    }
    $id = max(1, (int) ($author['id'] ?? 1));
    return 'assets/Author/' . (($id - 1) % 75 + 1) . '.png';
}

$authorDetail = null;
$authorBooks = [];
$requestedAuthor = filter_input(INPUT_GET, 'author', FILTER_VALIDATE_INT);
if (is_int($requestedAuthor) && $requestedAuthor > 0) {
    $detailStatement = $db->prepare('SELECT * FROM authors WHERE id = ?');
    $detailStatement->execute([$requestedAuthor]);
    $authorDetail = $detailStatement->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($authorDetail !== null) {
        $booksStatement = $db->prepare('SELECT id, title, type FROM books WHERE author_id = ? ORDER BY title COLLATE NOCASE ASC');
        $booksStatement->execute([$requestedAuthor]);
        $authorBooks = $booksStatement->fetchAll(PDO::FETCH_ASSOC);
    }
}

$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$where = '';
$params = [];
if ($search !== '') {
    $where = 'WHERE authors.name LIKE ? OR authors.writer_id LIKE ?';
    $params = ['%' . $search . '%', '%' . $search . '%'];
}
$perPage = 18;
$page = max(1, (int) ($_GET['page'] ?? 1));
$countStatement = $db->prepare("SELECT COUNT(*) FROM authors {$where}");
$countStatement->execute($params);
$totalAuthors = (int) $countStatement->fetchColumn();
$totalPages = max(1, (int) ceil($totalAuthors / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$authorsStatement = $db->prepare("SELECT authors.*, COUNT(books.id) AS book_count FROM authors LEFT JOIN books ON books.author_id = authors.id {$where} GROUP BY authors.id ORDER BY authors.name COLLATE NOCASE ASC LIMIT {$perPage} OFFSET {$offset}");
$authorsStatement->execute($params);
$authors = $authorsStatement->fetchAll(PDO::FETCH_ASSOC);
$paginationUrl = static function (int $targetPage): string {
    $parameters = $_GET;
    unset($parameters['author']);
    $parameters['page'] = $targetPage;
    return 'authors.php?' . http_build_query($parameters);
};
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Authors</title></head>
<body>
<?php if ($requestedAuthor !== null): ?>
    <?php if ($authorDetail === null): ?>
        <section class="card" style="max-width:700px;margin:3rem auto;text-align:center;"><span class="badge">Not found</span><h1>That author could not be found.</h1><p>Return to the directory to explore other authors.</p><a class="pf-button pf-button-primary" href="authors.php">View all authors</a></section>
    <?php else: ?>
        <article class="pf-author-profile">
            <div class="pf-author-portrait"><img src="<?= e_attr(pageflowAuthorPhoto($authorDetail, $pageflowPublicRoot)) ?>" alt="Portrait of <?= e_attr((string) ($authorDetail['name'] ?? 'author')) ?>"></div>
            <div>
                <p class="pf-eyebrow">Author profile</p>
                <h1><?= e((string) ($authorDetail['name'] ?? 'Unknown author')) ?></h1>
                <?php if (!empty($authorDetail['writer_id'])): ?><p class="badge">Writer ID <?= e((string) $authorDetail['writer_id']) ?></p><?php endif; ?>
                <div class="pf-author-bio"><?= nl2br(e((string) ($authorDetail['bio'] ?? 'No biography is available yet.'))) ?></div>
                <?php if (!empty($authorDetail['gmail'])): ?><p><strong>Contact:</strong> <a href="mailto:<?= e_attr((string) $authorDetail['gmail']) ?>"><?= e((string) $authorDetail['gmail']) ?></a></p><?php endif; ?>
                <div class="pf-hero-actions"><a class="pf-button pf-button-primary" href="books.php?<?= http_build_query(['q' => (string) ($authorDetail['name'] ?? '')]) ?>">Search this author’s books</a><a class="pf-button pf-button-ghost" href="authors.php">Back to authors</a></div>
            </div>
        </article>
        <section class="pf-section" aria-labelledby="author-books-title">
            <div class="pf-section-heading"><div><p class="pf-eyebrow">Bibliography</p><h2 id="author-books-title"><?= e(count($authorBooks)) ?> <?= count($authorBooks) === 1 ? 'book' : 'books' ?> in PageFlow</h2></div></div>
            <?php if ($authorBooks === []): ?><div class="empty">No books are currently linked to this author.</div><?php else: ?><div class="pf-author-books-grid"><?php foreach ($authorBooks as $book): ?><a class="pf-author-book" href="books.php?id=<?= e_attr((string) ($book['id'] ?? '')) ?>"><span class="pf-book-category"><?= e((string) ($book['type'] ?? 'Book')) ?></span><strong><?= e((string) ($book['title'] ?? 'Untitled')) ?></strong><span>View book →</span></a><?php endforeach; ?></div><?php endif; ?>
        </section>
    <?php endif; ?>
<?php else: ?>
    <section class="pf-catalogue-hero" aria-labelledby="authors-title"><div><p class="pf-eyebrow">Writers behind the pages</p><h1 id="authors-title">Meet the authors</h1><p>Explore author profiles and follow their work into the PageFlow catalogue.</p></div><div class="pf-catalogue-count"><strong><?= e($totalAuthors) ?></strong><span><?= $totalAuthors === 1 ? 'author found' : 'authors found' ?></span></div></section>
    <form method="get" class="pf-author-search"><div class="pf-field"><label for="author-search">Search authors</label><input id="author-search" type="search" name="search" value="<?= e_attr($search) ?>" placeholder="Name or writer ID"></div><button type="submit">Search</button><?php if ($search !== ''): ?><a class="pf-button pf-button-ghost" href="authors.php">Clear</a><?php endif; ?></form>
    <?php if ($authors === []): ?><div class="empty"><h2>No authors match that search</h2><p>Try a different spelling or clear the search.</p></div><?php else: ?>
        <div class="pf-authors-grid">
            <?php foreach ($authors as $author): ?><a class="pf-author-card" href="authors.php?author=<?= e_attr((string) ($author['id'] ?? '')) ?>"><img src="<?= e_attr(pageflowAuthorPhoto($author, $pageflowPublicRoot)) ?>" alt="Portrait of <?= e_attr((string) ($author['name'] ?? 'author')) ?>" loading="lazy"><span><strong><?= e((string) ($author['name'] ?? 'Unknown author')) ?></strong><small><?= e((int) ($author['book_count'] ?? 0)) ?> <?= (int) ($author['book_count'] ?? 0) === 1 ? 'book' : 'books' ?></small><?php if (!empty($author['writer_id'])): ?><span>Writer ID <?= e((string) $author['writer_id']) ?></span><?php endif; ?></span><b aria-hidden="true">→</b></a><?php endforeach; ?>
        </div>
        <?php if ($totalPages > 1): ?><nav class="pagination" aria-label="Author pages"><?php if ($page > 1): ?><a href="<?= e_attr($paginationUrl($page - 1)) ?>" aria-label="Previous page">←</a><?php endif; ?><?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?><?php if ($i === $page): ?><span class="current" aria-current="page"><?= e($i) ?></span><?php else: ?><a href="<?= e_attr($paginationUrl($i)) ?>"><?= e($i) ?></a><?php endif; ?><?php endfor; ?><?php if ($page < $totalPages): ?><a href="<?= e_attr($paginationUrl($page + 1)) ?>" aria-label="Next page">→</a><?php endif; ?></nav><?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</body>
</html>
