<?php

declare(strict_types=1);

namespace Centraliza\Connector\Core\Port;

use Centraliza\Connector\Core\Model\Action;
use Centraliza\Connector\Core\Model\ConnectionEvent;
use Centraliza\Connector\Core\Model\HeldEvent;
use Centraliza\Connector\Core\Model\Outcome;

/**
 * The traffic of the module: what the store put on the queue and what delivery did with it. Always counted for the
 * health panel, kept whole for the traffic log while that is switched on; never breaks a save nor a delivery.
 */
interface TrafficRecorderInterface
{
    /**
     * An event put on the queue: a change captured in the store, or one record of a whole-stream send.
     *
     * @param string $origin who caused it; empty for the current request or command
     */
    public function captured(ConnectionEvent $event, string $lane, string $origin = ''): void;

    /**
     * A change committed in the store that could not be put on the queue.
     *
     * @param string $type stream.verb
     */
    public function lost(string $type, string $reason): void;

    /**
     * What one delivery attempt did.
     *
     * @param ConnectionEvent $event the event as it was sent, with its record once read
     * @param string $result the outcome kind, or why nothing was sent (circuit_open, record_gone, ...)
     * @param Outcome|null $outcome null when no request was made
     */
    public function delivered(
        HeldEvent $held,
        ConnectionEvent $event,
        Action $action,
        string $result,
        string $detail,
        ?Outcome $outcome,
        ?int $sendMs
    ): void;
}
