<?php

declare(strict_types=1);

include_once 'includes/db_connect.php';

$pageflowPublicRoot = defined('PAGEFLOW_PUBLIC_ROOT') ? PAGEFLOW_PUBLIC_ROOT : __DIR__ . '/public';
$coverDirectory = $pageflowPublicRoot . '/assets/Covers/';
$coverFiles = array_values(array_filter(glob($coverDirectory . '*') ?: [], 'is_file'));
$coverUrls = array_map(static fn(string $path): string => 'assets/Covers/' . basename($path), $coverFiles);

/** @param array<string,mixed> $book */
function pageflowBookCover(array $book, array $coverUrls, string $publicRoot): string
{
    $cover = trim((string) ($book['cover'] ?? ''));
    if ($cover !== '' && is_file($publicRoot . '/' . ltrim($cover, '/'))) {
        return $cover;
    }
    if ($coverUrls !== []) {
        $id = max(0, (int) ($book['id'] ?? 0));
        return $coverUrls[$id % count($coverUrls)];
    }
    return 'assets/Covers/default.jpg';
}

$typeStatement = $db->query("SELECT DISTINCT type FROM books WHERE type IS NOT NULL AND TRIM(type) != '' ORDER BY type ASC");
$allTypes = $typeStatement->fetchAll(PDO::FETCH_COLUMN);

$bookDetail = null;
$branchStocks = [];
$totalBranchStock = 0;
$requestedId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (is_int($requestedId) && $requestedId > 0) {
    $statement = $db->prepare('SELECT books.*, authors.name AS author_name, authors.writer_id, authors.photo AS author_photo FROM books LEFT JOIN authors ON books.author_id = authors.id WHERE books.id = ?');
    $statement->execute([$requestedId]);
    $bookDetail = $statement->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($bookDetail !== null) {
        $branchStatement = $db->prepare('SELECT branches.name AS branch_name, IFNULL(book_branches.amount, 0) AS stock FROM branches LEFT JOIN book_branches ON branches.id = book_branches.branch_id AND book_branches.book_id = ? ORDER BY branches.name ASC');
        $branchStatement->execute([$requestedId]);
        $branchStocks = $branchStatement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($branchStocks as $branchStock) {
            $totalBranchStock += (int) ($branchStock['stock'] ?? 0);
        }
    }
}

$where = [];
$params = [];
$pdfMode = isset($_GET['pdf']) && (string) $_GET['pdf'] === '1';
if ($pdfMode) {
    $where[] = "(books.pdf_type = 'yes' OR books.pdf_type = 'both')";
}
$selectedType = is_string($_GET['type'] ?? null) ? trim($_GET['type']) : '';
if ($selectedType !== '') {
    $where[] = 'LOWER(books.type) LIKE ?';
    $params[] = '%' . strtolower($selectedType) . '%';
}
$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
if ($query !== '') {
    $where[] = '(LOWER(books.title) LIKE ? OR LOWER(books.type) LIKE ? OR LOWER(authors.name) LIKE ?)';
    $needle = '%' . strtolower($query) . '%';
    array_push($params, $needle, $needle, $needle);
}
$minimumPrice = filter_input(INPUT_GET, 'pricemin', FILTER_VALIDATE_FLOAT);
if ($minimumPrice !== false && $minimumPrice !== null) {
    $where[] = 'books.price >= ?';
    $params[] = $minimumPrice;
}
$maximumPrice = filter_input(INPUT_GET, 'pricemax', FILTER_VALIDATE_FLOAT);
if ($maximumPrice !== false && $maximumPrice !== null) {
    $where[] = 'books.price <= ?';
    $params[] = $maximumPrice;
}
$whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

$perPage = 24;
$page = max(1, (int) ($_GET['page'] ?? 1));
$countStatement = $db->prepare("SELECT COUNT(*) FROM books LEFT JOIN authors ON books.author_id = authors.id {$whereSql}");
$countStatement->execute($params);
$totalBooks = (int) $countStatement->fetchColumn();
$totalPages = max(1, (int) ceil($totalBooks / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStatement = $db->prepare("SELECT books.*, authors.name AS author_name FROM books LEFT JOIN authors ON books.author_id = authors.id {$whereSql} ORDER BY books.title COLLATE NOCASE ASC LIMIT {$perPage} OFFSET {$offset}");
$listStatement->execute($params);
$books = $listStatement->fetchAll(PDO::FETCH_ASSOC);

$paginationUrl = static function (int $targetPage): string {
    $parameters = $_GET;
    unset($parameters['id']);
    $parameters['page'] = $targetPage;
    return 'books.php?' . http_build_query($parameters);
};
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Library</title></head>
<body>
<?php if ($requestedId !== null): ?>
    <?php if ($bookDetail === null): ?>
        <section class="card" style="max-width:700px;margin:3rem auto;text-align:center;"><span class="badge">Not found</span><h1>That book is not in the catalogue.</h1><p>The record may have moved or the link may be incorrect.</p><a class="pf-button pf-button-primary" href="books.php">Return to the library</a></section>
    <?php else: ?>
        <article class="pf-book-detail-layout">
            <div class="pf-book-detail-cover"><img src="<?= e_attr(pageflowBookCover($bookDetail, $coverUrls, $pageflowPublicRoot)) ?>" alt="Cover of <?= e_attr((string) ($bookDetail['title'] ?? 'book')) ?>"></div>
            <div class="pf-book-detail-content">
                <p class="pf-eyebrow"><?= e((string) ($bookDetail['type'] ?? 'Book')) ?></p>
                <h1><?= e((string) ($bookDetail['title'] ?? 'Untitled')) ?></h1>
                <p class="pf-book-byline">By <?php if (!empty($bookDetail['author_name'])): ?><a href="authors.php?author=<?= e_attr((string) ($bookDetail['author_id'] ?? '')) ?>"><?= e((string) $bookDetail['author_name']) ?></a><?php else: ?>Unknown author<?php endif; ?></p>
                <div class="pf-book-description"><?= nl2br(e((string) ($bookDetail['description'] ?? 'No description is available yet.'))) ?></div>
                <div class="pf-book-facts">
                    <div><small>Price</small><strong>$<?= number_format((float) ($bookDetail['price'] ?? 0), 2) ?></strong></div>
                    <div><small>Recorded stock</small><strong><?= e((int) ($bookDetail['stock'] ?? 0)) ?></strong></div>
                    <div><small>Branch stock</small><strong><?= e($totalBranchStock) ?></strong></div>
                    <div><small>Format</small><strong><?= in_array(($bookDetail['pdf_type'] ?? ''), ['yes', 'both'], true) ? 'Print + digital' : 'Print' ?></strong></div>
                </div>
                <div class="pf-hero-actions"><a class="pf-button pf-button-primary" href="profile.php">View my library activity</a><a class="pf-button pf-button-ghost" href="books.php">Back to catalogue</a></div>
            </div>
        </article>
        <section class="pf-section" aria-labelledby="availability-title">
            <div class="pf-section-heading"><div><p class="pf-eyebrow">Availability</p><h2 id="availability-title">Copies by branch</h2><p>Branch quantities reflect the inventory currently recorded in PageFlow.</p></div></div>
            <div class="table-wrap"><table><thead><tr><th scope="col">Branch</th><th scope="col">Available copies</th></tr></thead><tbody><?php foreach ($branchStocks as $branchStock): ?><tr><td><?= e((string) ($branchStock['branch_name'] ?? '')) ?></td><td><?= e((int) ($branchStock['stock'] ?? 0)) ?></td></tr><?php endforeach; ?><tr><td><strong>Total</strong></td><td><strong><?= e($totalBranchStock) ?></strong></td></tr></tbody></table></div>
        </section>
    <?php endif; ?>
<?php else: ?>
    <section class="pf-catalogue-hero" aria-labelledby="catalogue-title"><div><p class="pf-eyebrow"><?= $pdfMode ? 'Digital collection' : 'PageFlow library' ?></p><h1 id="catalogue-title"><?= $pdfMode ? 'Books available digitally' : 'Discover your next read' ?></h1><p>Search by title, author, category, or price, then open a book to see branch availability.</p></div><div class="pf-catalogue-count"><strong><?= e($totalBooks) ?></strong><span><?= $totalBooks === 1 ? 'book found' : 'books found' ?></span></div></section>

    <form method="get" class="pf-catalogue-filters" aria-label="Filter books">
        <?php if ($pdfMode): ?><input type="hidden" name="pdf" value="1"><?php endif; ?>
        <div class="pf-field pf-filter-search"><label for="book-query">Search</label><input id="book-query" type="search" name="q" value="<?= e_attr($query) ?>" placeholder="Title, author, or category"></div>
        <div class="pf-field"><label for="book-type">Category</label><select id="book-type" name="type"><option value="">All categories</option><?php foreach ($allTypes as $typeOption): ?><option value="<?= e_attr((string) $typeOption) ?>" <?= $selectedType === (string) $typeOption ? 'selected' : '' ?>><?= e((string) $typeOption) ?></option><?php endforeach; ?></select></div>
        <div class="pf-field"><label for="price-min">Minimum price</label><input id="price-min" type="number" step="0.01" min="0" name="pricemin" value="<?= e_attr(is_scalar($_GET['pricemin'] ?? null) ? (string) $_GET['pricemin'] : '') ?>"></div>
        <div class="pf-field"><label for="price-max">Maximum price</label><input id="price-max" type="number" step="0.01" min="0" name="pricemax" value="<?= e_attr(is_scalar($_GET['pricemax'] ?? null) ? (string) $_GET['pricemax'] : '') ?>"></div>
        <div class="pf-filter-actions"><button type="submit">Apply filters</button><a class="pf-button pf-button-ghost" href="books.php">Clear</a></div>
    </form>

    <?php if ($books === []): ?>
        <div class="empty"><h2>No books match those filters</h2><p>Try a broader search or clear one of the filters.</p><a class="pf-button pf-button-primary" href="books.php">Show all books</a></div>
    <?php else: ?>
        <div class="pf-catalogue-grid">
            <?php foreach ($books as $book): ?>
                <a class="pf-book-card" href="books.php?id=<?= e_attr((string) ($book['id'] ?? '')) ?>">
                    <span class="pf-book-cover-wrap"><img src="<?= e_attr(pageflowBookCover($book, $coverUrls, $pageflowPublicRoot)) ?>" alt="Cover of <?= e_attr((string) ($book['title'] ?? 'book')) ?>" loading="lazy"><?php if (in_array(($book['pdf_type'] ?? ''), ['yes', 'both'], true)): ?><span class="pf-format-badge">Digital</span><?php endif; ?></span>
                    <span class="pf-book-card-body"><span class="pf-book-category"><?= e((string) ($book['type'] ?? 'Book')) ?></span><strong><?= e((string) ($book['title'] ?? 'Untitled')) ?></strong><span class="pf-book-author-name"><?= e((string) ($book['author_name'] ?: 'Unknown author')) ?></span><span class="pf-book-card-bottom"><b>$<?= number_format((float) ($book['price'] ?? 0), 2) ?></b><span><?= e((int) ($book['stock'] ?? 0)) ?> in stock</span></span></span>
                </a>
            <?php endforeach; ?>
        </div>
        <?php if ($totalPages > 1): ?><nav class="pagination" aria-label="Catalogue pages"><?php if ($page > 1): ?><a href="<?= e_attr($paginationUrl($page - 1)) ?>" aria-label="Previous page">←</a><?php endif; ?><?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?><?php if ($i === $page): ?><span class="current" aria-current="page"><?= e($i) ?></span><?php else: ?><a href="<?= e_attr($paginationUrl($i)) ?>"><?= e($i) ?></a><?php endif; ?><?php endfor; ?><?php if ($page < $totalPages): ?><a href="<?= e_attr($paginationUrl($page + 1)) ?>" aria-label="Next page">→</a><?php endif; ?></nav><?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</body>
</html>
