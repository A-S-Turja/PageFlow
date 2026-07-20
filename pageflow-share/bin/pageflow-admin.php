<?php

declare(strict_types=1);

use PageFlow\Account\AccountProvisioningRejected;
use PageFlow\Account\AccountProvisioningService;
use PageFlow\Support\Autoloader;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

umask(0077);
$root = dirname(__DIR__);
require_once $root . '/app/Support/Autoloader.php';
Autoloader::register();

/** @param resource $stream */
function pageflow_admin_cli_usage($stream): void
{
    $usage = <<<'TEXT'
PageFlow local administrator provisioning

Secrets are accepted only as newline-delimited standard input; passwords and
invitation tokens are never accepted in process arguments.

Bootstrap (only when no administrator row exists):
  php bin/pageflow-admin.php bootstrap \
    --database=/absolute/private/app.sqlite \
    --name='Local Administrator' --username=local-admin \
    --email=admin@example.test --secrets-stdin=confirmed \
    < /absolute/private/bootstrap-secrets.txt

Issue an invitation (stdin line 1 is the current administrator password):
  php bin/pageflow-admin.php invite \
    --database=/absolute/private/app.sqlite --actor-id=1 \
    --ttl-seconds=3600 --secrets-stdin=confirmed \
    < /absolute/private/current-admin-password.txt

Consume an invitation (stdin lines: token, new password, confirmation):
  php bin/pageflow-admin.php consume \
    --database=/absolute/private/app.sqlite \
    --name='Invited Administrator' --username=invited-admin \
    --email=invited@example.test --secrets-stdin=confirmed \
    < /absolute/private/invitation-consume-secrets.txt

Each input file above must be outside the repository, mode 0600, and contain
only the documented newline-delimited values. Use a no-echo local prompt to
create it; never type a password or token into a command argument or shell
history.

Optional non-secret account fields for bootstrap/consume:
  --phone=<value> --address=<value>
TEXT;

    fwrite($stream, $usage . PHP_EOL);
}

/**
 * @param list<string> $arguments
 * @return array<string, string>
 */
function pageflow_admin_cli_options(array $arguments): array
{
    $options = [];
    foreach ($arguments as $argument) {
        if (!str_starts_with($argument, '--') || !str_contains($argument, '=')) {
            throw new InvalidArgumentException('Options must use --name=value syntax.');
        }
        [$name, $value] = explode('=', substr($argument, 2), 2);
        if ($name === '' || $value === '' || array_key_exists($name, $options)) {
            throw new InvalidArgumentException('Options must be non-empty and may appear once.');
        }
        $options[$name] = $value;
    }

    return $options;
}

/** @param array<string, string> $options @param list<string> $allowed */
function pageflow_admin_cli_require_options(array $options, array $allowed, array $required): void
{
    foreach (array_keys($options) as $name) {
        if (!in_array($name, $allowed, true)) {
            throw new InvalidArgumentException('Unknown option --' . $name . '.');
        }
    }
    foreach ($required as $name) {
        if (!array_key_exists($name, $options)) {
            throw new InvalidArgumentException('--' . $name . ' is required.');
        }
    }
    if (($options['secrets-stdin'] ?? null) !== 'confirmed') {
        throw new InvalidArgumentException('--secrets-stdin=confirmed is required.');
    }
}

/** @return list<string> */
function pageflow_admin_cli_read_secrets(int $count): array
{
    if ($count < 1 || $count > 3) {
        throw new RuntimeException('The secret-input contract is invalid.');
    }
    if (function_exists('stream_isatty') && stream_isatty(STDIN)) {
        throw new InvalidArgumentException(
            'Refusing echoed terminal secret input; pipe newline-delimited secrets over stdin.'
        );
    }

    $values = [];
    for ($index = 0; $index < $count; ++$index) {
        $line = fgets(STDIN, 4098);
        if (!is_string($line) || !str_ends_with($line, "\n")) {
            throw new InvalidArgumentException('The required newline-delimited secret input is incomplete.');
        }
        $values[] = rtrim($line, "\r\n");
    }

    return $values;
}

function pageflow_admin_cli_database(string $path, string $root): PDO
{
    if (!str_starts_with($path, '/') || is_link($path)) {
        throw new InvalidArgumentException('The database must be an absolute non-symbolic-link path.');
    }
    $canonical = realpath($path);
    $repository = realpath($root);
    if ($canonical === false
        || $canonical !== $path
        || !is_file($canonical)
        || $repository === false
        || $canonical === $repository
        || str_starts_with($canonical, $repository . DIRECTORY_SEPARATOR)
    ) {
        throw new InvalidArgumentException(
            'The database must be an existing canonical private file outside the repository.'
        );
    }

    $filePermissions = fileperms($canonical);
    $directoryPermissions = fileperms(dirname($canonical));
    if ($filePermissions === false
        || $directoryPermissions === false
        || ($filePermissions & 0600) !== 0600
        || ($filePermissions & 0077) !== 0
        || ($directoryPermissions & 0700) !== 0700
        || ($directoryPermissions & 0077) !== 0
    ) {
        throw new InvalidArgumentException('The database and its directory must have private permissions.');
    }

    $handle = fopen($canonical, 'rb');
    if (!is_resource($handle)) {
        throw new InvalidArgumentException('The database cannot be inspected.');
    }
    $header = fread($handle, 16);
    fclose($handle);
    if ($header !== "SQLite format 3\0") {
        throw new InvalidArgumentException('The target is not a SQLite 3 database.');
    }

    $database = new PDO('sqlite:' . $canonical, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE,
    ]);
    $database->exec('PRAGMA busy_timeout = 5000');
    $database->exec('PRAGMA foreign_keys = ON');
    if ($database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']) {
        throw new RuntimeException('SQLite integrity_check did not return ok.');
    }

    $requiredTables = ['account_identity_claims', 'admin_invitations', 'audit_events', 'users'];
    $tables = $database->query(
        "SELECT name FROM sqlite_schema WHERE type = 'table' ORDER BY name"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($requiredTables as $requiredTable) {
        if (!in_array($requiredTable, $tables, true)) {
            throw new RuntimeException('The Phase 3A identity migration is not fully applied.');
        }
    }
    $authVersion = $database->query(
        "SELECT COUNT(*) FROM pragma_table_info('users') WHERE name = 'auth_version'"
    )->fetchColumn();
    if ((int) $authVersion !== 1) {
        throw new RuntimeException('The Phase 3A auth_version migration is not applied.');
    }

    return $database;
}

try {
    $command = $argv[1] ?? 'help';
    if (in_array($command, ['help', '--help', '-h'], true)) {
        pageflow_admin_cli_usage(STDOUT);
        exit(0);
    }
    if (!in_array($command, ['bootstrap', 'invite', 'consume'], true)) {
        pageflow_admin_cli_usage(STDERR);
        throw new InvalidArgumentException('Unknown provisioning command.');
    }

    $options = pageflow_admin_cli_options(array_slice($argv, 2));
    $baseAccountOptions = [
        'database', 'name', 'username', 'email', 'phone', 'address', 'secrets-stdin',
    ];
    if ($command === 'bootstrap' || $command === 'consume') {
        pageflow_admin_cli_require_options(
            $options,
            $baseAccountOptions,
            ['database', 'name', 'username', 'email', 'secrets-stdin']
        );
    } else {
        pageflow_admin_cli_require_options(
            $options,
            ['database', 'actor-id', 'ttl-seconds', 'secrets-stdin'],
            ['database', 'actor-id', 'secrets-stdin']
        );
    }

    $database = pageflow_admin_cli_database($options['database'], $root);
    $service = new AccountProvisioningService($database);

    if ($command === 'bootstrap') {
        [$password, $confirmation] = pageflow_admin_cli_read_secrets(2);
        $userId = $service->bootstrapAdministrator([
            'name' => $options['name'],
            'username' => $options['username'],
            'email' => $options['email'],
            'phone' => $options['phone'] ?? '',
            'address' => $options['address'] ?? '',
            'password' => $password,
            'confirm' => $confirmation,
        ]);
        fwrite(STDOUT, 'Administrator account #' . $userId . ' created by local bootstrap.' . PHP_EOL);
        exit(0);
    }

    if ($command === 'invite') {
        [$currentPassword] = pageflow_admin_cli_read_secrets(1);
        $actorId = filter_var($options['actor-id'], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 2147483647],
        ]);
        $ttl = isset($options['ttl-seconds'])
            ? filter_var($options['ttl-seconds'], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 300, 'max_range' => 86400],
            ])
            : 3600;
        if (!is_int($actorId) || !is_int($ttl)) {
            throw new InvalidArgumentException('The actor ID or invitation lifetime is invalid.');
        }
        $invitation = $service->issueAdministratorInvitation(
            $actorId,
            $currentPassword,
            $ttl
        );
        fwrite(STDOUT, 'Invitation ID: ' . $invitation['id'] . PHP_EOL);
        fwrite(STDOUT, 'Expires at (UTC): ' . $invitation['expires_at_utc'] . PHP_EOL);
        fwrite(STDOUT, 'Invitation token (shown once): ' . $invitation['token'] . PHP_EOL);
        exit(0);
    }

    [$token, $password, $confirmation] = pageflow_admin_cli_read_secrets(3);
    $userId = $service->consumeAdministratorInvitation($token, [
        'name' => $options['name'],
        'username' => $options['username'],
        'email' => $options['email'],
        'phone' => $options['phone'] ?? '',
        'address' => $options['address'] ?? '',
        'password' => $password,
        'confirm' => $confirmation,
    ]);
    fwrite(STDOUT, 'Administrator account #' . $userId . ' created; invitation consumed.' . PHP_EOL);
    exit(0);
} catch (AccountProvisioningRejected | InvalidArgumentException $exception) {
    fwrite(STDERR, 'Provisioning command rejected: ' . $exception->getMessage() . PHP_EOL);
    exit(2);
} catch (Throwable) {
    fwrite(STDERR, 'Provisioning command failed safely; no partial change was committed.' . PHP_EOL);
    exit(1);
}
