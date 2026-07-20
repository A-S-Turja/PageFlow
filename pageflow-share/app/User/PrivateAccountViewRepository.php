<?php

declare(strict_types=1);

namespace PageFlow\User;

use PDO;

final class PrivateAccountViewRepository
{
    public function __construct(private readonly PDO $database)
    {
    }

    /** @return array<string, mixed>|null */
    public function profile(int $userId): ?array
    {
        $statement = $this->database->prepare(
            'SELECT id, name, username, email, phone, address, photo, role, unique_id, rating '
            . 'FROM users WHERE id = :user_id LIMIT 1'
        );
        $statement->execute(['user_id' => $userId]);
        $profile = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($profile) ? $profile : null;
    }

    /** @return list<array<string, mixed>> */
    public function purchases(int $userId): array
    {
        $statement = $this->database->prepare(
            'SELECT buy.id, buy.branch, buy.time, buy.method, buy.payment_total, buy.payment_id, '
            . 'books.title FROM buy LEFT JOIN books ON books.id = CAST(buy.books AS INTEGER) '
            . 'WHERE buy.user_id = :user_id ORDER BY buy.time DESC, buy.id DESC'
        );
        $statement->execute(['user_id' => $userId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function loans(int $userId): array
    {
        $statement = $this->database->prepare(
            'SELECT lend.id, lend.branch, lend.received_time, lend.return_time, lend.returned_time, '
            . 'lend.method, lend.status, books.title FROM lend '
            . 'LEFT JOIN books ON books.id = CAST(COALESCE(lend.book_id, lend.books) AS INTEGER) '
            . 'WHERE lend.user_id = :user_id ORDER BY lend.received_time DESC, lend.id DESC'
        );
        $statement->execute(['user_id' => $userId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function attendance(int $userId): array
    {
        $statement = $this->database->prepare(
            'SELECT branch_entries.id, branch_entries.date, branch_entries.entry_time, '
            . 'branch_entries.leave_time, branches.name AS branch_name FROM branch_entries '
            . 'LEFT JOIN branches ON branches.id = branch_entries.branch_id '
            . 'WHERE branch_entries.user_id = :user_id '
            . 'ORDER BY branch_entries.date DESC, branch_entries.entry_time DESC, branch_entries.id DESC'
        );
        $statement->execute(['user_id' => $userId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function amounts(int $userId): array
    {
        $statement = $this->database->prepare(
            'SELECT id, "change", reason, date, final_amount FROM amounts '
            . 'WHERE user_id = :user_id ORDER BY date DESC, id DESC'
        );
        $statement->execute(['user_id' => $userId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function receipt(int $userId, string $paymentId): ?array
    {
        $statement = $this->database->prepare(
            'SELECT buy.id, buy.branch, buy.time, buy.method, buy.payment_total, buy.payment_id, '
            . 'users.name AS user_name, users.email, users.unique_id, books.title '
            . 'FROM buy INNER JOIN users ON users.id = buy.user_id '
            . 'LEFT JOIN books ON books.id = CAST(buy.books AS INTEGER) '
            . 'WHERE buy.payment_id = :payment_id AND buy.user_id = :user_id LIMIT 1'
        );
        $statement->execute(['user_id' => $userId, 'payment_id' => $paymentId]);
        $receipt = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($receipt) ? $receipt : null;
    }
}
