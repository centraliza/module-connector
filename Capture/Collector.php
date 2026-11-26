<?php

declare(strict_types=1);

namespace Centraliza\Connector\Capture;

use Centraliza\Connector\Core\Model\ConnectionEvent;
use Centraliza\Connector\Core\Model\EventVerb;
use Centraliza\Connector\Core\Port\ChangeRecorderInterface;
use Centraliza\Connector\Core\Port\ClockInterface;
use Centraliza\Connector\Core\Port\EventPublisherInterface;
use Centraliza\Connector\Core\Port\IdGeneratorInterface;
use Centraliza\Connector\Core\Port\SettingsInterface;
use Centraliza\Connector\Core\Port\TrafficRecorderInterface;
use Centraliza\Connector\Core\Port\TransactionStateInterface;
use Centraliza\Connector\Core\Stream\StreamRegistry;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Holds what the hooks recorded until the database transaction commits; a rollback throws it away.
 *
 * In a web request the committed changes wait for the end of the request and go out as one event per record: the
 * checkout saves the same order and cart once per step, each step in its own transaction, and the event is read
 * again when it is sent, so one event already carries the last state. A CLI process publishes at each commit.
 */
class Collector implements ChangeRecorderInterface
{
    /** A record deleted is reported as deleted, whatever else happened to it; one created, as created. */
    private const PRECEDENCE = ['updated' => 1, 'created' => 2, 'deleted' => 3];

    /** @var array<string, array{stream: string, verb: EventVerb, key: array<string, scalar>}> the open transaction */
    private array $buffer = [];

    /**
     * @var array<string, array{stream: string, verb: EventVerb, key: array<string, scalar>, at: string}> committed,
     *      waiting for the end of the request
     */
    private array $held = [];

    private bool $endRegistered = false;

    private bool $flushing = false;

    public function __construct(
        private readonly StreamRegistry $streams,
        private readonly SettingsInterface $settings,
        private readonly TransactionStateInterface $transaction,
        private readonly EventPublisherInterface $publisher,
        private readonly IdGeneratorInterface $ids,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly RequestEnd $requestEnd,
        private readonly TrafficRecorderInterface $traffic
    ) {
    }

    public function record(string $stream, EventVerb $verb, array $key): void
    {
        try {
            if (!$this->settings->isEnabled() || !$this->streams->has($stream)) {
                return;
            }
            $key = $this->streams->key($stream, $key);
            $id = $stream . "\x1f" . implode("\x1f", array_map('strval', $key));
            $known = $this->buffer[$id]['verb'] ?? null;

            if ($known === null || self::PRECEDENCE[$verb->value] > self::PRECEDENCE[$known->value]) {
                $this->buffer[$id] = ['stream' => $stream, 'verb' => $verb, 'key' => $key];
            }
            if (!$this->transaction->inTransaction()) {
                $this->flush();
            }
        } catch (Throwable $e) {
            $this->logger->error('Centraliza Connector could not record a change.', ['exception' => $e]);
        }
    }

    /**
     * Called when the outermost transaction commits: publishes what it recorded, or, in a web request, keeps it
     * for the end of the request.
     */
    public function flush(): void
    {
        if ($this->buffer === [] || $this->flushing) {
            return;
        }
        $committed = $this->buffer;
        $this->buffer = [];
        $at = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now());

        if (!$this->requestEnd->holdsChanges()) {
            $this->publish(array_map(static fn (array $change): array => $change + ['at' => $at], $committed));

            return;
        }

        foreach ($committed as $id => $change) {
            $known = $this->held[$id]['verb'] ?? null;
            if ($known === null || self::PRECEDENCE[$change['verb']->value] > self::PRECEDENCE[$known->value]) {
                // The time of the first commit: from then on Centraliza is behind.
                $this->held[$id] = $change + ['at' => $this->held[$id]['at'] ?? $at];
            }
        }
        if (!$this->endRegistered) {
            $this->endRegistered = true;
            $this->requestEnd->onEnd($this->publishHeld(...));
        }
    }

    /**
     * Called when the request ends: publishes the committed changes of the whole request.
     */
    public function publishHeld(): void
    {
        if ($this->held === [] || $this->flushing) {
            return;
        }
        $held = $this->held;
        $this->held = [];
        $this->publish($held);
    }

    /**
     * Forgets what the open transaction recorded. Called when it rolls back; what earlier transactions committed
     * stays.
     */
    public function discard(): void
    {
        $this->buffer = [];
    }

    /**
     * @param array<string, array{stream: string, verb: EventVerb, key: array<string, scalar>, at: string}> $changes
     */
    private function publish(array $changes): void
    {
        $this->flushing = true;
        try {
            foreach ($changes as $change) {
                try {
                    $lane = $this->streams->lane($change['stream']);
                    $event = new ConnectionEvent(
                        $change['stream'],
                        $change['verb'],
                        $change['key'],
                        $this->ids->next(),
                        $change['at']
                    );
                    $this->publisher->publish($lane, $event);
                    $this->traffic->captured($event, $lane);
                } catch (Throwable $e) {
                    // The data is already committed; the request of the merchant must go on.
                    $this->logger->error('Centraliza Connector lost an event.', [
                        'stream' => $change['stream'],
                        'verb' => $change['verb']->value,
                        'exception' => $e,
                    ]);
                    $this->traffic->lost($change['stream'] . '.' . $change['verb']->value, $e::class . ': ' . $e->getMessage());
                }
            }
        } finally {
            $this->flushing = false;
        }
    }
}
