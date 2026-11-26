<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Health;

use Centraliza\Connector\Core\Model\Action;
use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Magento\Framework\App\ResourceConnection;

/**
 * Reads the activity of the module back as the health panel shows it: each counted item falls in one class
 * (captured, delivered, retry...), summed by slot of time, in total and by type.
 */
class ActivityStats
{
    /** Each range of the panel: how far back, and how wide each bar is. */
    public const RANGES = [
        '1h' => ['span' => 3600, 'step' => 60],
        '6h' => ['span' => 21600, 'step' => 300],
        '24h' => ['span' => 86400, 'step' => 900],
        '7d' => ['span' => 604800, 'step' => 7200],
        '30d' => ['span' => 2592000, 'step' => 86400],
    ];

    public const DEFAULT_RANGE = '1h';

    /** The classes counted as a slot of the charts and in the totals. */
    public const CLASSES = [
        'captured', 'lost',
        'delivered', 'simulated', 'retry', 'postponed', 'quarantined', 'skipped',
        'messages_sent', 'messages_simulated', 'messages_failed',
        'checks_ok', 'checks_failed',
        'callbacks', 'callbacks_failed',
        'cart_links', 'cart_links_refused',
    ];

    /** Only these kinds have a type worth a row of the table by type. */
    private const TYPED_KINDS = [TrafficLog::KIND_CAPTURE, TrafficLog::KIND_EVENT, TrafficLog::KIND_MESSAGE];

    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * The class of one counted item, or null for a kind the panel does not show.
     */
    public static function classify(string $kind, string $outcome, string $action): ?string
    {
        return match ($kind) {
            TrafficLog::KIND_CAPTURE => $outcome === TrafficLog::OUTCOME_LOST ? 'lost' : 'captured',
            TrafficLog::KIND_EVENT => match (true) {
                $outcome === TrafficLog::OUTCOME_SIMULATED => 'simulated',
                $action === Action::Delivered->value => 'delivered',
                $action === Action::Skipped->value => 'skipped',
                $action === Action::Postpone->value => 'postponed',
                $action === Action::Quarantine->value => 'quarantined',
                default => 'retry',
            },
            TrafficLog::KIND_MESSAGE => match ($outcome) {
                'accepted' => 'messages_sent',
                TrafficLog::OUTCOME_SIMULATED => 'messages_simulated',
                default => 'messages_failed',
            },
            TrafficLog::KIND_API => in_array($outcome, ['accepted', TrafficLog::OUTCOME_SIMULATED], true)
                ? 'checks_ok'
                : 'checks_failed',
            TrafficLog::KIND_CALLBACK => in_array($outcome, ['recorded', 'already_settled'], true)
                ? 'callbacks'
                : 'callbacks_failed',
            TrafficLog::KIND_CART_LINK => in_array($outcome, ['opened', 'login', 'preview'], true)
                ? 'cart_links'
                : 'cart_links_refused',
            default => null,
        };
    }

    /**
     * The charts, the totals and the table by type of one range, ending with the current slot.
     *
     * @param int $offset seconds the time zone of the store is ahead of UTC: a day starts at its midnight
     * @return array{
     *     step: int,
     *     labels: list<int>,
     *     series: array<string, list<int|float|null>>,
     *     totals: array<string, int|float|null>,
     *     by_type: list<array<string, int|float|string|null>>
     * }
     */
    public function window(string $range, int $now, int $offset = 0): array
    {
        ['span' => $span, 'step' => $step] = self::RANGES[$range] ?? self::RANGES[self::DEFAULT_RANGE];
        $slots = intdiv($span, $step);
        $current = $this->slot($now, $step, $offset);
        $from = $current - ($slots - 1) * $step;

        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName(Activity::TABLE), [
                    'slot' => new \Zend_Db_Expr(sprintf('FLOOR((bucket + %d) / %d) * %d - %d', $offset, $step, $step, $offset)),
                    'kind',
                    'type',
                    'outcome',
                    'action',
                    'total' => 'SUM(total)',
                    'timed' => 'SUM(timed)',
                    'duration_sum' => 'SUM(duration_sum)',
                    'duration_max' => 'MAX(duration_max)',
                    'lagged' => 'SUM(lagged)',
                    'lag_sum' => 'SUM(lag_sum)',
                    'lag_max' => 'MAX(lag_max)',
                ])
                ->where('bucket >= ?', $from)
                ->group(['slot', 'kind', 'type', 'outcome', 'action'])
        );

        return $this->fold($rows, $from, $step, $slots);
    }

    /**
     * For the health rules: by class, when it last happened in the past day and how many in the last 10, 15 and 60
     * minutes.
     *
     * @return array<string, array{last_at: int|null, last10: int, last15: int, last60: int}>
     */
    public function recent(int $now): array
    {
        $minute = intdiv($now, Activity::BUCKET_SECONDS) * Activity::BUCKET_SECONDS;
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName(Activity::TABLE), [
                    'kind',
                    'outcome',
                    'action',
                    'last_at' => 'MAX(bucket)',
                    'last10' => new \Zend_Db_Expr(sprintf('SUM(IF(bucket > %d, total, 0))', $minute - 600)),
                    'last15' => new \Zend_Db_Expr(sprintf('SUM(IF(bucket > %d, total, 0))', $minute - 900)),
                    'last60' => new \Zend_Db_Expr(sprintf('SUM(IF(bucket > %d, total, 0))', $minute - 3600)),
                ])
                ->where('bucket >= ?', $now - 86400)
                ->group(['kind', 'outcome', 'action'])
        );

        $recent = array_fill_keys(self::CLASSES, ['last_at' => null, 'last10' => 0, 'last15' => 0, 'last60' => 0]);
        foreach ($rows as $row) {
            $class = self::classify((string)$row['kind'], (string)$row['outcome'], (string)$row['action']);
            if ($class === null) {
                continue;
            }
            $recent[$class] = [
                'last_at' => max($recent[$class]['last_at'] ?? 0, (int)$row['last_at']),
                'last10' => $recent[$class]['last10'] + (int)$row['last10'],
                'last15' => $recent[$class]['last15'] + (int)$row['last15'],
                'last60' => $recent[$class]['last60'] + (int)$row['last60'],
            ];
        }

        return $recent;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{
     *     step: int,
     *     labels: list<int>,
     *     series: array<string, list<int|float|null>>,
     *     totals: array<string, int|float|null>,
     *     by_type: list<array<string, int|float|string|null>>
     * }
     */
    public function fold(array $rows, int $from, int $step, int $slots): array
    {
        $labels = [];
        for ($i = 0; $i < $slots; $i++) {
            $labels[] = $from + $i * $step;
        }
        $zeros = array_fill(0, $slots, 0);
        $series = array_fill_keys(self::CLASSES, $zeros);
        $timed = $zeros;
        $durationSum = $zeros;
        $durationMax = $zeros;
        $totals = array_fill_keys(self::CLASSES, 0);
        $send = ['timed' => 0, 'sum' => 0, 'max' => 0];
        $lag = ['lagged' => 0, 'sum' => 0, 'max' => 0];
        $byType = [];

        foreach ($rows as $row) {
            $kind = (string)$row['kind'];
            $class = self::classify($kind, (string)$row['outcome'], (string)$row['action']);
            $index = intdiv((int)$row['slot'] - $from, $step);
            if ($class === null || $index < 0 || $index >= $slots) {
                continue;
            }
            $total = (int)$row['total'];
            $series[$class][$index] += $total;
            $totals[$class] += $total;

            if ($kind === TrafficLog::KIND_EVENT && (int)$row['timed'] > 0) {
                $timed[$index] += (int)$row['timed'];
                $durationSum[$index] += (int)$row['duration_sum'];
                $durationMax[$index] = max($durationMax[$index], (int)$row['duration_max']);
                $send['timed'] += (int)$row['timed'];
                $send['sum'] += (int)$row['duration_sum'];
                $send['max'] = max($send['max'], (int)$row['duration_max']);
            }
            if ($kind === TrafficLog::KIND_EVENT && (int)$row['lagged'] > 0) {
                $lag['lagged'] += (int)$row['lagged'];
                $lag['sum'] += (int)$row['lag_sum'];
                $lag['max'] = max($lag['max'], (int)$row['lag_max']);
            }

            if (in_array($kind, self::TYPED_KINDS, true)) {
                $key = ($kind === TrafficLog::KIND_MESSAGE ? 'message' : 'event') . '|' . $row['type'];
                $byType[$key] ??= [
                    'channel' => $kind === TrafficLog::KIND_MESSAGE ? 'message' : 'event',
                    'type' => (string)$row['type'],
                    'timed' => 0,
                    'duration_sum' => 0,
                ] + array_fill_keys(self::CLASSES, 0);
                $byType[$key][$class] += $total;
                if ($kind === TrafficLog::KIND_EVENT) {
                    $byType[$key]['timed'] += (int)$row['timed'];
                    $byType[$key]['duration_sum'] += (int)$row['duration_sum'];
                }
            }
        }

        $series['send_ms_avg'] = [];
        $series['send_ms_max'] = [];
        for ($i = 0; $i < $slots; $i++) {
            $series['send_ms_avg'][] = $timed[$i] > 0 ? (int)round($durationSum[$i] / $timed[$i]) : null;
            $series['send_ms_max'][] = $timed[$i] > 0 ? $durationMax[$i] : null;
        }

        $totals['send_ms_avg'] = $send['timed'] > 0 ? (int)round($send['sum'] / $send['timed']) : null;
        $totals['send_ms_max'] = $send['timed'] > 0 ? $send['max'] : null;
        $totals['lag_avg'] = $lag['lagged'] > 0 ? (int)round($lag['sum'] / $lag['lagged']) : null;
        $totals['lag_max'] = $lag['lagged'] > 0 ? $lag['max'] : null;
        $totals['success_rate'] = self::successRate($totals);
        $totals['messages_rate'] = self::successRate($totals, 'message');

        $rows = [];
        foreach ($byType as $type) {
            $type['send_ms_avg'] = $type['timed'] > 0 ? (int)round($type['duration_sum'] / $type['timed']) : null;
            $type['success_rate'] = self::successRate($type, (string)$type['channel']);
            unset($type['timed'], $type['duration_sum']);
            $rows[] = $type;
        }
        usort($rows, static fn (array $a, array $b): int => [$a['channel'], self::volume($b)] <=> [$b['channel'], self::volume($a)]);

        return ['step' => $step, 'labels' => $labels, 'series' => $series, 'totals' => $totals, 'by_type' => $rows];
    }

    /**
     * The share of the attempts that went through: accepted (or simulated) over accepted, retried and quarantined
     * for events, over accepted and failed for messages. Postponed and skipped events were not attempts. Null without
     * attempts.
     *
     * @param array<string, mixed> $counts
     */
    public static function successRate(array $counts, string $channel = 'event'): ?float
    {
        [$ok, $failed] = $channel === 'message'
            ? [
                (int)($counts['messages_sent'] ?? 0) + (int)($counts['messages_simulated'] ?? 0),
                (int)($counts['messages_failed'] ?? 0),
            ]
            : [
                (int)($counts['delivered'] ?? 0) + (int)($counts['simulated'] ?? 0),
                (int)($counts['retry'] ?? 0) + (int)($counts['quarantined'] ?? 0),
            ];

        return $ok + $failed > 0 ? round($ok / ($ok + $failed), 4) : null;
    }

    private function slot(int $time, int $step, int $offset): int
    {
        return intdiv($time + $offset, $step) * $step - $offset;
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function volume(array $type): int
    {
        $sum = 0;
        foreach (self::CLASSES as $class) {
            $sum += (int)($type[$class] ?? 0);
        }

        return $sum;
    }
}
