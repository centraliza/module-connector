<?php

declare(strict_types=1);

namespace Centraliza\Connector\Test\Unit\Core;

use Centraliza\Connector\Core\Breaker\CircuitBreaker;
use Centraliza\Connector\Core\Breaker\CircuitGate;
use Centraliza\Connector\Core\Breaker\CircuitState;
use Centraliza\Connector\Core\Model\Action;
use Centraliza\Connector\Core\Model\ConnectionEvent;
use Centraliza\Connector\Core\Model\EventVerb;
use Centraliza\Connector\Core\Model\HeldEvent;
use Centraliza\Connector\Core\Model\Outcome;
use Centraliza\Connector\Core\Model\OutcomeKind;
use Centraliza\Connector\Core\Policy\ConnectionEventPolicy;
use Centraliza\Connector\Core\Port\CircuitStoreInterface;
use Centraliza\Connector\Core\Port\ClockInterface;
use Centraliza\Connector\Core\Port\DeliveryLogInterface;
use Centraliza\Connector\Core\Port\QuarantineStoreInterface;
use Centraliza\Connector\Core\Port\RecordReaderInterface;
use Centraliza\Connector\Core\Port\RetryStoreInterface;
use Centraliza\Connector\Core\Port\TelemetryInterface;
use Centraliza\Connector\Core\Port\TrafficRecorderInterface;
use Centraliza\Connector\Core\Port\SettingsInterface;
use Centraliza\Connector\Core\Port\TransportInterface;
use Centraliza\Connector\Core\Service\Backoff;
use Centraliza\Connector\Core\Service\DeliverEvent;
use Centraliza\Connector\Core\Telemetry\NullTelemetry;
use PHPUnit\Framework\TestCase;

class DeliverEventTest extends TestCase
{
    private const NOW = 1000;

    /** @var array<int, array<int, mixed>> */
    private array $held = [];

    /** @var array<int, array<int, mixed>> */
    private array $quarantined = [];

    private int $sent = 0;

    /** @var array<int, array<string, mixed>> */
    private array $sentBodies = [];

    /** @var array<string, mixed>|null|false what the store holds for the record; false when it cannot be read */
    private array|null|false $record = ['sku' => 'A', 'name' => 'Luva'];

    private int $reads = 0;

    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    private array $told = [];

    /** @var list<array{0: string, 1: string, 2: bool}> outcome, action and whether the sent event carried the record */
    private array $logged = [];

    /**
     * @var list<array{result: string, action: string, record: bool, http: ?int, body: ?string}> each delivery on the
     *      traffic page
     */
    private array $traffic = [];

    public function testAnAcceptedEventLeavesNothingBehind(): void
    {
        self::assertSame(Action::Delivered, $this->service(Outcome::of(OutcomeKind::Accepted))->deliver($this->event(2), 0.0));
        self::assertSame([], $this->held);
        self::assertSame([], $this->quarantined);
    }

    public function testAnOutageIsHeldWithOneMoreAttemptAndABackoff(): void
    {
        $this->service(Outcome::unavailable(null, 'HTTP 503'))->deliver($this->event(2), 1.0);

        self::assertCount(1, $this->held);
        [, $lane, $attempts, $dueAt, $error] = $this->held[0];
        self::assertSame('bulk', $lane);
        self::assertSame(3, $attempts);
        self::assertSame(self::NOW + 120, $dueAt);
        self::assertSame('unavailable HTTP 503', $error);
    }

    public function testARateLimitIsHeldForRetryAfterWithoutSpendingAnAttempt(): void
    {
        $this->service(Outcome::rateLimited(90))->deliver($this->event(2), 0.0);

        self::assertSame(2, $this->held[0][2]);
        self::assertSame(self::NOW + 90, $this->held[0][3]);
    }

    public function testARefusedKeyWaitsAtLeastHalfAMinute(): void
    {
        $this->service(Outcome::of(OutcomeKind::Unauthorized))->deliver($this->event(0), 0.0);

        self::assertSame(self::NOW + 30, $this->held[0][3]);
    }

    public function testARejectedEventGoesToQuarantine(): void
    {
        self::assertSame(Action::Quarantine, $this->service(Outcome::of(OutcomeKind::Rejected, 'sku is required'))->deliver($this->event(0), 0.0));
        self::assertSame('rejected sku is required', $this->quarantined[0][3]);
        self::assertSame([], $this->held);
    }

    public function testTheLastAttemptOfAnOutageGoesToQuarantine(): void
    {
        self::assertSame(Action::Quarantine, $this->service(Outcome::unavailable())->deliver($this->event(4), 0.0));
        self::assertSame(5, $this->quarantined[0][2]);
    }

    public function testWithTheCircuitOpenNothingIsSentAndNoAttemptIsSpent(): void
    {
        $service = $this->service(Outcome::of(OutcomeKind::Unauthorized));
        $service->deliver($this->event(0), 0.0);
        $this->held = [];
        $this->sent = 0;

        $this->reads = 0;

        self::assertSame(Action::Postpone, $service->deliver($this->event(4), 0.0));
        self::assertSame(0, $this->sent);
        self::assertSame(0, $this->reads);
        self::assertSame(4, $this->held[0][2]);
        self::assertSame('Circuit open.', $this->held[0][4]);
    }

    public function testTheRecordIsReadAtSendTimeAndTravelsNextToTheKey(): void
    {
        $this->service(Outcome::of(OutcomeKind::Accepted))->deliver($this->event(0), 0.0);

        self::assertSame(['sku' => 'A', 'record' => ['sku' => 'A', 'name' => 'Luva']], $this->sentBodies[0]['data']);
    }

    public function testADeleteCarriesOnlyTheKey(): void
    {
        $this->service(Outcome::of(OutcomeKind::Accepted))->deliver($this->event(0, EventVerb::Deleted), 0.0);

        self::assertSame(['sku' => 'A'], $this->sentBodies[0]['data']);
        self::assertSame(0, $this->reads);
    }

    public function testAnEventForARecordThatIsGoneIsSkipped(): void
    {
        $this->record = null;

        self::assertSame(Action::Skipped, $this->service(Outcome::of(OutcomeKind::Accepted))->deliver($this->event(0), 0.0));
        self::assertSame(0, $this->sent);
        self::assertSame([], $this->held);
    }

    public function testARecordThatCannotBeReadSpendsAnAttemptWithoutSending(): void
    {
        $this->record = false;

        self::assertSame(Action::Retry, $this->service(Outcome::of(OutcomeKind::Accepted))->deliver($this->event(1), 1.0));
        self::assertSame(0, $this->sent);
        self::assertSame(2, $this->held[0][2]);
        self::assertStringStartsWith('unavailable Could not read the record:', $this->held[0][4]);
    }

    public function testEveryEventTakenFromTheQueueIsToldToTelemetryWithoutItsRecord(): void
    {
        $this->service(Outcome::unavailable(null, 'HTTP 503'))->deliver($this->event(2), 1.0);

        [$name, $attributes] = $this->told[0];
        self::assertSame('CentralizaDelivery', $name);
        self::assertSame('products', $attributes['stream']);
        self::assertSame('retry', $attributes['action']);
        self::assertSame('unavailable', $attributes['outcome']);
        self::assertSame('HTTP 503', $attributes['detail']);
        self::assertSame(2, $attributes['attempts']);
        self::assertIsInt($attributes['sendMs']);
        self::assertArrayNotHasKey('record', $attributes);
        self::assertStringNotContainsString('Luva', (string)json_encode($attributes));
    }

    public function testAnEventHeldByTheOpenCircuitIsToldAsSuch(): void
    {
        $service = $this->service(Outcome::of(OutcomeKind::Unauthorized));
        $service->deliver($this->event(0), 0.0);
        $this->told = [];

        $service->deliver($this->event(0), 0.0);

        self::assertSame('circuit_open', $this->told[0][1]['outcome']);
        self::assertNull($this->told[0][1]['sendMs']);
    }

    private function telemetry(): TelemetryInterface
    {
        $telemetry = $this->createStub(TelemetryInterface::class);
        $telemetry->method('event')->willReturnCallback(function (string $name, array $attributes): void {
            $this->told[] = [$name, $attributes];
        });

        return $telemetry;
    }

    private function reader(): RecordReaderInterface
    {
        $reader = $this->createStub(RecordReaderInterface::class);
        $reader->method('supports')->willReturn(true);
        $reader->method('read')->willReturnCallback(function (): ?array {
            $this->reads++;
            if ($this->record === false) {
                throw new \RuntimeException('database is gone');
            }

            return $this->record;
        });

        return $reader;
    }

    private function event(int $attempts, EventVerb $verb = EventVerb::Updated): HeldEvent
    {
        return new HeldEvent(
            new ConnectionEvent('products', $verb, ['sku' => 'A'], 'k', '2026-11-13T12:00:00Z'),
            'bulk',
            $attempts
        );
    }

    private function service(Outcome $outcome): DeliverEvent
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(self::NOW);
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willReturnCallback(function (ConnectionEvent $event) use ($outcome) {
            $this->sent++;
            $this->sentBodies[] = $event->toRequestBody('c');

            return $outcome;
        });
        $retry = $this->createMock(RetryStoreInterface::class);
        $retry->method('hold')->willReturnCallback(function (...$args): void {
            $this->held[] = $args;
        });
        $quarantine = $this->createMock(QuarantineStoreInterface::class);
        $quarantine->method('quarantine')->willReturnCallback(function (...$args): void {
            $this->quarantined[] = $args;
        });
        $store = new class implements CircuitStoreInterface {
            private ?CircuitState $state = null;

            public function load(string $scope): CircuitState
            {
                return $this->state ??= CircuitState::closed();
            }

            public function compareAndSet(string $scope, CircuitState $expected, CircuitState $next): bool
            {
                $this->state = $next;

                return true;
            }
        };

        $settings = $this->createStub(SettingsInterface::class);
        $settings->method('maxAttempts')->willReturn(5);

        return new DeliverEvent(
            new CircuitGate(new CircuitBreaker(), $store, $clock, new NullTelemetry()),
            $transport,
            new ConnectionEventPolicy(new Backoff(30, 3600), $settings),
            $retry,
            $quarantine,
            $clock,
            $this->reader(),
            $this->telemetry(),
            $this->log(),
            $this->traffic()
        );
    }

    private function traffic(): TrafficRecorderInterface
    {
        $traffic = $this->createMock(TrafficRecorderInterface::class);
        $traffic->method('delivered')->willReturnCallback(
            function (HeldEvent $held, ConnectionEvent $event, Action $action, string $result, string $detail, ?Outcome $outcome): void {
                $this->traffic[] = [
                    'result' => $result,
                    'action' => $action->value,
                    'record' => $event->record !== null,
                    'http' => $outcome?->httpStatus,
                    'body' => $outcome?->responseBody,
                ];
            }
        );

        return $traffic;
    }

    public function testEachAttemptIsShownOnTheTrafficPageWithTheRecordSentAndTheAnswer(): void
    {
        $answer = (new Outcome(OutcomeKind::Rejected, null, 'HTTP 422', 422))->withResponseBody('{"message":"no stream"}');

        $this->service($answer)->deliver($this->event(0), 0.0);

        self::assertSame(
            [['result' => 'rejected', 'action' => 'quarantine', 'record' => true, 'http' => 422, 'body' => '{"message":"no stream"}']],
            $this->traffic
        );
    }

    public function testAnAttemptWithoutARequestIsAlsoShownOnTheTrafficPage(): void
    {
        $this->record = null;
        $this->service(Outcome::of(OutcomeKind::Accepted))->deliver($this->event(0), 0.0);
        $this->record = ['sku' => 'A'];
        $service = $this->service(Outcome::of(OutcomeKind::Unauthorized));
        $service->deliver($this->event(0), 0.0);
        $service->deliver($this->event(0), 0.0);

        self::assertSame(['record_gone', 'unauthorized', 'circuit_open'], array_column($this->traffic, 'result'));
        self::assertNull($this->traffic[0]['http']);
        self::assertNull($this->traffic[2]['body']);
    }

    private function log(): DeliveryLogInterface
    {
        $log = $this->createMock(DeliveryLogInterface::class);
        $log->method('record')->willReturnCallback(
            function (HeldEvent $held, ConnectionEvent $sent, Outcome $outcome, Action $action): void {
                $this->logged[] = [$outcome->kind->value, $action->value, $sent->record !== null];
            }
        );

        return $log;
    }

    public function testEachRequestIsLoggedWithWhatWasDoneAfterwards(): void
    {
        $this->service(Outcome::of(OutcomeKind::Rejected, 'sku is required'))->deliver($this->event(0), 0.0);

        // The event logged carries the record read for this attempt, so its request body can be kept.
        self::assertSame([['rejected', 'quarantine', true]], $this->logged);
    }

    public function testAnEventHeldWithoutARequestIsNotLogged(): void
    {
        $this->service(Outcome::held(OutcomeKind::RateLimited, 30, 'Shared request quota used up or paused.'))
            ->deliver($this->event(0), 0.0);

        self::assertSame([], $this->logged);
    }

    public function testAGoneRecordIsNotLogged(): void
    {
        $this->record = null;

        $this->service(Outcome::of(OutcomeKind::Accepted))->deliver($this->event(0), 0.0);

        self::assertSame([], $this->logged);
    }
}
