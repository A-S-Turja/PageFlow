<?php

if (defined('PAGEFLOW_ERROR_HANDLER_READY')) {
    return;
}

define('PAGEFLOW_ERROR_HANDLER_READY', true);

require_once dirname(__DIR__) . '/app/config.php';

$pageflowEnvironment = strtolower((string) (getenv('PAGEFLOW_ENV') ?: 'production'));
$pageflowRemoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
$pageflowIsLocal = PHP_SAPI === 'cli'
    || in_array($pageflowRemoteAddress, ['127.0.0.1', '::1'], true);
$pageflowDebug = $pageflowEnvironment === 'development'
    && getenv('PAGEFLOW_DEBUG') === '1'
    && $pageflowIsLocal;

define('PAGEFLOW_DEBUG', $pageflowDebug);

error_reporting(E_ALL);
ini_set('display_errors', PAGEFLOW_DEBUG ? '1' : '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ini_set('zend.exception_ignore_args', '1');

try {
    $pageflowRequestId = bin2hex(random_bytes(16));
} catch (Throwable $exception) {
    $pageflowRequestId = hash('sha256', uniqid('pageflow-', true));
}

define('PAGEFLOW_REQUEST_ID', $pageflowRequestId);

// Detailed diagnostics are written only to an explicitly configured, private
// file outside the source repository. If that sink cannot be secured, later
// logging emits a generic request-ID record to PHP's server-managed log.
$pageflowPrivateLogReady = false;
$pageflowLogFile = null;
try {
    $pageflowLogFile = pageflow_config_string('error_log_path', 'PAGEFLOW_LOG_PATH');
} catch (Throwable $exception) {
    error_log('[PageFlow] Runtime configuration could not be loaded.');
}

if (is_string($pageflowLogFile)
    && pageflow_is_absolute_path($pageflowLogFile)
    && !is_link($pageflowLogFile)
) {
    $pageflowLogDirectory = dirname($pageflowLogFile);
    $canonicalLogDirectory = realpath($pageflowLogDirectory);
    $canonicalLogFile = $canonicalLogDirectory === false
        ? false
        : $canonicalLogDirectory . DIRECTORY_SEPARATOR . basename($pageflowLogFile);

    if ($canonicalLogDirectory !== false
        && $canonicalLogDirectory === $pageflowLogDirectory
        && is_dir($canonicalLogDirectory)
        && !is_link($canonicalLogDirectory)
        && !pageflow_path_is_in_repository($canonicalLogDirectory)
        && ($canonicalLogFile === $pageflowLogFile)
        && (!file_exists($pageflowLogFile) || is_file($pageflowLogFile))
    ) {
        $previousUmask = umask(0077);
        $pageflowLogAvailable = is_file($pageflowLogFile) || @touch($pageflowLogFile);
        umask($previousUmask);

        if ($pageflowLogAvailable
            && !is_link($pageflowLogFile)
            && @chmod($pageflowLogFile, 0600)
            && ini_set('error_log', $pageflowLogFile) !== false
        ) {
            $pageflowPrivateLogReady = true;
        }
    }
}

define('PAGEFLOW_PRIVATE_ERROR_LOG_READY', $pageflowPrivateLogReady);

if (!PAGEFLOW_PRIVATE_ERROR_LOG_READY) {
    // PHP can emit uncaught-fatal details directly to its configured error log,
    // bypassing userland handlers on some SAPIs. Discard those details when no
    // private sink is available; pageflow_log_runtime_error() still emits a
    // generic correlation record to the server's standard error stream.
    ini_set('error_log', '/dev/null');
}

define('PAGEFLOW_BASE_OUTPUT_LEVEL', ob_get_level());
ob_start();

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Request-ID: ' . PAGEFLOW_REQUEST_ID);
}

function pageflow_log_runtime_error(
    string $kind,
    string $message,
    string $file,
    int $line,
    ?string $trace = null
): void {
    if (!PAGEFLOW_PRIVATE_ERROR_LOG_READY) {
        @file_put_contents(
            'php://stderr',
            '[PageFlow][' . PAGEFLOW_REQUEST_ID . '] '
            . $kind
            . '; private error log unavailable.'
            . PHP_EOL,
            FILE_APPEND
        );
        return;
    }

    $record = [
        'timestamp' => gmdate('c'),
        'request_id' => PAGEFLOW_REQUEST_ID,
        'kind' => $kind,
        'message' => $message,
        'file' => $file,
        'line' => $line,
    ];

    if ($trace !== null && $trace !== '') {
        $record['trace'] = $trace;
    }

    $encoded = json_encode(
        $record,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    error_log($encoded !== false
        ? $encoded
        : '[PageFlow][' . PAGEFLOW_REQUEST_ID . '] Runtime error could not be encoded.');
}

function pageflow_send_error_response(?string $debugDetails = null): void
{
    while (ob_get_level() > PAGEFLOW_BASE_OUTPUT_LEVEL) {
        ob_end_clean();
    }

    $message = "The application could not complete this request.\n"
        . 'Request ID: ' . PAGEFLOW_REQUEST_ID;

    if (PAGEFLOW_DEBUG && $debugDetails !== null) {
        $message .= "\n\n" . $debugDetails;
    }

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . PHP_EOL);
        return;
    }

    http_response_code(500);
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Request-ID: ' . PAGEFLOW_REQUEST_ID);
    }

    echo $message;
}

set_error_handler(static function (
    int $severity,
    string $message,
    string $file,
    int $line
): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }

    pageflow_log_runtime_error('php_error_' . $severity, $message, $file, $line);

    // Production logs warnings without placing paths or diagnostics in the response.
    return !PAGEFLOW_DEBUG;
});

set_exception_handler(static function (Throwable $exception): void {
    pageflow_log_runtime_error(
        get_class($exception),
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine(),
        $exception->getTraceAsString()
    );

    pageflow_send_error_response(PAGEFLOW_DEBUG ? (string) $exception : null);
    exit(1);
});

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error === null || !in_array(
        $error['type'],
        [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR],
        true
    )) {
        return;
    }

    pageflow_log_runtime_error(
        'fatal_' . $error['type'],
        $error['message'],
        $error['file'],
        $error['line']
    );
    pageflow_send_error_response(PAGEFLOW_DEBUG
        ? $error['message'] . ' in ' . $error['file'] . ':' . $error['line']
        : null);
});
