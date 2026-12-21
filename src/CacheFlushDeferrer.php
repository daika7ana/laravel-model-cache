<?php

namespace Daika7ana\LaravelModelCache;

use Illuminate\Database\Connection;

/**
 * Defers cache invalidation until an open database transaction commits.
 *
 * Lives on a concrete class rather than a trait because PHP 8.1+ deprecates
 * calling static methods directly on a trait name (e.g. from builders and
 * pivot relations that do not use {@see HasCachedQueries}).
 */
final class CacheFlushDeferrer
{
    /**
     * Run the flush now, or once $connection's open transaction commits so a
     * rollback never flushes. True when deferred; otherwise the flush's own
     * result.
     */
    public static function deferUntilCommit(Connection $connection, \Closure $flush): bool
    {
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($flush);

            return true;
        }

        return (bool) $flush();
    }
}
