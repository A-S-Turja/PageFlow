<?php

declare(strict_types=1);

namespace PageFlow\Support {
    use JsonException;

    final class Escape
    {
        public static function html(string|int|float|null $value): string
        {
            return htmlspecialchars(
                (string) ($value ?? ''),
                ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
                'UTF-8',
                true
            );
        }

        public static function attribute(string|int|float|null $value): string
        {
            return self::html($value);
        }

        /** @throws JsonException */
        public static function jsonForHtml(mixed $value): string
        {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR
                | JSON_HEX_TAG
                | JSON_HEX_AMP
                | JSON_HEX_APOS
                | JSON_HEX_QUOT
                | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
            );
        }
    }
}

namespace {
    if (!function_exists('e')) {
        function e(string|int|float|null $value): string
        {
            return \PageFlow\Support\Escape::html($value);
        }
    }

    if (!function_exists('e_attr')) {
        function e_attr(string|int|float|null $value): string
        {
            return \PageFlow\Support\Escape::attribute($value);
        }
    }
}
