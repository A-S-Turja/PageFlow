<?php

declare(strict_types=1);

namespace PageFlow\Admin;

use DateTimeImmutable;
use PageFlow\Audit\AuditLogger;
use PDO;
use RuntimeException;

final class AdminOperationRejected extends RuntimeException
{
}

/**
 * Containment boundary for the legacy catalogue, circulation, sales, and
 * attendance administrator screens.
 *
 * This service deliberately preserves the existing records and column model.
 * Transactional inventory accounting is a later change; Phase 2C only makes
 * each existing mutation explicit, bounded, authorized, and auditable.
 */
final class OperationsAdminService
{
    private const MAX_SELECTIONS = 50;
    private const MAX_BOOK_TITLE_BYTES = 200;
    private const MAX_BOOK_TYPE_BYTES = 80;
    private const MAX_BOOK_DESCRIPTION_BYTES = 5000;
    private const MAX_PAYMENT_METHOD_BYTES = 80;
    private const MAX_PAYMENT_ID_BYTES = 120;

    public function __construct(private readonly PDO $database)
    {
    }

    /** @return list<array<string, mixed>> */
    public function authors(): array
    {
        return $this->database->query(
            'SELECT id, name FROM authors ORDER BY name ASC, id ASC LIMIT 500'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function branches(): array
    {
        return $this->database->query(
            'SELECT id, name FROM branches ORDER BY name ASC, id ASC LIMIT 500'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function activeUsers(): array
    {
        $statement = $this->database->prepare(
            'SELECT id, name FROM users '
            . 'WHERE account_status = :account_status '
            . 'ORDER BY name ASC, id ASC LIMIT 1000'
        );
        $statement->execute(['account_status' => 'active']);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function bookChoices(): array
    {
        return $this->database->query(
            'SELECT id, title, price FROM books ORDER BY title ASC, id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<string> */
    public function bookTypes(): array
    {
        return $this->database->query(
            "SELECT DISTINCT type FROM books WHERE type IS NOT NULL AND type != '' "
            . 'ORDER BY type ASC LIMIT 200'
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<array<string, mixed>> */
    public function books(mixed $searchInput = ''): array
    {
        $search = $this->optionalBoundedString($searchInput, 160, 'The search is too long.');
        $sql = 'SELECT books.id, books.title, books.type, books.author_id, books.cover, '
            . 'books.description, books.price, books.stock, books.pdf_type, '
            . 'authors.name AS author_name, '
            . "COALESCE(GROUP_CONCAT(branches.name, ', '), '') AS branch_names "
            . 'FROM books '
            . 'LEFT JOIN authors ON authors.id = books.author_id '
            . 'LEFT JOIN book_branches ON book_branches.book_id = books.id '
            . 'LEFT JOIN branches ON branches.id = book_branches.branch_id ';
        $parameters = [];
        if ($search !== '') {
            $sql .= 'WHERE books.title LIKE :search ESCAPE \'\\\' '
                . 'OR authors.name LIKE :search ESCAPE \'\\\' '
                . 'OR branches.name LIKE :search ESCAPE \'\\\' ';
            $parameters['search'] = '%' . $this->escapeLike($search) . '%';
        }
        $sql .= 'GROUP BY books.id ORDER BY books.title ASC, books.id ASC';
        $statement = $this->database->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function bookForEdit(int $bookId): ?array
    {
        if ($bookId < 1) {
            return null;
        }

        $statement = $this->database->prepare(
            'SELECT id, title, type, author_id, description, price, stock, pdf_type '
            . 'FROM books WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $bookId]);
        $book = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($book)) {
            return null;
        }

        $inventory = $this->database->prepare(
            'SELECT branch_id, amount FROM book_branches WHERE book_id = :book_id ORDER BY branch_id ASC'
        );
        $inventory->execute(['book_id' => $bookId]);
        $book['branch_inventory'] = $inventory->fetchAll(PDO::FETCH_ASSOC);

        return $book;
    }

    /** @param array<string, mixed> $authenticatedUser @param array<string, mixed> $input */
    public function createBook(array $authenticatedUser, array $input): int
    {
        $book = $this->validateBook($input);

        return (new AdminMutationExecutor($this->database))->run(
            $authenticatedUser,
            function (array $actor, AuditLogger $audit) use ($book): int {
                $this->requireAuthor($book['author_id']);
                $this->requireBranches($book['branch_inventory']);

                $statement = $this->database->prepare(
                    'INSERT INTO books '
                    . '(title, type, author_id, description, price, stock, cover, pdf_type) '
                    . 'VALUES (:title, :type, :author_id, :description, :price, :stock, :cover, :pdf_type)'
                );
                $statement->execute([
                    'title' => $book['title'],
                    'type' => $book['type'],
                    'author_id' => $book['author_id'],
                    'description' => $book['description'],
                    'price' => $book['price'],
                    'stock' => $book['stock'],
                    'cover' => '',
                    'pdf_type' => $book['pdf_type'],
                ]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The book was not created.');
                }

                $bookId = (int) $this->database->lastInsertId();
                $this->replaceBranchInventory($bookId, $book['branch_inventory'], false);
                $audit->record(
                    (int) $actor['id'],
                    'book.create',
                    'book',
                    $bookId,
                    ['branch_count' => count($book['branch_inventory'])]
                );

                return $bookId;
            }
        );
    }

    /** @param array<string, mixed> $authenticatedUser @param array<string, mixed> $input */
    public function updateBook(array $authenticatedUser, int $bookId, array $input): void
    {
        if ($bookId < 1) {
            throw new AdminOperationRejected('The selected book is invalid.');
        }
        $book = $this->validateBook($input);

        (new AdminMutationExecutor($this->database))->run(
            $authenticatedUser,
            function (array $actor, AuditLogger $audit) use ($bookId, $book): void {
                $existing = $this->database->prepare(
                    'SELECT id, cover FROM books WHERE id = :id LIMIT 1'
                );
                $existing->execute(['id' => $bookId]);
                $record = $existing->fetch(PDO::FETCH_ASSOC);
                if (!is_array($record)) {
                    throw new AdminOperationRejected('The selected book no longer exists.');
                }
                $this->requireAuthor($book['author_id']);
                $this->requireBranches($book['branch_inventory']);

                $statement = $this->database->prepare(
                    'UPDATE books SET title = :title, type = :type, author_id = :author_id, '
                    . 'description = :description, price = :price, stock = :stock, '
                    . 'cover = :cover, pdf_type = :pdf_type WHERE id = :id'
                );
                $statement->execute([
                    'title' => $book['title'],
                    'type' => $book['type'],
                    'author_id' => $book['author_id'],
                    'description' => $book['description'],
                    'price' => $book['price'],
                    'stock' => $book['stock'],
                    'cover' => is_string($record['cover'] ?? null) ? $record['cover'] : '',
                    'pdf_type' => $book['pdf_type'],
                    'id' => $bookId,
                ]);
                $this->replaceBranchInventory($bookId, $book['branch_inventory'], true);
                $audit->record(
                    (int) $actor['id'],
                    'book.update',
                    'book',
                    $bookId,
                    ['branch_count' => count($book['branch_inventory'])]
                );
            }
        );
    }

    /** @param array<string, mixed> $authenticatedUser */
    public function deleteBook(array $authenticatedUser, int $bookId): void
    {
        if ($bookId < 1) {
            throw new AdminOperationRejected('The selected book is invalid.');
        }

        (new AdminMutationExecutor($this->database))->run(
            $authenticatedUser,
            function (array $actor, AuditLogger $audit) use ($bookId): void {
                $existing = $this->database->prepare('SELECT id FROM books WHERE id = :id LIMIT 1');
                $existing->execute(['id' => $bookId]);
                if ($existing->fetchColumn() === false) {
                    throw new AdminOperationRejected('The selected book no longer exists.');
                }

                $references = $this->database->prepare(
                    'SELECT '
                    . 'EXISTS(SELECT 1 FROM lend WHERE book_id = :lend_book_id LIMIT 1) '
                    . 'OR EXISTS(SELECT 1 FROM buy WHERE books = CAST(:sale_book_id AS TEXT) LIMIT 1)'
                );
                $references->execute([
                    'lend_book_id' => $bookId,
                    'sale_book_id' => $bookId,
                ]);
                if ((int) $references->fetchColumn() === 1) {
                    throw new AdminOperationRejected(
                        'Books with lending or sales history cannot be deleted.'
                    );
                }

                $inventory = $this->database->prepare(
                    'DELETE FROM book_branches WHERE book_id = :book_id'
                );
                $inventory->execute(['book_id' => $bookId]);
                $statement = $this->database->prepare('DELETE FROM books WHERE id = :id');
                $statement->execute(['id' => $bookId]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The book was not deleted.');
                }
                $audit->record((int) $actor['id'], 'book.delete', 'book', $bookId);
            }
        );
    }

    /** @return list<array<string, mixed>> */
    public function lends(): array
    {
        return $this->database->query(
            'SELECT lend.id, lend.user_id, lend.branch_id, lend.book_id, lend.received_time, '
            . 'lend.return_time, lend.status, users.name AS user_name, '
            . 'books.title AS book_title, branches.name AS branch_name '
            . 'FROM lend '
            . 'LEFT JOIN users ON users.id = lend.user_id '
            . 'LEFT JOIN books ON books.id = lend.book_id '
            . 'LEFT JOIN branches ON branches.id = lend.branch_id '
            . 'ORDER BY lend.received_time DESC, lend.id DESC LIMIT 1000'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $authenticatedUser @param array<string, mixed> $input */
    public function createLend(array $authenticatedUser, array $input): int
    {
        $lend = $this->validateLend($input);

        return (new AdminMutationExecutor($this->database))->run(
            $authenticatedUser,
            function (array $actor, AuditLogger $audit) use ($lend): int {
                $this->requireActiveUser($lend['user_id']);
                $this->requireBranch($lend['branch_id']);
                $this->requireBook($lend['book_id']);
                $statement = $this->database->prepare(
                    'INSERT INTO lend '
                    . '(user_id, branch_id, book_id, received_time, return_time, status) '
                    . 'VALUES (:user_id, :branch_id, :book_id, :received_time, :return_time, :status)'
                );
                $statement->execute($lend);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The lending record was not created.');
                }
                $lendId = (int) $this->database->lastInsertId();
                $audit->record(
                    (int) $actor['id'],
                    'lend.create',
                    'lend',
                    $lendId,
                    [
                        'user_id' => $lend['user_id'],
                        'branch_id' => $lend['branch_id'],
                        'book_id' => $lend['book_id'],
                    ]
                );

                return $lendId;
            }
        );
    }

    /** @param array<string, mixed> $authenticatedUser @param array<string, mixed> $input */
    public function updateLend(array $authenticatedUser, int $lendId, array $input): void
    {
        if ($lendId < 1) {
            throw new AdminOperationRejected('The selected lending record is invalid.');
        }
        $lend = $this->validateLend($input);

        (new AdminMutationExecutor($this->database))->run(
            $authenticatedUser,
            function (array $actor, AuditLogger $audit) use ($lendId, $lend): void {
                $existing = $this->database->prepare('SELECT id FROM lend WHERE id = :id LIMIT 1');
                $existing->execute(['id' => $lendId]);
                if ($existing->fetchColumn() === false) {
                    throw new AdminOperationRejected('The selected lending record no longer exists.');
                }
                $this->requireActiveUser($lend['user_id']);
                $this->requireBranch($lend['branch_id']);
                $this->requireBook($lend['book_id']);
                $statement = $this->database->prepare(
                    'UPDATE lend SET user_id = :user_id, branch_id = :branch_id, '
                    . 'book_id = :book_id, received_time = :received_time, '
                    . 'return_time = :return_time, status = :status WHERE id = :id'
                );
                $statement->execute($lend + ['id' => $lendId]);
                $audit->record(
                    (int) $actor['id'],
                    'lend.update',
                    'lend',
                    $lendId,
                    [
                        'user_id' => $lend['user_id'],
                        'branch_id' => $lend['branch_id'],
                        'book_id' => $lend['book_id'],
                    ]
                );
            }
        );
    }

    /** @return list<array<string, mixed>> */
    public function sales(): array
    {
        return $this->database->query(
            'SELECT buy.id, buy.user_id, buy.branch_id, buy.books, buy.payment_total, '
            . 'buy.method, buy.payment_id, buy.time, users.name AS user_name, '
            . 'books.title AS book_title, branches.name AS branch_name '
            . 'FROM buy '
            . 'LEFT JOIN users ON users.id = buy.user_id '
            . 'LEFT JOIN books ON CAST(books.id AS TEXT) = buy.books '
            . 'LEFT JOIN branches ON branches.id = buy.branch_id '
            . 'ORDER BY buy.time DESC, buy.id DESC LIMIT 1000'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $authenticatedUser @param array<string, mixed> $input */
    public function createSale(array $authenticatedUser, array $input): string
    {
        $userId = $this->positiveInt($input['user_id'] ?? null, 'Select a valid user.');
        $branchId = $this->positiveInt($input['branch_id'] ?? null, 'Select a valid branch.');
        $bookIds = $this->positiveIntList(
            $input['book_ids'] ?? null,
            'Select between one and 50 books.'
        );
        $method = $this->requiredBoundedString(
            $input['method'] ?? null,
            self::MAX_PAYMENT_METHOD_BYTES,
            'Enter a valid payment method.'
        );
        $paymentId = $this->requiredBoundedString(
            $input['payment_id'] ?? null,
            self::MAX_PAYMENT_ID_BYTES,
            'Enter a valid payment identifier.'
        );
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,119}$/D', $paymentId) !== 1) {
            throw new AdminOperationRejected('Enter a valid payment identifier.');
        }
        $occurredAt = $this->date($input['date'] ?? null, 'Enter a valid sale date.')
            . ' ' . $this->time($input['time'] ?? null, false, 'Enter a valid sale time.');

        return (new AdminMutationExecutor($this->database))->run(
            $authenticatedUser,
            function (array $actor, AuditLogger $audit) use (
                $userId,
                $branchId,
                $bookIds,
                $method,
                $paymentId,
                $occurredAt
            ): string {
                $this->requireActiveUser($userId);
                $this->requireBranch($branchId);

                $duplicate = $this->database->prepare(
                    'SELECT id FROM buy WHERE payment_id = :payment_id LIMIT 1'
                );
                $duplicate->execute(['payment_id' => $paymentId]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new AdminOperationRejected('That payment identifier is already in use.');
                }

                $prices = [];
                foreach ($bookIds as $bookId) {
                    $statement = $this->database->prepare(
                        'SELECT price FROM books WHERE id = :id LIMIT 1'
                    );
                    $statement->execute(['id' => $bookId]);
                    $price = $statement->fetchColumn();
                    if ($price === false || !is_numeric($price) || (float) $price < 0) {
                        throw new AdminOperationRejected('One of the selected books no longer exists.');
                    }
                    $prices[$bookId] = round((float) $price, 2);
                }
                $paymentTotal = round(array_sum($prices), 2);

                $insert = $this->database->prepare(
                    'INSERT INTO buy '
                    . '(user_id, branch_id, books, payment_total, method, payment_id, time) '
                    . 'VALUES (:user_id, :branch_id, :books, :payment_total, '
                    . ':method, :payment_id, :time)'
                );
                foreach ($bookIds as $bookId) {
                    // The existing model stores one row per selected book and
                    // repeats the transaction total/payment identifier.
                    $insert->execute([
                        'user_id' => $userId,
                        'branch_id' => $branchId,
                        'books' => (string) $bookId,
                        'payment_total' => $paymentTotal,
                        'method' => $method,
                        'payment_id' => $paymentId,
                        'time' => $occurredAt,
                    ]);
                    if ($insert->rowCount() !== 1) {
                        throw new RuntimeException('The sale was not recorded.');
                    }
                }
                $audit->record(
                    (int) $actor['id'],
                    'sale.create',
                    'sale',
                    $paymentId,
                    [
                        'user_id' => $userId,
                        'branch_id' => $branchId,
                        'book_count' => count($bookIds),
                        'payment_total' => $paymentTotal,
                    ]
                );

                return $paymentId;
            }
        );
    }

    /** @return list<array<string, mixed>> */
    public function attendance(mixed $searchInput = '', mixed $branchInput = null, mixed $dateInput = ''): array
    {
        $search = $this->optionalBoundedString($searchInput, 160, 'The search is too long.');
        $branchId = ($branchInput === null || $branchInput === '')
            ? null
            : $this->positiveInt($branchInput, 'Select a valid branch.');
        $date = ($dateInput === null || $dateInput === '')
            ? ''
            : $this->date($dateInput, 'Enter a valid attendance date.');

        $sql = 'SELECT branch_entries.id, branch_entries.user_id, branch_entries.branch_id, '
            . 'branch_entries.date, branch_entries.entry_time, branch_entries.leave_time, '
            . 'users.name AS user_name, branches.name AS branch_name '
            . 'FROM branch_entries '
            . 'LEFT JOIN users ON users.id = branch_entries.user_id '
            . 'LEFT JOIN branches ON branches.id = branch_entries.branch_id WHERE 1 = 1 ';
        $parameters = [];
        if ($search !== '') {
            $sql .= 'AND (CAST(users.id AS TEXT) = :exact_user_id '
                . 'OR users.name LIKE :user_name ESCAPE \'\\\') ';
            $parameters['exact_user_id'] = $search;
            $parameters['user_name'] = '%' . $this->escapeLike($search) . '%';
        }
        if ($branchId !== null) {
            $sql .= 'AND branch_entries.branch_id = :branch_id ';
            $parameters['branch_id'] = $branchId;
        }
        if ($date !== '') {
            $sql .= 'AND branch_entries.date = :attendance_date ';
            $parameters['attendance_date'] = $date;
        }
        $sql .= 'ORDER BY branch_entries.date DESC, branch_entries.entry_time ASC, '
            . 'branch_entries.id DESC LIMIT 1000';
        $statement = $this->database->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $authenticatedUser @param array<string, mixed> $input */
    public function createAttendance(array $authenticatedUser, array $input): int
    {
        $attendance = $this->validateAttendance($input);

        return (new AdminMutationExecutor($this->database))->run(
            $authenticatedUser,
            function (array $actor, AuditLogger $audit) use ($attendance): int {
                $this->requireActiveUser($attendance['user_id']);
                $this->requireBranch($attendance['branch_id']);
                $statement = $this->database->prepare(
                    'INSERT INTO branch_entries '
                    . '(user_id, branch_id, date, entry_time, leave_time) '
                    . 'VALUES (:user_id, :branch_id, :date, :entry_time, :leave_time)'
                );
                $statement->execute($attendance);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The attendance record was not created.');
                }
                $attendanceId = (int) $this->database->lastInsertId();

                // Preserve the existing attendance reward side effect, but
                // bind it to the server-validated user in this transaction.
                $rating = $this->database->prepare(
                    'UPDATE users SET rating = COALESCE(rating, 800) + 2 WHERE id = :id'
                );
                $rating->execute(['id' => $attendance['user_id']]);
                if ($rating->rowCount() !== 1) {
                    throw new RuntimeException('The attendance reward was not recorded.');
                }

                $audit->record(
                    (int) $actor['id'],
                    'attendance.create',
                    'attendance',
                    $attendanceId,
                    [
                        'user_id' => $attendance['user_id'],
                        'branch_id' => $attendance['branch_id'],
                    ]
                );

                return $attendanceId;
            }
        );
    }

    /** @param array<string, mixed> $authenticatedUser @param array<string, mixed> $input */
    public function updateAttendance(array $authenticatedUser, int $attendanceId, array $input): void
    {
        if ($attendanceId < 1) {
            throw new AdminOperationRejected('The selected attendance record is invalid.');
        }
        $attendance = $this->validateAttendance($input);

        (new AdminMutationExecutor($this->database))->run(
            $authenticatedUser,
            function (array $actor, AuditLogger $audit) use ($attendanceId, $attendance): void {
                $existing = $this->database->prepare(
                    'SELECT id FROM branch_entries WHERE id = :id LIMIT 1'
                );
                $existing->execute(['id' => $attendanceId]);
                if ($existing->fetchColumn() === false) {
                    throw new AdminOperationRejected('The selected attendance record no longer exists.');
                }
                $this->requireActiveUser($attendance['user_id']);
                $this->requireBranch($attendance['branch_id']);
                $statement = $this->database->prepare(
                    'UPDATE branch_entries SET user_id = :user_id, branch_id = :branch_id, '
                    . 'date = :date, entry_time = :entry_time, leave_time = :leave_time '
                    . 'WHERE id = :id'
                );
                $statement->execute($attendance + ['id' => $attendanceId]);
                $audit->record(
                    (int) $actor['id'],
                    'attendance.update',
                    'attendance',
                    $attendanceId,
                    [
                        'user_id' => $attendance['user_id'],
                        'branch_id' => $attendance['branch_id'],
                    ]
                );
            }
        );
    }

    /** @param array<string, mixed> $authenticatedUser */
    public function deleteAttendance(array $authenticatedUser, int $attendanceId): void
    {
        if ($attendanceId < 1) {
            throw new AdminOperationRejected('The selected attendance record is invalid.');
        }

        (new AdminMutationExecutor($this->database))->run(
            $authenticatedUser,
            function (array $actor, AuditLogger $audit) use ($attendanceId): void {
                $existing = $this->database->prepare(
                    'SELECT user_id, branch_id FROM branch_entries WHERE id = :id LIMIT 1'
                );
                $existing->execute(['id' => $attendanceId]);
                $record = $existing->fetch(PDO::FETCH_ASSOC);
                if (!is_array($record)) {
                    throw new AdminOperationRejected('The selected attendance record no longer exists.');
                }
                $statement = $this->database->prepare('DELETE FROM branch_entries WHERE id = :id');
                $statement->execute(['id' => $attendanceId]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('The attendance record was not deleted.');
                }
                $audit->record(
                    (int) $actor['id'],
                    'attendance.delete',
                    'attendance',
                    $attendanceId,
                    [
                        'user_id' => (int) $record['user_id'],
                        'branch_id' => (int) $record['branch_id'],
                    ]
                );
            }
        );
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validateBook(array $input): array
    {
        if (array_key_exists('cover', $input) || array_key_exists('cover_url', $input)) {
            throw new AdminOperationRejected('Book-cover changes are unavailable.');
        }
        $title = $this->requiredBoundedString(
            $input['title'] ?? null,
            self::MAX_BOOK_TITLE_BYTES,
            'Enter a valid book title.'
        );
        $typeChoice = $this->requiredBoundedString(
            $input['type'] ?? null,
            self::MAX_BOOK_TYPE_BYTES,
            'Select a valid book type.'
        );
        $type = $typeChoice === 'new'
            ? $this->requiredBoundedString(
                $input['new_type'] ?? null,
                self::MAX_BOOK_TYPE_BYTES,
                'Enter a valid new book type.'
            )
            : ($typeChoice === 'others' ? 'Others' : $typeChoice);
        $authorId = $this->positiveInt($input['author_id'] ?? null, 'Select a valid author.');
        $description = $this->optionalBoundedString(
            $input['description'] ?? null,
            self::MAX_BOOK_DESCRIPTION_BYTES,
            'The book description is too long.'
        );
        $price = $this->money($input['price'] ?? null, 'Enter a valid non-negative price.');
        $stock = $this->nonNegativeInt($input['stock'] ?? null, 'Enter a valid stock amount.');
        $branchIds = $this->positiveIntList(
            $input['branch_ids'] ?? null,
            'Select between one and 50 branches.'
        );
        $branchStocksInput = $input['branch_stock'] ?? null;
        if (!is_array($branchStocksInput) || count($branchStocksInput) > 500) {
            throw new AdminOperationRejected('Enter valid branch stock amounts.');
        }
        $branchInventory = [];
        foreach ($branchIds as $branchId) {
            $amountInput = $branchStocksInput[(string) $branchId]
                ?? $branchStocksInput[$branchId]
                ?? null;
            $branchInventory[$branchId] = $this->nonNegativeInt(
                $amountInput,
                'Enter valid branch stock amounts.'
            );
        }
        $pdfAvailable = $input['pdf_available'] ?? null;
        if ($pdfAvailable !== null && $pdfAvailable !== '1' && $pdfAvailable !== 1) {
            throw new AdminOperationRejected('Select a valid PDF availability value.');
        }

        return [
            'title' => $title,
            'type' => $type,
            'author_id' => $authorId,
            'description' => $description,
            'price' => $price,
            'stock' => $stock,
            'pdf_type' => $pdfAvailable === null ? 'no' : 'yes',
            'branch_inventory' => $branchInventory,
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validateLend(array $input): array
    {
        $received = $this->date($input['received_time'] ?? null, 'Enter a valid received date.');
        $return = ($input['return_time'] ?? null) === '' || ($input['return_time'] ?? null) === null
            ? ''
            : $this->date($input['return_time'], 'Enter a valid return date.');
        if ($return !== '' && $return < $received) {
            throw new AdminOperationRejected('The return date cannot precede the received date.');
        }
        $status = $input['status'] ?? null;
        if (!is_string($status) || !in_array($status, ['lent', 'returned', 'overdue'], true)) {
            throw new AdminOperationRejected('Select a valid lending status.');
        }

        return [
            'user_id' => $this->positiveInt($input['user_id'] ?? null, 'Select a valid user.'),
            'branch_id' => $this->positiveInt($input['branch_id'] ?? null, 'Select a valid branch.'),
            'book_id' => $this->positiveInt($input['book_id'] ?? null, 'Select a valid book.'),
            'received_time' => $received,
            'return_time' => $return,
            'status' => $status,
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validateAttendance(array $input): array
    {
        $entryTime = $this->time(
            $input['entry_time'] ?? null,
            false,
            'Enter a valid entry time.'
        );
        $leaveTime = ($input['leave_time'] ?? null) === '' || ($input['leave_time'] ?? null) === null
            ? ''
            : $this->time($input['leave_time'], false, 'Enter a valid leave time.');
        if ($leaveTime !== '' && $leaveTime < $entryTime) {
            throw new AdminOperationRejected('The leave time cannot precede the entry time.');
        }

        return [
            'user_id' => $this->positiveInt($input['user_id'] ?? null, 'Select a valid user.'),
            'branch_id' => $this->positiveInt($input['branch_id'] ?? null, 'Select a valid branch.'),
            'date' => $this->date($input['date'] ?? null, 'Enter a valid attendance date.'),
            'entry_time' => $entryTime,
            'leave_time' => $leaveTime,
        ];
    }

    private function requireAuthor(int $authorId): void
    {
        $statement = $this->database->prepare('SELECT id FROM authors WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $authorId]);
        if ($statement->fetchColumn() === false) {
            throw new AdminOperationRejected('The selected author no longer exists.');
        }
    }

    /** @param array<int, int> $inventory */
    private function requireBranches(array $inventory): void
    {
        foreach (array_keys($inventory) as $branchId) {
            $this->requireBranch((int) $branchId);
        }
    }

    private function requireBranch(int $branchId): void
    {
        $statement = $this->database->prepare('SELECT id FROM branches WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $branchId]);
        if ($statement->fetchColumn() === false) {
            throw new AdminOperationRejected('The selected branch no longer exists.');
        }
    }

    private function requireBook(int $bookId): void
    {
        $statement = $this->database->prepare('SELECT id FROM books WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $bookId]);
        if ($statement->fetchColumn() === false) {
            throw new AdminOperationRejected('The selected book no longer exists.');
        }
    }

    private function requireActiveUser(int $userId): void
    {
        $statement = $this->database->prepare(
            'SELECT id FROM users WHERE id = :id AND account_status = :account_status LIMIT 1'
        );
        $statement->execute(['id' => $userId, 'account_status' => 'active']);
        if ($statement->fetchColumn() === false) {
            throw new AdminOperationRejected('The selected active user no longer exists.');
        }
    }

    /** @param array<int, int> $inventory */
    private function replaceBranchInventory(int $bookId, array $inventory, bool $deleteExisting): void
    {
        if ($deleteExisting) {
            $delete = $this->database->prepare(
                'DELETE FROM book_branches WHERE book_id = :book_id'
            );
            $delete->execute(['book_id' => $bookId]);
        }
        $insert = $this->database->prepare(
            'INSERT INTO book_branches (book_id, branch_id, amount) '
            . 'VALUES (:book_id, :branch_id, :amount)'
        );
        foreach ($inventory as $branchId => $amount) {
            $insert->execute([
                'book_id' => $bookId,
                'branch_id' => $branchId,
                'amount' => $amount,
            ]);
            if ($insert->rowCount() !== 1) {
                throw new RuntimeException('The branch inventory was not recorded.');
            }
        }
    }

    private function positiveInt(mixed $value, string $message): int
    {
        $validated = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 2147483647]]
        );
        if ($validated === false) {
            throw new AdminOperationRejected($message);
        }

        return (int) $validated;
    }

    private function nonNegativeInt(mixed $value, string $message): int
    {
        $validated = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 1000000]]
        );
        if ($validated === false) {
            throw new AdminOperationRejected($message);
        }

        return (int) $validated;
    }

    /** @return list<int> */
    private function positiveIntList(mixed $values, string $message): array
    {
        if (!is_array($values) || $values === [] || count($values) > self::MAX_SELECTIONS) {
            throw new AdminOperationRejected($message);
        }
        $result = [];
        foreach ($values as $value) {
            $validated = $this->positiveInt($value, $message);
            if (isset($result[$validated])) {
                throw new AdminOperationRejected($message);
            }
            $result[$validated] = $validated;
        }

        return array_values($result);
    }

    private function requiredBoundedString(mixed $value, int $maxBytes, string $message): string
    {
        $normalized = $this->optionalBoundedString($value, $maxBytes, $message);
        if ($normalized === '') {
            throw new AdminOperationRejected($message);
        }

        return $normalized;
    }

    private function optionalBoundedString(mixed $value, int $maxBytes, string $message): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)
            || strlen($value) > $maxBytes
            || str_contains($value, "\0")
            || preg_match('//u', $value) !== 1
        ) {
            throw new AdminOperationRejected($message);
        }

        return trim($value);
    }

    private function money(mixed $value, string $message): float
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new AdminOperationRejected($message);
        }
        $raw = (string) $value;
        if (preg_match('/^(?:0|[1-9][0-9]{0,6})(?:\.[0-9]{1,2})?$/D', $raw) !== 1) {
            throw new AdminOperationRejected($message);
        }

        return round((float) $raw, 2);
    }

    private function date(mixed $value, string $message): string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            throw new AdminOperationRejected($message);
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            throw new AdminOperationRejected($message);
        }

        return $value;
    }

    private function time(mixed $value, bool $allowEmpty, string $message): string
    {
        if ($allowEmpty && ($value === null || $value === '')) {
            return '';
        }
        if (!is_string($value)
            || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $value) !== 1
        ) {
            throw new AdminOperationRejected($message);
        }

        return strlen($value) === 5 ? $value . ':00' : $value;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
