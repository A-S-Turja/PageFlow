<?php

declare(strict_types=1);

namespace PageFlow\Audit;

use JsonException;
use PDO;
use RuntimeException;

final class AuditLogger
{
    private int $recordCount = 0;

    /** @var list<int> */
    private array $recordedEventIds = [];

    public function __construct(private readonly PDO $database)
    {
    }

    public function recordCount(): int
    {
        return $this->recordCount;
    }

    /** @return list<int> */
    public function recordedEventIds(): array
    {
        return $this->recordedEventIds;
    }

    /** @param array<string, bool|float|int|string|null> $metadata */
    public function record(
        int $actorUserId,
        string $action,
        string $resourceType,
        int|string|null $resourceId = null,
        array $metadata = []
    ): void {
        if ($actorUserId < 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $action) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,79}$/D', $resourceType) !== 1
        ) {
            throw new RuntimeException('The audit event is invalid.');
        }

        $resource = $resourceId === null ? null : (string) $resourceId;
        if ($resource !== null && (strlen($resource) > 160 || str_contains($resource, "\0"))) {
            throw new RuntimeException('The audit resource identifier is invalid.');
        }

        foreach ($metadata as $key => $value) {
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) !== 1
                || preg_match('/(?:password|passphrase|secret|token|credential|hash)/i', $key) === 1
                || !(is_bool($value) || is_float($value) || is_int($value)
                    || is_string($value) || $value === null)
                || (is_string($value) && (strlen($value) > 500 || str_contains($value, "\0")))
            ) {
                throw new RuntimeException('The audit metadata is invalid.');
            }
        }

        try {
            $metadataJson = json_encode(
                $metadata,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('The audit metadata could not be encoded.', 0, $exception);
        }
        if (strlen($metadataJson) > 4000) {
            throw new RuntimeException('The audit metadata is too large.');
        }

        $statement = $this->database->prepare(
            'INSERT INTO audit_events '
            . '(occurred_at_utc, actor_user_id, action, resource_type, resource_id, metadata_json) '
            . 'VALUES (:occurred_at_utc, :actor_user_id, :action, :resource_type, :resource_id, :metadata_json)'
        );
        $statement->execute([
            'occurred_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resource,
            'metadata_json' => $metadataJson,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('The audit event was not recorded.');
        }

        $eventId = filter_var(
            $this->database->lastInsertId(),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if (!is_int($eventId)) {
            throw new RuntimeException('The audit event identifier is invalid.');
        }

        $this->recordCount++;
        $this->recordedEventIds[] = $eventId;
    }
}
