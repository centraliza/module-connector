<?php

declare(strict_types=1);

namespace Centraliza\Connector\Test\Unit\Infra\Health;

use Centraliza\Connector\Infra\Health\RecoveryStats;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class RecoveryStatsTest extends TestCase
{
    public function testTheRecoveredOrdersFoldIntoAlignedSlotsWithTotals(): void
    {
        $from = 1_764_000_000;
        $step = 60;
        $out = $this->stats()->fold(
            [
                ['slot' => $from, 'orders' => 2, 'revenue' => '250.50'],
                ['slot' => $from + 120, 'orders' => 1, 'revenue' => '99.90'],
                // Outside the window: dropped.
                ['slot' => $from + 600, 'orders' => 5, 'revenue' => '1000'],
            ],
            7,
            'BRL',
            $from,
            $step,
            3
        );

        self::assertSame([$from, $from + 60, $from + 120], $out['labels']);
        self::assertSame([2, 0, 1], $out['recovered']['orders']);
        self::assertSame([250.5, 0.0, 99.9], $out['recovered']['revenue']);
        self::assertSame(3, $out['recovered']['total_orders']);
        self::assertSame(350.4, $out['recovered']['total_revenue']);
        self::assertSame(7, $out['abandoned']);
        self::assertSame('BRL', $out['currency']);
    }

    public function testAnEmptyWindowIsAllZeros(): void
    {
        $from = 1_764_000_000;
        $out = $this->stats()->fold([], 0, 'USD', $from, 900, 4);

        self::assertSame([0, 0, 0, 0], $out['recovered']['orders']);
        self::assertSame([0.0, 0.0, 0.0, 0.0], $out['recovered']['revenue']);
        self::assertSame(0, $out['recovered']['total_orders']);
        self::assertSame(0.0, $out['recovered']['total_revenue']);
        self::assertSame('USD', $out['currency']);
        self::assertCount(4, $out['labels']);
    }

    private function stats(): RecoveryStats
    {
        return new RecoveryStats($this->createMock(ResourceConnection::class), new NullLogger());
    }
}
