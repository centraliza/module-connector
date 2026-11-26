<?php

declare(strict_types=1);

namespace Centraliza\Connector\Test\Unit\Infra\Health;

use Centraliza\Connector\Infra\Health\ActivityStats;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

class ActivityStatsTest extends TestCase
{
    public function testEachItemFallsInOneClass(): void
    {
        self::assertSame('captured', ActivityStats::classify('capture', 'queued', ''));
        self::assertSame('lost', ActivityStats::classify('capture', 'lost', ''));
        self::assertSame('delivered', ActivityStats::classify('event', 'accepted', 'delivered'));
        self::assertSame('simulated', ActivityStats::classify('event', 'simulated', 'delivered'));
        self::assertSame('retry', ActivityStats::classify('event', 'unavailable', 'retry'));
        self::assertSame('postponed', ActivityStats::classify('event', 'circuit_open', 'postpone'));
        self::assertSame('quarantined', ActivityStats::classify('event', 'rejected', 'quarantine'));
        self::assertSame('skipped', ActivityStats::classify('event', 'record_gone', 'skipped'));
        self::assertSame('messages_sent', ActivityStats::classify('message', 'accepted', ''));
        self::assertSame('messages_failed', ActivityStats::classify('message', 'quota_exceeded', ''));
        self::assertSame('callbacks', ActivityStats::classify('callback', 'already_settled', ''));
        self::assertSame('callbacks_failed', ActivityStats::classify('callback', 'unknown_id', ''));
        self::assertSame('cart_links_refused', ActivityStats::classify('cart_link', 'rejected', ''));
        self::assertNull(ActivityStats::classify('something_else', '', ''));
    }

    public function testAWindowHasOneSlotPerStepWithTheEmptyOnesAtZero(): void
    {
        $from = 1_764_000_000;
        $window = $this->stats()->fold([
            $this->row($from, 'capture', 'orders.created', 'queued', '', 2),
            $this->row($from, 'event', 'orders.created', 'accepted', 'delivered', 2, 2, 300, 200, 2, 10, 6),
            $this->row($from + 120, 'event', 'orders.created', 'unavailable', 'retry', 1, 1, 5000, 5000),
            $this->row($from + 120, 'message', 'order.status_updated', 'accepted', '', 1, 1, 400, 400),
            // Outside the window: not counted.
            $this->row($from + 600, 'capture', 'orders.created', 'queued', '', 9),
        ], $from, 60, 3);

        self::assertSame([$from, $from + 60, $from + 120], $window['labels']);
        self::assertSame([2, 0, 0], $window['series']['captured']);
        self::assertSame([2, 0, 0], $window['series']['delivered']);
        self::assertSame([0, 0, 1], $window['series']['retry']);
        self::assertSame([150, null, 5000], $window['series']['send_ms_avg'], 'messages are not in the send time of events');
        self::assertSame(2, $window['totals']['captured']);
        self::assertSame(1767, $window['totals']['send_ms_avg']);
        self::assertSame(5000, $window['totals']['send_ms_max']);
        self::assertSame(5, $window['totals']['lag_avg']);
        self::assertSame(6, $window['totals']['lag_max']);
        self::assertEqualsWithDelta(2 / 3, $window['totals']['success_rate'], 0.0001);
        self::assertSame(1.0, $window['totals']['messages_rate']);
    }

    public function testTheTableByTypePutsEventsFirstAndTheBusiestOnTop(): void
    {
        $from = 1_764_000_000;
        $window = $this->stats()->fold([
            $this->row($from, 'message', 'order.status_updated', 'accepted', '', 5),
            $this->row($from, 'capture', 'carts.updated', 'queued', '', 1),
            $this->row($from, 'capture', 'orders.created', 'queued', '', 3),
            $this->row($from, 'event', 'orders.created', 'accepted', 'delivered', 3, 3, 600, 300),
        ], $from, 60, 1);

        self::assertSame(
            [['event', 'orders.created'], ['event', 'carts.updated'], ['message', 'order.status_updated']],
            array_map(static fn (array $row): array => [$row['channel'], $row['type']], $window['by_type'])
        );
        self::assertSame([3, 3, 200, 1.0], [
            $window['by_type'][0]['captured'],
            $window['by_type'][0]['delivered'],
            $window['by_type'][0]['send_ms_avg'],
            $window['by_type'][0]['success_rate'],
        ]);
        self::assertNull($window['by_type'][1]['success_rate'], 'captured, not attempted yet');
    }

    public function testPostponedAndSkippedAreNotAttempts(): void
    {
        self::assertNull(ActivityStats::successRate(['postponed' => 4, 'skipped' => 2]));
        self::assertSame(0.5, ActivityStats::successRate(['delivered' => 1, 'quarantined' => 1, 'postponed' => 9]));
    }

    private function stats(): ActivityStats
    {
        return new ActivityStats($this->createMock(ResourceConnection::class));
    }

    /**
     * @return array<string, int|string>
     */
    private function row(
        int $slot,
        string $kind,
        string $type,
        string $outcome,
        string $action,
        int $total,
        int $timed = 0,
        int $durationSum = 0,
        int $durationMax = 0,
        int $lagged = 0,
        int $lagSum = 0,
        int $lagMax = 0
    ): array {
        return [
            'slot' => $slot, 'kind' => $kind, 'type' => $type, 'outcome' => $outcome, 'action' => $action,
            'total' => $total, 'timed' => $timed, 'duration_sum' => $durationSum, 'duration_max' => $durationMax,
            'lagged' => $lagged, 'lag_sum' => $lagSum, 'lag_max' => $lagMax,
        ];
    }
}
