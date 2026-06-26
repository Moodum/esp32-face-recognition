<?php
declare(strict_types=1);

namespace App;

/**
 * Centralised configuration read from environment variables.
 */
final class Config
{
    public static function get(string $key, ?string $default = null): string
    {
        $val = getenv($key);
        if ($val === false || $val === '') {
            if ($default === null) {
                throw new \RuntimeException("Missing required env var: {$key}");
            }
            return $default;
        }
        return $val;
    }

    public static function float(string $key, float $default): float
    {
        $val = getenv($key);
        return ($val === false || $val === '') ? $default : (float) $val;
    }
}
