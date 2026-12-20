<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

/**
 * Runs a body with a PHP setting changed and puts the setting back whatever the body does, preparation included. A
 * setting left changed by one failing test would change what every later test observes.
 */
final class IniSetting
{
    /**
     * @template T
     *
     * @param callable(): T $body
     *
     * @return T
     */
    public static function during(string $name, string $value, callable $body): mixed
    {
        $previous = ini_set($name, $value);

        try {
            return $body();
        } finally {
            if ($previous !== false) {
                ini_set($name, $previous);
            }
        }
    }
}
