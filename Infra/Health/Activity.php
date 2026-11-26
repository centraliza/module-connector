<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Health;

use Centraliza\Connector\Core\Port\ClockInterface;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * How much the module received and sent, a minute at a time, for the health panel of the dashboard: counts and
 * timings by direction, kind, type and outcome, nothing of the records themselves. Always on, unlike the traffic log,
 * and small: one row per minute and combination, whatever the volume. Counting never throws.
 */
class Activity
{
    public const TABLE = 'centraliza_connector_activity';

    /** A month of history, the longest range of the panel, and a day of margin. */
    public const RETENTION_DAYS = 31;

    public const BUCKET_SECONDS = 60;

    private const MAX_TYPE_LENGTH = 64;
    private const MAX_OUTCOME_LENGTH = 32;
    private const MAX_ACTION_LENGTH = 16;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * One more of this kind in the current minute.
     *
     * @param int|null $durationMs how long it took; null when nothing was timed (no request was made)
     * @param int|null $lagSeconds for a delivery, from the change in the store until the request
     */
    public function count(
        string $direction,
        string $kind,
        string $type,
        string $outcome,
        string $action = '',
        ?int $durationMs = null,
        ?int $lagSeconds = null
    ): void {
        try {
            $connection = $this->resource->getConnection();
            $durationMs = $durationMs === null ? null : max(0, $durationMs);
            $lagSeconds = $lagSeconds === null ? null : max(0, $lagSeconds);
            $connection->query(
                sprintf(
                    'INSERT INTO %s (bucket, direction, kind, type, outcome, action, total, timed, duration_sum,'
                    . ' duration_max, lagged, lag_sum, lag_max) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)'
                    . ' ON DUPLICATE KEY UPDATE total = total + 1, timed = timed + VALUES(timed),'
                    . ' duration_sum = duration_sum + VALUES(duration_sum),'
                    . ' duration_max = GREATEST(duration_max, VALUES(duration_max)),'
                    . ' lagged = lagged + VALUES(lagged), lag_sum = lag_sum + VALUES(lag_sum),'
                    . ' lag_max = GREATEST(lag_max, VALUES(lag_max))',
                    $connection->quoteIdentifier($this->resource->getTableName(self::TABLE))
                ),
                [
                    intdiv($this->clock->now(), self::BUCKET_SECONDS) * self::BUCKET_SECONDS,
                    $direction,
                    $kind,
                    mb_substr($type, 0, self::MAX_TYPE_LENGTH),
                    mb_substr($outcome, 0, self::MAX_OUTCOME_LENGTH),
                    mb_substr($action, 0, self::MAX_ACTION_LENGTH),
                    $durationMs === null ? 0 : 1,
                    (int)$durationMs,
                    (int)$durationMs,
                    $lagSeconds === null ? 0 : 1,
                    (int)$lagSeconds,
                    (int)$lagSeconds,
                ]
            );
        } catch (Throwable $e) {
            $this->logger->warning('Centraliza Connector could not count its activity.', ['exception_class' => $e::class]);
        }
    }

    /**
     * Deletes the minutes older than the retention, a batch at a time.
     *
     * @return int rows deleted
     */
    public function deleteExpired(int $batchSize = 1000): int
    {
        $connection = $this->resource->getConnection();
        $sql = sprintf(
            'DELETE FROM %s WHERE bucket < %d LIMIT %d',
            $connection->quoteIdentifier($this->resource->getTableName(self::TABLE)),
            $this->clock->now() - self::RETENTION_DAYS * 86400,
            $batchSize
        );
        $deleted = 0;
        do {
            $count = $connection->query($sql)->rowCount();
            $deleted += $count;
        } while ($count === $batchSize);

        return $deleted;
    }
}
