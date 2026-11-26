<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Health;

use Centraliza\Connector\Core\Port\ClockInterface;
use Centraliza\Connector\Core\Service\DeliverEvent;
use Centraliza\Connector\Infra\Config\Settings;
use Centraliza\Connector\Infra\Persistence\CircuitStore;
use Centraliza\Connector\Infra\Persistence\DeliveryLog;
use Centraliza\Connector\Infra\Persistence\QuarantineStore;
use Centraliza\Connector\Infra\Persistence\RetryStore;
use Centraliza\Connector\Infra\Queue\QueueDepth;
use Centraliza\Connector\Messaging\Api\ConfigInterface as MessagingConfig;
use Centraliza\Connector\Messaging\Api\Data\AbandonedCartInterface;
use Centraliza\Connector\Messaging\Model\OrderNotification\Notification;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Throwable;

/**
 * Everything the health panel shows, in one answer: the verdict, the state right now, the activity of the chosen
 * range and the recent problems. Module state only: counts, timings and errors, never the data of a record.
 */
class HealthReport
{
    private const PROBLEMS = 10;
    private const DETAIL_LENGTH = 300;

    public function __construct(
        private readonly Settings $settings,
        private readonly MessagingConfig $messagingConfig,
        private readonly QueueDepth $queueDepth,
        private readonly RetryStore $retryStore,
        private readonly QuarantineStore $quarantine,
        private readonly CircuitStore $circuits,
        private readonly ActivityStats $activity,
        private readonly RecoveryStats $recovery,
        private readonly CronStatus $cron,
        private readonly HealthStatus $status,
        private readonly ResourceConnection $resource,
        private readonly ClockInterface $clock,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(string $range): array
    {
        $range = isset(ActivityStats::RANGES[$range]) ? $range : ActivityStats::DEFAULT_RANGE;
        $now = $this->clock->now();
        $websiteId = $this->settings->reportingWebsiteId();
        $recent = $this->activity->recent($now);
        $cron = $this->cron->jobs();
        $state = $this->now($now, $websiteId, $recent);

        $verdict = $this->status->evaluate([
            'now' => $now,
            'reporting' => $websiteId !== null,
            'live' => $state['live'],
            'channel_set' => $this->settings->connectionId() !== '',
            'key_checked' => $state['key_checked'],
            'circuit' => $state['circuit'],
            'queue' => $state['queue'],
            'held' => $state['held']['count'],
            'quarantined' => $state['quarantined'],
            'blocked_seconds' => $state['rate_limit']['blocked_seconds'],
            'key_refused_seconds' => $state['rate_limit']['key_refused_seconds'],
            'recent' => $recent,
            'cron' => $cron,
        ]);

        $offset = $this->offset($now);
        $window = $this->activity->window($range, $now, $offset);

        return [
            'generated_at' => $now,
            'range' => $range,
            'status' => $verdict,
            'now' => $state,
            'window' => $window,
            'value' => $this->value($range, $now, $offset, $websiteId, $window),
            'cron' => $cron,
            'problems' => $this->problems(),
        ];
    }

    /**
     * What Centraliza brought back, for the "Value for the business" section: the orders and revenue recovered
     * through the cart link, plus the recovery funnel. The funnel's middle stages reuse what the window already has.
     *
     * @param array{by_type: list<array<string, mixed>>, totals: array<string, mixed>} $window
     * @return array<string, mixed>
     */
    private function value(string $range, int $now, int $offset, ?int $websiteId, array $window): array
    {
        $recovery = $this->recovery->window($range, $now, $offset, $websiteId);
        $reminded = 0;
        foreach ($window['by_type'] as $type) {
            if (($type['channel'] ?? '') === 'message' && str_starts_with((string)($type['type'] ?? ''), 'cart')) {
                $reminded += (int)($type['messages_sent'] ?? 0) + (int)($type['messages_simulated'] ?? 0);
            }
        }

        return [
            'currency' => $recovery['currency'],
            'labels' => $recovery['labels'],
            'recovered' => $recovery['recovered'],
            'funnel' => [
                'abandoned' => $recovery['abandoned'],
                'reminded' => $reminded,
                'clicked' => (int)($window['totals']['cart_links'] ?? 0),
                'recovered' => $recovery['recovered']['total_orders'],
            ],
        ];
    }

    /**
     * @param array<string, array{last_at: int|null, last10: int, last15: int, last60: int}> $recent
     * @return array<string, mixed>
     */
    private function now(int $now, ?int $websiteId, array $recent): array
    {
        $lanes = $this->queueDepth->lanes();
        $queue = null;
        if ($lanes !== null) {
            $queue = ['waiting' => 0, 'realtime' => 0, 'bulk' => 0, 'oldest_seconds' => null, 'stalled' => false];
            foreach ($lanes as $name => $lane) {
                $queue['waiting'] += $lane['waiting'];
                $queue[$name] = $lane['waiting'];
                $queue['oldest_seconds'] = max($queue['oldest_seconds'] ?? 0, $lane['oldest_seconds']);
                $queue['stalled'] = $queue['stalled'] || $lane['stalled'];
            }
        }
        $held = $this->retryStore->summary();
        $circuit = $this->circuits->load(DeliverEvent::CIRCUIT_SCOPE);
        $last = static fn (string ...$classes): ?int => array_reduce(
            $classes,
            static fn (?int $carry, string $class): ?int => max($carry ?? 0, $recent[$class]['last_at'] ?? 0) ?: null,
            null
        );

        return [
            'reporting' => $websiteId !== null,
            'live' => $this->settings->isLive(),
            'environment' => $this->settings->environment(),
            'key_checked' => $websiteId !== null && $this->messagingConfig->isConnected($websiteId),
            'queue' => $queue,
            'held' => [
                'count' => $held['count'],
                'oldest_seconds' => $held['oldest'] === null ? null : max(0, $now - $held['oldest']),
            ],
            'quarantined' => $this->quarantine->count(),
            'circuit' => [
                'status' => $circuit->status->value,
                'open_seconds' => max(0, $circuit->openUntil - $now),
            ],
            'rate_limit' => $this->rateLimit(),
            'messages' => $this->messagesWaiting(),
            'last' => [
                'captured' => $last('captured'),
                'delivered' => $last('delivered', 'simulated'),
                'failed' => $last('retry', 'quarantined'),
                'message' => $last('messages_sent', 'messages_simulated'),
                'callback' => $last('callbacks'),
                'cart_link' => $last('cart_links'),
            ],
        ];
    }

    /**
     * @return array{blocked_seconds: int, key_refused_seconds: int}
     */
    private function rateLimit(): array
    {
        try {
            $connection = $this->resource->getConnection();
            $row = $connection->fetchRow(
                $connection->select()->from($this->resource->getTableName('centraliza_rate_limit'), [
                    'blocked' => 'MAX(COALESCE(TIMESTAMPDIFF(SECOND, NOW(), blocked_until), 0))',
                    'refused' => 'MAX(COALESCE(TIMESTAMPDIFF(SECOND, NOW(), key_refused_until), 0))',
                ])
            );
        } catch (Throwable) {
            $row = [];
        }

        return [
            'blocked_seconds' => max(0, (int)($row['blocked'] ?? 0)),
            'key_refused_seconds' => max(0, (int)($row['refused'] ?? 0)),
        ];
    }

    /**
     * @return array{notifications: int, carts: int}
     */
    private function messagesWaiting(): array
    {
        $connection = $this->resource->getConnection();
        $count = function (string $table, array $statuses) use ($connection): int {
            try {
                return (int)$connection->fetchOne(
                    $connection->select()
                        ->from($this->resource->getTableName($table), ['COUNT(*)'])
                        ->where('status IN (?)', $statuses)
                );
            } catch (Throwable) {
                return 0;
            }
        };

        return [
            'notifications' => $count('centraliza_notification', [
                Notification::STATUS_PENDING, Notification::STATUS_SENDING, Notification::STATUS_RETRY,
            ]),
            'carts' => $count('centraliza_sales_abandoned_cart', [
                AbandonedCartInterface::STATUS_PENDING,
                AbandonedCartInterface::STATUS_PROCESSING,
                AbandonedCartInterface::STATUS_RETRY,
            ]),
        ];
    }

    /**
     * The last failures of the past day, newest first: events Centraliza did not accept, notifications and abandoned
     * carts that failed. What went wrong, not whose record it was.
     *
     * @return list<array{at: int, source: string, type: string, outcome: string, http_status: int|null, detail: string}>
     */
    private function problems(): array
    {
        $connection = $this->resource->getConnection();
        $problems = [];
        try {
            foreach ($connection->fetchAll(
                $connection->select()
                    ->from($this->resource->getTableName(DeliveryLog::TABLE), [
                        'at' => 'UNIX_TIMESTAMP(created_at)', 'stream', 'verb', 'outcome', 'action', 'http_status', 'detail',
                    ])
                    ->where('created_at >= NOW() - INTERVAL 1 DAY')
                    ->where('outcome <> ?', 'accepted')
                    ->order('log_id DESC')
                    ->limit(self::PROBLEMS)
            ) as $row) {
                $problems[] = [
                    'at' => (int)$row['at'],
                    'source' => 'event',
                    'type' => $row['stream'] . '.' . $row['verb'],
                    'outcome' => $row['outcome'] . ' → ' . $row['action'],
                    'http_status' => $row['http_status'] === null ? null : (int)$row['http_status'],
                    'detail' => (string)$row['detail'],
                ];
            }
            foreach ($connection->fetchAll(
                $connection->select()
                    ->from($this->resource->getTableName('centraliza_notification'), [
                        'at' => 'UNIX_TIMESTAMP(updated_at)', 'event_type', 'status', 'last_error_code', 'last_error_message',
                    ])
                    ->where('status IN (?)', [Notification::STATUS_FAILED, Notification::STATUS_RETRY, Notification::STATUS_UNKNOWN])
                    ->where('updated_at >= NOW() - INTERVAL 1 DAY')
                    ->order('updated_at DESC')
                    ->limit(self::PROBLEMS)
            ) as $row) {
                $problems[] = [
                    'at' => (int)$row['at'],
                    'source' => 'notification',
                    'type' => (string)$row['event_type'],
                    'outcome' => (string)$row['status'],
                    'http_status' => $row['last_error_code'] === null ? null : (int)$row['last_error_code'],
                    'detail' => (string)$row['last_error_message'],
                ];
            }
            foreach ($connection->fetchAll(
                $connection->select()
                    ->from($this->resource->getTableName('centraliza_sales_abandoned_cart'), [
                        'at' => 'UNIX_TIMESTAMP(updated_at)', 'status', 'last_http_status', 'last_error',
                    ])
                    ->where('status IN (?)', [AbandonedCartInterface::STATUS_FAILED, AbandonedCartInterface::STATUS_RETRY])
                    ->where('updated_at >= NOW() - INTERVAL 1 DAY')
                    ->order('updated_at DESC')
                    ->limit(self::PROBLEMS)
            ) as $row) {
                $problems[] = [
                    'at' => (int)$row['at'],
                    'source' => 'cart',
                    'type' => 'cart.abandoned',
                    'outcome' => (string)$row['status'],
                    'http_status' => $row['last_http_status'] === null ? null : (int)$row['last_http_status'],
                    'detail' => (string)$row['last_error'],
                ];
            }
        } catch (Throwable) {
            // The panel shows what it could read.
        }
        usort($problems, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return array_map(
            static fn (array $problem): array => ['detail' => mb_substr($problem['detail'], 0, self::DETAIL_LENGTH)] + $problem,
            array_slice($problems, 0, self::PROBLEMS)
        );
    }

    /**
     * Seconds the time zone of the store is ahead of UTC now, so a day of the charts starts at its midnight.
     */
    private function offset(int $now): int
    {
        try {
            return (new \DateTimeZone($this->timezone->getConfigTimezone()))->getOffset(new \DateTimeImmutable('@' . $now));
        } catch (Throwable) {
            return 0;
        }
    }
}
