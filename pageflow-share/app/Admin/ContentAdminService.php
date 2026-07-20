<?php

declare(strict_types=1);

namespace PageFlow\Admin;

use PageFlow\Audit\AuditLogger;
use PDO;
use RuntimeException;

final class ContentAdminService
{
    private const AUTHOR_NAME_MAX_BYTES = 120;
    private const AUTHOR_BIO_MAX_BYTES = 5000;
    private const EMAIL_MAX_BYTES = 254;
    private const NEWS_TITLE_MAX_BYTES = 180;
    private const NEWS_WRITER_MAX_BYTES = 120;
    private const NEWS_CONTENT_MAX_BYTES = 20000;
    private const SEARCH_MAX_BYTES = 100;

    public function __construct(
        private readonly PDO $database,
        private readonly AdminMutationExecutor $mutations
    ) {
    }

    public static function positiveId(mixed $value): int
    {
        if (!is_string($value)
            || preg_match('/^[1-9][0-9]{0,9}$/D', $value) !== 1
            || (int) $value > 2147483647
        ) {
            throw new ContentInputInvalid(['id' => 'Select a valid resource.']);
        }

        return (int) $value;
    }

    public static function searchTerm(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new ContentInputInvalid(['search' => 'Enter a valid search term.']);
        }

        $value = trim($value);
        if (strlen($value) > self::SEARCH_MAX_BYTES
            || str_contains($value, "\0")
            || preg_match('//u', $value) !== 1
        ) {
            throw new ContentInputInvalid(['search' => 'Search must be at most 100 bytes of UTF-8 text.']);
        }

        return $value;
    }

    /** @return list<array<string, mixed>> */
    public function authors(): array
    {
        $statement = $this->database->query(
            'SELECT a.id, a.name, a.bio, a.photo, a.gmail, a.writer_id, COUNT(b.id) AS book_count '
            . 'FROM authors a LEFT JOIN books b ON b.author_id = a.id '
            . 'GROUP BY a.id, a.name, a.bio, a.photo, a.gmail, a.writer_id '
            . 'ORDER BY a.name COLLATE NOCASE ASC, a.id ASC'
        );

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    public function author(int $authorId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, name, bio, photo, gmail, writer_id FROM authors WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $authorId]);
        $author = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($author)) {
            throw new ContentResourceNotFound('The author was not found.');
        }

        return $author;
    }

    /**
     * @param array<string, mixed> $authenticatedAdmin
     * @param array<string, mixed> $input
     */
    public function createAuthor(array $authenticatedAdmin, array $input): int
    {
        $values = $this->validateAuthor($input);

        return $this->mutations->run(
            $authenticatedAdmin,
            function (array $actor, AuditLogger $audit) use ($values): int {
                $number = $this->nextAuthorNumber();
                $writerId = 'AU' . str_pad((string) $number, 5, '0', STR_PAD_LEFT);
                $photo = 'assets/Author/' . (($number - 1) % 75 + 1) . '.png';
                $statement = $this->database->prepare(
                    'INSERT INTO authors (name, bio, photo, gmail, writer_id) '
                    . 'VALUES (:name, :bio, :photo, :gmail, :writer_id)'
                );
                $statement->execute([
                    'name' => $values['name'],
                    'bio' => $values['bio'],
                    'photo' => $photo,
                    'gmail' => $values['gmail'],
                    'writer_id' => $writerId,
                ]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The author was not created.');
                }

                $authorId = (int) $this->database->lastInsertId();
                $audit->record((int) $actor['id'], 'author.create', 'author', $authorId);

                return $authorId;
            }
        );
    }

    /**
     * @param array<string, mixed> $authenticatedAdmin
     * @param array<string, mixed> $input
     */
    public function updateAuthor(array $authenticatedAdmin, int $authorId, array $input): void
    {
        $values = $this->validateAuthor($input);

        $this->mutations->run(
            $authenticatedAdmin,
            function (array $actor, AuditLogger $audit) use ($authorId, $values): void {
                $this->requireAuthorInsideTransaction($authorId);
                $statement = $this->database->prepare(
                    'UPDATE authors SET name = :name, bio = :bio, gmail = :gmail WHERE id = :id'
                );
                $statement->execute([
                    'name' => $values['name'],
                    'bio' => $values['bio'],
                    'gmail' => $values['gmail'],
                    'id' => $authorId,
                ]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The author update was not applied.');
                }
                $audit->record((int) $actor['id'], 'author.update', 'author', $authorId);
            }
        );
    }

    /** @param array<string, mixed> $authenticatedAdmin */
    public function deleteAuthor(array $authenticatedAdmin, int $authorId): void
    {
        $this->mutations->run(
            $authenticatedAdmin,
            function (array $actor, AuditLogger $audit) use ($authorId): void {
                $this->requireAuthorInsideTransaction($authorId);
                $references = $this->database->prepare(
                    'SELECT COUNT(*) FROM books WHERE author_id = :author_id'
                );
                $references->execute(['author_id' => $authorId]);
                if ((int) $references->fetchColumn() !== 0) {
                    throw new ContentResourceConflict('Authors with books cannot be deleted.');
                }

                $statement = $this->database->prepare('DELETE FROM authors WHERE id = :id');
                $statement->execute(['id' => $authorId]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The author was not deleted.');
                }
                $audit->record((int) $actor['id'], 'author.delete', 'author', $authorId);
            }
        );
    }

    /** @return list<array<string, mixed>> */
    public function news(string $search): array
    {
        if ($search === '') {
            $statement = $this->database->prepare(
                'SELECT id, news_id, title, date, writer, admin_id '
                . 'FROM news ORDER BY date DESC, id DESC LIMIT 20'
            );
            $statement->execute();
        } else {
            $term = '%' . $this->escapeLike($search) . '%';
            $statement = $this->database->prepare(
                "SELECT id, news_id, title, date, writer, admin_id FROM news "
                . "WHERE title LIKE :title ESCAPE '\\' OR content LIKE :content ESCAPE '\\' "
                . "OR news_id LIKE :news_id ESCAPE '\\' OR writer LIKE :writer ESCAPE '\\' "
                . "OR date LIKE :date ESCAPE '\\' "
                . 'ORDER BY date DESC, id DESC LIMIT 20'
            );
            $statement->execute([
                'title' => $term,
                'content' => $term,
                'news_id' => $term,
                'writer' => $term,
                'date' => $term,
            ]);
        }

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    public function newsDetails(int $newsId): array
    {
        $statement = $this->database->prepare(
            'SELECT n.id, n.news_id, n.title, n.content, n.date, n.writer, n.admin_id, '
            . "SUM(CASE WHEN r.react_type = 'up' THEN 1 ELSE 0 END) AS up_count, "
            . "SUM(CASE WHEN r.react_type = 'down' THEN 1 ELSE 0 END) AS down_count, "
            . '(SELECT COUNT(*) FROM news_comments c WHERE c.news_id = n.id) AS comment_count '
            . 'FROM news n LEFT JOIN news_reacts r ON r.news_id = n.id '
            . 'WHERE n.id = :id '
            . 'GROUP BY n.id, n.news_id, n.title, n.content, n.date, n.writer, n.admin_id '
            . 'LIMIT 1'
        );
        $statement->execute(['id' => $newsId]);
        $news = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($news)) {
            throw new ContentResourceNotFound('The news item was not found.');
        }

        $comments = $this->database->prepare(
            'SELECT id, user_id, comment, parent_id, created_at '
            . 'FROM news_comments WHERE news_id = :news_id '
            . 'ORDER BY CASE WHEN parent_id IS NULL THEN id ELSE parent_id END DESC, '
            . 'CASE WHEN parent_id IS NULL THEN 0 ELSE 1 END ASC, id ASC LIMIT 100'
        );
        $comments->execute(['news_id' => $newsId]);
        $news['comments'] = $comments->fetchAll(PDO::FETCH_ASSOC);

        return $news;
    }

    /** @param array<string, mixed> $authenticatedAdmin @return array<string, mixed> */
    public function editableNews(array $authenticatedAdmin, int $newsId): array
    {
        $news = $this->newsDetails($newsId);
        if ((int) ($news['admin_id'] ?? 0) !== (int) ($authenticatedAdmin['id'] ?? 0)) {
            throw new ContentResourceForbidden('Only the publishing administrator may edit this news item.');
        }

        return $news;
    }

    /**
     * @param array<string, mixed> $authenticatedAdmin
     * @param array<string, mixed> $input
     */
    public function createNews(array $authenticatedAdmin, array $input): int
    {
        $values = $this->validateNews($input);

        return $this->mutations->run(
            $authenticatedAdmin,
            function (array $actor, AuditLogger $audit) use ($values): int {
                $newsId = 'NNN' . str_pad((string) $this->nextNewsNumber(), 6, '0', STR_PAD_LEFT);
                $statement = $this->database->prepare(
                    'INSERT INTO news (news_id, title, content, date, writer, admin_id) '
                    . 'VALUES (:news_id, :title, :content, :date, :writer, :admin_id)'
                );
                $statement->execute([
                    'news_id' => $newsId,
                    'title' => $values['title'],
                    'content' => $values['content'],
                    'date' => gmdate('Y-m-d H:i'),
                    'writer' => $values['writer'],
                    'admin_id' => (int) $actor['id'],
                ]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The news item was not created.');
                }
                $rowId = (int) $this->database->lastInsertId();

                $rating = $this->database->prepare(
                    'UPDATE users SET rating = COALESCE(rating, 800) + 1 WHERE id = :id'
                );
                $rating->execute(['id' => (int) $actor['id']]);
                if ($rating->rowCount() !== 1) {
                    throw new RuntimeException('The administrator rating was not updated.');
                }

                $audit->record((int) $actor['id'], 'news.create', 'news', $rowId);

                return $rowId;
            }
        );
    }

    /**
     * @param array<string, mixed> $authenticatedAdmin
     * @param array<string, mixed> $input
     */
    public function updateNews(array $authenticatedAdmin, int $newsId, array $input): void
    {
        $values = $this->validateNews($input);

        $this->mutations->run(
            $authenticatedAdmin,
            function (array $actor, AuditLogger $audit) use ($newsId, $values): void {
                $this->requireOwnedNewsInsideTransaction($newsId, (int) $actor['id']);
                $statement = $this->database->prepare(
                    'UPDATE news SET title = :title, content = :content, writer = :writer WHERE id = :id'
                );
                $statement->execute([
                    'title' => $values['title'],
                    'content' => $values['content'],
                    'writer' => $values['writer'],
                    'id' => $newsId,
                ]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The news update was not applied.');
                }
                $audit->record((int) $actor['id'], 'news.update', 'news', $newsId);
            }
        );
    }

    /** @param array<string, mixed> $authenticatedAdmin */
    public function deleteNews(array $authenticatedAdmin, int $newsId): void
    {
        $this->mutations->run(
            $authenticatedAdmin,
            function (array $actor, AuditLogger $audit) use ($newsId): void {
                $this->requireOwnedNewsInsideTransaction($newsId, (int) $actor['id']);
                $comments = $this->database->prepare(
                    'SELECT COUNT(*) FROM news_comments WHERE news_id = :news_id'
                );
                $comments->execute(['news_id' => $newsId]);
                $reactions = $this->database->prepare(
                    'SELECT COUNT(*) FROM news_reacts WHERE news_id = :news_id'
                );
                $reactions->execute(['news_id' => $newsId]);
                if ((int) $comments->fetchColumn() !== 0 || (int) $reactions->fetchColumn() !== 0) {
                    throw new ContentResourceConflict(
                        'News with comments or reactions cannot be deleted.'
                    );
                }

                $statement = $this->database->prepare('DELETE FROM news WHERE id = :id');
                $statement->execute(['id' => $newsId]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The news item was not deleted.');
                }
                $audit->record((int) $actor['id'], 'news.delete', 'news', $newsId);
            }
        );
    }

    /** @param array<string, mixed> $input @return array{name: string, bio: string, gmail: string} */
    private function validateAuthor(array $input): array
    {
        $this->rejectMediaInput($input);
        $errors = [];
        $name = $this->requiredLine($input, 'name', 'Name', self::AUTHOR_NAME_MAX_BYTES, $errors);
        $bio = $this->optionalText($input, 'bio', 'Bio', self::AUTHOR_BIO_MAX_BYTES, $errors);
        $gmail = $this->requiredLine($input, 'gmail', 'Email', self::EMAIL_MAX_BYTES, $errors);
        if ($gmail !== '' && filter_var($gmail, FILTER_VALIDATE_EMAIL) === false) {
            $errors['gmail'] = 'Enter a valid email address.';
        }
        if ($errors !== []) {
            throw new ContentInputInvalid($errors);
        }

        return ['name' => $name, 'bio' => $bio, 'gmail' => $gmail];
    }

    /** @param array<string, mixed> $input @return array{title: string, content: string, writer: string} */
    private function validateNews(array $input): array
    {
        $this->rejectMediaInput($input);
        $errors = [];
        $title = $this->requiredLine($input, 'title', 'Title', self::NEWS_TITLE_MAX_BYTES, $errors);
        $writer = $this->requiredLine($input, 'writer', 'Writer', self::NEWS_WRITER_MAX_BYTES, $errors);
        $content = $this->requiredText(
            $input,
            'content',
            'Content',
            self::NEWS_CONTENT_MAX_BYTES,
            $errors
        );
        if ($errors !== []) {
            throw new ContentInputInvalid($errors);
        }

        return ['title' => $title, 'content' => $content, 'writer' => $writer];
    }

    /** @param array<string, mixed> $input */
    private function rejectMediaInput(array $input): void
    {
        foreach (['photo', 'photo_url', 'old_photo', 'image', 'image_url', 'media', 'media_url'] as $key) {
            if (array_key_exists($key, $input)) {
                throw new ContentInputInvalid([
                    'media' => 'Media changes are temporarily unavailable.',
                ]);
            }
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     */
    private function requiredLine(
        array $input,
        string $key,
        string $label,
        int $maxBytes,
        array &$errors
    ): string {
        $value = $this->scalarString($input, $key, $label, $errors);
        $value = trim($value);
        if ($value === '') {
            $errors[$key] = $label . ' is required.';
        } elseif (strlen($value) > $maxBytes) {
            $errors[$key] = $label . " must be at most {$maxBytes} bytes.";
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || preg_match('//u', $value) !== 1) {
            $errors[$key] = $label . ' must be valid single-line UTF-8 text.';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     */
    private function requiredText(
        array $input,
        string $key,
        string $label,
        int $maxBytes,
        array &$errors
    ): string {
        $value = trim($this->scalarString($input, $key, $label, $errors));
        if ($value === '') {
            $errors[$key] = $label . ' is required.';
        } elseif (strlen($value) > $maxBytes) {
            $errors[$key] = $label . " must be at most {$maxBytes} bytes.";
        } elseif (str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
            $errors[$key] = $label . ' must be valid UTF-8 text.';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     */
    private function optionalText(
        array $input,
        string $key,
        string $label,
        int $maxBytes,
        array &$errors
    ): string {
        $value = trim($this->scalarString($input, $key, $label, $errors));
        if (strlen($value) > $maxBytes) {
            $errors[$key] = $label . " must be at most {$maxBytes} bytes.";
        } elseif (str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
            $errors[$key] = $label . ' must be valid UTF-8 text.';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     */
    private function scalarString(array $input, string $key, string $label, array &$errors): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value)) {
            $errors[$key] = $label . ' must be text.';
            return '';
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function requireAuthorInsideTransaction(int $authorId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, writer_id FROM authors WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $authorId]);
        $author = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($author)) {
            throw new ContentResourceNotFound('The author was not found.');
        }

        return $author;
    }

    /** @return array<string, mixed> */
    private function requireOwnedNewsInsideTransaction(int $newsId, int $actorUserId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, admin_id FROM news WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $newsId]);
        $news = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($news)) {
            throw new ContentResourceNotFound('The news item was not found.');
        }
        if ((int) ($news['admin_id'] ?? 0) !== $actorUserId) {
            throw new ContentResourceForbidden(
                'Only the publishing administrator may change this news item.'
            );
        }

        return $news;
    }

    private function nextAuthorNumber(): int
    {
        $last = $this->database->query(
            "SELECT MAX(CAST(SUBSTR(writer_id, 3, 5) AS INTEGER)) FROM authors "
            . "WHERE LENGTH(writer_id) = 7 AND ("
            . "writer_id GLOB 'AU[0-9][0-9][0-9][0-9][0-9]' "
            . "OR writer_id GLOB 'WR[0-9][0-9][0-9][0-9][0-9]')"
        )->fetchColumn();
        $number = (int) $last + 1;
        if ($number < 1 || $number > 99999) {
            throw new ContentResourceConflict('No author identifiers remain available.');
        }

        return $number;
    }

    private function nextNewsNumber(): int
    {
        $last = $this->database->query(
            "SELECT MAX(CAST(SUBSTR(news_id, 4, 6) AS INTEGER)) FROM news "
            . "WHERE LENGTH(news_id) = 9 "
            . "AND news_id GLOB 'NNN[0-9][0-9][0-9][0-9][0-9][0-9]'"
        )->fetchColumn();
        $number = (int) $last + 1;
        if ($number < 1 || $number > 999999) {
            throw new ContentResourceConflict('No news identifiers remain available.');
        }

        return $number;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
