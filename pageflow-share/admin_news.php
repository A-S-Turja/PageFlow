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

function pageflow_admin_news_error(int $status, string $message): never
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
    pageflow_admin_news_error(405, 'Method Not Allowed');
}

$admin = pageflow_auth()->requireRole(AuthorizationPolicy::ADMIN_ROLE);
$service = new ContentAdminService(
    pageflow_database(),
    new AdminMutationExecutor(pageflow_database())
);

if ($method === 'POST') {
    $action = $_POST['action'] ?? null;
    if (!is_string($action) || !in_array($action, ['news.create', 'news.delete'], true)) {
        pageflow_admin_news_error(400, 'Invalid news action.');
    }

    $newsId = null;
    if ($action === 'news.delete') {
        try {
            $newsId = ContentAdminService::positiveId($_POST['news_id'] ?? null);
        } catch (ContentInputInvalid) {
            pageflow_admin_news_error(400, 'Invalid news resource.');
        }
    }
    $intent = $action === 'news.create'
        ? 'admin.news.create'
        : 'admin.news.delete:' . $newsId;
    if (!Csrf::validate($_POST['_token'] ?? null, $intent)) {
        pageflow_admin_news_error(403, 'Forbidden');
    }
    Csrf::rotate();

    try {
        if ($_FILES !== []) {
            throw new ContentInputInvalid(['media' => 'News media changes are temporarily unavailable.']);
        }
        if ($action === 'news.create') {
            $createdId = $service->createNews($admin, $_POST);
            Flash::add('success', 'News item published.');
            Redirect::afterPost('admin_news.php?news_id=' . $createdId);
        }

        $service->deleteNews($admin, (int) $newsId);
        Flash::add('success', 'News item deleted.');
    } catch (ContentInputInvalid $exception) {
        Flash::add('error', implode(' ', array_values($exception->errors())));
    } catch (ContentResourceConflict $exception) {
        Flash::add('warning', $exception->getMessage());
    } catch (ContentResourceNotFound) {
        pageflow_admin_news_error(404, 'Not Found');
    } catch (ContentResourceForbidden|AuthorizationDenied) {
        pageflow_admin_news_error(403, 'Forbidden');
    }

    Redirect::afterPost('admin_news.php');
}

try {
    $search = ContentAdminService::searchTerm($_GET['search'] ?? null);
} catch (ContentInputInvalid) {
    pageflow_admin_news_error(400, 'Invalid search.');
}

$selectedNews = null;
if (array_key_exists('news_id', $_GET)) {
    try {
        $selectedId = ContentAdminService::positiveId($_GET['news_id']);
        $selectedNews = $service->newsDetails($selectedId);
    } catch (ContentInputInvalid) {
        pageflow_admin_news_error(400, 'Invalid news resource.');
    } catch (ContentResourceNotFound) {
        pageflow_admin_news_error(404, 'Not Found');
    }
}
$messages = Flash::pull();
$newsItems = $service->news($search);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>News management - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body{margin:0;background:#f8f8fa;font-family:system-ui,sans-serif;color:#222}header,main{max-width:1050px;margin:auto;padding:24px}
        header{display:flex;justify-content:space-between;align-items:center}section{background:#fff;border:1px solid #ddd;border-radius:12px;padding:24px;margin-bottom:24px}
        label{display:block;font-weight:600;margin-top:12px}input,textarea{width:100%;box-sizing:border-box;padding:10px;margin-top:5px}
        button,.button{display:inline-block;border:0;border-radius:7px;padding:9px 15px;background:#284b63;color:#fff;text-decoration:none;cursor:pointer}.danger{background:#a32121}
        .notice{padding:10px;border-left:4px solid #284b63;background:#eef6fa;margin-bottom:12px}.search{display:flex;gap:8px}.search input{margin:0}
        table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid #ddd;vertical-align:top}.actions{display:flex;gap:8px;align-items:center}.actions form{margin:0}
        .comment{border-left:3px solid #ccd8df;padding:8px 12px;margin:8px 0}.reply{margin-left:24px}
        @media(max-width:760px){table,thead,tbody,tr,th,td{display:block}thead{display:none}td{padding:7px}.actions,.search{flex-wrap:wrap;margin-bottom:16px}}
    </style>
</head>
<body>
<header>
    <h1>News management</h1>
    <a class="button" href="admin.php">Dashboard</a>
</header>
<main>
    <?php foreach ($messages as $message): ?>
        <div class="notice" role="status"><?= e($message['message']) ?></div>
    <?php endforeach; ?>

    <section aria-labelledby="publish-heading">
        <h2 id="publish-heading">Publish news</h2>
        <form method="post" action="admin_news.php">
            <input type="hidden" name="action" value="news.create">
            <?= Csrf::field('admin.news.create') ?>
            <label for="news-title">Title</label>
            <input id="news-title" name="title" maxlength="180" required>
            <label for="news-writer">Writer</label>
            <input id="news-writer" name="writer" maxlength="120" value="<?= e_attr($admin['name'] ?? '') ?>" required>
            <label for="news-content">Content</label>
            <textarea id="news-content" name="content" rows="8" maxlength="20000" required></textarea>
            <p>File uploads and remote media are unavailable.</p>
            <button type="submit">Publish</button>
        </form>
    </section>

    <section aria-labelledby="browse-heading">
        <h2 id="browse-heading">Published news</h2>
        <form class="search" method="get" action="admin_news.php">
            <label for="news-search">Search</label>
            <input id="news-search" name="search" maxlength="100" value="<?= e_attr($search) ?>">
            <button type="submit">Search</button>
        </form>
        <?php if ($newsItems === []): ?>
            <p>No news items match this view.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>ID</th><th>Title</th><th>Date</th><th>Writer</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($newsItems as $item): ?>
                    <tr>
                        <td><a href="admin_news.php?news_id=<?= e_attr((int) $item['id']) ?>"><?= e($item['news_id'] ?? '') ?></a></td>
                        <td><?= e($item['title'] ?? '') ?></td>
                        <td><?= e($item['date'] ?? '') ?></td>
                        <td><?= e($item['writer'] ?? '') ?></td>
                        <td>
                            <?php if ((int) ($item['admin_id'] ?? 0) === (int) $admin['id']): ?>
                                <div class="actions">
                                    <a class="button" href="admin_news_edit.php?news_id=<?= e_attr((int) $item['id']) ?>">Edit</a>
                                    <form method="post" action="admin_news.php">
                                        <input type="hidden" name="action" value="news.delete">
                                        <input type="hidden" name="news_id" value="<?= e_attr((int) $item['id']) ?>">
                                        <?= Csrf::field('admin.news.delete:' . (int) $item['id']) ?>
                                        <button class="danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <span>Published by another administrator</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <?php if (is_array($selectedNews)): ?>
        <section aria-labelledby="selected-news-heading">
            <h2 id="selected-news-heading"><?= e($selectedNews['title'] ?? '') ?></h2>
            <p><strong><?= e($selectedNews['news_id'] ?? '') ?></strong> · <?= e($selectedNews['writer'] ?? '') ?> · <?= e($selectedNews['date'] ?? '') ?></p>
            <div><?= nl2br(e($selectedNews['content'] ?? '')) ?></div>
            <p>Up reactions: <?= e((int) ($selectedNews['up_count'] ?? 0)) ?> · Down reactions: <?= e((int) ($selectedNews['down_count'] ?? 0)) ?> · Comments: <?= e((int) ($selectedNews['comment_count'] ?? 0)) ?></p>
            <?php if ((int) ($selectedNews['comment_count'] ?? 0) > count($selectedNews['comments'] ?? [])): ?>
                <p>Showing the first 100 comments and replies.</p>
            <?php endif; ?>
            <?php foreach (($selectedNews['comments'] ?? []) as $comment): ?>
                <div class="comment<?= $comment['parent_id'] === null ? '' : ' reply' ?>">
                    <strong><?= $comment['parent_id'] === null ? 'Comment' : 'Reply' ?> by user <?= e((int) ($comment['user_id'] ?? 0)) ?></strong><br>
                    <?= e($comment['comment'] ?? '') ?>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>
</body>
</html>
