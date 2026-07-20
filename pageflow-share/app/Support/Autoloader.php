<?php

declare(strict_types=1);

namespace PageFlow\Support;

final class Autoloader
{
    private const PREFIX = 'PageFlow\\';

    public static function register(): void
    {
        spl_autoload_register([self::class, 'load'], true, true);
    }

    public static function load(string $class): void
    {
        if (!str_starts_with($class, self::PREFIX)) {
            return;
        }

        $relative = substr($class, strlen(self::PREFIX));
        if ($relative === ''
            || preg_match(
                '/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D',
                $relative
            ) !== 1
        ) {
            return;
        }

        $path = dirname(__DIR__) . '/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($path) && !is_link($path)) {
            require_once $path;
        }
    }
}
