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

function pageflow_edit_news_error(int $status, string $message): never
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
    pageflow_edit_news_error(405, 'Method Not Allowed');
}

$admin = pageflow_auth()->requireRole(AuthorizationPolicy::ADMIN_ROLE);
$service = new ContentAdminService(
    pageflow_database(),
    new AdminMutationExecutor(pageflow_database())
);

try {
    $newsId = ContentAdminService::positiveId(
        $method === 'POST' ? ($_POST['news_id'] ?? null) : ($_GET['news_id'] ?? null)
    );
} catch (ContentInputInvalid) {
    pageflow_edit_news_error(400, 'Invalid news resource.');
}

if ($method === 'POST') {
    if (($_POST['action'] ?? null) !== 'news.update') {
        pageflow_edit_news_error(400, 'Invalid news action.');
    }
    if (!Csrf::validate($_POST['_token'] ?? null, 'admin.news.update:' . $newsId)) {
        pageflow_edit_news_error(403, 'Forbidden');
    }
    Csrf::rotate();

    try {
        if ($_FILES !== []) {
            throw new ContentInputInvalid(['media' => 'News media changes are temporarily unavailable.']);
        }
        $service->updateNews($admin, $newsId, $_POST);
        Flash::add('success', 'News item updated.');
    } catch (ContentInputInvalid $exception) {
        Flash::add('error', implode(' ', array_values($exception->errors())));
        Redirect::afterPost('admin_news_edit.php?news_id=' . $newsId);
    } catch (ContentResourceNotFound) {
        pageflow_edit_news_error(404, 'Not Found');
    } catch (ContentResourceForbidden|AuthorizationDenied) {
        pageflow_edit_news_error(403, 'Forbidden');
    }

    Redirect::afterPost('admin_news.php?news_id=' . $newsId);
}

try {
    $news = $service->editableNews($admin, $newsId);
} catch (ContentResourceNotFound) {
    pageflow_edit_news_error(404, 'Not Found');
} catch (ContentResourceForbidden) {
    pageflow_edit_news_error(403, 'Forbidden');
}
$messages = Flash::pull();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit news - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body{background:#f8f8fa;font-family:system-ui,sans-serif}.panel{max-width:700px;margin:40px auto;background:#fff;border:1px solid #ddd;border-radius:12px;padding:28px}
        label{display:block;font-weight:600;margin-top:14px}input,textarea{box-sizing:border-box;width:100%;padding:10px;margin-top:5px}
        button,.button{display:inline-block;margin-top:18px;border:0;border-radius:7px;padding:10px 16px;background:#284b63;color:#fff;text-decoration:none}.notice{padding:10px;background:#eef6fa}
    </style>
</head>
<body>
<main class="panel">
    <h1>Edit news</h1>
    <?php foreach ($messages as $message): ?>
        <div class="notice" role="status"><?= e($message['message']) ?></div>
    <?php endforeach; ?>
    <form method="post" action="admin_news_edit.php">
        <input type="hidden" name="action" value="news.update">
        <input type="hidden" name="news_id" value="<?= e_attr($newsId) ?>">
        <?= Csrf::field('admin.news.update:' . $newsId) ?>
        <label for="news-title">Title</label>
        <input id="news-title" name="title" maxlength="180" value="<?= e_attr($news['title'] ?? '') ?>" required>
        <label for="news-writer">Writer</label>
        <input id="news-writer" name="writer" maxlength="120" value="<?= e_attr($news['writer'] ?? '') ?>" required>
        <label for="news-content">Content</label>
        <textarea id="news-content" name="content" rows="10" maxlength="20000" required><?= e($news['content'] ?? '') ?></textarea>
        <p>File uploads and remote media are unavailable.</p>
        <button type="submit">Save changes</button>
        <a class="button" href="admin_news.php?news_id=<?= e_attr($newsId) ?>">Cancel</a>
    </form>
</main>
</body>
</html>
