<?php

namespace Daika7ana\LaravelModelCache;

final class ModelCacheDebugger
{
    /**
     * Resolve the debugger only when debug mode is enabled.
     *
     * Pairing this with the nullsafe operator (`ModelCacheDebugger::ifEnabled()?->debug(...)`)
     * skips container resolution and argument evaluation when debug mode is off.
     *
     * @return object|null Returns ModelCacheDebugger or a bound test spy when enabled.
     */
    public static function ifEnabled(): ?object
    {
        return self::isDebugModeEnabled()
            ? resolve(self::class)
            : null;
    }

    /**
     * Determine whether debug/info logging should run.
     */
    public static function isDebugModeEnabled(): bool
    {
        return (bool) config('model-cache.debug_mode', false);
    }

    /**
     * Log a debug-level message (gated behind debug_mode).
     */
    public function debug(string $message): void
    {
        if (! self::isDebugModeEnabled()) {
            return;
        }

        $this->log('debug', $message);
    }

    /**
     * Log an info-level message (gated behind debug_mode).
     */
    public function info(string $message): void
    {
        if (! self::isDebugModeEnabled()) {
            return;
        }

        $this->log('info', $message);
    }

    /**
     * Log a warning-level message (always logged regardless of debug_mode).
     */
    public function warning(string $message): void
    {
        $this->log('warning', $message);
    }

    /**
     * Log an error-level message (always logged regardless of debug_mode).
     */
    public function error(string $message): void
    {
        $this->log('error', $message);
    }

    /**
     * Write a log message if the logger is available.
     */
    private function log(string $level, string $message): void
    {
        if (function_exists('logger')) {
            logger()->{$level}($message);
        }
    }
}
