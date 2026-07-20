<?php

declare(strict_types=1);

if (defined('PAGEFLOW_CONFIG_LOADER_READY')) {
    return;
}

define('PAGEFLOW_CONFIG_LOADER_READY', true);

/**
 * Return the absolute repository root without consulting request state.
 */
function pageflow_repository_root(): string
{
    return dirname(__DIR__);
}

/**
 * Load machine-local runtime settings once.
 *
 * The default file is optional so the error boundary can still initialize and
 * return a generic failure when local configuration has not been installed.
 * An explicitly selected PAGEFLOW_CONFIG_PATH is mandatory and must be a
 * canonical, regular, non-symbolic-link file.
 *
 * @return array<string, mixed>
 */
function pageflow_runtime_config(): array
{
    static $loaded = false;
    static $configuration = [];

    if ($loaded) {
        return $configuration;
    }

    $configuredPath = getenv('PAGEFLOW_CONFIG_PATH');
    $explicitPath = is_string($configuredPath) && trim($configuredPath) !== '';
    $configurationPath = $explicitPath
        ? trim($configuredPath)
        : pageflow_repository_root() . '/config/pageflow.local.php';

    if (!is_file($configurationPath)) {
        if ($explicitPath || is_link($configurationPath)) {
            throw new RuntimeException('The runtime configuration is unavailable.');
        }

        $loaded = true;
        return $configuration;
    }

    if (is_link($configurationPath)) {
        throw new RuntimeException('The runtime configuration is unavailable.');
    }

    $canonicalPath = realpath($configurationPath);
    if ($canonicalPath === false || $canonicalPath !== $configurationPath) {
        throw new RuntimeException('The runtime configuration is unavailable.');
    }

    $candidate = require $canonicalPath;
    if (!is_array($candidate)) {
        throw new RuntimeException('The runtime configuration is invalid.');
    }

    foreach (['database_path', 'error_log_path', 'media_root', 'session_path'] as $key) {
        if (array_key_exists($key, $candidate)
            && (!is_string($candidate[$key]) || trim($candidate[$key]) === '')
        ) {
            throw new RuntimeException('The runtime configuration is invalid.');
        }
    }

    $configuration = $candidate;
    $loaded = true;

    return $configuration;
}

/**
 * Resolve a string setting, preferring a process-local environment override.
 */
function pageflow_config_string(string $key, string $environmentVariable): ?string
{
    $environmentValue = getenv($environmentVariable);
    if (is_string($environmentValue) && trim($environmentValue) !== '') {
        return trim($environmentValue);
    }

    $configuration = pageflow_runtime_config();
    if (!array_key_exists($key, $configuration)) {
        return null;
    }

    $value = $configuration[$key];
    if (!is_string($value) || trim($value) === '') {
        throw new RuntimeException('The runtime configuration is invalid.');
    }

    return trim($value);
}

function pageflow_is_absolute_path(string $path): bool
{
    return str_starts_with($path, '/');
}

/**
 * Determine whether a canonical path is located in the source repository.
 */
function pageflow_path_is_in_repository(string $canonicalPath): bool
{
    $repositoryRoot = realpath(pageflow_repository_root());
    if ($repositoryRoot === false) {
        throw new RuntimeException('The application source path is unavailable.');
    }

    return $canonicalPath === $repositoryRoot
        || str_starts_with($canonicalPath, $repositoryRoot . DIRECTORY_SEPARATOR);
}
