<?php

declare(strict_types=1);

use PageFlow\Account\AccountProvisioningRejected;
use PageFlow\Account\AccountProvisioningService;
use PageFlow\Support\Autoloader;

$root = dirname(__DIR__);
require_once $root . '/app/Support/Autoloader.php';
Autoloader::register();

$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
    } else {
        $failures[] = $description;
    }
};
$rejected = static function (callable $operation): bool {
    try {
        $operation();
    } catch (AccountProvisioningRejected) {
        return true;
    }
    return false;
};

$legacySchema = <<<'SQL'
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    username TEXT UNIQUE NOT NULL,
    photo TEXT,
    email TEXT UNIQUE NOT NULL,
    phone TEXT,
    address TEXT,
    password TEXT NOT NULL,
    role TEXT DEFAULT 'user',
    unique_id TEXT UNIQUE NOT NULL,
    reset_code TEXT,
    reset_expiry TEXT,
    rating INTEGER DEFAULT 800,
    account_status TEXT NOT NULL DEFAULT 'active'
        CHECK (account_status IN ('active', 'disabled', 'locked'))
);
CREATE TABLE audit_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    occurred_at_utc TEXT NOT NULL,
    actor_user_id INTEGER NOT NULL,
    action TEXT NOT NULL CHECK (length(action) BETWEEN 1 AND 100),
    resource_type TEXT NOT NULL CHECK (length(resource_type) BETWEEN 1 AND 80),
    resource_id TEXT,
    metadata_json TEXT NOT NULL DEFAULT '{}',
    FOREIGN KEY (actor_user_id) REFERENCES users(id)
);
SQL;

$openDatabase = static function () use ($legacySchema): PDO {
    $database = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $database->exec('PRAGMA foreign_keys = ON');
    $database->exec($legacySchema);
    return $database;
};

$migration = file_get_contents(
    $root . '/database/migrations/20260717120000_identity_admin_invitations.sql'
);
if (!is_string($migration) || trim($migration) === '') {
    fwrite(STDERR, "Phase 3A migration is unavailable.\n");
    exit(2);
}

$database = $openDatabase();
$legacyAdminPassword = 'Legacy-Administrator-Password-123!';
$legacyUserPassword = 'Legacy-User-Password-123!';
$legacyAdminHash = password_hash($legacyAdminPassword, PASSWORD_BCRYPT);
$legacyUserHash = password_hash($legacyUserPassword, PASSWORD_BCRYPT);
if (!is_string($legacyAdminHash) || !is_string($legacyUserHash)) {
    fwrite(STDERR, "Could not create fixture password hashes.\n");
    exit(2);
}

$insertLegacy = $database->prepare(
    'INSERT INTO users '
    . '(id, name, username, photo, email, phone, address, password, role, unique_id, account_status) '
    . 'VALUES (:id, :name, :username, :photo, :email, :phone, :address, :password, :role, :unique_id, :status)'
);
foreach ([
    [1, 'Legacy Admin', 'LegacyAdmin', 'Admin@Example.test', $legacyAdminHash, 'admin', 'NNA000001'],
    [2, 'Legacy User A', 'LegacyName', 'Duplicate@Example.test', $legacyUserHash, 'user', 'NNU000001'],
    [3, 'Legacy User B', ' legacyname ', ' duplicate@example.test ', $legacyUserHash, 'user', 'NNU000002'],
] as [$id, $name, $username, $email, $passwordHash, $role, $uniqueId]) {
    $insertLegacy->execute([
        'id' => $id,
        'name' => $name,
        'username' => $username,
        'photo' => '',
        'email' => $email,
        'phone' => '',
        'address' => '',
        'password' => $passwordHash,
        'role' => $role,
        'unique_id' => $uniqueId,
        'status' => 'active',
    ]);
}

$legacyRowsBefore = $database->query(
    'SELECT id, name, username, photo, email, phone, address, password, role, unique_id, '
    . 'reset_code, reset_expiry, rating, account_status FROM users ORDER BY id'
)->fetchAll(PDO::FETCH_ASSOC);
$database->exec($migration);
$legacyRowsAfter = $database->query(
    'SELECT id, name, username, photo, email, phone, address, password, role, unique_id, '
    . 'reset_code, reset_expiry, rating, account_status FROM users WHERE id <= 3 ORDER BY id'
)->fetchAll(PDO::FETCH_ASSOC);

$check(
    $legacyRowsAfter === $legacyRowsBefore,
    'additive migration preserves every pre-existing user value despite normalized legacy duplicates'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM users WHERE auth_version = 1')->fetchColumn() === 3,
    'auth_version resolves to additive default 1 for every existing account'
);
$check(
    (string) $database->query('SELECT password FROM users WHERE id = 1')->fetchColumn()
        === $legacyAdminHash
        && password_verify(
            $legacyAdminPassword,
            (string) $database->query('SELECT password FROM users WHERE id = 1')->fetchColumn()
        ),
    'existing password hash bytes remain unchanged and usable'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM account_identity_claims')->fetchColumn() === 0,
    'migration does not backfill claims or fail on duplicate-normalization legacy data'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM admin_invitations')->fetchColumn() === 0,
    'migration creates an empty invitation store without provisioning data'
);

$service = new AccountProvisioningService($database);
$publicUserId = $service->registerPublicUser([
    'name' => '  New Reader  ',
    'username' => ' New.Reader ',
    'email' => ' NEW.READER@EXAMPLE.TEST ',
    'phone' => '  +1 555 0100 ',
    'address' => ' Reader address ',
    'password' => 'Public-Reader-Password-123!',
    'confirm' => 'Public-Reader-Password-123!',
    'role' => 'admin',
    'account_status' => 'active',
    'administrator_gate' => 'ignored-client-value',
]);
$publicUser = $database->query(
    'SELECT name, username, email, role, unique_id, account_status, auth_version, password '
    . 'FROM users WHERE id = ' . $publicUserId
)->fetch(PDO::FETCH_ASSOC);
$check(
    is_array($publicUser)
        && $publicUser['name'] === 'New Reader'
        && $publicUser['username'] === 'new.reader'
        && $publicUser['email'] === 'new.reader@example.test'
        && $publicUser['role'] === 'user'
        && $publicUser['unique_id'] === 'NNU000003'
        && $publicUser['account_status'] === 'active'
        && (int) $publicUser['auth_version'] === 1
        && password_verify('Public-Reader-Password-123!', (string) $publicUser['password']),
    'public provisioning normalizes identity and hard-codes the ordinary user role'
);
$claims = $database->query(
    'SELECT identity_type, normalized_value FROM account_identity_claims '
    . 'WHERE user_id = ' . $publicUserId . ' ORDER BY identity_type'
)->fetchAll(PDO::FETCH_KEY_PAIR);
$check(
    $claims === [
        'email' => 'new.reader@example.test',
        'username' => 'new.reader',
    ],
    'new public account atomically reserves both normalized identities'
);

$usersBeforeConflict = (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn();
$claimsBeforeConflict = (int) $database->query(
    'SELECT COUNT(*) FROM account_identity_claims'
)->fetchColumn();
$legacyConflictRejected = $rejected(static function () use ($service): void {
    $service->registerPublicUser([
        'name' => 'Conflicting Reader',
        'username' => 'LEGACYNAME',
        'email' => 'available@example.test',
        'password' => 'Conflicting-Password-123!',
        'confirm' => 'Conflicting-Password-123!',
    ]);
});
$claimedConflictRejected = $rejected(static function () use ($service): void {
    $service->registerPublicUser([
        'name' => 'Claim Conflict',
        'username' => 'another-reader',
        'email' => 'NEW.READER@example.test',
        'password' => 'Conflicting-Password-456!',
        'confirm' => 'Conflicting-Password-456!',
    ]);
});
$check(
    $legacyConflictRejected && $claimedConflictRejected,
    'normalized uniqueness rejects both legacy-table and prospective-claim conflicts'
);
$check(
    (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn() === $usersBeforeConflict
        && (int) $database->query('SELECT COUNT(*) FROM account_identity_claims')->fetchColumn()
            === $claimsBeforeConflict,
    'identity conflict rejection leaves users and claims unchanged'
);

$invitationsBeforeAuthentication = (int) $database->query(
    'SELECT COUNT(*) FROM admin_invitations'
)->fetchColumn();
$auditBeforeAuthentication = (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
$wrongPasswordRejected = $rejected(static function () use ($service): void {
    $service->issueAdministratorInvitation(1, 'wrong-administrator-password', 3600);
});
$check(
    $wrongPasswordRejected
        && (int) $database->query('SELECT COUNT(*) FROM admin_invitations')->fetchColumn()
            === $invitationsBeforeAuthentication
        && (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn()
            === $auditBeforeAuthentication,
    'invitation issuance requires the active administrator password and rolls back on failure'
);

$invitation = $service->issueAdministratorInvitation(1, $legacyAdminPassword, 3600);
$storedInvitation = $database->query(
    'SELECT token_hash_sha256, issued_by_user_id, consumed_at_utc, consumed_by_user_id '
    . 'FROM admin_invitations WHERE id = ' . $invitation['id']
)->fetch(PDO::FETCH_ASSOC);
$issuedAudit = $database->query(
    "SELECT actor_user_id, action, resource_type, resource_id, metadata_json "
    . "FROM audit_events WHERE action = 'admin.invitation.issued' ORDER BY id DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$check(
    preg_match('/^[A-Za-z0-9_-]{43}$/D', $invitation['token']) === 1
        && is_array($storedInvitation)
        && $storedInvitation['token_hash_sha256'] === hash('sha256', $invitation['token'])
        && !hash_equals($storedInvitation['token_hash_sha256'], $invitation['token'])
        && (int) $storedInvitation['issued_by_user_id'] === 1
        && $storedInvitation['consumed_at_utc'] === null
        && $storedInvitation['consumed_by_user_id'] === null,
    'issued invitation stores only a SHA-256 of a 256-bit URL-safe random token'
);
$check(
    is_array($issuedAudit)
        && (int) $issuedAudit['actor_user_id'] === 1
        && $issuedAudit['action'] === 'admin.invitation.issued'
        && $issuedAudit['resource_type'] === 'admin_invitation'
        && (int) $issuedAudit['resource_id'] === $invitation['id']
        && !str_contains((string) $issuedAudit['metadata_json'], $invitation['token']),
    'invitation issuance emits one actor-bound audit event without token material'
);

$invitedAdminId = $service->consumeAdministratorInvitation($invitation['token'], [
    'name' => ' Invited Administrator ',
    'username' => ' Invited.Admin ',
    'email' => ' INVITED.ADMIN@EXAMPLE.TEST ',
    'password' => 'Invited-Administrator-Password-123!',
    'confirm' => 'Invited-Administrator-Password-123!',
    'role' => 'user',
]);
$invitedAdmin = $database->query(
    'SELECT username, email, role, unique_id, account_status, auth_version, password '
    . 'FROM users WHERE id = ' . $invitedAdminId
)->fetch(PDO::FETCH_ASSOC);
$consumedInvitation = $database->query(
    'SELECT consumed_at_utc, consumed_by_user_id FROM admin_invitations '
    . 'WHERE id = ' . $invitation['id']
)->fetch(PDO::FETCH_ASSOC);
$consumedAudit = $database->query(
    "SELECT actor_user_id, action, resource_type, resource_id, metadata_json "
    . "FROM audit_events WHERE action = 'admin.invitation.consumed' ORDER BY id DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$check(
    is_array($invitedAdmin)
        && $invitedAdmin['username'] === 'invited.admin'
        && $invitedAdmin['email'] === 'invited.admin@example.test'
        && $invitedAdmin['role'] === 'admin'
        && $invitedAdmin['unique_id'] === 'NNA000002'
        && $invitedAdmin['account_status'] === 'active'
        && (int) $invitedAdmin['auth_version'] === 1
        && password_verify(
            'Invited-Administrator-Password-123!',
            (string) $invitedAdmin['password']
        ),
    'valid invitation consumption atomically creates one normalized active administrator'
);
$check(
    is_array($consumedInvitation)
        && is_string($consumedInvitation['consumed_at_utc'])
        && (int) $consumedInvitation['consumed_by_user_id'] === $invitedAdminId,
    'invitation records its one-time consumer in the account-creation transaction'
);
$check(
    is_array($consumedAudit)
        && (int) $consumedAudit['actor_user_id'] === 1
        && $consumedAudit['action'] === 'admin.invitation.consumed'
        && $consumedAudit['resource_type'] === 'user'
        && (int) $consumedAudit['resource_id'] === $invitedAdminId
        && !str_contains((string) $consumedAudit['metadata_json'], $invitation['token']),
    'invitation consumption emits one issuer-bound audit event without token material'
);

$usersBeforeReplay = (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn();
$eventsBeforeReplay = (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
$replayRejected = $rejected(static function () use ($service, $invitation): void {
    $service->consumeAdministratorInvitation($invitation['token'], [
        'name' => 'Replay Administrator',
        'username' => 'replay-admin',
        'email' => 'replay-admin@example.test',
        'password' => 'Replay-Administrator-Password-123!',
        'confirm' => 'Replay-Administrator-Password-123!',
    ]);
});
$check(
    $replayRejected
        && (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn() === $usersBeforeReplay
        && (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn()
            === $eventsBeforeReplay,
    'a consumed invitation cannot be replayed and creates no account or audit event'
);

$expiredInvitation = $service->issueAdministratorInvitation(1, $legacyAdminPassword, 3600);
$expire = $database->prepare(
    'UPDATE admin_invitations SET issued_at_utc = :issued, expires_at_utc = :expires WHERE id = :id'
);
$expire->execute([
    'issued' => '1999-01-01T00:00:00Z',
    'expires' => '2000-01-01T00:00:00Z',
    'id' => $expiredInvitation['id'],
]);
$expiredRejected = $rejected(static function () use ($service, $expiredInvitation): void {
    $service->consumeAdministratorInvitation($expiredInvitation['token'], [
        'name' => 'Expired Administrator',
        'username' => 'expired-admin',
        'email' => 'expired-admin@example.test',
        'password' => 'Expired-Administrator-Password-123!',
        'confirm' => 'Expired-Administrator-Password-123!',
    ]);
});
$expiredState = $database->query(
    'SELECT consumed_at_utc, consumed_by_user_id FROM admin_invitations WHERE id = '
    . $expiredInvitation['id']
)->fetch(PDO::FETCH_ASSOC);
$check(
    $expiredRejected
        && is_array($expiredState)
        && $expiredState['consumed_at_utc'] === null
        && $expiredState['consumed_by_user_id'] === null,
    'expired invitation is rejected and remains unconsumed'
);

$conflictInvitation = $service->issueAdministratorInvitation(1, $legacyAdminPassword, 3600);
$eventsBeforeConflictConsume = (int) $database->query(
    'SELECT COUNT(*) FROM audit_events'
)->fetchColumn();
$consumeConflictRejected = $rejected(static function () use ($service, $conflictInvitation): void {
    $service->consumeAdministratorInvitation($conflictInvitation['token'], [
        'name' => 'Duplicate Administrator',
        'username' => 'duplicate-admin',
        'email' => 'NEW.READER@example.test',
        'password' => 'Duplicate-Administrator-Password-123!',
        'confirm' => 'Duplicate-Administrator-Password-123!',
    ]);
});
$conflictInvitationState = $database->query(
    'SELECT consumed_at_utc, consumed_by_user_id FROM admin_invitations WHERE id = '
    . $conflictInvitation['id']
)->fetch(PDO::FETCH_ASSOC);
$check(
    $consumeConflictRejected
        && is_array($conflictInvitationState)
        && $conflictInvitationState['consumed_at_utc'] === null
        && $conflictInvitationState['consumed_by_user_id'] === null
        && (int) $database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn()
            === $eventsBeforeConflictConsume,
    'identity conflict rolls back administrator creation and leaves invitation reusable'
);

$disabledIssuerInvitation = $service->issueAdministratorInvitation(
    1,
    $legacyAdminPassword,
    3600
);
$database->exec("UPDATE users SET account_status = 'disabled' WHERE id = 1");
$disabledIssuerRejected = $rejected(static function () use (
    $service,
    $disabledIssuerInvitation
): void {
    $service->consumeAdministratorInvitation($disabledIssuerInvitation['token'], [
        'name' => 'Disabled Issuer Administrator',
        'username' => 'disabled-issuer-admin',
        'email' => 'disabled-issuer-admin@example.test',
        'password' => 'Disabled-Issuer-Password-123!',
        'confirm' => 'Disabled-Issuer-Password-123!',
    ]);
});
$disabledIssuerState = $database->query(
    'SELECT consumed_at_utc, consumed_by_user_id FROM admin_invitations WHERE id = '
    . $disabledIssuerInvitation['id']
)->fetch(PDO::FETCH_ASSOC);
$check(
    $disabledIssuerRejected
        && is_array($disabledIssuerState)
        && $disabledIssuerState['consumed_at_utc'] === null
        && $disabledIssuerState['consumed_by_user_id'] === null,
    'invitation consumption rechecks that its issuer remains an active administrator'
);
$database->exec("UPDATE users SET account_status = 'active' WHERE id = 1");

$serializedText = implode("\n", array_map(
    static fn (array $row): string => implode('|', array_map(
        static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
        $row
    )),
    $database->query(
        'SELECT token_hash_sha256, issued_at_utc, expires_at_utc, '
        . 'COALESCE(consumed_at_utc, \'\') AS consumed_at_utc FROM admin_invitations'
    )->fetchAll(PDO::FETCH_ASSOC)
));
$check(
    !str_contains($serializedText, $invitation['token'])
        && !str_contains($serializedText, $expiredInvitation['token'])
        && !str_contains($serializedText, $conflictInvitation['token'])
        && !str_contains($serializedText, $disabledIssuerInvitation['token']),
    'database invitation rows contain no raw invitation token'
);

$bootstrapDatabase = $openDatabase();
$ordinaryHash = password_hash('Existing-Ordinary-Password-123!', PASSWORD_BCRYPT);
if (!is_string($ordinaryHash)) {
    fwrite(STDERR, "Could not create bootstrap fixture hash.\n");
    exit(2);
}
$bootstrapInsert = $bootstrapDatabase->prepare(
    'INSERT INTO users '
    . '(name, username, photo, email, phone, address, password, role, unique_id, account_status) '
    . "VALUES ('Existing User', 'existing-user', '', 'existing@example.test', '', '', "
    . ":password, 'user', 'NNU000001', 'active')"
);
$bootstrapInsert->execute(['password' => $ordinaryHash]);
$bootstrapDatabase->exec($migration);
$bootstrapService = new AccountProvisioningService($bootstrapDatabase);
$bootstrapAdminId = $bootstrapService->bootstrapAdministrator([
    'name' => 'Bootstrap Administrator',
    'username' => 'BOOTSTRAP.ADMIN',
    'email' => 'BOOTSTRAP.ADMIN@EXAMPLE.TEST',
    'password' => 'Bootstrap-Administrator-Password-123!',
    'confirm' => 'Bootstrap-Administrator-Password-123!',
]);
$bootstrapAdmin = $bootstrapDatabase->query(
    'SELECT role, username, email, unique_id, auth_version FROM users WHERE id = '
    . $bootstrapAdminId
)->fetch(PDO::FETCH_ASSOC);
$bootstrapAudit = $bootstrapDatabase->query(
    "SELECT actor_user_id, action, resource_id FROM audit_events "
    . "WHERE action = 'admin.bootstrap.created'"
)->fetch(PDO::FETCH_ASSOC);
$check(
    is_array($bootstrapAdmin)
        && $bootstrapAdmin['role'] === 'admin'
        && $bootstrapAdmin['username'] === 'bootstrap.admin'
        && $bootstrapAdmin['email'] === 'bootstrap.admin@example.test'
        && $bootstrapAdmin['unique_id'] === 'NNA000001'
        && (int) $bootstrapAdmin['auth_version'] === 1,
    'local zero-administrator bootstrap creates one normalized administrator'
);
$check(
    is_array($bootstrapAudit)
        && (int) $bootstrapAudit['actor_user_id'] === $bootstrapAdminId
        && (int) $bootstrapAudit['resource_id'] === $bootstrapAdminId,
    'bootstrap is atomically audited against the newly created administrator'
);
$check(
    $bootstrapDatabase->query('SELECT password FROM users WHERE id = 1')->fetchColumn()
        === $ordinaryHash
        && password_verify(
            'Existing-Ordinary-Password-123!',
            (string) $bootstrapDatabase->query(
                'SELECT password FROM users WHERE id = 1'
            )->fetchColumn()
        ),
    'bootstrap leaves an existing ordinary-account hash byte-identical and usable'
);
$secondBootstrapRejected = $rejected(static function () use ($bootstrapService): void {
    $bootstrapService->bootstrapAdministrator([
        'name' => 'Second Bootstrap',
        'username' => 'second-bootstrap',
        'email' => 'second-bootstrap@example.test',
        'password' => 'Second-Bootstrap-Password-123!',
        'confirm' => 'Second-Bootstrap-Password-123!',
    ]);
});
$check(
    $secondBootstrapRejected
        && (int) $bootstrapDatabase->query(
            "SELECT COUNT(*) FROM users WHERE role = 'admin'"
        )->fetchColumn() === 1,
    'bootstrap fails closed after any administrator record exists'
);

$cliDirectory = sys_get_temp_dir() . '/pageflow-phase3a-cli-' . bin2hex(random_bytes(8));
if (!mkdir($cliDirectory, 0700) || !chmod($cliDirectory, 0700)) {
    fwrite(STDERR, "Could not create the private CLI test directory.\n");
    exit(2);
}
$cliDatabasePath = $cliDirectory . '/app.sqlite';
$cliFixture = new PDO('sqlite:' . $cliDatabasePath, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$cliFixture->exec('PRAGMA foreign_keys = ON');
$cliFixture->exec($legacySchema);
$cliAdminPassword = 'CLI-Existing-Administrator-Password-123!';
$cliAdminHash = password_hash($cliAdminPassword, PASSWORD_BCRYPT);
if (!is_string($cliAdminHash)) {
    fwrite(STDERR, "Could not create the CLI fixture hash.\n");
    exit(2);
}
$cliAdminInsert = $cliFixture->prepare(
    'INSERT INTO users '
    . '(name, username, photo, email, phone, address, password, role, unique_id, account_status) '
    . "VALUES ('CLI Administrator', 'cli-admin', '', 'cli-admin@example.test', '', '', "
    . ":password, 'admin', 'NNA000001', 'active')"
);
$cliAdminInsert->execute(['password' => $cliAdminHash]);
$cliFixture->exec($migration);
$cliFixture = null;
chmod($cliDatabasePath, 0600);

/** @return array{exit: int, stdout: string, stderr: string} */
$runCli = static function (array $arguments, string $stdin) use ($root): array {
    $pipes = [];
    $process = proc_open(
        array_merge([PHP_BINARY, $root . '/bin/pageflow-admin.php'], $arguments),
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $root
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the Phase 3A CLI subprocess.');
    }
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'exit' => proc_close($process),
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
};

$cliIssue = $runCli([
    'invite',
    '--database=' . $cliDatabasePath,
    '--actor-id=1',
    '--ttl-seconds=3600',
    '--secrets-stdin=confirmed',
], $cliAdminPassword . "\n");
$cliToken = preg_match(
    '/^Invitation token \(shown once\): ([A-Za-z0-9_-]{43})$/m',
    $cliIssue['stdout'],
    $cliTokenMatch
) === 1 ? $cliTokenMatch[1] : '';
$check(
    $cliIssue['exit'] === 0
        && $cliIssue['stderr'] === ''
        && preg_match('/^Invitation ID: \d+$/m', $cliIssue['stdout']) === 1
        && preg_match('/^Expires at \(UTC\): \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/m', $cliIssue['stdout']) === 1
        && preg_match('/^[A-Za-z0-9_-]{43}$/D', $cliToken) === 1,
    'local CLI authenticates an active administrator and emits one invitation token once'
);

$cliNewPassword = 'CLI-Invited-Administrator-Password-123!';
$cliConsume = $runCli([
    'consume',
    '--database=' . $cliDatabasePath,
    '--name=CLI Invited Administrator',
    '--username=CLI.Invited',
    '--email=CLI.INVITED@EXAMPLE.TEST',
    '--secrets-stdin=confirmed',
], $cliToken . "\n" . $cliNewPassword . "\n" . $cliNewPassword . "\n");
$check(
    $cliConsume['exit'] === 0
        && $cliConsume['stderr'] === ''
        && preg_match('/^Administrator account #\d+ created; invitation consumed\.$/m', $cliConsume['stdout']) === 1
        && !str_contains($cliConsume['stdout'], $cliToken),
    'local CLI consumes stdin-only token/password material without echoing either secret'
);

$cliVerified = new PDO('sqlite:' . $cliDatabasePath, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$cliAccount = $cliVerified->query(
    "SELECT role, username, email, password FROM users WHERE username = 'cli.invited'"
)->fetch(PDO::FETCH_ASSOC);
$cliStoredHash = $cliVerified->query(
    'SELECT token_hash_sha256 FROM admin_invitations ORDER BY id DESC LIMIT 1'
)->fetchColumn();
$cliActions = $cliVerified->query(
    'SELECT action FROM audit_events ORDER BY id'
)->fetchAll(PDO::FETCH_COLUMN);
$check(
    is_array($cliAccount)
        && $cliAccount['role'] === 'admin'
        && $cliAccount['email'] === 'cli.invited@example.test'
        && password_verify($cliNewPassword, (string) $cliAccount['password'])
        && $cliStoredHash === hash('sha256', $cliToken)
        && !hash_equals((string) $cliStoredHash, $cliToken)
        && $cliActions === ['admin.invitation.issued', 'admin.invitation.consumed'],
    'CLI workflow persists normalized administrator, hash-only token and exact audit sequence'
);
$cliVerified = null;

$cliArgumentRejection = $runCli([
    'consume',
    '--database=' . $cliDatabasePath,
    '--name=Argument Probe',
    '--username=argument-probe',
    '--email=argument-probe@example.test',
    '--token=' . str_repeat('x', 43),
    '--secrets-stdin=confirmed',
], '');
$check(
    $cliArgumentRejection['exit'] === 2
        && !str_contains($cliArgumentRejection['stdout'] . $cliArgumentRejection['stderr'], str_repeat('x', 43)),
    'CLI rejects token process arguments without reflecting their value'
);

foreach ([$cliDatabasePath . '-journal', $cliDatabasePath . '-wal', $cliDatabasePath . '-shm'] as $sidecar) {
    if (is_file($sidecar)) {
        unlink($sidecar);
    }
}
unlink($cliDatabasePath);
rmdir($cliDirectory);

foreach ([$database, $bootstrapDatabase] as $fixture) {
    $check(
        $fixture->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'],
        'disposable Phase 3A fixture retains SQLite integrity'
    );
    $check(
        $fixture->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC) === [],
        'disposable Phase 3A fixture introduces no foreign-key violation'
    );
}

foreach ($passes as $description) {
    echo 'PASS: ' . $description . PHP_EOL;
}
if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, 'FAIL: ' . $description . PHP_EOL);
    }
    exit(1);
}

echo 'Phase 3A identity unit checks passed: ' . count($passes) . " assertions.\n";
