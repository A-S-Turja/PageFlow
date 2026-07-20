<?php

declare(strict_types=1);

use PageFlow\Admin\AdminMutationExecutor;
use PageFlow\Admin\ContentAdminService;
use PageFlow\Admin\ContentInputInvalid;
use PageFlow\Admin\ContentResourceForbidden;
use PageFlow\Admin\ContentResourceNotFound;
use PageFlow\Http\Redirect;
use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;

require_once __DIR__ . '/app/bootstrap.php';

function pageflow_edit_author_error(int $status, string $message): never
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
    pageflow_edit_author_error(405, 'Method Not Allowed');
}

$admin = pageflow_auth()->requireRole(AuthorizationPolicy::ADMIN_ROLE);
$service = new ContentAdminService(
    pageflow_database(),
    new AdminMutationExecutor(pageflow_database())
);

try {
    $authorId = ContentAdminService::positiveId(
        $method === 'POST' ? ($_POST['author_id'] ?? null) : ($_GET['id'] ?? null)
    );
} catch (ContentInputInvalid) {
    pageflow_edit_author_error(400, 'Invalid author resource.');
}

if ($method === 'POST') {
    if (($_POST['action'] ?? null) !== 'author.update') {
        pageflow_edit_author_error(400, 'Invalid author action.');
    }
    if (!Csrf::validate($_POST['_token'] ?? null, 'admin.author.update:' . $authorId)) {
        pageflow_edit_author_error(403, 'Forbidden');
    }
    Csrf::rotate();

    try {
        if ($_FILES !== []) {
            throw new ContentInputInvalid(['media' => 'Author image changes are temporarily unavailable.']);
        }
        $service->updateAuthor($admin, $authorId, $_POST);
        Flash::add('success', 'Author updated.');
    } catch (ContentInputInvalid $exception) {
        Flash::add('error', implode(' ', array_values($exception->errors())));
        Redirect::afterPost('edit_author.php?id=' . $authorId);
    } catch (ContentResourceNotFound) {
        pageflow_edit_author_error(404, 'Not Found');
    } catch (ContentResourceForbidden|AuthorizationDenied) {
        pageflow_edit_author_error(403, 'Forbidden');
    }

    Redirect::afterPost('admin_authors.php');
}

try {
    $author = $service->author($authorId);
} catch (ContentResourceNotFound) {
    pageflow_edit_author_error(404, 'Not Found');
}
$messages = Flash::pull();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit author - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body{background:#f8f8fa;font-family:system-ui,sans-serif}.panel{max-width:620px;margin:40px auto;background:#fff;border:1px solid #ddd;border-radius:12px;padding:28px}
        label{display:block;font-weight:600;margin-top:14px}input,textarea{box-sizing:border-box;width:100%;padding:10px;margin-top:5px}
        button,.button{display:inline-block;margin-top:18px;border:0;border-radius:7px;padding:10px 16px;background:#284b63;color:#fff;text-decoration:none}.notice{padding:10px;background:#eef6fa}
    </style>
</head>
<body>
<main class="panel">
    <h1>Edit author</h1>
    <?php foreach ($messages as $message): ?>
        <div class="notice" role="status"><?= e($message['message']) ?></div>
    <?php endforeach; ?>
    <form method="post" action="edit_author.php">
        <input type="hidden" name="action" value="author.update">
        <input type="hidden" name="author_id" value="<?= e_attr($authorId) ?>">
        <?= Csrf::field('admin.author.update:' . $authorId) ?>
        <label for="author-name">Name</label>
        <input id="author-name" name="name" maxlength="120" value="<?= e_attr($author['name'] ?? '') ?>" required>
        <label for="author-bio">Biography</label>
        <textarea id="author-bio" name="bio" rows="7" maxlength="5000"><?= e($author['bio'] ?? '') ?></textarea>
        <label for="author-email">Email</label>
        <input id="author-email" name="gmail" type="email" maxlength="254" value="<?= e_attr($author['gmail'] ?? '') ?>" required>
        <p>Image changes are unavailable. The existing image path is preserved.</p>
        <button type="submit">Save changes</button>
        <a class="button" href="admin_authors.php">Cancel</a>
    </form>
</main>
</body>
</html>
