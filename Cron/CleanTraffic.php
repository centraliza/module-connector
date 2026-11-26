<?php

declare(strict_types=1);

namespace Centraliza\Connector\Cron;

use Centraliza\Connector\Infra\Health\Activity;
use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Deletes the traffic log older than its retention (traffic_retention_hours), even while recording is off: turning it
 * off must not keep the personal data in the bodies. Also the activity of the health panel older than a month.
 */
class CleanTraffic
{
    public function __construct(
        private readonly TrafficLog $traffic,
        private readonly Activity $activity,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        try {
            $this->traffic->deleteExpired();
        } catch (Throwable $e) {
            $this->logger->warning('Centraliza Connector could not clean the traffic log.', ['exception' => $e]);
        }
        try {
            $this->activity->deleteExpired();
        } catch (Throwable $e) {
            $this->logger->warning('Centraliza Connector could not clean its activity.', ['exception' => $e]);
        }
    }
}
