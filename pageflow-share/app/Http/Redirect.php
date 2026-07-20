<?php

declare(strict_types=1);

namespace PageFlow\Http;

use RuntimeException;

final class Redirect
{
    public static function toLocal(string $location, int $status = 303): never
    {
        LocalUrl::require($location);
        if (!in_array($status, [302, 303, 307, 308], true)) {
            throw new RuntimeException('The redirect status is invalid.');
        }
        if (headers_sent()) {
            throw new RuntimeException('The redirect could not be sent.');
        }

        header('Cache-Control: no-store', true);
        header('Location: ' . $location, true, $status);
        exit;
    }

    public static function afterPost(string $location): never
    {
        self::toLocal($location, 303);
    }
}
