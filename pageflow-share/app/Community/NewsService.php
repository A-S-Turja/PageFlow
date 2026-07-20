<?php

declare(strict_types=1);

namespace PageFlow\Community;

use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Validation\ErrorBag;
use PDO;
use Throwable;

final class NewsService
{
    public const MAX_COMMENT_BYTES = 2000;
    public const REACTION_TYPES = ['up', 'down', 'remove'];

    public function __construct(private readonly PDO $database)
    {
    }

    /** @return array<string, mixed>|null */
    public function findArticle(int $newsId): ?array
    {
        if ($newsId < 1) {
            return null;
        }

        $statement = $this->database->prepare(
            'SELECT id, news_id, title, content, date, writer, admin_id '
            . 'FROM news WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $newsId]);
        $article = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($article) ? $article : null;
    }

    /**
     * @param array<string, mixed> $authenticatedUser
     */
    public function addComment(
        array $authenticatedUser,
        int $newsId,
        mixed $commentInput,
        mixed $parentInput
    ): ErrorBag {
        $errors = new ErrorBag();
        $comment = is_string($commentInput) ? trim($commentInput) : '';
        if ($comment === ''
            || strlen($comment) > self::MAX_COMMENT_BYTES
            || str_contains($comment, "\0")
        ) {
            $errors->add(
                'comment',
                'Enter a comment no longer than ' . self::MAX_COMMENT_BYTES . ' bytes.'
            );
        }

        $parentId = null;
        if ($parentInput !== null && $parentInput !== '') {
            $validatedParent = filter_var(
                $parentInput,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($validatedParent === false) {
                $errors->add('parent_id', 'The reply target is invalid.');
            } else {
                $parentId = (int) $validatedParent;
            }
        }
        if ($errors->any()) {
            return $errors;
        }

        $transactionStarted = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;
            $freshUser = $this->freshActiveUser((int) ($authenticatedUser['id'] ?? 0));
            $this->requireArticle($newsId);

            if ($parentId !== null) {
                $parentStatement = $this->database->prepare(
                    'SELECT id FROM news_comments '
                    . 'WHERE id = :id AND news_id = :news_id AND parent_id IS NULL LIMIT 1'
                );
                $parentStatement->execute(['id' => $parentId, 'news_id' => $newsId]);
                if ($parentStatement->fetchColumn() === false) {
                    $errors->add('parent_id', 'The reply target is invalid.');
                    $this->database->exec('ROLLBACK');
                    $transactionStarted = false;
                    return $errors;
                }
            }

            $statement = $this->database->prepare(
                'INSERT INTO news_comments (news_id, user_id, comment, parent_id) '
                . 'VALUES (:news_id, :user_id, :comment, :parent_id)'
            );
            $statement->bindValue(':news_id', $newsId, PDO::PARAM_INT);
            $statement->bindValue(':user_id', (int) $freshUser['id'], PDO::PARAM_INT);
            $statement->bindValue(':comment', $comment, PDO::PARAM_STR);
            if ($parentId === null) {
                $statement->bindValue(':parent_id', null, PDO::PARAM_NULL);
            } else {
                $statement->bindValue(':parent_id', $parentId, PDO::PARAM_INT);
            }
            $statement->execute();

            $this->database->exec('COMMIT');
            $transactionStarted = false;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }

        return $errors;
    }

    /**
     * Replace all reactions owned by this user for this article with the
     * selected state. Legacy duplicate rows are collapsed only when their
     * owner deliberately changes that same article's reaction.
     *
     * @param array<string, mixed> $authenticatedUser
     */
    public function react(
        array $authenticatedUser,
        int $newsId,
        mixed $reactionInput
    ): ErrorBag {
        $errors = new ErrorBag();
        $reaction = is_string($reactionInput) ? $reactionInput : '';
        if (!in_array($reaction, self::REACTION_TYPES, true)) {
            $errors->add('react_type', 'Choose a supported reaction.');
            return $errors;
        }

        $transactionStarted = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;
            $freshUser = $this->freshActiveUser((int) ($authenticatedUser['id'] ?? 0));
            $this->requireArticle($newsId);

            $delete = $this->database->prepare(
                'DELETE FROM news_reacts WHERE news_id = :news_id AND user_id = :user_id'
            );
            $delete->execute([
                'news_id' => $newsId,
                'user_id' => (int) $freshUser['id'],
            ]);

            if ($reaction !== 'remove') {
                $insert = $this->database->prepare(
                    'INSERT INTO news_reacts (news_id, user_id, react_type) '
                    . 'VALUES (:news_id, :user_id, :react_type)'
                );
                $insert->execute([
                    'news_id' => $newsId,
                    'user_id' => (int) $freshUser['id'],
                    'react_type' => $reaction,
                ]);
            }

            $this->database->exec('COMMIT');
            $transactionStarted = false;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }

        return $errors;
    }

    /** @return array{up: int, down: int} */
    public function reactionCounts(int $newsId): array
    {
        $statement = $this->database->prepare(
            "SELECT "
            . "SUM(CASE WHEN react_type = 'up' THEN 1 ELSE 0 END) AS up_count, "
            . "SUM(CASE WHEN react_type = 'down' THEN 1 ELSE 0 END) AS down_count "
            . 'FROM news_reacts WHERE news_id = :news_id'
        );
        $statement->execute(['news_id' => $newsId]);
        $counts = $statement->fetch(PDO::FETCH_ASSOC);

        return [
            'up' => (int) ($counts['up_count'] ?? 0),
            'down' => (int) ($counts['down_count'] ?? 0),
        ];
    }

    public function reactionFor(int $newsId, int $userId): ?string
    {
        if ($newsId < 1 || $userId < 1) {
            return null;
        }

        $statement = $this->database->prepare(
            "SELECT react_type FROM news_reacts "
            . "WHERE news_id = :news_id AND user_id = :user_id "
            . "AND react_type IN ('up', 'down') ORDER BY id DESC LIMIT 1"
        );
        $statement->execute(['news_id' => $newsId, 'user_id' => $userId]);
        $reaction = $statement->fetchColumn();

        return is_string($reaction) ? $reaction : null;
    }

    /**
     * Only comments and replies explicitly attached to this article are read.
     *
     * @return array{top: list<array<string, mixed>>, replies: array<int, list<array<string, mixed>>>, count: int}
     */
    public function commentThread(int $newsId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, news_id, user_id, comment, parent_id, created_at '
            . 'FROM news_comments WHERE news_id = :news_id '
            . 'ORDER BY created_at ASC, id ASC'
        );
        $statement->execute(['news_id' => $newsId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $top = [];
        $replies = [];
        foreach ($rows as $row) {
            if ($row['parent_id'] === null) {
                $top[] = $row;
                continue;
            }

            $parentId = (int) $row['parent_id'];
            $replies[$parentId] ??= [];
            $replies[$parentId][] = $row;
        }

        usort(
            $top,
            static fn (array $left, array $right): int =>
                strcmp((string) $right['created_at'], (string) $left['created_at'])
                ?: ((int) $right['id'] <=> (int) $left['id'])
        );

        return ['top' => $top, 'replies' => $replies, 'count' => count($rows)];
    }

    private function requireArticle(int $newsId): void
    {
        $statement = $this->database->prepare('SELECT 1 FROM news WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $newsId]);
        if ($statement->fetchColumn() === false) {
            throw new ResourceNotFound('The requested news article does not exist.');
        }
    }

    /** @return array<string, mixed> */
    private function freshActiveUser(int $userId): array
    {
        if ($userId < 1) {
            throw new AuthorizationDenied('An active account is required.');
        }

        $statement = $this->database->prepare(
            'SELECT id, role, account_status FROM users WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $userId]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($user)
            || !AuthorizationPolicy::isActive($user)
            || !in_array($user['role'] ?? null, [
                AuthorizationPolicy::USER_ROLE,
                AuthorizationPolicy::ADMIN_ROLE,
            ], true)
        ) {
            throw new AuthorizationDenied('An active account is required.');
        }

        $user['id'] = (int) $user['id'];
        return $user;
    }
}
