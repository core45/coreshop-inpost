<?php

declare(strict_types=1);

namespace Core45\InPost\Support;

/**
 * Whether queued jobs run at once, inside the request that dispatches them (the sync driver).
 * Then a delayed, self-releasing job such as PollShipXShipment cannot wait for anything.
 */
final class QueueConnection
{
    public static function isSync(): bool
    {
        $default = config('queue.default');

        if (!is_string($default) || $default === '' || $default === 'sync') {
            return true;
        }

        return config("queue.connections.{$default}.driver") === 'sync';
    }
}
