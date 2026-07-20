<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/Support/Escape.php';
require_once $root . '/app/Security/AuthorizationPolicy.php';
require_once $root . '/app/Audit/AuditLogger.php';
require_once $root . '/app/Admin/AdminMutationExecutor.php';
require_once $root . '/app/Admin/OperationsAdminService.php';

use PageFlow\Admin\AdminMutationExecutor;
use PageFlow\Admin\AdminOperationRejected;
use PageFlow\Admin\OperationsAdminService;
use PageFlow\Audit\AuditLogger;
use PageFlow\Security\AuthorizationDenied;

$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
    } else {
        $failures[] = $description;
    }
};

$database = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$database->exec(
    "CREATE TABLE users ("
    . "id INTEGER PRIMARY KEY, name TEXT NOT NULL, role TEXT NOT NULL, "
    . "account_status TEXT NOT NULL);"
    . "CREATE TABLE resources (id INTEGER PRIMARY KEY, value TEXT NOT NULL);"
    . "CREATE TABLE audit_events ("
    . "id INTEGER PRIMARY KEY AUTOINCREMENT, occurred_at_utc TEXT NOT NULL, "
    . "actor_user_id INTEGER NOT NULL, action TEXT NOT NULL, resource_type TEXT NOT NULL, "
    . "resource_id TEXT, metadata_json TEXT NOT NULL DEFAULT '{}');"
    . "INSERT INTO users VALUES (1, 'Active admin', 'admin', 'active');"
    . "INSERT INTO users VALUES (2, 'Ordinary user', 'user', 'active');"
    . "INSERT INTO users VALUES (3, 'Disabled admin', 'admin', 'disabled');"
);

$executor = new AdminMutationExecutor($database);
$result = $executor->run(
    ['id' => 1, 'role' => 'user', 'account_status' => 'disabled'],
    static function (array $actor, AuditLogger $audit) use ($database): int {
        $database->exec("INSERT INTO resources (id, value) VALUES (10, 'created')");
        $audit->record(
            (int) $actor['id'],
            'test.resource.create',
            'resource',
            10,
            ['changed_fields' => 'value', 'count' => 1]
        );
        return 10;
    }
);
$event = $database->query('SELECT * FROM audit_events WHERE id = 1')->fetch();
$check($result === 10, 'administrator transaction returns the mutation result');
$check(
    (int) $database->query('SELECT COUNT(*) FROM resources WHERE id = 10')->fetchColumn() === 1,
    'administrator mutation commits its resource write'
);
$check(
    is_array($event)
        && (int) $event['actor_user_id'] === 1
        && $event['action'] === 'test.resource.create'
        && $event['resource_type'] === 'resource'
        && $event['resource_id'] === '10',
    'audit row records the freshly loaded administrator and resource tuple'
);
$metadata = is_array($event)
    ? json_decode((string) $event['metadata_json'], true, 8, JSON_THROW_ON_ERROR)
    : null;
$check(
    $metadata === ['changed_fields' => 'value', 'count' => 1],
    'audit metadata is deterministic JSON with approved scalar values'
);
$check(
    is_array($event)
        && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', (string) $event['occurred_at_utc']) === 1,
    'audit event uses an explicit UTC timestamp'
);

foreach ([
    ['user' => ['id' => 2], 'label' => 'ordinary account'],
    ['user' => ['id' => 3], 'label' => 'disabled administrator'],
    ['user' => ['id' => 999], 'label' => 'missing account'],
] as $probe) {
    $denied = false;
    try {
        $executor->run(
            $probe['user'],
            static function (): void {
                throw new RuntimeException('The denied callback must not execute.');
            }
        );
    } catch (AuthorizationDenied) {
        $denied = true;
    }
    $check($denied, $probe['label'] . ' cannot enter an administrator mutation');
}

$beforeResources = (int) $database->query('SELECT COUNT(*) FROM resources')->fetchColumn();
$beforeEvents = (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
$rolledBack = false;
try {
    $executor->run(
        ['id' => 1],
        static function (array $actor, AuditLogger $audit) use ($database): void {
            $database->exec("INSERT INTO resources (id, value) VALUES (11, 'rollback')");
            $audit->record((int) $actor['id'], 'test.resource.update', 'resource', 11);
            throw new RuntimeException('rollback probe');
        }
    );
} catch (RuntimeException $exception) {
    $rolledBack = $exception->getMessage() === 'rollback probe';
}
$check($rolledBack, 'mutation exception is propagated after rollback');
$check(
    (int) $database->query('SELECT COUNT(*) FROM resources')->fetchColumn() === $beforeResources,
    'resource write rolls back when the transaction fails'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === $beforeEvents,
    'audit write rolls back atomically with its resource write'
);

foreach (['missing' => 0, 'duplicate' => 2] as $label => $auditCount) {
    $rejected = false;
    try {
        $executor->run(
            ['id' => 1],
            static function (array $actor, AuditLogger $logger) use ($auditCount): void {
                for ($index = 0; $index < $auditCount; $index++) {
                    $logger->record(
                        (int) $actor['id'],
                        'test.audit.contract',
                        'resource',
                        $index + 100
                    );
                }
            }
        );
    } catch (RuntimeException $exception) {
        $rejected = str_contains($exception->getMessage(), 'exactly one audit event');
    }
    $check($rejected, "administrator transaction rejects {$label} audit coverage");
    $check(
        (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === $beforeEvents,
        "{$label} audit coverage rolls back every event"
    );
}

$directResourcesBefore = (int) $database->query('SELECT COUNT(*) FROM resources')->fetchColumn();
$directEventsBefore = (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
$directAuditRejected = false;
try {
    $executor->run(
        ['id' => 1],
        static function (array $actor) use ($database): void {
            $database->exec("INSERT INTO resources (id, value) VALUES (12, 'direct-audit')");
            $statement = $database->prepare(
                'INSERT INTO audit_events '
                . '(occurred_at_utc, actor_user_id, action, resource_type, resource_id, metadata_json) '
                . "VALUES ('2026-07-17T00:00:00Z', :actor_user_id, "
                . "'test.direct.insert', 'resource', '12', '{}')"
            );
            $statement->execute(['actor_user_id' => (int) $actor['id']]);
        }
    );
} catch (RuntimeException $exception) {
    $directAuditRejected = str_contains($exception->getMessage(), 'exactly one audit event');
}
$check($directAuditRejected, 'executor rejects a direct audit insert that bypasses its logger');
$check(
    (int) $database->query('SELECT COUNT(*) FROM resources')->fetchColumn() === $directResourcesBefore,
    'direct audit bypass rolls back its resource write'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === $directEventsBefore,
    'direct audit bypass rolls back its untracked event'
);

$compensatingResourcesBefore = (int) $database->query('SELECT COUNT(*) FROM resources')->fetchColumn();
$compensatingEventsBefore = (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
$compensatingAuditRejected = false;
try {
    $executor->run(
        ['id' => 1],
        static function (array $actor, AuditLogger $logger) use ($database): void {
            $database->exec("INSERT INTO resources (id, value) VALUES (13, 'compensating-audit')");
            $logger->record((int) $actor['id'], 'test.logger.original', 'resource', 13);
            $recordedIds = $logger->recordedEventIds();
            $delete = $database->prepare('DELETE FROM audit_events WHERE id = :id');
            $delete->execute(['id' => $recordedIds[0]]);
            $replacement = $database->prepare(
                'INSERT INTO audit_events '
                . '(occurred_at_utc, actor_user_id, action, resource_type, resource_id, metadata_json) '
                . "VALUES ('2026-07-17T00:00:00Z', :actor_user_id, "
                . "'test.direct.replacement', 'resource', '13', '{}')"
            );
            $replacement->execute(['actor_user_id' => (int) $actor['id']]);
        }
    );
} catch (RuntimeException $exception) {
    $compensatingAuditRejected = str_contains(
        $exception->getMessage(),
        'does not match the active actor'
    );
}
$check(
    $compensatingAuditRejected,
    'executor rejects deletion of the logger event followed by a compensating direct insert'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM resources')->fetchColumn() === $compensatingResourcesBefore,
    'compensating audit substitution rolls back its resource write'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === $compensatingEventsBefore,
    'compensating audit substitution rolls back both original and replacement events'
);

$audit = new AuditLogger($database);
$invalidEvents = [
    [0, 'test.action', 'resource', null, []],
    [1, 'INVALID ACTION', 'resource', null, []],
    [1, 'test.action', '../resource', null, []],
    [1, 'test.action', 'resource', str_repeat('x', 161), []],
    [1, 'test.action', 'resource', null, ['password_hash' => 'forbidden']],
    [1, 'test.action', 'resource', null, ['bad-key' => 'forbidden']],
    [1, 'test.action', 'resource', null, ['note' => str_repeat('x', 501)]],
];
foreach ($invalidEvents as $index => $arguments) {
    $rejected = false;
    try {
        $audit->record(...$arguments);
    } catch (RuntimeException) {
        $rejected = true;
    }
    $check($rejected, 'audit logger rejects invalid event probe ' . ($index + 1));
}
$check(
    (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === $beforeEvents,
    'invalid audit probes create no event rows'
);

$database->exec(
    'CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT NOT NULL);'
    . 'CREATE TABLE branches (id INTEGER PRIMARY KEY, name TEXT NOT NULL);'
    . 'CREATE TABLE books ('
    . 'id INTEGER PRIMARY KEY, title TEXT NOT NULL, type TEXT, author_id INTEGER, cover TEXT, '
    . 'description TEXT, price REAL, stock INTEGER, pdf_type TEXT);'
    . 'CREATE TABLE book_branches (book_id INTEGER, branch_id INTEGER, amount INTEGER);'
    . 'WITH RECURSIVE sequence(value) AS ('
    . 'SELECT 1 UNION ALL SELECT value + 1 FROM sequence WHERE value < 1001'
    . ') INSERT INTO books '
    . '(id, title, type, author_id, cover, description, price, stock, pdf_type) '
    . "SELECT value, printf('Phase 2C Book %04d', value), 'test', NULL, '', '', 1.00, 1, 'no' "
    . 'FROM sequence;'
);
$operations = new OperationsAdminService($database);
$bookChoices = $operations->bookChoices();
$bookListing = $operations->books();
$check(
    count($bookChoices) === 1001
        && (int) $bookChoices[0]['id'] === 1
        && (int) $bookChoices[1000]['id'] === 1001,
    'book choices return the complete deterministic 1,001-row catalogue without truncation'
);
$check(
    count($bookListing) === 1001
        && (int) $bookListing[0]['id'] === 1
        && (int) $bookListing[1000]['id'] === 1001,
    'administrator book listing returns the complete deterministic 1,001-row catalogue'
);
$invalidUtf8Rejected = false;
try {
    $operations->books("\xC3\x28");
} catch (AdminOperationRejected) {
    $invalidUtf8Rejected = true;
}
$check($invalidUtf8Rejected, 'optional administrator text rejects invalid UTF-8 before querying');

$check(
    $database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'],
    'administrator component fixture retains SQLite integrity'
);

foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}
if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}
echo 'Phase 2C unit checks passed: ' . count($passes) . " assertions.\n";
