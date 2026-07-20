<?php

declare(strict_types=1);

use PageFlow\Community\NewsService;
use PageFlow\Community\ResourceNotFound;
use PageFlow\Http\Redirect;
use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;

require_once __DIR__ . '/app/bootstrap.php';

$newsService = new NewsService($db);
$newsUser = pageflow_auth()->reloadCurrentUser();
$newsForbidden = static function (): never {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Forbidden';
    exit;
};
$newsBadRequest = static function (): never {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Bad Request';
    exit;
};
$newsNotFound = static function (): never {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Not Found';
    exit;
};
$newsUrl = static function (array $parameters = []): string {
    return $parameters === [] ? 'news.php' : 'news.php?' . http_build_query($parameters);
};

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($requestMethod === 'POST') {
    if ($newsUser === null) {
        $newsForbidden();
    }

    $action = $_POST['action'] ?? null;
    if (!is_string($action) || !in_array($action, ['news.comment', 'news.react'], true)) {
        $newsBadRequest();
    }
    $validatedNewsId = filter_var(
        $_POST['news_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    if ($validatedNewsId === false) {
        $newsBadRequest();
    }
    $newsId = (int) $validatedNewsId;
    $intent = $action === 'news.comment'
        ? 'community.news.comment:' . $newsId
        : 'community.news.react:' . $newsId;
    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, $intent)) {
        $newsForbidden();
    }

    // Consume the accepted token before validation or persistence so a
    // rejected form cannot be replayed later with altered input.
    Csrf::rotate();
    if ($newsService->findArticle($newsId) === null) {
        $newsNotFound();
    }

    try {
        $errors = $action === 'news.comment'
            ? $newsService->addComment(
                $newsUser,
                $newsId,
                $_POST['comment'] ?? null,
                $_POST['parent_id'] ?? null
            )
            : $newsService->react($newsUser, $newsId, $_POST['react_type'] ?? null);
    } catch (AuthorizationDenied) {
        $newsForbidden();
    } catch (ResourceNotFound) {
        $newsNotFound();
    }

    $redirectLocation = $newsUrl(['id' => $newsId]);
    if ($errors->any()) {
        $commentInput = is_string($_POST['comment'] ?? null)
            && strlen($_POST['comment']) <= NewsService::MAX_COMMENT_BYTES
            && !str_contains($_POST['comment'], "\0")
            ? trim($_POST['comment'])
            : '';
        $parentInput = filter_var(
            $_POST['parent_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        Flash::putForm($errors, [
            'action' => $action,
            'comment' => $commentInput,
            'parent_id' => $parentInput === false ? null : (int) $parentInput,
        ]);
        Redirect::afterPost($redirectLocation);
    }

    Flash::add(
        'success',
        $action === 'news.comment' ? 'Your comment was posted.' : 'Your reaction was updated.'
    );
    Redirect::afterPost($redirectLocation);
}
if ($requestMethod !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Method Not Allowed';
    exit;
}

$searchInput = $_GET['q'] ?? '';
$search = is_string($searchInput)
    && strlen($searchInput) <= 160
    && !str_contains($searchInput, "\0")
    ? trim($searchInput)
    : '';
$pageInput = filter_var(
    $_GET['page'] ?? 1,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$page = $pageInput === false ? 1 : (int) $pageInput;
$selectedId = null;
$selectedArticle = null;
if (array_key_exists('id', $_GET)) {
    $selectedInput = filter_var(
        $_GET['id'],
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    if ($selectedInput === false) {
        $newsNotFound();
    }
    $selectedId = (int) $selectedInput;
    $selectedArticle = $newsService->findArticle($selectedId);
    if ($selectedArticle === null) {
        $newsNotFound();
    }
}

$where = [];
$queryParameters = [];
if ($search !== '') {
    $where[] = '(title LIKE :search OR content LIKE :search OR date LIKE :search OR writer LIKE :search)';
    $queryParameters['search'] = '%' . $search . '%';
}
if ($selectedId !== null) {
    $where[] = 'id <> :selected_id';
    $queryParameters['selected_id'] = $selectedId;
}
$whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

$countWhere = [];
$countParameters = [];
if ($search !== '') {
    $countWhere[] = '(title LIKE :search OR content LIKE :search OR date LIKE :search OR writer LIKE :search)';
    $countParameters['search'] = '%' . $search . '%';
}
$countSql = $countWhere === [] ? '' : ' WHERE ' . implode(' AND ', $countWhere);
$countStatement = $db->prepare('SELECT COUNT(*) FROM news' . $countSql);
$countStatement->execute($countParameters);
$totalNews = (int) $countStatement->fetchColumn();
$perPage = 10;
$totalPages = max(1, (int) ceil($totalNews / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStatement = $db->prepare(
    'SELECT id, news_id, title, content, date, writer FROM news'
    . $whereSql . ' ORDER BY date DESC, id DESC LIMIT :limit OFFSET :offset'
);
foreach ($queryParameters as $parameter => $value) {
    $listStatement->bindValue(
        ':' . $parameter,
        $value,
        $parameter === 'selected_id' ? PDO::PARAM_INT : PDO::PARAM_STR
    );
}
$listStatement->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listStatement->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStatement->execute();
$articles = $listStatement->fetchAll(PDO::FETCH_ASSOC);

$newsForm = Flash::pullForm();
$newsMessages = Flash::pull();
$newsErrors = $newsForm['errors'];
$newsInput = $newsForm['input'];
$selectedCounts = $selectedId === null
    ? ['up' => 0, 'down' => 0]
    : $newsService->reactionCounts($selectedId);
$selectedReaction = $selectedId === null || $newsUser === null
    ? null
    : $newsService->reactionFor($selectedId, (int) $newsUser['id']);
$selectedThread = $selectedId === null
    ? ['top' => [], 'replies' => [], 'count' => 0]
    : $newsService->commentThread($selectedId);
$newsExcerpt = static function (string $text, int $maximumCharacters = 180): string {
    if (function_exists('mb_strimwidth')) {
        return mb_strimwidth($text, 0, $maximumCharacters, '…', 'UTF-8');
    }

    // Keep the core-PHP fallback UTF-8 safe when mbstring is unavailable.
    if (preg_match_all('/./us', $text, $characters) !== false
        && count($characters[0]) > $maximumCharacters
    ) {
        return implode('', array_slice($characters[0], 0, $maximumCharacters - 1)) . '…';
    }

    return $text;
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>News - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { margin:0; background:#f8f8fa; font-family:sans-serif; color:#222; }
        .hero { padding:30px 18px; color:#fff; text-align:center; background:linear-gradient(90deg,#18181b,#ff3366); }
        .container { max-width:900px; margin:30px auto; padding:0 18px; }
        .card { background:#fff; border-radius:14px; box-shadow:0 3px 16px #0002; padding:24px; margin-bottom:20px; }
        .article-link { color:inherit; text-decoration:none; }
        .article-link .card:hover { box-shadow:0 5px 22px #ff336644; }
        .meta { color:#666; font-size:.92rem; }
        .search { display:flex; gap:8px; margin-bottom:22px; }
        .search input { flex:1; min-width:0; }
        input, textarea { box-sizing:border-box; border:1px solid #aaa; border-radius:8px; padding:9px; font:inherit; }
        textarea { width:100%; resize:vertical; }
        button, .button { border:0; border-radius:8px; padding:9px 16px; background:#ff3366; color:#fff; font-weight:700; cursor:pointer; text-decoration:none; }
        .reaction-row { display:flex; flex-wrap:wrap; gap:9px; margin:18px 0; }
        .reaction-row form { margin:0; }
        .reaction-up.active { background:#18794e; }
        .reaction-down.active { background:#222; }
        .reaction-remove { background:#777; }
        .notice, .error { border-radius:8px; padding:10px 12px; margin:10px 0; }
        .notice { background:#e9f8ee; color:#135c2d; }
        .error { background:#fff0f0; color:#8b1111; }
        .comment { border-top:1px solid #ddd; padding:15px 0; }
        .reply { background:#f1f6fb; border-radius:8px; margin:9px 0 9px 20px; padding:10px; }
        .reply-form { margin:10px 0 0 20px; }
        .pagination { display:flex; gap:7px; justify-content:center; flex-wrap:wrap; margin:25px 0; }
        .pagination a, .pagination span { padding:7px 11px; border-radius:7px; background:#222; color:#fff; text-decoration:none; }
        .pagination .current { background:#ff3366; }
        footer { text-align:center; padding:28px; background:#222; color:#fff; }
        footer a { color:#fff; margin:0 8px; }
    </style>
</head>
<body>
    <header class="hero">
        <h1>PageFlow News</h1>
        <p>Updates from across the library</p>
    </header>
    <main class="container">
        <form method="get" action="news.php" class="search" role="search">
            <label class="pf-visually-hidden" for="news-search">Search news</label>
            <input id="news-search" type="search" name="q" maxlength="160" value="<?= e_attr($search) ?>" placeholder="Search news">
            <button type="submit">Search</button>
        </form>

        <?php foreach ($newsMessages as $flashMessage): ?>
            <div class="notice"><?= e($flashMessage['message']) ?></div>
        <?php endforeach; ?>
        <?php foreach ($newsErrors->all() as $fieldMessages): ?>
            <?php foreach ($fieldMessages as $errorMessage): ?>
                <div class="error"><?= e($errorMessage) ?></div>
            <?php endforeach; ?>
        <?php endforeach; ?>

        <?php if ($selectedArticle !== null && $selectedId !== null): ?>
            <article class="card">
                <a class="button" href="<?= e_attr($newsUrl(array_filter(['q' => $search, 'page' => $page], static fn (mixed $value): bool => $value !== ''))) ?>">&larr; All news</a>
                <h2><?= e($selectedArticle['title'] ?? '') ?></h2>
                <div class="meta">
                    <?= e($selectedArticle['date'] ?? '') ?>
                    <?php if (trim((string) ($selectedArticle['writer'] ?? '')) !== ''): ?>
                        · <?= e($selectedArticle['writer']) ?>
                    <?php endif; ?>
                    <?php if (trim((string) ($selectedArticle['news_id'] ?? '')) !== ''): ?>
                        · <?= e($selectedArticle['news_id']) ?>
                    <?php endif; ?>
                </div>
                <p><?= nl2br(e($selectedArticle['content'] ?? '')) ?></p>

                <div class="reaction-row" aria-label="Article reactions">
                    <?php if ($newsUser !== null): ?>
                        <form method="post" action="<?= e_attr($newsUrl(['id' => $selectedId])) ?>">
                            <input type="hidden" name="action" value="news.react">
                            <input type="hidden" name="news_id" value="<?= e_attr($selectedId) ?>">
                            <input type="hidden" name="react_type" value="up">
                            <?= Csrf::field('community.news.react:' . $selectedId) ?>
                            <button class="reaction-up<?= $selectedReaction === 'up' ? ' active' : '' ?>" type="submit">Up (<?= e($selectedCounts['up']) ?>)</button>
                        </form>
                        <form method="post" action="<?= e_attr($newsUrl(['id' => $selectedId])) ?>">
                            <input type="hidden" name="action" value="news.react">
                            <input type="hidden" name="news_id" value="<?= e_attr($selectedId) ?>">
                            <input type="hidden" name="react_type" value="down">
                            <?= Csrf::field('community.news.react:' . $selectedId) ?>
                            <button class="reaction-down<?= $selectedReaction === 'down' ? ' active' : '' ?>" type="submit">Down (<?= e($selectedCounts['down']) ?>)</button>
                        </form>
                        <?php if ($selectedReaction !== null): ?>
                            <form method="post" action="<?= e_attr($newsUrl(['id' => $selectedId])) ?>">
                                <input type="hidden" name="action" value="news.react">
                                <input type="hidden" name="news_id" value="<?= e_attr($selectedId) ?>">
                                <input type="hidden" name="react_type" value="remove">
                                <?= Csrf::field('community.news.react:' . $selectedId) ?>
                                <button class="reaction-remove" type="submit">Remove reaction</button>
                            </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <span>Up (<?= e($selectedCounts['up']) ?>)</span>
                        <span>Down (<?= e($selectedCounts['down']) ?>)</span>
                    <?php endif; ?>
                </div>

                <section aria-labelledby="comments-heading">
                    <h3 id="comments-heading">Comments (<?= e($selectedThread['count']) ?>)</h3>
                    <?php foreach ($selectedThread['top'] as $comment): ?>
                        <article class="comment">
                            <strong>User #<?= e((int) ($comment['user_id'] ?? 0)) ?></strong>
                            <div class="meta"><?= e($comment['created_at'] ?? '') ?></div>
                            <p><?= nl2br(e($comment['comment'] ?? '')) ?></p>

                            <?php foreach ($selectedThread['replies'][(int) $comment['id']] ?? [] as $reply): ?>
                                <div class="reply">
                                    <strong>User #<?= e((int) ($reply['user_id'] ?? 0)) ?></strong>
                                    <div class="meta"><?= e($reply['created_at'] ?? '') ?></div>
                                    <div><?= nl2br(e($reply['comment'] ?? '')) ?></div>
                                </div>
                            <?php endforeach; ?>

                            <?php if ($newsUser !== null): ?>
                                <?php
                                $replyOldValue = ($newsInput['action'] ?? null) === 'news.comment'
                                    && (int) ($newsInput['parent_id'] ?? 0) === (int) $comment['id']
                                    && is_string($newsInput['comment'] ?? null)
                                    ? $newsInput['comment']
                                    : '';
                                ?>
                                <form class="reply-form" method="post" action="<?= e_attr($newsUrl(['id' => $selectedId])) ?>">
                                    <input type="hidden" name="action" value="news.comment">
                                    <input type="hidden" name="news_id" value="<?= e_attr($selectedId) ?>">
                                    <input type="hidden" name="parent_id" value="<?= e_attr((int) $comment['id']) ?>">
                                    <?= Csrf::field('community.news.comment:' . $selectedId) ?>
                                    <label class="pf-visually-hidden" for="reply-<?= e_attr((int) $comment['id']) ?>">Write a reply</label>
                                    <textarea id="reply-<?= e_attr((int) $comment['id']) ?>" name="comment" rows="2" maxlength="<?= e_attr(NewsService::MAX_COMMENT_BYTES) ?>" required placeholder="Write a reply"><?= e($replyOldValue) ?></textarea>
                                    <button type="submit">Reply</button>
                                </form>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>

                    <?php if ($newsUser !== null): ?>
                        <?php
                        $commentOldValue = ($newsInput['action'] ?? null) === 'news.comment'
                            && empty($newsInput['parent_id'])
                            && is_string($newsInput['comment'] ?? null)
                            ? $newsInput['comment']
                            : '';
                        ?>
                        <form method="post" action="<?= e_attr($newsUrl(['id' => $selectedId])) ?>">
                            <input type="hidden" name="action" value="news.comment">
                            <input type="hidden" name="news_id" value="<?= e_attr($selectedId) ?>">
                            <?= Csrf::field('community.news.comment:' . $selectedId) ?>
                            <label for="news-comment">Add a comment</label>
                            <textarea id="news-comment" name="comment" rows="3" maxlength="<?= e_attr(NewsService::MAX_COMMENT_BYTES) ?>" required placeholder="Add a comment"><?= e($commentOldValue) ?></textarea>
                            <p><button type="submit">Post comment</button></p>
                        </form>
                    <?php else: ?>
                        <p><a href="login.php">Sign in</a> to comment or react.</p>
                    <?php endif; ?>
                </section>
            </article>
        <?php endif; ?>

        <?php if ($articles === []): ?>
            <div class="card">No news found.</div>
        <?php endif; ?>
        <?php foreach ($articles as $article): ?>
            <?php
            $articleId = (int) $article['id'];
            $articleCounts = $newsService->reactionCounts($articleId);
            $articleThread = $newsService->commentThread($articleId);
            $articleParameters = array_filter(
                ['id' => $articleId, 'q' => $search, 'page' => $page],
                static fn (mixed $value): bool => $value !== ''
            );
            ?>
            <a class="article-link" href="<?= e_attr($newsUrl($articleParameters)) ?>">
                <article class="card">
                    <h2><?= e($article['title'] ?? '') ?></h2>
                    <div class="meta">
                        <?= e($article['date'] ?? '') ?>
                        <?php if (trim((string) ($article['writer'] ?? '')) !== ''): ?>
                            · <?= e($article['writer']) ?>
                        <?php endif; ?>
                    </div>
                    <p><?= e($newsExcerpt((string) ($article['content'] ?? ''))) ?></p>
                    <div class="meta">
                        Up <?= e($articleCounts['up']) ?> · Down <?= e($articleCounts['down']) ?> · Comments <?= e($articleThread['count']) ?>
                    </div>
                </article>
            </a>
        <?php endforeach; ?>

        <?php if ($totalPages > 1): ?>
            <nav class="pagination" aria-label="News pages">
                <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?>
                    <?php
                    $pageParameters = array_filter(
                        ['q' => $search, 'page' => $pageNumber],
                        static fn (mixed $value): bool => $value !== ''
                    );
                    ?>
                    <?php if ($pageNumber === $page): ?>
                        <span class="current" aria-current="page"><?= e($pageNumber) ?></span>
                    <?php else: ?>
                        <a href="<?= e_attr($newsUrl($pageParameters)) ?>"><?= e($pageNumber) ?></a>
                    <?php endif; ?>
                <?php endfor; ?>
            </nav>
        <?php endif; ?>
    </main>

    <footer>
        <a href="index.php">Home</a>
        <a href="contact.php">Contact</a>
        <a href="about.php">About</a>
    </footer>
</body>
</html>
