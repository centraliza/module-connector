<?php

declare(strict_types=1);

namespace Centraliza\Connector\Capture;

/**
 * Where the request ends, for the collector to hold committed changes until then.
 *
 * Only a web request holds them: it is short and saves the same record several times (the checkout saves the order
 * and the cart once per step, each in its own transaction). A CLI process (an import, a cron, a queue consumer) can
 * run for hours, so its changes go out at each commit, as soon as they are visible.
 */
class RequestEnd
{
    public function holdsChanges(): bool
    {
        return PHP_SAPI !== 'cli';
    }

    /**
     * PHP runs shutdown functions after the response and on a fatal error, before it destroys the objects, so the
     * connection to the database is still there.
     */
    public function onEnd(callable $callback): void
    {
        register_shutdown_function($callback);
    }
}
