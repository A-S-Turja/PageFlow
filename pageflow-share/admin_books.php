<?php

declare(strict_types=1);

use PageFlow\Admin\AdminOperationRejected;
use PageFlow\Admin\OperationsAdminService;
use PageFlow\Http\Redirect;
use PageFlow\Security\AuthenticationRequired;
use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;

require_once __DIR__ . '/app/bootstrap.php';

header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Method Not Allowed';
    return;
}

$forbidden = static function (): never {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Forbidden';
    exit;
};
$badRequest = static function (): never {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Bad Request';
    exit;
};
$positiveId = static function (mixed $value) use ($badRequest): int {
    $validated = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 2147483647]]
    );
    if ($validated === false) {
        $badRequest();
    }

    return (int) $validated;
};

try {
    $administrator = pageflow_auth()->requireRole(AuthorizationPolicy::ADMIN_ROLE);
} catch (AuthenticationRequired) {
    if ($method === 'GET') {
        Redirect::toLocal('login.php', 302);
    }
    $forbidden();
} catch (AuthorizationDenied) {
    $forbidden();
}

$service = new OperationsAdminService($db);
if ($method === 'POST') {
    $action = $_POST['action'] ?? null;
    if (!is_string($action)
        || !in_array($action, ['book.create', 'book.update', 'book.delete'], true)
    ) {
        $badRequest();
    }

    $bookId = null;
    $intent = 'admin.book.create';
    if ($action !== 'book.create') {
        $bookId = $positiveId($_POST['book_id'] ?? null);
        $intent = $action === 'book.update'
            ? 'admin.book.update:' . $bookId
            : 'admin.book.delete:' . $bookId;
    }
    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, $intent)) {
        $forbidden();
    }

    // Consume every accepted action token before validation or persistence.
    Csrf::rotate();
    if ($_FILES !== []) {
        http_response_code(422);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Book-cover uploads are unavailable.';
        return;
    }
    try {
        if ($action === 'book.create') {
            $createdId = $service->createBook($administrator, $_POST);
            Flash::add('success', 'Book #' . $createdId . ' was created.');
        } elseif ($action === 'book.update') {
            $service->updateBook($administrator, (int) $bookId, $_POST);
            Flash::add('success', 'The book was updated.');
        } else {
            $service->deleteBook($administrator, (int) $bookId);
            Flash::add('success', 'The book and its branch inventory rows were deleted.');
        }
    } catch (AdminOperationRejected $exception) {
        Flash::add('error', $exception->getMessage());
    } catch (AuthorizationDenied) {
        $forbidden();
    }

    Redirect::afterPost('admin_books.php');
}

$searchInput = $_GET['search'] ?? '';
try {
    $books = $service->books($searchInput);
} catch (AdminOperationRejected) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Bad Request';
    return;
}
$search = is_string($searchInput) && strlen($searchInput) <= 160
    ? trim($searchInput)
    : '';
$authors = $service->authors();
$branches = $service->branches();
$bookTypes = $service->bookTypes();
$editBook = null;
$editInventory = [];
if (array_key_exists('edit', $_GET)) {
    $editId = $positiveId($_GET['edit']);
    $editBook = $service->bookForEdit($editId);
    if ($editBook === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Not Found';
        return;
    }
    foreach ($editBook['branch_inventory'] as $inventory) {
        $editInventory[(int) $inventory['branch_id']] = (int) $inventory['amount'];
    }
}
$messages = Flash::pull();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Book Management - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; color:#222; font-family:sans-serif; }
        header, footer { background:#222; color:#fff; padding:22px; text-align:center; }
        main { max-width:1120px; margin:32px auto; padding:0 18px; }
        .panel { background:#fff; border-radius:14px; padding:24px; margin-bottom:24px; box-shadow:0 2px 10px #0001; }
        .grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; }
        label { display:block; font-weight:700; }
        input, select, textarea { box-sizing:border-box; width:100%; margin-top:6px; padding:9px; font:inherit; }
        textarea { min-height:100px; resize:vertical; }
        .inventory { border:1px solid #ddd; border-radius:8px; padding:10px; margin-top:8px; }
        .inventory label { display:flex; align-items:center; gap:8px; }
        .inventory input[type="checkbox"] { width:auto; margin:0; }
        .inventory input[type="number"] { width:110px; margin-left:auto; }
        button, .button { display:inline-block; border:0; border-radius:8px; padding:10px 18px; background:#c82757; color:#fff; text-decoration:none; font:inherit; font-weight:700; cursor:pointer; }
        .secondary { background:#58606b; }
        .danger { background:#a61b2b; }
        .notice { padding:12px 16px; border-radius:8px; margin-bottom:12px; background:#e9f8ee; color:#135c2d; }
        .notice.error { background:#fff0f0; color:#8b1111; }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; }
        th, td { border-bottom:1px solid #ddd; padding:10px; text-align:left; vertical-align:top; }
        th { background:#f1f2f4; }
        .actions { display:flex; flex-wrap:wrap; gap:8px; }
        .actions form { margin:0; }
        .hint { color:#666; }
    </style>
</head>
<body>
<header><h1>PageFlow Book Management</h1></header>
<main>
    <?php foreach ($messages as $message): ?>
        <div class="notice <?= $message['type'] === 'error' ? 'error' : '' ?>"><?= e($message['message']) ?></div>
    <?php endforeach; ?>

    <section class="panel">
        <h2><?= $editBook === null ? 'Add a book' : 'Edit book #' . e($editBook['id']) ?></h2>
        <p class="hint">Cover uploads and remote cover URLs are unavailable during security containment.</p>
        <form method="post" autocomplete="off">
            <input type="hidden" name="action" value="<?= $editBook === null ? 'book.create' : 'book.update' ?>">
            <?php if ($editBook === null): ?>
                <?= Csrf::field('admin.book.create') ?>
            <?php else: ?>
                <input type="hidden" name="book_id" value="<?= e_attr($editBook['id']) ?>">
                <?= Csrf::field('admin.book.update:' . (int) $editBook['id']) ?>
            <?php endif; ?>
            <div class="grid">
                <label>Title
                    <input type="text" name="title" maxlength="200" required value="<?= e_attr($editBook['title'] ?? '') ?>">
                </label>
                <label>Type
                    <select name="type" required>
                        <option value="">Select type</option>
                        <?php foreach ($bookTypes as $type): ?>
                            <option value="<?= e_attr($type) ?>" <?= ($editBook['type'] ?? null) === $type ? 'selected' : '' ?>><?= e($type) ?></option>
                        <?php endforeach; ?>
                        <option value="others">Others</option>
                        <option value="new">Add a new type</option>
                    </select>
                </label>
                <label>New type, when selected
                    <input type="text" name="new_type" maxlength="80">
                </label>
                <label>Author
                    <select name="author_id" required>
                        <option value="">Select author</option>
                        <?php foreach ($authors as $author): ?>
                            <option value="<?= e_attr($author['id']) ?>" <?= (int) ($editBook['author_id'] ?? 0) === (int) $author['id'] ? 'selected' : '' ?>><?= e($author['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Price
                    <input type="number" name="price" min="0" max="9999999.99" step="0.01" required value="<?= e_attr($editBook['price'] ?? '') ?>">
                </label>
                <label>Total stock
                    <input type="number" name="stock" min="0" max="1000000" required value="<?= e_attr($editBook['stock'] ?? 0) ?>">
                </label>
            </div>
            <label>Description
                <textarea name="description" maxlength="5000"><?= e($editBook['description'] ?? '') ?></textarea>
            </label>
            <fieldset>
                <legend>Branch inventory</legend>
                <?php foreach ($branches as $branch): ?>
                    <?php $branchId = (int) $branch['id']; ?>
                    <div class="inventory">
                        <label>
                            <input type="checkbox" name="branch_ids[]" value="<?= e_attr($branchId) ?>" <?= array_key_exists($branchId, $editInventory) ? 'checked' : '' ?>>
                            <?= e($branch['name']) ?>
                            <input type="number" name="branch_stock[<?= e_attr($branchId) ?>]" min="0" max="1000000" value="<?= e_attr($editInventory[$branchId] ?? 0) ?>" aria-label="<?= e_attr($branch['name']) ?> stock">
                        </label>
                    </div>
                <?php endforeach; ?>
            </fieldset>
            <label><input type="checkbox" name="pdf_available" value="1" <?= ($editBook['pdf_type'] ?? 'no') === 'yes' ? 'checked' : '' ?>> PDF available</label>
            <p>
                <button type="submit"><?= $editBook === null ? 'Add book' : 'Save book' ?></button>
                <?php if ($editBook !== null): ?><a class="button secondary" href="admin_books.php">Cancel</a><?php endif; ?>
            </p>
        </form>
    </section>

    <section class="panel">
        <h2>Catalogue</h2>
        <form method="get" class="actions">
            <label>Search <input type="search" name="search" maxlength="160" value="<?= e_attr($search) ?>"></label>
            <button type="submit">Search</button>
            <a class="button secondary" href="admin_books.php">Clear</a>
        </form>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Book</th><th>Author / branches</th><th>Price / stock</th><th>Description</th><th>Actions</th></tr></thead>
                <tbody>
                <?php if ($books === []): ?>
                    <tr><td colspan="5">No books found.</td></tr>
                <?php else: ?>
                    <?php foreach ($books as $book): ?>
                        <tr>
                            <td><strong><?= e($book['title']) ?></strong><br><?= e($book['type'] ?? '') ?></td>
                            <td><?= e($book['author_name'] ?? 'Unknown') ?><br><span class="hint"><?= e($book['branch_names'] ?? '') ?></span></td>
                            <td>$<?= e(number_format((float) ($book['price'] ?? 0), 2)) ?><br><?= e($book['stock'] ?? 0) ?> total</td>
                            <td><?= e($book['description'] ?? '') ?></td>
                            <td>
                                <div class="actions">
                                    <a class="button secondary" href="admin_books.php?edit=<?= e_attr($book['id']) ?>">Edit</a>
                                    <form method="post">
                                        <input type="hidden" name="action" value="book.delete">
                                        <input type="hidden" name="book_id" value="<?= e_attr($book['id']) ?>">
                                        <?= Csrf::field('admin.book.delete:' . (int) $book['id']) ?>
                                        <button type="submit" class="danger">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <p><a class="button secondary" href="admin.php">Back to dashboard</a></p>
</main>
<footer>&copy; <?= e(date('Y')) ?> PageFlow</footer>
</body>
</html>
