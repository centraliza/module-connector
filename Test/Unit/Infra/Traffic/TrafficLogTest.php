<?php

declare(strict_types=1);

namespace Centraliza\Connector\Test\Unit\Infra\Traffic;

use Centraliza\Connector\Core\Model\Action;
use Centraliza\Connector\Core\Model\ConnectionEvent;
use Centraliza\Connector\Core\Model\EventVerb;
use Centraliza\Connector\Core\Model\HeldEvent;
use Centraliza\Connector\Core\Model\Outcome;
use Centraliza\Connector\Core\Model\OutcomeKind;
use Centraliza\Connector\Infra\Config\Settings;
use Centraliza\Connector\Infra\Health\Activity;
use Centraliza\Connector\Infra\Traffic\Origin;
use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

class TrafficLogTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $inserted = [];

    /** @var list<list<mixed>> */
    private array $counted = [];

    private bool $on = true;

    private bool $live = true;

    private bool $insertFails = false;

    public function testWhileRecordingIsOffEverythingIsCountedAndNothingKept(): void
    {
        $this->on = false;

        $this->log()->captured($this->event(), 'realtime');
        $this->log()->write(['direction' => 'in', 'kind' => 'callback', 'type' => 'notification.sent', 'outcome' => 'recorded']);
        $this->log()->delivered($this->held(), $this->event(), Action::Delivered, 'accepted', '', Outcome::of(OutcomeKind::Accepted), 10);

        self::assertSame([], $this->inserted);
        self::assertSame([
            ['in', 'capture', 'orders.created', 'queued', '', null],
            ['in', 'callback', 'notification.sent', 'recorded', '', null],
            ['out', 'event', 'orders.created', 'accepted', 'delivered', 10],
        ], array_map(static fn (array $count): array => array_slice($count, 0, 6), $this->counted));
        self::assertFalse($this->log()->isOn());
    }

    public function testADeliveryIsCountedWithItsLagFromTheChange(): void
    {
        $event = new ConnectionEvent('orders', EventVerb::Created, ['order_id' => 1], 'key-2', gmdate('Y-m-d\\TH:i:s\\Z', time() - 90));

        $this->log()->delivered(new HeldEvent($event, 'realtime', 0), $event, Action::Delivered, 'accepted', '', Outcome::of(OutcomeKind::Accepted), 120);

        $lag = $this->counted[0][6];
        self::assertIsInt($lag);
        self::assertGreaterThanOrEqual(90, $lag);
        self::assertLessThan(100, $lag);
        self::assertArrayNotHasKey('lag_seconds', $this->inserted[0], 'the lag is counted, not kept');
    }

    public function testAnEventAcceptedInDryRunIsCountedAsSimulated(): void
    {
        $this->live = false;

        $this->log()->delivered($this->held(), $this->event(), Action::Delivered, 'accepted', '', Outcome::of(OutcomeKind::Accepted), 3);

        self::assertSame('simulated', $this->counted[0][3]);
        self::assertSame('accepted', $this->inserted[0]['outcome'], 'the kept row says what the transport answered');
        self::assertSame('dry_run', $this->inserted[0]['mode']);
    }

    public function testALostChangeIsCounted(): void
    {
        $this->on = false;

        $this->log()->lost('orders.created', 'RuntimeException: queue down');

        self::assertSame(['in', 'capture', 'orders.created', 'lost'], array_slice($this->counted[0], 0, 4));
    }

    public function testACaptureCarriesItsKeyOriginAndIdempotencyKey(): void
    {
        $this->log()->captured($this->event(), 'realtime');

        $row = $this->inserted[0];
        self::assertSame(['in', 'capture', 'orders.created'], [$row['direction'], $row['kind'], $row['type']]);
        self::assertSame('order_id=3337 · increment_id=000003652', $row['record_key']);
        self::assertSame('key-1', $row['idempotency_key']);
        self::assertSame('webapi_rest POST /V1/guest-carts/x/payment-information', $row['origin']);
        self::assertSame('{"order_id":3337,"increment_id":"000003652"}', $row['request_body']);
        self::assertSame(['live', 'staging', 1], [$row['mode'], $row['environment'], $row['website_id']]);
    }

    public function testADeliveryCarriesTheBodySentAndTheAnswer(): void
    {
        $answer = (new Outcome(OutcomeKind::Rejected, null, 'HTTP 422', 422))->withResponseBody('{"message":"no stream"}');

        $this->log()->delivered($this->held(), $this->event()->withRecord(['status' => 'pending']), Action::Quarantine, 'rejected', 'HTTP 422', $answer, 180);

        $row = $this->inserted[0];
        self::assertSame(['out', 'event', 'rejected', 'quarantine', 422, 180], [
            $row['direction'], $row['kind'], $row['outcome'], $row['action'], $row['http_status'], $row['duration_ms'],
        ]);
        self::assertSame('queue realtime · attempt 3', $row['origin']);
        self::assertStringContainsString('"record":{"status":"pending"}', (string)$row['request_body']);
        self::assertStringContainsString('"connection":"conn-1"', (string)$row['request_body']);
        self::assertSame('{"message":"no stream"}', $row['response_body']);
    }

    public function testADeliveryWithoutARequestHasNoBody(): void
    {
        $this->log()->delivered($this->held(), $this->event(), Action::Postpone, 'circuit_open', '', null, null);
        $this->log()->delivered($this->held(), $this->event(), Action::Postpone, 'rate_limited', '', Outcome::held(OutcomeKind::RateLimited, 30), null);

        self::assertNull($this->inserted[0]['request_body']);
        self::assertNull($this->inserted[1]['request_body']);
    }

    public function testLongValuesAreCutToTheirColumns(): void
    {
        $this->log()->write([
            'origin' => str_repeat('o', 400),
            'detail' => str_repeat('d', 900),
            'request_body' => str_repeat('b', TrafficLog::MAX_BODY_LENGTH + 10),
        ]);

        self::assertSame(255, mb_strlen((string)$this->inserted[0]['origin']));
        self::assertSame(500, mb_strlen((string)$this->inserted[0]['detail']));
        self::assertSame(TrafficLog::MAX_BODY_LENGTH, strlen((string)$this->inserted[0]['request_body']));
    }

    public function testAFailedWriteNeverThrows(): void
    {
        $this->insertFails = true;

        $this->log()->captured($this->event(), 'realtime');

        self::assertSame([], $this->inserted);
    }

    private function log(): TrafficLog
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('insert')->willReturnCallback(function (string $table, array $row): int {
            if ($this->insertFails) {
                throw new RuntimeException('table missing');
            }
            $this->inserted[] = $row;

            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(fn (string $path) => $path === TrafficLog::XML_PATH_ENABLED ? ($this->on ? '1' : '0') : null);
        $settings->method('reportingWebsiteId')->willReturn(1);
        $settings->method('isLive')->willReturnCallback(fn (): bool => $this->live);
        $settings->method('environment')->willReturn('staging');
        $settings->method('connectionId')->willReturn('conn-1');
        $origin = $this->createMock(Origin::class);
        $origin->method('describe')->willReturn('webapi_rest POST /V1/guest-carts/x/payment-information');

        $activity = $this->createMock(Activity::class);
        $activity->method('count')->willReturnCallback(function (...$args): void {
            $this->counted[] = $args + [4 => '', 5 => null, 6 => null];
        });

        return new TrafficLog($resource, $settings, $origin, $activity, new NullLogger());
    }

    private function event(): ConnectionEvent
    {
        return new ConnectionEvent('orders', EventVerb::Created, ['order_id' => 3337, 'increment_id' => '000003652'], 'key-1', '2026-11-24T12:00:00Z');
    }

    private function held(): HeldEvent
    {
        return new HeldEvent($this->event(), 'realtime', 2);
    }
}
