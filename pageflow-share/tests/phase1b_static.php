<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$failures = [];
$passes = [];

$check = static function (bool $condition, string $description) use (&$failures, &$passes): void {
    if ($condition) {
        $passes[] = $description;
        return;
    }

    $failures[] = $description;
};

$read = static function (string $relativePath) use ($root): string {
    $contents = file_get_contents($root . '/' . $relativePath);
    if ($contents === false) {
        throw new RuntimeException('Unable to read test target: ' . $relativePath);
    }
    return $contents;
};

$applicationFiles = array_merge(
    glob($root . '/*.php') ?: [],
    glob($root . '/includes/*.php') ?: []
);
sort($applicationFiles);

$applicationSource = '';
foreach ($applicationFiles as $file) {
    $contents = file_get_contents($file);
    if ($contents === false) {
        $failures[] = 'read application source: ' . basename($file);
        continue;
    }
    $applicationSource .= "\n" . $contents;
}

$check(
    !str_contains($applicationSource, 'move_uploaded_file'),
    'application contains no file-moving upload call'
);
$check(
    preg_match('/enctype\s*=\s*["\']multipart\/form-data["\']/i', $applicationSource) !== 1,
    'application renders no multipart form'
);
$check(
    preg_match('/type\s*=\s*["\']file["\']/i', $applicationSource) !== 1,
    'application renders no file input'
);

$register = $read('register.php');
$provisioning = $read('app/Account/AccountProvisioningService.php');
$registerMethod = preg_match(
    '/public function registerPublicUser\b.*?(?=\n    public function )/s',
    $provisioning,
    $registerMethodMatch
) === 1 ? $registerMethodMatch[0] : '';
$check(
    $registerMethod !== ''
        && str_contains($registerMethod, "insertAccount('user', 'NNU'")
        && !str_contains($registerMethod, "insertAccount('admin'"),
    'public registration fixes the role to user'
);
$check(!str_contains($register, 'is_admin'), 'public registration has no administrator selector');
$check(!str_contains($register, 'admin_pass'), 'public registration has no administrator gate field');
$check(
    !str_contains($register, ", 'admin',") && !str_contains($register, ', "admin",'),
    'public registration contains no administrator insert'
);

$adminCompatibility = $read('admin_password.php');
$check(str_contains($adminCompatibility, 'http_response_code(410)'), 'legacy administrator route returns 410');
$check(!str_contains($adminCompatibility, 'db_connect'), 'legacy administrator route has no database access');
$check(preg_match('/INSERT\s+INTO/i', $adminCompatibility) !== 1, 'legacy administrator route cannot insert');
$check(!str_contains($adminCompatibility, 'session_start'), 'legacy administrator route has no pending session flow');

$recovery = $read('forgot_password.php');
$check(str_contains($recovery, 'http_response_code(503)'), 'password recovery returns 503');
$check(!str_contains($recovery, 'db_connect'), 'password recovery has no database access');
$check(preg_match('/\b(SELECT|UPDATE|INSERT|DELETE)\b/i', $recovery) !== 1, 'password recovery contains no SQL');
$check(!str_contains($recovery, 'password_hash'), 'password recovery cannot create a replacement hash');

$connection = $read('includes/db_connect.php');
$check(
    preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP)\b/i', $connection) !== 1,
    'database connection include is write-free'
);
$check(!str_contains($connection, 'Sample Book'), 'database connection include has no sample fixture');
$check(str_contains($connection, 'is_file'), 'database connection refuses an absent database');
$check(str_contains($connection, 'is_link'), 'database connection refuses a symbolic-link database');

$handler = $read('includes/error_handler.php');
$check(str_contains($handler, 'PAGEFLOW_REQUEST_ID'), 'production error boundary creates request IDs');
$check(str_contains($handler, "PAGEFLOW_ENV"), 'development diagnostics require an explicit environment');
$check(str_contains($handler, "PAGEFLOW_DEBUG"), 'development diagnostics require an explicit debug flag');

$news = $read('news.php');
$check(str_contains($news, "function_exists('mb_strimwidth')"), 'news checks for mbstring before use');
$check(str_contains($news, 'preg_match_all'), 'news provides a core fallback for excerpts');

$index = $read('index.php');
$commentContainsPhp = false;
if (preg_match_all('/<!--([\s\S]*?)-->/', $index, $htmlComments) !== false) {
    foreach ($htmlComments[1] as $htmlComment) {
        if (str_contains($htmlComment, '<?')) {
            $commentContainsPhp = true;
            break;
        }
    }
}
$check(
    !$commentContainsPhp,
    'HTML comments contain no executable short echo blocks'
);

$rawExceptionFiles = [];
foreach ($applicationFiles as $file) {
    if (basename($file) === 'error_handler.php') {
        continue;
    }
    $contents = file_get_contents($file) ?: '';
    if (preg_match('/\b(?:echo|print|die|exit)\s*\(?[^;]*->getMessage\(\)/s', $contents) === 1) {
        $rawExceptionFiles[] = basename($file);
    }
}
$check($rawExceptionFiles === [], 'no route renders raw exception messages');

$check(
    str_contains($register, 'registerPublicUser(')
        && str_contains($registerMethod, "insertAccount('user', 'NNU'")
        && !str_contains($registerMethod, "insertAccount('admin'"),
    'public registration has only the ordinary-user provisioning path'
);
$check(
    preg_match(
        '/\$_(?:POST|REQUEST)\s*\[\s*[\'\"](?:admin_pass|admin_secret|administrator_gate)[\'\"]\s*\]/i',
        $applicationSource
    ) !== 1,
    'application source accepts no public administrator-gate input'
);
$check(
    preg_match(
        '/(?:admin_pass|admin_secret|administrator_gate).{0,200}(?:===|==|hash_equals|password_verify)/is',
        $applicationSource
    ) !== 1,
    'application source contains no shared administrator-gate comparison'
);
$check(
    preg_match('/\$_(?:POST|REQUEST)\s*\[\s*[\'\"](?:role|is_admin)[\'\"]\s*\]/i', $register) !== 1,
    'public role input cannot influence administrator provisioning'
);

$probeCode = <<<'PHP'
require getcwd() . '/includes/error_handler.php';
throw new RuntimeException('SENSITIVE_SQL_MARKER SELECT secret FROM private_table AT /private/path');
PHP;
$command = [PHP_BINARY, '-r', $probeCode];
$pipes = [];
$process = proc_open(
    $command,
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $root,
    ['PAGEFLOW_ENV' => 'production', 'PAGEFLOW_DEBUG' => '0']
);
if (!is_resource($process)) {
    $failures[] = 'start production error-redaction probe';
} else {
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $combined = $stdout . $stderr;
    $check($exitCode !== 0, 'production error probe fails closed');
    $check(str_contains($combined, 'Request ID:'), 'production error response contains a request ID');
    $check(!str_contains($combined, 'SENSITIVE_SQL_MARKER'), 'production response hides exception text');
    $check(!str_contains($combined, '/private/path'), 'production response hides local paths');
    $check(!str_contains($combined, 'private_table'), 'production response hides SQL details');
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

echo 'Phase 1B static checks passed: ' . count($passes) . " assertions.\n";
