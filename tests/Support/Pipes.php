<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use RuntimeException;

/** Reads the pipes `proc_open` hands back, typed. */
final class Pipes
{
    /** @return resource */
    public static function stream(mixed $pipes, int $index)
    {
        $pipe = is_array($pipes) ? ($pipes[$index] ?? null) : null;

        return is_resource($pipe) ? $pipe : throw new RuntimeException('The process has no pipe ' . $index . '.');
    }

    /** Everything the process wrote to the pipe, until it closes. */
    public static function read(mixed $pipes, int $index): string
    {
        $text = stream_get_contents(self::stream($pipes, $index));

        return $text === false ? '' : $text;
    }
}
