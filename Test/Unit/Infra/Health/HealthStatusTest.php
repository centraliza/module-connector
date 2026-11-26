<?php

declare(strict_types=1);

namespace Centraliza\Connector\Test\Unit\Infra\Health;

use Centraliza\Connector\Infra\Health\ActivityStats;
use Centraliza\Connector\Infra\Health\CronStatus;
use Centraliza\Connector\Infra\Health\HealthStatus;
use PHPUnit\Framework\TestCase;

class HealthStatusTest extends TestCase
{
    private const NOW = 1_764_000_000;

    public function testAModuleDeliveringWithNothingWaitingIsHealthy(): void
    {
        $verdict = (new HealthStatus())->evaluate($this->facts());

        self::assertSame(HealthStatus::OK, $verdict['level']);
        self::assertSame([], $verdict['reasons']);
    }

    public function testAStalledQueueIsAProblem(): void
    {
        $verdict = (new HealthStatus())->evaluate($this->facts([
            'queue' => ['waiting' => 98, 'oldest_seconds' => 3 * 86400, 'stalled' => true],
        ]));

        self::assertSame(HealthStatus::BAD, $verdict['level']);
        self::assertSame(['queue_stalled'], $this->codes($verdict));
        self::assertSame('pending', $verdict['reasons'][0]['link']);
    }

    public function testCronNotRunningIsAProblemAndNamesTheStoppedJobs(): void
    {
        $facts = $this->facts();
        foreach ($facts['cron'] as &$job) {
            $job['last_run'] = $job['interval'] === 60 ? self::NOW - 3600 : null;
        }
        unset($job);

        $verdict = (new HealthStatus())->evaluate($facts);

        self::assertSame(['cron_stopped'], $this->codes($verdict));
        self::assertStringContainsString('1 h', $verdict['reasons'][0]['text']);
        self::assertStringContainsString('New attempts', $verdict['reasons'][0]['text']);
        self::assertStringNotContainsString('Cleaning', $verdict['reasons'][0]['text'], 'a daily job is not late after an hour');
    }

    public function testAFewFailuresNeedAttentionAndMostlyFailuresAreAProblem(): void
    {
        $few = (new HealthStatus())->evaluate($this->facts([], ['delivered' => 20, 'retry' => 1]));
        $most = (new HealthStatus())->evaluate($this->facts([], ['delivered' => 2, 'retry' => 6]));

        self::assertSame([HealthStatus::WARN, ['failures']], [$few['level'], $this->codes($few)]);
        self::assertSame([HealthStatus::BAD, ['failures']], [$most['level'], $this->codes($most)]);
    }

    public function testEventsQuarantinedInTheLastHourAreAProblemNotJustAWaitingCount(): void
    {
        $verdict = (new HealthStatus())->evaluate($this->facts(['quarantined' => 3], ['delivered' => 10, 'quarantined' => 3]));

        self::assertSame(HealthStatus::BAD, $verdict['level']);
        self::assertContains('quarantined_now', $this->codes($verdict));
        self::assertNotContains('quarantined', $this->codes($verdict), 'told once');
    }

    public function testOldQuarantineAndHeldEventsNeedAttention(): void
    {
        $verdict = (new HealthStatus())->evaluate($this->facts(['quarantined' => 8, 'held' => 2]));

        self::assertSame(HealthStatus::WARN, $verdict['level']);
        self::assertSame(['held', 'quarantined'], $this->codes($verdict));
    }

    public function testAnOpenCircuitIsAProblemWithTheTimeLeft(): void
    {
        $verdict = (new HealthStatus())->evaluate($this->facts(['circuit' => ['status' => 'open', 'open_seconds' => 240]]));

        self::assertSame(['circuit_open'], $this->codes($verdict));
        self::assertStringContainsString('4 min', $verdict['reasons'][0]['text']);
    }

    public function testDryRunAndAnUncheckedKeyNeedAttention(): void
    {
        $verdict = (new HealthStatus())->evaluate($this->facts(['live' => false, 'key_checked' => false]));

        self::assertSame(HealthStatus::WARN, $verdict['level']);
        self::assertSame(['dry_run', 'key_not_checked'], $this->codes($verdict));
    }

    public function testWithoutAReportingWebsiteTheEventsAreOff(): void
    {
        $verdict = (new HealthStatus())->evaluate($this->facts(['reporting' => false, 'channel_set' => false]));

        self::assertSame(HealthStatus::OFF, $verdict['level']);
        self::assertSame(['not_reporting'], $this->codes($verdict));
    }

    public function testWithRabbitMqEventsComingInAndNoneGoingOutNeedAttention(): void
    {
        $verdict = (new HealthStatus())->evaluate($this->facts(['queue' => null], ['captured' => 12]));

        self::assertSame(['nothing_out'], $this->codes($verdict));
    }

    public function testTheWorstReasonComesFirst(): void
    {
        $verdict = (new HealthStatus())->evaluate($this->facts([
            'live' => false,
            'queue' => ['waiting' => 5, 'oldest_seconds' => 900, 'stalled' => true],
        ]));

        self::assertSame(['queue_stalled', 'dry_run'], $this->codes($verdict));
        self::assertSame(HealthStatus::BAD, $verdict['level']);
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, int> $lastFifteenMinutes counts by class, also in the last 10 and 60 minutes
     * @return array<string, mixed>
     */
    private function facts(array $overrides = [], array $lastFifteenMinutes = []): array
    {
        $recent = array_fill_keys(ActivityStats::CLASSES, ['last_at' => null, 'last10' => 0, 'last15' => 0, 'last60' => 0]);
        foreach ($lastFifteenMinutes as $class => $count) {
            $recent[$class] = ['last_at' => self::NOW - 60, 'last10' => $count, 'last15' => $count, 'last60' => $count];
        }
        $cron = [];
        foreach (CronStatus::JOBS as $code => $interval) {
            $cron[] = [
                'code' => $code,
                'label' => match ($code) {
                    'centraliza_connector_retry_due' => 'New attempts',
                    'centraliza_connector_clean_delivery_log' => 'Cleaning of the sent requests',
                    default => $code,
                },
                'interval' => $interval,
                'last_run' => self::NOW - 30,
                'status' => 'success',
            ];
        }

        return $overrides + [
            'now' => self::NOW,
            'reporting' => true,
            'live' => true,
            'channel_set' => true,
            'key_checked' => true,
            'circuit' => ['status' => 'closed', 'open_seconds' => 0],
            'queue' => ['waiting' => 0, 'oldest_seconds' => null, 'stalled' => false],
            'held' => 0,
            'quarantined' => 0,
            'blocked_seconds' => 0,
            'key_refused_seconds' => 0,
            'recent' => $recent,
            'cron' => $cron,
        ];
    }

    /**
     * @param array{reasons: list<array{code: string}>} $verdict
     * @return list<string>
     */
    private function codes(array $verdict): array
    {
        return array_column($verdict['reasons'], 'code');
    }
}
