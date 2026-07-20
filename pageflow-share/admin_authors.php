<?php

declare(strict_types=1);

use PageFlow\Admin\AdminMutationExecutor;
use PageFlow\Admin\ContentAdminService;
use PageFlow\Admin\ContentInputInvalid;
use PageFlow\Admin\ContentResourceConflict;
use PageFlow\Admin\ContentResourceForbidden;
use PageFlow\Admin\ContentResourceNotFound;
use PageFlow\Http\Redirect;
use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;

require_once __DIR__ . '/app/bootstrap.php';

function pageflow_admin_author_error(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo $message;
    exit;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    pageflow_admin_author_error(405, 'Method Not Allowed');
}

$admin = pageflow_auth()->requireRole(AuthorizationPolicy::ADMIN_ROLE);
$service = new ContentAdminService(
    pageflow_database(),
    new AdminMutationExecutor(pageflow_database())
);

if ($method === 'POST') {
    $action = $_POST['action'] ?? null;
    if (!is_string($action) || !in_array($action, ['author.create', 'author.delete'], true)) {
        pageflow_admin_author_error(400, 'Invalid author action.');
    }

    $authorId = null;
    if ($action === 'author.delete') {
        try {
            $authorId = ContentAdminService::positiveId($_POST['author_id'] ?? null);
        } catch (ContentInputInvalid) {
            pageflow_admin_author_error(400, 'Invalid author resource.');
        }
    }
    $intent = $action === 'author.create'
        ? 'admin.author.create'
        : 'admin.author.delete:' . $authorId;
    if (!Csrf::validate($_POST['_token'] ?? null, $intent)) {
        pageflow_admin_author_error(403, 'Forbidden');
    }
    Csrf::rotate();

    try {
        if ($_FILES !== []) {
            throw new ContentInputInvalid(['media' => 'Author image changes are temporarily unavailable.']);
        }
        if ($action === 'author.create') {
            $service->createAuthor($admin, $_POST);
            Flash::add('success', 'Author created.');
        } else {
            $service->deleteAuthor($admin, (int) $authorId);
            Flash::add('success', 'Author deleted.');
        }
    } catch (ContentInputInvalid $exception) {
        Flash::add('error', implode(' ', array_values($exception->errors())));
    } catch (ContentResourceConflict $exception) {
        Flash::add('warning', $exception->getMessage());
    } catch (ContentResourceNotFound) {
        pageflow_admin_author_error(404, 'Not Found');
    } catch (ContentResourceForbidden|AuthorizationDenied) {
        pageflow_admin_author_error(403, 'Forbidden');
    }

    Redirect::afterPost('admin_authors.php');
}

$messages = Flash::pull();
$authors = $service->authors();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Author management - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body{margin:0;background:#f8f8fa;font-family:system-ui,sans-serif;color:#222}
        header,main{max-width:1100px;margin:auto;padding:24px}header{display:flex;justify-content:space-between;align-items:center}
        section{background:#fff;border:1px solid #ddd;border-radius:12px;padding:24px;margin-bottom:24px}
        label{display:block;font-weight:600;margin-top:12px}input,textarea{width:100%;box-sizing:border-box;padding:10px;margin-top:5px}
        button,.button{display:inline-block;border:0;border-radius:7px;padding:9px 15px;background:#284b63;color:#fff;text-decoration:none;cursor:pointer}
        .danger{background:#a32121}.notice{padding:10px;border-left:4px solid #284b63;background:#eef6fa;margin-bottom:12px}
        table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid #ddd;vertical-align:top}
        .photo{width:44px;height:44px;object-fit:cover;border-radius:50%}.actions{display:flex;gap:8px;align-items:center}.actions form{margin:0}
        @media(max-width:760px){table,thead,tbody,tr,th,td{display:block}thead{display:none}td{padding:7px}.actions{margin-bottom:16px}}
    </style>
</head>
<body>
<header>
    <h1>Author management</h1>
    <a class="button" href="admin.php">Dashboard</a>
</header>
<main>
    <?php foreach ($messages as $message): ?>
        <div class="notice" role="status"><?= e($message['message']) ?></div>
    <?php endforeach; ?>

    <section aria-labelledby="create-author-heading">
        <h2 id="create-author-heading">Add author</h2>
        <form method="post" action="admin_authors.php">
            <input type="hidden" name="action" value="author.create">
            <?= Csrf::field('admin.author.create') ?>
            <label for="author-name">Name</label>
            <input id="author-name" name="name" maxlength="120" required>
            <label for="author-bio">Biography</label>
            <textarea id="author-bio" name="bio" rows="5" maxlength="5000"></textarea>
            <label for="author-email">Email</label>
            <input id="author-email" name="gmail" type="email" maxlength="254" required>
            <p>Image changes are unavailable. A local default image is assigned to new authors.</p>
            <button type="submit">Add author</button>
        </form>
    </section>

    <section aria-labelledby="authors-heading">
        <h2 id="authors-heading">Authors</h2>
        <?php if ($authors === []): ?>
            <p>No authors are available.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Photo</th><th>ID</th><th>Name</th><th>Biography</th><th>Email</th><th>Books</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($authors as $author): ?>
                    <tr>
                        <td><img class="photo" src="<?= e_attr((string) ($author['photo'] ?? '')) ?>" alt=""></td>
                        <td><?= e($author['writer_id'] ?? '') ?></td>
                        <td><?= e($author['name'] ?? '') ?></td>
                        <td><?= e($author['bio'] ?? '') ?></td>
                        <td><?= e($author['gmail'] ?? '') ?></td>
                        <td><?= e((int) ($author['book_count'] ?? 0)) ?></td>
                        <td>
                            <div class="actions">
                                <a class="button" href="edit_author.php?id=<?= e_attr((int) $author['id']) ?>">Edit</a>
                                <?php if ((int) ($author['book_count'] ?? 0) === 0): ?>
                                    <form method="post" action="admin_authors.php">
                                        <input type="hidden" name="action" value="author.delete">
                                        <input type="hidden" name="author_id" value="<?= e_attr((int) $author['id']) ?>">
                                        <?= Csrf::field('admin.author.delete:' . (int) $author['id']) ?>
                                        <button class="danger" type="submit">Delete</button>
                                    </form>
                                <?php else: ?>
                                    <span>Deletion unavailable while books refer to this author.</span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
