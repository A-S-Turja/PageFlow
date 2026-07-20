<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$root = dirname(__DIR__);
$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (!str_starts_with($argument, '--') || !str_contains($argument, '=')) {
        fwrite(STDERR, "Use --source=/absolute/migrated.sqlite --directory=/absolute/private/test-directory.\n");
        exit(2);
    }
    [$name, $value] = explode('=', substr($argument, 2), 2);
    if (!in_array($name, ['source', 'directory'], true)
        || $value === ''
        || array_key_exists($name, $options)
    ) {
        fwrite(STDERR, "Unknown, empty, or duplicate fixture option.\n");
        exit(2);
    }
    $options[$name] = $value;
}

$sourceOption = $options['source'] ?? '';
$directoryOption = $options['directory'] ?? '';
if (!is_string($sourceOption)
    || !is_string($directoryOption)
    || preg_match('/^\/[A-Za-z0-9._\/-]+$/D', $sourceOption) !== 1
    || preg_match('/^\/[A-Za-z0-9._\/-]+$/D', $directoryOption) !== 1
) {
    fwrite(STDERR, "Source and destination must be simple absolute paths without shell metacharacters.\n");
    exit(2);
}

$source = realpath($sourceOption);
$directoryParent = realpath(dirname($directoryOption));
$repository = realpath($root);
if ($source === false
    || !is_file($source)
    || is_link($sourceOption)
    || $source !== $sourceOption
    || $directoryParent === false
    || !is_dir($directoryParent)
    || is_link(dirname($directoryOption))
    || file_exists($directoryOption)
    || $repository === false
    || str_starts_with($source, $repository . '/')
    || str_starts_with($directoryOption, $repository . '/')
    || $source === '/home/shezad/PageFlow-backups/nn_library-20260717T061303Z.sqlite'
) {
    fwrite(STDERR, "Refusing a linked, repository, recovery, missing, non-canonical, or existing fixture path.\n");
    exit(2);
}
foreach (['-wal', '-shm', '-journal'] as $suffix) {
    if (file_exists($source . $suffix)) {
        fwrite(STDERR, "Refusing a source database with a SQLite sidecar.\n");
        exit(2);
    }
}

$findExecutable = static function (string $name): ?string {
    $path = getenv('PATH');
    if (!is_string($path)) {
        return null;
    }
    foreach (explode(PATH_SEPARATOR, $path) as $directory) {
        $candidate = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }

    return null;
};

$sqlite = $findExecutable('sqlite3');
$lsof = $findExecutable('lsof');
if ($sqlite === null || $lsof === null) {
    fwrite(STDERR, "sqlite3 and lsof are required; no package installation is attempted.\n");
    exit(2);
}

$run = static function (array $command, string $workingDirectory) use ($root): array {
    $pipes = [];
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $workingDirectory
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start fixture subprocess.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
};

[$lsofExit, $lsofOutput, $lsofError] = $run([$lsof, '-t', '--', $source], $root);
if ($lsofExit === 0 && trim($lsofOutput) !== '') {
    fwrite(STDERR, "ABORT: the fixture source database is open by another process.\n");
    exit(1);
}
if (!in_array($lsofExit, [0, 1], true) || trim($lsofError) !== '') {
    fwrite(STDERR, "Could not prove that application writers are stopped.\n");
    exit(1);
}

$sourceHashBefore = hash_file('sha256', $source);
if (!is_string($sourceHashBefore)) {
    fwrite(STDERR, "Could not fingerprint the fixture source.\n");
    exit(1);
}

$databasePath = $directoryOption . '/app.sqlite';
$sessionPath = $directoryOption . '/sessions';
$mediaPath = $directoryOption . '/media';
$logPath = $directoryOption . '/pageflow-error.log';

try {
    umask(0077);
    if (!mkdir($directoryOption, 0700)
        || !mkdir($sessionPath, 0700)
        || !mkdir($mediaPath, 0700)
    ) {
        throw new RuntimeException('Could not create the private fixture directories.');
    }
    chmod($directoryOption, 0700);
    chmod($sessionPath, 0700);
    chmod($mediaPath, 0700);

    $logHandle = fopen($logPath, 'x');
    if (!is_resource($logHandle)) {
        throw new RuntimeException('Could not create the private fixture log.');
    }
    fclose($logHandle);
    chmod($logPath, 0600);

    [$backupExit, $backupOutput, $backupError] = $run(
        [$sqlite, '-readonly', $source, ".backup '{$databasePath}'"],
        $root
    );
    if ($backupExit !== 0 || trim($backupOutput . $backupError) !== '') {
        throw new RuntimeException('SQLite backup failed: ' . trim($backupOutput . $backupError));
    }
    if (!is_file($databasePath) || is_link($databasePath)) {
        throw new RuntimeException('SQLite backup did not create a regular fixture database.');
    }
    chmod($databasePath, 0600);

    $sourceHashAfter = hash_file('sha256', $source);
    if (!is_string($sourceHashAfter) || !hash_equals($sourceHashBefore, $sourceHashAfter)) {
        throw new RuntimeException('The fixture source fingerprint changed during backup.');
    }

    $manifest = static function (string $path) use ($run, $root): array {
        [$exit, $stdout, $stderr] = $run(
            [PHP_BINARY, $root . '/tests/db_logical_manifest.php', $path],
            $root
        );
        if ($exit !== 0) {
            throw new RuntimeException('Fixture manifest failed: ' . trim($stderr));
        }

        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    };
    $sourceManifest = $manifest($source);
    $fixtureManifest = $manifest($databasePath);
    foreach ([
        'user_version',
        'integrity_check',
        'foreign_key_check',
        'schema',
        'tables',
        'aggregate_logical_manifest_sha256',
    ] as $key) {
        if (($sourceManifest[$key] ?? null) !== ($fixtureManifest[$key] ?? null)) {
            throw new RuntimeException("Fixture logical verification failed for {$key}.");
        }
    }

    $connection = new PDO('sqlite:' . $databasePath);
    $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $connection->exec('PRAGMA query_only = ON');
    $hasStatus = (int) $connection->query(
        "SELECT COUNT(*) FROM pragma_table_info('users') WHERE name = 'account_status'"
    )->fetchColumn() === 1;
    $ledgerRows = (int) $connection->query(
        "SELECT COUNT(*) FROM schema_migrations"
    )->fetchColumn();
    if (!$hasStatus || $ledgerRows < 1 || $fixtureManifest['integrity_check'] !== ['ok']) {
        throw new RuntimeException('The source is not a verified migrated Phase 2A database.');
    }

    $quote = static fn (string $value): string => escapeshellarg($value);
    $serverCommand = 'PAGEFLOW_DB_PATH=' . $quote($databasePath)
        . ' PAGEFLOW_LOG_PATH=' . $quote($logPath)
        . ' PAGEFLOW_MEDIA_ROOT=' . $quote($mediaPath)
        . ' PAGEFLOW_SESSION_PATH=' . $quote($sessionPath)
        . ' PAGEFLOW_ENV=production PAGEFLOW_DEBUG=0 '
        . $quote(PHP_BINARY) . ' -S 127.0.0.1:8000 -t public';
    $httpCommand = 'PAGEFLOW_BASE_URL=http://127.0.0.1:8000'
        . ' PAGEFLOW_TEST_DB=' . $quote($databasePath)
        . ' PAGEFLOW_TEST_LOG=' . $quote($logPath)
        . ' PAGEFLOW_TEST_SESSION_PATH=' . $quote($sessionPath)
        . ' PAGEFLOW_TEST_DB_MUTABLE=phase2a-fixture '
        . $quote(PHP_BINARY) . ' tests/phase2a_http.php';
    $phase1cCommand = 'PAGEFLOW_BASE_URL=http://127.0.0.1:8000'
        . ' PAGEFLOW_TEST_DB=' . $quote($databasePath)
        . ' PAGEFLOW_TEST_LOG=' . $quote($logPath)
        . ' PAGEFLOW_TEST_SESSION_PATH=' . $quote($sessionPath)
        . ' PAGEFLOW_USER_SESSION_ID=pfcuser' . substr(hash('sha256', $directoryOption . 'user'), 0, 24)
        . ' PAGEFLOW_ADMIN_SESSION_ID=pfcadmin' . substr(hash('sha256', $directoryOption . 'admin'), 0, 23)
        . ' ' . $quote(PHP_BINARY) . ' tests/phase1c_http.php';

    echo "FIXTURE_DATABASE={$databasePath}\n";
    echo 'FIXTURE_FILE_SHA256=' . hash_file('sha256', $databasePath) . "\n";
    echo 'FIXTURE_LOGICAL_SHA256=' . $fixtureManifest['aggregate_logical_manifest_sha256'] . "\n";
    echo "SOURCE_SHA256_UNCHANGED={$sourceHashAfter}\n";
    echo "SERVER_COMMAND={$serverCommand}\n";
    echo "PHASE2A_HTTP_COMMAND={$httpCommand}\n";
    echo "PHASE1C_HTTP_COMMAND={$phase1cCommand}\n";
    echo "Fixture created and verified; no generated file was deleted.\n";
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        'Fixture creation stopped: ' . $exception->getMessage()
        . " Generated paths, if any, were retained under {$directoryOption}.\n"
    );
    exit(1);
}
