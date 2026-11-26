<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Health;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Phrase;

/**
 * When each cron job of the module last ran and how it ended, from cron_schedule. The jobs of every minute carry
 * the new attempts, the whole-stream sends, the order notifications and the abandoned carts: without cron, those stop.
 */
class CronStatus
{
    /** Code => expected seconds between runs. */
    public const JOBS = [
        'centraliza_connector_retry_due' => 60,
        'centraliza_connector_run_backfills' => 60,
        'centraliza_connector_notification_send' => 60,
        'centraliza_connector_abandoned_cart' => 60,
        'centraliza_connector_clean_traffic' => 3600,
        'centraliza_connector_clean_delivery_log' => 86400,
        'centraliza_connector_notification_clean' => 86400,
    ];

    private const MAX_MESSAGE_LENGTH = 300;

    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * @return list<array{code: string, label: string, interval: int, last_run: int|null, status: string|null, message: string}>
     */
    public function jobs(): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('cron_schedule');
        $jobs = [];
        foreach (self::JOBS as $code => $interval) {
            $row = $connection->fetchRow(
                $connection->select()
                    ->from($table, ['status', 'messages', 'executed_at'])
                    ->where('job_code = ?', $code)
                    ->where('executed_at IS NOT NULL')
                    ->order('executed_at DESC')
                    ->limit(1)
            );
            // cron_schedule keeps UTC times.
            $ranAt = is_array($row) && $row['executed_at'] !== null ? strtotime($row['executed_at'] . ' UTC') : false;
            $jobs[] = [
                'code' => $code,
                'label' => (string)$this->label($code),
                'interval' => $interval,
                'last_run' => $ranAt === false ? null : $ranAt,
                'status' => is_array($row) ? (string)$row['status'] : null,
                'message' => is_array($row) && $row['status'] === 'error'
                    ? mb_substr(trim((string)$row['messages']), 0, self::MAX_MESSAGE_LENGTH)
                    : '',
            ];
        }

        return $jobs;
    }

    private function label(string $code): Phrase
    {
        return match ($code) {
            'centraliza_connector_retry_due' => __('New attempts'),
            'centraliza_connector_run_backfills' => __('Sends of every record'),
            'centraliza_connector_notification_send' => __('Order notifications'),
            'centraliza_connector_abandoned_cart' => __('Abandoned cart messages'),
            'centraliza_connector_clean_traffic' => __('Cleaning of the traffic log and activity'),
            'centraliza_connector_clean_delivery_log' => __('Cleaning of the sent requests'),
            'centraliza_connector_notification_clean' => __('Cleaning of the notifications'),
            default => __($code),
        };
    }
}
