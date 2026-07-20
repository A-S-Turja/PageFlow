<?php

declare(strict_types=1);

namespace PageFlow\Admin;

use PageFlow\Audit\AuditLogger;
use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\AuthorizationPolicy;
use PDO;
use Throwable;

final class AdminMutationExecutor
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @template T
     * @param array<string, mixed> $authenticatedUser
     * @param callable(array<string, mixed>, AuditLogger): T $mutation
     * @return T
     */
    public function run(array $authenticatedUser, callable $mutation): mixed
    {
        $transactionStarted = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;
            $actor = $this->freshAdministrator((int) ($authenticatedUser['id'] ?? 0));
            $auditRowsBefore = (int) $this->database->query(
                'SELECT COUNT(*) FROM audit_events'
            )->fetchColumn();
            $auditMaxIdBefore = (int) $this->database->query(
                'SELECT COALESCE(MAX(id), 0) FROM audit_events'
            )->fetchColumn();
            $audit = new AuditLogger($this->database);
            $result = $mutation($actor, $audit);
            $auditRowsAfter = (int) $this->database->query(
                'SELECT COUNT(*) FROM audit_events'
            )->fetchColumn();
            $recordedEventIds = $audit->recordedEventIds();
            if ($audit->recordCount() !== 1
                || count($recordedEventIds) !== 1
                || $auditRowsAfter !== $auditRowsBefore + 1
            ) {
                throw new \RuntimeException(
                    'An administrator mutation must create exactly one audit event.'
                );
            }
            $eventStatement = $this->database->prepare(
                'SELECT actor_user_id FROM audit_events WHERE id = :id AND id > :minimum_id'
            );
            $eventStatement->execute([
                'id' => $recordedEventIds[0],
                'minimum_id' => $auditMaxIdBefore,
            ]);
            $eventActorId = $eventStatement->fetchColumn();
            $newAuditRows = $this->database->prepare(
                'SELECT COUNT(*) FROM audit_events WHERE id > :minimum_id'
            );
            $newAuditRows->execute(['minimum_id' => $auditMaxIdBefore]);
            if ((int) $newAuditRows->fetchColumn() !== 1
                || (int) $eventActorId !== (int) $actor['id']
            ) {
                throw new \RuntimeException(
                    'The administrator audit event does not match the active actor.'
                );
            }
            $this->database->exec('COMMIT');
            $transactionStarted = false;

            return $result;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function freshAdministrator(int $actorUserId): array
    {
        if ($actorUserId < 1) {
            throw new AuthorizationDenied('An active administrator account is required.');
        }

        $statement = $this->database->prepare(
            'SELECT id, name, role, account_status FROM users WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $actorUserId]);
        $actor = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($actor)
            || !AuthorizationPolicy::isActive($actor)
            || !AuthorizationPolicy::hasRole($actor, AuthorizationPolicy::ADMIN_ROLE)
        ) {
            throw new AuthorizationDenied('An active administrator account is required.');
        }

        $actor['id'] = (int) $actor['id'];
        return $actor;
    }
}
