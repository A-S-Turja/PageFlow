<?php

declare(strict_types=1);

// Copy this file to pageflow.local.php and replace each placeholder with an
// absolute path in a private directory outside the repository and public root.
// pageflow.local.php is ignored by Git and may contain machine-local settings.
return [
    'database_path' => '/absolute/private/path/PageFlow-data/nn_library.sqlite',
    'error_log_path' => '/absolute/private/path/PageFlow-data/logs/pageflow-error.log',
    'media_root' => '/absolute/private/path/PageFlow-data/uploads',
    'session_path' => '/absolute/private/path/PageFlow-data/sessions',
    // Raw 32+ byte key file: mode 0600 inside its immediate mode-0700 directory.
    // Write exact bytes without a trailing newline; never place the key in PHP.
    'rate_limit_secret_path' => '/absolute/private/path/PageFlow-secrets/rate-limit.key',
];
