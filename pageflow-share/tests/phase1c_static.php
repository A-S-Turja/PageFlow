<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$publicRoot = $root . '/public';
$failures = [];
$passes = [];

$check = static function (bool $condition, string $description) use (&$failures, &$passes): void {
    if ($condition) {
        $passes[] = $description;
        return;
    }

    $failures[] = $description;
};

$mode = static fn(string $path): string => sprintf('%04o', fileperms($path) & 0777);

$runPhp = static function (string $code, array $environment = []) use ($root): array {
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-r', $code],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        array_merge(getenv(), $environment)
    );
    if (!is_resource($process)) {
        return [255, '', 'Could not start PHP child process.'];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
};

$manifest = static function (string $databasePath) use ($root): array {
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, $root . '/tests/db_logical_manifest.php', $databasePath],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start database manifest process.');
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        throw new RuntimeException('Database manifest failed: ' . trim($stderr));
    }

    return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
};

$expectedRoutes = [
    'about.php',
    'admin.php',
    'admin_attendence.php',
    'admin_authors.php',
    'admin_books.php',
    'admin_branches.php',
    'admin_list.php',
    'admin_messages.php',
    'admin_news.php',
    'admin_news_edit.php',
    'admin_password.php',
    'authors.php',
    'book.php',
    'books.php',
    'contact.php',
    'delete_news.php',
    'delete_user.php',
    'edit_author.php',
    'forgot_password.php',
    'index.php',
    'languages.php',
    'lend.php',
    'login.php',
    'logout.php',
    'news.php',
    'profile.php',
    'profile_update.php',
    'receipt.php',
    'register.php',
    'sales.php',
    'statement.php',
    'update_profile.php',
    'update_user.php',
    'users.php',
];
sort($expectedRoutes);

$rootRoutes = array_map('basename', glob($root . '/*.php') ?: []);
$publicRoutes = array_map('basename', glob($publicRoot . '/*.php') ?: []);
sort($rootRoutes);
sort($publicRoutes);
$check($rootRoutes === $expectedRoutes, 'legacy route implementations remain private and complete');
$check($publicRoutes === $expectedRoutes, 'public document root has one compatibility entry per legacy route');

foreach ($expectedRoutes as $route) {
    $wrapper = file_get_contents($publicRoot . '/' . $route) ?: '';
    $check(
        str_contains($wrapper, "pageflow_run_legacy_route('{$route}')")
            && str_contains($wrapper, "'/app/public_entry.php'"),
        "public wrapper delegates {$route} through the private entry helper"
    );
}

$entrySource = file_get_contents($root . '/app/public_entry.php') ?: '';
$check(
    str_contains($entrySource, '$allowedRoutes') || str_contains($entrySource, '$routePolicies'),
    'private route entry helper uses an explicit route allow-list or policy map'
);
$check(str_contains($entrySource, "chdir(\$publicRoot)"), 'legacy routes execute with public as their filesystem base');
$check(str_contains($entrySource, "require \$implementation"), 'route implementations are required from outside public');

$forbiddenExtensions = ['bak', 'backup', 'db', 'dump', 'env', 'log', 'sql', 'sqlite', 'sqlite3'];
$forbiddenDirectories = ['app', 'backups', 'config', 'db', 'docs', 'includes', 'logs', 'private', 'storage', 'tests', 'uploads'];
$publicViolations = [];
$publicPhpBelowRoot = [];
$publicSymlinks = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($publicRoot, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($iterator as $item) {
    $path = $item->getPathname();
    $relative = substr($path, strlen($publicRoot) + 1);
    $segments = array_map('strtolower', explode(DIRECTORY_SEPARATOR, $relative));
    $basename = basename($relative);
    $extension = strtolower(pathinfo($basename, PATHINFO_EXTENSION));

    if ($item->isLink()) {
        $publicSymlinks[] = $relative;
    }
    if (str_starts_with($basename, '.')
        || array_intersect($segments, $forbiddenDirectories) !== []
        || ($item->isFile() && in_array($extension, $forbiddenExtensions, true))
    ) {
        $publicViolations[] = $relative;
    }
    if ($item->isFile() && $extension === 'php' && dirname($relative) !== '.') {
        $publicPhpBelowRoot[] = $relative;
    }
}
$check($publicViolations === [], 'public tree contains no private extension, dotfile, or private directory');
$check($publicPhpBelowRoot === [], 'public assets contain no executable PHP file');
$check($publicSymlinks === [], 'public tree contains no symbolic links to private data');
$check(!is_dir($publicRoot . '/assets/uploads'), 'public tree has no upload destination');

$gitignore = file_get_contents($root . '/.gitignore') ?: '';
$check(str_contains($gitignore, '/config/pageflow.local.php'), 'machine-local configuration is ignored by Git');
$localConfigPath = $root . '/config/pageflow.local.php';
$check(is_file($localConfigPath) && !is_link($localConfigPath), 'machine-local configuration is a regular file');
$check($mode($localConfigPath) === '0600', 'machine-local configuration has mode 0600');

$exampleConfig = file_get_contents($root . '/config/pageflow.example.php') ?: '';
$check(!str_contains($exampleConfig, '/home/'), 'committed example configuration contains no machine home path');
$check(str_contains($exampleConfig, '/absolute/private/path/'), 'example configuration uses non-secret placeholders');

$configuration = require $localConfigPath;
$privateDatabase = (string) ($configuration['database_path'] ?? '');
$privateLog = (string) ($configuration['error_log_path'] ?? '');
$privateMedia = (string) ($configuration['media_root'] ?? '');
$privateDataRoot = dirname($privateDatabase);
$check(realpath($privateDataRoot) === $privateDataRoot, 'private data directory path is canonical');
$check(is_dir($privateDataRoot) && !is_link($privateDataRoot), 'private data directory is a regular directory');
$check($mode($privateDataRoot) === '0700', 'private data directory has mode 0700');
$check(is_dir(dirname($privateLog)) && $mode(dirname($privateLog)) === '0700', 'private log directory has mode 0700');
$check(is_dir($privateMedia) && $mode($privateMedia) === '0700', 'future private media directory has mode 0700');
$check(is_file($privateDatabase) && !is_link($privateDatabase), 'private database is a regular non-link file');
$check($mode($privateDatabase) === '0600', 'private database has mode 0600');
$check(!str_starts_with($privateDatabase, $root . '/'), 'private database is outside the repository');
$check(!str_starts_with($privateLog, $root . '/'), 'private log is outside the repository');
$check(!str_starts_with($privateMedia, $root . '/'), 'private media root is outside the repository');

$sourceDatabase = $root . '/db/nn_library.sqlite';
$recoveryDatabase = '/home/shezad/PageFlow-backups/nn_library-20260717T061303Z.sqlite';
$expectedSourceHash = '21c9752de031f2e1a581bd08e16e6bf8ed7a6c5b9339933eba825fb23a629a3d';
$check(hash_file('sha256', $sourceDatabase) === $expectedSourceHash, 'observation database retains its approved SHA-256');
$check($mode($sourceDatabase) === '0444', 'observation database is read-only');

try {
    $sourceManifest = $manifest($sourceDatabase);
    $recoveryManifest = $manifest($recoveryDatabase);
    $privateManifest = $manifest($privateDatabase);
    $logicalKeys = [
        'user_version',
        'integrity_check',
        'foreign_key_check',
        'schema',
        'tables',
        'aggregate_logical_manifest_sha256',
    ];
    foreach ($logicalKeys as $key) {
        $check(
            $sourceManifest[$key] === $recoveryManifest[$key],
            "observation and recovery database manifests match for {$key}"
        );
    }

    $privateUserColumns = $privateManifest['tables']['users']['columns'] ?? [];
    $phase2aMigrated = in_array('account_status', $privateUserColumns, true);
    $phase2cMigrated = isset($privateManifest['tables']['audit_events']);
    if (!$phase2aMigrated) {
        foreach ($logicalKeys as $key) {
            $check(
                $sourceManifest[$key] === $privateManifest[$key],
                "pre-migration private database manifest matches for {$key}"
            );
        }
    } else {
        $check(
            $privateManifest['user_version'] === $sourceManifest['user_version'],
            'additive Phase 2A migration preserves PRAGMA user_version'
        );
        $check(
            $privateManifest['foreign_key_check'] === $sourceManifest['foreign_key_check'],
            'additive Phase 2A migration preserves the foreign-key violation manifest'
        );
        foreach ($sourceManifest['tables'] as $table => $tableManifest) {
            if ($table === 'users') {
                continue;
            }
            $check(
                ($privateManifest['tables'][$table] ?? null) === $tableManifest,
                "additive Phase 2A migration preserves legacy table {$table}"
            );
        }

        $legacyUserColumns = $sourceManifest['tables']['users']['columns'];
        $check(
            $privateUserColumns === array_merge($legacyUserColumns, ['account_status']),
            'Phase 2A adds only account_status to the legacy users columns'
        );
        $check(
            ($privateManifest['tables']['users']['row_count'] ?? null)
                === ($sourceManifest['tables']['users']['row_count'] ?? null),
            'Phase 2A migration preserves the users row count'
        );
        $check(
            isset($privateManifest['tables']['schema_migrations'])
                && ($privateManifest['tables']['schema_migrations']['row_count'] ?? null)
                    === ($phase2cMigrated ? 2 : 1),
            'private database contains only the authorized migration ledger rows'
        );
        if ($phase2cMigrated) {
            $check(
                ($privateManifest['tables']['audit_events']['columns'] ?? null) === [
                    'id', 'occurred_at_utc', 'actor_user_id', 'action',
                    'resource_type', 'resource_id', 'metadata_json',
                ],
                'Phase 2C adds only the authorized audit-event layout'
            );
        }

        $quoteIdentifiers = static function (array $columns): string {
            foreach ($columns as $column) {
                if (!is_string($column)
                    || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) !== 1
                ) {
                    throw new RuntimeException('Unsafe legacy column identifier in manifest.');
                }
            }

            return implode(', ', array_map(
                static fn (string $column): string => '"' . $column . '"',
                $columns
            ));
        };
        $projection = $quoteIdentifiers($legacyUserColumns);
        $sourceConnection = new PDO('sqlite:' . $sourceDatabase);
        $privateConnection = new PDO('sqlite:' . $privateDatabase);
        $sourceConnection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $privateConnection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sourceConnection->exec('PRAGMA query_only = ON');
        $privateConnection->exec('PRAGMA query_only = ON');
        $sourceUsers = $sourceConnection->query(
            'SELECT ' . $projection . ' FROM users ORDER BY id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $privateUsers = $privateConnection->query(
            'SELECT ' . $projection . ' FROM users ORDER BY id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $check($privateUsers === $sourceUsers, 'Phase 2A preserves every legacy account value');
        $check(
            (int) $privateConnection->query(
                "SELECT COUNT(*) FROM users WHERE account_status <> 'active'"
            )->fetchColumn() === 0,
            'all pre-existing accounts initially remain active'
        );
    }
    $check($privateManifest['integrity_check'] === ['ok'], 'private database integrity_check is ok');
    $check(
        count($privateManifest['tables']) === ($phase2cMigrated ? 18 : ($phase2aMigrated ? 17 : 16)),
        'private database manifest covers every legacy and authorized additive table'
    );
} catch (Throwable $exception) {
    $failures[] = 'database manifest comparison: ' . $exception->getMessage();
}

foreach ([$sourceDatabase, $recoveryDatabase, $privateDatabase] as $databasePath) {
    foreach (['-wal', '-shm', '-journal'] as $suffix) {
        $check(!file_exists($databasePath . $suffix), basename($databasePath) . " has no {$suffix} sidecar");
    }
}

$connectionSource = file_get_contents($root . '/includes/db_connect.php') ?: '';
$check(!str_contains($connectionSource, '/db/nn_library.sqlite'), 'database connection has no repository fallback');
$check(str_contains($connectionSource, 'pageflow_path_is_in_repository'), 'database connection rejects repository paths');
$check(str_contains($connectionSource, 'pageflow_config_string'), 'database connection uses private runtime configuration');

$readme = file_get_contents($root . '/README.md') ?: '';
$check(
    str_contains($readme, 'php -S 127.0.0.1:8000 -t public'),
    'README defines the required local public-root command'
);
$check(!str_contains($readme, 'SQLite DB auto-generates'), 'README does not promise silent database creation');

$probe = <<<'PHP'
require getcwd() . '/includes/db_connect.php';
echo "CONNECTED\n";
PHP;

[$privateExit, $privateOutput, $privateError] = $runPhp($probe, [
    'PAGEFLOW_DB_PATH' => $privateDatabase,
    'PAGEFLOW_ENV' => 'production',
    'PAGEFLOW_DEBUG' => '0',
]);
$check($privateExit === 0 && trim($privateOutput) === 'CONNECTED', 'configured private database opens successfully');
$check($privateError === '', 'private database connection emits no diagnostic output');

[$repoExit, $repoOutput, $repoError] = $runPhp($probe, [
    'PAGEFLOW_DB_PATH' => $sourceDatabase,
    'PAGEFLOW_ENV' => 'production',
    'PAGEFLOW_DEBUG' => '0',
]);
$repoCombined = $repoOutput . $repoError;
$check($repoExit !== 0, 'repository database override fails closed');
$check(str_contains($repoCombined, 'Request ID:'), 'repository database rejection has a generic request ID');
$check(!str_contains($repoCombined, $root), 'repository database rejection exposes no repository path');

$missingConfig = '/tmp/pageflow-phase1c-missing-' . bin2hex(random_bytes(8)) . '.php';
$check(!file_exists($missingConfig), 'missing-configuration probe starts absent');
[$missingExit, $missingOutput, $missingError] = $runPhp($probe, [
    'PAGEFLOW_CONFIG_PATH' => $missingConfig,
    'PAGEFLOW_DB_PATH' => '',
    'PAGEFLOW_ENV' => 'production',
    'PAGEFLOW_DEBUG' => '0',
]);
$missingCombined = $missingOutput . $missingError;
$check($missingExit !== 0, 'missing required configuration fails closed');
$check(str_contains($missingCombined, 'Request ID:'), 'missing configuration response has a generic request ID');
$check(!str_contains($missingCombined, $missingConfig), 'missing configuration response hides its path');
$check(!file_exists($missingConfig), 'missing configuration probe creates no file or database');

if (is_file($privateLog)) {
    $check(!is_link($privateLog), 'private error log is not a symbolic link');
    $check($mode($privateLog) === '0600', 'private error log has mode 0600');
}

foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}

if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}

echo 'Phase 1C static checks passed: ' . count($passes) . " assertions.\n";
