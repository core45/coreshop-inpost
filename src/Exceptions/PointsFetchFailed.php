<?php

declare(strict_types=1);

namespace Core45\InPost\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The InPost points API did not return a complete, valid list. Nothing is written.
 */
final class PointsFetchFailed extends RuntimeException
{
    public static function unreachable(int $page, Throwable $previous): self
    {
        return new self("InPost points API unreachable on page {$page}: {$previous->getMessage()}", 0, $previous);
    }

    public static function badStatus(int $page, int $status): self
    {
        return new self("InPost points API answered HTTP {$status} on page {$page}.");
    }

    public static function incomplete(string $reason): self
    {
        return new self("InPost points list is incomplete: {$reason}.");
    }

    public static function invalidBody(int $page, string $reason): self
    {
        return new self("InPost points API sent an invalid body on page {$page}: {$reason}.");
    }
}
