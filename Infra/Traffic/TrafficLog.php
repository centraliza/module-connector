<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Traffic;

use Centraliza\Connector\Core\Model\Action;
use Centraliza\Connector\Core\Model\ConnectionEvent;
use Centraliza\Connector\Core\Model\HeldEvent;
use Centraliza\Connector\Core\Model\Outcome;
use Centraliza\Connector\Core\Port\TrafficRecorderInterface;
use Centraliza\Connector\Infra\Config\Settings;
use Centraliza\Connector\Infra\Health\Activity;
use Centraliza\Connector\Infra\Persistence\DeliveryLog;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Everything the module receives and sends: changes captured in the store, events and messages sent to Centraliza
 * with their answers, and what Centraliza calls back (delivery callback, cart link).
 *
 * Each item is always counted for the health panel of the dashboard (Activity: counts and timings, no record data).
 * While "Record traffic" is on it is also kept whole, bodies included, for the traffic log page; those rows carry
 * personal data and expire on their own. Writing never throws: watching must not cost a save or a delivery.
 */
class TrafficLog implements TrafficRecorderInterface
{
    public const TABLE = 'centraliza_connector_traffic';
    public const XML_PATH_ENABLED = 'centraliza_connector/general/traffic_log';
    public const XML_PATH_RETENTION_HOURS = 'centraliza_connector/general/traffic_retention_hours';
    public const DEFAULT_RETENTION_HOURS = 72;

    public const IN = 'in';
    public const OUT = 'out';

    public const KIND_CAPTURE = 'capture';
    public const KIND_EVENT = 'event';
    public const KIND_MESSAGE = 'message';
    public const KIND_API = 'api';
    public const KIND_CALLBACK = 'callback';
    public const KIND_CART_LINK = 'cart_link';

    /** A change the store could not put on the queue: lost, apart from a whole-stream send. */
    public const OUTCOME_LOST = 'lost';
    /** A delivery accepted while the mode is dry run: nothing reached Centraliza. */
    public const OUTCOME_SIMULATED = 'simulated';

    /** Of each body; a longer one is cut, and then shown as text. */
    public const MAX_BODY_LENGTH = 262144;

    private const MAX_DETAIL_LENGTH = 500;
    private const MAX_SHORT_LENGTH = 255;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Settings $settings,
        private readonly Origin $origin,
        private readonly Activity $activity,
        private readonly LoggerInterface $logger
    ) {
    }

    public function isOn(?int $websiteId = null): bool
    {
        try {
            return (bool)$this->settings->get(self::XML_PATH_ENABLED, $websiteId);
        } catch (Throwable) {
            return false;
        }
    }

    public function retentionHours(): int
    {
        $hours = (int)$this->settings->get(self::XML_PATH_RETENTION_HOURS);

        return $hours > 0 ? $hours : self::DEFAULT_RETENTION_HOURS;
    }

    public function describeOrigin(): string
    {
        return $this->origin->describe();
    }

    public function captured(ConnectionEvent $event, string $lane, string $origin = ''): void
    {
        $kept = $this->isOn();
        $this->write([
            'direction' => self::IN,
            'kind' => self::KIND_CAPTURE,
            'type' => $event->type(),
            'record_key' => DeliveryLog::keyLabel($event->key),
            'idempotency_key' => $event->idempotencyKey,
            'origin' => $kept ? ($origin !== '' ? $origin : $this->origin->describe()) : '',
            'outcome' => 'queued',
            'detail' => 'lane ' . $lane,
            'request_body' => $kept ? $this->json($event->key) : null,
        ]);
    }

    public function lost(string $type, string $reason): void
    {
        $this->write([
            'direction' => self::IN,
            'kind' => self::KIND_CAPTURE,
            'type' => $type,
            'origin' => $this->isOn() ? $this->origin->describe() : '',
            'outcome' => self::OUTCOME_LOST,
            'detail' => $reason,
        ]);
    }

    public function delivered(
        HeldEvent $held,
        ConnectionEvent $event,
        Action $action,
        string $result,
        string $detail,
        ?Outcome $outcome,
        ?int $sendMs
    ): void {
        $kept = $this->isOn();
        $requested = $outcome !== null && $outcome->requested;
        $occurredAt = strtotime($event->occurredAt);
        $this->write([
            'direction' => self::OUT,
            'kind' => self::KIND_EVENT,
            'type' => $event->type(),
            'record_key' => DeliveryLog::keyLabel($event->key),
            'idempotency_key' => $event->idempotencyKey,
            'origin' => 'queue ' . $held->lane . ' · attempt ' . ($held->attempts + 1),
            'outcome' => $result,
            'action' => $action->value,
            'http_status' => $outcome?->httpStatus,
            'duration_ms' => $sendMs,
            'lag_seconds' => $requested && $occurredAt !== false ? max(0, time() - $occurredAt) : null,
            'detail' => $detail,
            'request_body' => $kept && $requested ? $this->json($event->toRequestBody($this->settings->connectionId())) : null,
            'response_body' => $kept ? $outcome?->responseBody : null,
        ]);
    }

    /**
     * Counts one item for the health panel and, while recording is on, keeps it as it is. The columns not given take
     * the current mode, environment and reporting website; lag_seconds is counted, not kept.
     *
     * @param array<string, mixed> $row
     */
    public function write(array $row): void
    {
        try {
            $websiteId = isset($row['website_id']) ? (int)$row['website_id'] : $this->settings->reportingWebsiteId();
            $row += [
                'website_id' => $websiteId,
                'mode' => $this->settings->isLive($websiteId) ? Settings::MODE_LIVE : Settings::MODE_DRY_RUN,
                'environment' => $this->settings->environment($websiteId),
            ];
            $lagSeconds = isset($row['lag_seconds']) ? (int)$row['lag_seconds'] : null;
            unset($row['lag_seconds']);
            $this->count($row, $lagSeconds);
            if (!$this->isOn($websiteId)) {
                return;
            }
            foreach (['type', 'record_key', 'idempotency_key', 'origin', 'outcome', 'action'] as $field) {
                if (isset($row[$field])) {
                    $row[$field] = mb_substr((string)$row[$field], 0, self::MAX_SHORT_LENGTH);
                }
            }
            if (isset($row['detail'])) {
                $row['detail'] = mb_substr((string)$row['detail'], 0, self::MAX_DETAIL_LENGTH);
            }
            foreach (['request_body', 'response_body'] as $field) {
                if (isset($row[$field])) {
                    $row[$field] = substr((string)$row[$field], 0, self::MAX_BODY_LENGTH);
                }
            }
            $this->resource->getConnection()->insert($this->resource->getTableName(self::TABLE), $row);
        } catch (Throwable $e) {
            $this->logger->warning('Centraliza Connector could not record traffic.', ['exception_class' => $e::class]);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function count(array $row, ?int $lagSeconds): void
    {
        $kind = (string)($row['kind'] ?? '');
        $outcome = (string)($row['outcome'] ?? '');
        // In dry run an event is "accepted" by the simulated transport: the panel must not show it as delivered.
        if ($kind === self::KIND_EVENT && $outcome === 'accepted' && $row['mode'] === Settings::MODE_DRY_RUN) {
            $outcome = self::OUTCOME_SIMULATED;
        }
        $this->activity->count(
            (string)($row['direction'] ?? ''),
            $kind,
            (string)($row['type'] ?? ''),
            $outcome,
            (string)($row['action'] ?? ''),
            isset($row['duration_ms']) ? (int)$row['duration_ms'] : null,
            $lagSeconds
        );
    }

    /**
     * Deletes what is older than the retention, a batch at a time so no delete holds the table long.
     *
     * @return int rows deleted
     */
    public function deleteExpired(int $batchSize = 1000): int
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $sql = sprintf(
            'DELETE FROM %s WHERE created_at < NOW() - INTERVAL %d HOUR LIMIT %d',
            $connection->quoteIdentifier($table),
            $this->retentionHours(),
            $batchSize
        );
        $deleted = 0;
        do {
            $count = $connection->query($sql)->rowCount();
            $deleted += $count;
        } while ($count === $batchSize);

        return $deleted;
    }

    public function json(mixed $value): string
    {
        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
