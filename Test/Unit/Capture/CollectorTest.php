<?php

declare(strict_types=1);

namespace Centraliza\Connector\Test\Unit\Capture;

use Centraliza\Connector\Capture\Collector;
use Centraliza\Connector\Capture\RequestEnd;
use Centraliza\Connector\Core\Model\ConnectionEvent;
use Centraliza\Connector\Core\Model\EventVerb;
use Centraliza\Connector\Core\Port\ClockInterface;
use Centraliza\Connector\Core\Port\EventPublisherInterface;
use Centraliza\Connector\Core\Port\IdGeneratorInterface;
use Centraliza\Connector\Core\Port\SettingsInterface;
use Centraliza\Connector\Core\Port\TrafficRecorderInterface;
use Centraliza\Connector\Core\Port\TransactionStateInterface;
use Centraliza\Connector\Core\Stream\StreamRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

class CollectorTest extends TestCase
{
    /** @var array<int, array{0: string, 1: ConnectionEvent}> */
    private array $published = [];

    private bool $inTransaction = false;

    private bool $enabled = true;

    private bool $publisherFails = false;

    /** A web request holds the committed changes until it ends; the other tests run as CLI. */
    private bool $webRequest = false;

    private int $now = 1794571200;

    /** @var list<callable> */
    private array $onEnd = [];

    /** @var list<array{0: string, 1: string}> idempotency key and lane of each capture on the traffic page */
    private array $captured = [];

    /** @var list<array{0: string, 1: string}> type and reason of each change that could not be queued */
    private array $lost = [];

    public function testOutsideATransactionTheEventGoesOutAtOnce(): void
    {
        $this->collector()->record('stock', EventVerb::Updated, ['source_code' => 'default', 'sku' => 'A', 'x' => 1]);

        self::assertCount(1, $this->published);
        [$lane, $event] = $this->published[0];
        self::assertSame('realtime', $lane);
        self::assertSame('stock.updated', $event->type());
        self::assertSame(['sku' => 'A', 'source_code' => 'default'], $event->key);
        self::assertSame('2026-11-13T12:00:00Z', $event->occurredAt);
    }

    public function testInsideATransactionNothingGoesOutUntilTheCommit(): void
    {
        $collector = $this->collector();
        $this->inTransaction = true;
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->record('products', EventVerb::Updated, ['sku' => 'B']);
        self::assertSame([], $this->published);

        $collector->flush();

        self::assertCount(2, $this->published);
        self::assertSame('bulk', $this->published[0][0]);
    }

    public function testARollbackDropsWhatWasRecorded(): void
    {
        $collector = $this->collector();
        $this->inTransaction = true;
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);

        $collector->discard();
        $collector->flush();

        self::assertSame([], $this->published);
    }

    /**
     * @dataProvider verbSequences
     */
    public function testTheSameRecordIsReportedOncePerTransaction(array $verbs, EventVerb $expected): void
    {
        $collector = $this->collector();
        $this->inTransaction = true;
        foreach ($verbs as $verb) {
            $collector->record('products', $verb, ['sku' => 'A']);
        }

        $collector->flush();

        self::assertCount(1, $this->published);
        self::assertSame($expected, $this->published[0][1]->verb);
    }

    public static function verbSequences(): array
    {
        return [
            'saved three times' => [[EventVerb::Updated, EventVerb::Updated, EventVerb::Updated], EventVerb::Updated],
            'created then updated' => [[EventVerb::Created, EventVerb::Updated], EventVerb::Created],
            'updated then deleted' => [[EventVerb::Updated, EventVerb::Deleted], EventVerb::Deleted],
            'deleted then touched again' => [[EventVerb::Deleted, EventVerb::Updated], EventVerb::Deleted],
        ];
    }

    public function testAnOptionalKeyFieldTravelsOnlyWhenItHasAValue(): void
    {
        $collector = $this->collector();
        $collector->record('products', EventVerb::Updated, ['sku' => 'NEW', 'previous_sku' => 'OLD']);
        $collector->record('products', EventVerb::Updated, ['sku' => 'A', 'previous_sku' => '']);

        self::assertSame(['sku' => 'NEW', 'previous_sku' => 'OLD'], $this->published[0][1]->key);
        self::assertSame(['sku' => 'A'], $this->published[1][1]->key);
    }

    public function testEachEventGetsItsOwnIdempotencyKey(): void
    {
        $collector = $this->collector();
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);

        self::assertNotSame($this->published[0][1]->idempotencyKey, $this->published[1][1]->idempotencyKey);
    }

    public function testNothingIsRecordedWhileTheModuleIsOff(): void
    {
        $this->enabled = false;

        $this->collector()->record('products', EventVerb::Updated, ['sku' => 'A']);

        self::assertSame([], $this->published);
    }

    /**
     * @dataProvider badInput
     */
    public function testAHookWithBadInputNeverBreaksTheSave(string $stream, array $key): void
    {
        $this->collector()->record($stream, EventVerb::Updated, $key);

        self::assertSame([], $this->published);
    }

    public static function badInput(): array
    {
        return [
            'unknown stream' => ['unknown', ['sku' => 'A']],
            'missing key field' => ['stock', ['sku' => 'A']],
            'empty key field' => ['products', ['sku' => '']],
            'non scalar key field' => ['products', ['sku' => ['A']]],
        ];
    }

    public function testAFailingPublisherDoesNotStopTheOtherEventsNorThrow(): void
    {
        $collector = $this->collector();
        $this->inTransaction = true;
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->record('products', EventVerb::Updated, ['sku' => 'B']);
        $this->publisherFails = true;

        $collector->flush();
        $this->publisherFails = false;
        $collector->flush();

        self::assertSame([], $this->published, 'a failed flush is not replayed by the next commit');
    }

    public function testInAWebRequestCommittedChangesWaitForTheEndOfTheRequest(): void
    {
        $this->webRequest = true;
        $collector = $this->collector();
        $this->inTransaction = true;
        // The checkout saves the order once per step, each step in its own transaction.
        $collector->record('stock', EventVerb::Created, ['sku' => 'A', 'source_code' => 'default']);
        $collector->flush();
        $collector->record('stock', EventVerb::Updated, ['sku' => 'A', 'source_code' => 'default']);
        $collector->flush();
        $collector->record('products', EventVerb::Updated, ['sku' => 'B']);
        $collector->flush();
        $collector->record('stock', EventVerb::Updated, ['sku' => 'A', 'source_code' => 'default']);
        $collector->flush();

        self::assertSame([], $this->published, 'nothing goes out before the request ends');
        $this->endRequest();

        self::assertCount(2, $this->published);
        self::assertSame('stock.created', $this->published[0][1]->type(), 'created, whatever was saved after it');
        self::assertSame('products.updated', $this->published[1][1]->type());
    }

    public function testInAWebRequestAChangeOutsideATransactionAlsoWaits(): void
    {
        $this->webRequest = true;
        $collector = $this->collector();
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);

        self::assertSame([], $this->published);
        $this->endRequest();

        self::assertCount(1, $this->published);
    }

    public function testInAWebRequestTheEventCarriesTheTimeOfTheFirstCommit(): void
    {
        $this->webRequest = true;
        $collector = $this->collector();
        $this->inTransaction = true;
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->flush();
        $this->now += 20;
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->flush();

        $this->endRequest();

        self::assertSame('2026-11-13T12:00:00Z', $this->published[0][1]->occurredAt);
    }

    public function testInAWebRequestARollbackDropsOnlyTheOpenTransaction(): void
    {
        $this->webRequest = true;
        $collector = $this->collector();
        $this->inTransaction = true;
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->flush();
        $collector->record('products', EventVerb::Updated, ['sku' => 'B']);
        $collector->discard();

        $this->endRequest();

        self::assertCount(1, $this->published);
        self::assertSame(['sku' => 'A'], $this->published[0][1]->key);
    }

    public function testInAWebRequestARecordDeletedByALaterTransactionIsReportedDeleted(): void
    {
        $this->webRequest = true;
        $collector = $this->collector();
        $this->inTransaction = true;
        $collector->record('products', EventVerb::Created, ['sku' => 'A']);
        $collector->flush();
        $collector->record('products', EventVerb::Deleted, ['sku' => 'A']);
        $collector->flush();

        $this->endRequest();

        self::assertCount(1, $this->published);
        self::assertSame(EventVerb::Deleted, $this->published[0][1]->verb);
    }

    public function testTheEndOfTheRequestIsWaitedForOnce(): void
    {
        $this->webRequest = true;
        $collector = $this->collector();
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->record('products', EventVerb::Updated, ['sku' => 'B']);

        self::assertCount(1, $this->onEnd);
        $this->endRequest();
        $this->endRequest();
        self::assertCount(2, $this->published, 'a second end publishes nothing again');
    }

    public function testInACliProcessEachCommitGoesOutAtOnce(): void
    {
        $collector = $this->collector();
        $this->inTransaction = true;
        $collector->record('products', EventVerb::Created, ['sku' => 'A']);
        $collector->flush();
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->flush();

        self::assertCount(2, $this->published);
        self::assertSame([], $this->onEnd);
    }

    public function testEachPublishedEventIsShownAsACaptureWithItsIdempotencyKey(): void
    {
        $this->webRequest = true;
        $collector = $this->collector();
        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);
        $collector->record('stock', EventVerb::Updated, ['sku' => 'A', 'source_code' => 'default']);
        self::assertSame([], $this->captured, 'nothing is captured before it goes on the queue');

        $this->endRequest();

        self::assertSame(
            [[$this->published[0][1]->idempotencyKey, 'bulk'], [$this->published[1][1]->idempotencyKey, 'realtime']],
            $this->captured
        );
    }

    public function testAFailedPublishIsCountedAsLostNotAsACapture(): void
    {
        $collector = $this->collector();
        $this->publisherFails = true;

        $collector->record('products', EventVerb::Updated, ['sku' => 'A']);

        self::assertSame([], $this->captured);
        self::assertSame([['products.updated', 'RuntimeException: down']], $this->lost);
    }

    private function endRequest(): void
    {
        foreach ($this->onEnd as $callback) {
            $callback();
        }
    }

    private function collector(): Collector
    {
        $settings = $this->createMock(SettingsInterface::class);
        $settings->method('isEnabled')->willReturnCallback(fn () => $this->enabled);
        $transaction = $this->createMock(TransactionStateInterface::class);
        $transaction->method('inTransaction')->willReturnCallback(fn () => $this->inTransaction);
        $publisher = $this->createMock(EventPublisherInterface::class);
        $publisher->method('publish')->willReturnCallback(function (string $lane, ConnectionEvent $event): void {
            if ($this->publisherFails) {
                throw new RuntimeException('down');
            }
            $this->published[] = [$lane, $event];
        });
        $ids = $this->createMock(IdGeneratorInterface::class);
        $counter = 0;
        $ids->method('next')->willReturnCallback(function () use (&$counter) {
            return 'id-' . ++$counter;
        });
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturnCallback(fn () => $this->now);
        $traffic = $this->createMock(TrafficRecorderInterface::class);
        $traffic->method('captured')->willReturnCallback(function (ConnectionEvent $event, string $lane): void {
            $this->captured[] = [$event->idempotencyKey, $lane];
        });
        $traffic->method('lost')->willReturnCallback(function (string $type, string $reason): void {
            $this->lost[] = [$type, $reason];
        });
        $requestEnd = $this->createMock(RequestEnd::class);
        $requestEnd->method('holdsChanges')->willReturnCallback(fn () => $this->webRequest);
        $requestEnd->method('onEnd')->willReturnCallback(function (callable $callback): void {
            $this->onEnd[] = $callback;
        });

        return new Collector(
            new StreamRegistry([
                'products' => ['lane' => 'bulk', 'key' => ['sku'], 'optional' => ['previous_sku']],
                'stock' => ['lane' => 'realtime', 'key' => ['sku', 'source_code']],
            ]),
            $settings,
            $transaction,
            $publisher,
            $ids,
            $clock,
            new NullLogger(),
            $requestEnd,
            $traffic
        );
    }
}
