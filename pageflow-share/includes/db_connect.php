<?php

require_once __DIR__ . '/error_handler.php';
require_once dirname(__DIR__) . '/app/config.php';

if (!function_exists('pageflow_database_path')) {
    function pageflow_database_path(): string
    {
        static $canonicalDatabasePath;
        if (is_string($canonicalDatabasePath)) {
            return $canonicalDatabasePath;
        }

        $databasePath = pageflow_config_string('database_path', 'PAGEFLOW_DB_PATH');
        if ($databasePath === null
            || !pageflow_is_absolute_path($databasePath)
            || is_link($databasePath)
            || !is_file($databasePath)
        ) {
            throw new RuntimeException('The configured database is unavailable.');
        }

        $resolvedPath = realpath($databasePath);
        if ($resolvedPath === false
            || $resolvedPath !== $databasePath
            || !is_file($resolvedPath)
            || pageflow_path_is_in_repository($resolvedPath)
        ) {
            throw new RuntimeException('The configured database is unavailable.');
        }

        $canonicalDatabasePath = $resolvedPath;

        return $canonicalDatabasePath;
    }
}

if (!function_exists('pageflow_database')) {
    function pageflow_database(): PDO
    {
        static $connection;
        if ($connection instanceof PDO) {
            return $connection;
        }

        $connection = new PDO('sqlite:' . pageflow_database_path());
        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $connection;
    }
}

$db = pageflow_database();
$db_file = pageflow_database_path();
