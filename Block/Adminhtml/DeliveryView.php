<?php

declare(strict_types=1);

namespace Centraliza\Connector\Block\Adminhtml;

use Centraliza\Connector\Infra\Persistence\DeliveryLog;
use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;

/**
 * One request of the sync history (centraliza_connector_delivery_log). The log keeps the metadata and, kept with the
 * row for 30 days, the body sent and the answer received. Those bodies carry personal data, so they are shown only
 * with the "See bodies" permission. When the traffic log also recorded this request (same idempotency key, same
 * moment), a link offers the whole event chain there.
 */
class DeliveryView extends Template
{
    public const BODIES_RESOURCE = 'Centraliza_Connector::traffic_bodies';

    /** The delivery row and its traffic row are written in the same request; a few seconds isolates this attempt. */
    private const MATCH_WINDOW_SECONDS = 5;

    /** @var array<string, mixed>|false|null false until read */
    private array|false|null $row = false;

    /** @var array<string, mixed>|false|null false until read */
    private array|false|null $traffic = false;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly ResourceConnection $resource,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getRow(): ?array
    {
        if ($this->row === false) {
            $connection = $this->resource->getConnection();
            $row = $connection->fetchRow(
                $connection->select()
                    ->from($this->resource->getTableName(DeliveryLog::TABLE))
                    ->where('log_id = ?', (int)$this->getRequest()->getParam('id'))
            );
            $this->row = $row === false ? null : $row;
        }

        return $this->row;
    }

    /**
     * The event type: stream.verb.
     */
    public function getType(): string
    {
        $row = $this->getRow();

        return $row === null ? '' : trim((string)$row['stream'] . '.' . (string)$row['verb'], '.');
    }

    /**
     * The traffic-log row of this same request, when it was recorded and is still kept.
     *
     * @return array<string, mixed>|null
     */
    public function getTraffic(): ?array
    {
        if ($this->traffic === false) {
            $this->traffic = null;
            $row = $this->getRow();
            if ($row !== null && (string)$row['idempotency_key'] !== '') {
                $connection = $this->resource->getConnection();
                $at = (string)$row['created_at'];
                $found = $connection->fetchRow(
                    $connection->select()
                        ->from($this->resource->getTableName(TrafficLog::TABLE))
                        ->where('idempotency_key = ?', (string)$row['idempotency_key'])
                        ->where('kind = ?', TrafficLog::KIND_EVENT)
                        ->where('created_at >= ?', date('Y-m-d H:i:s', strtotime($at) - self::MATCH_WINDOW_SECONDS))
                        ->where('created_at <= ?', date('Y-m-d H:i:s', strtotime($at) + self::MATCH_WINDOW_SECONDS))
                        ->order(new \Zend_Db_Expr('ABS(TIMESTAMPDIFF(SECOND, created_at, ' . $connection->quote($at) . ')) ASC'))
                        ->limit(1)
                );
                $this->traffic = $found === false ? null : $found;
            }
        }

        return $this->traffic;
    }

    public function canSeeBodies(): bool
    {
        return $this->_authorization->isAllowed(self::BODIES_RESOURCE);
    }

    /**
     * The body sent, kept with this row, indented when it is JSON. Empty when the row has none (nothing was sent, or
     * it was written before the sync history started keeping bodies).
     */
    public function getRequestBody(): string
    {
        $row = $this->getRow();

        return $row === null ? '' : $this->formatBody(isset($row['request_body']) ? (string)$row['request_body'] : null);
    }

    /**
     * The answer received, kept with this row, indented when it is JSON.
     */
    public function getResponseBody(): string
    {
        $row = $this->getRow();

        return $row === null ? '' : $this->formatBody(isset($row['response_body']) ? (string)$row['response_body'] : null);
    }

    /**
     * The body indented when it is JSON, as it came otherwise (a body cut at its limit is no longer JSON).
     */
    public function formatBody(?string $body): string
    {
        if ($body === null || $body === '') {
            return '';
        }
        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return $body;
        }

        return (string)json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function getIndexUrl(): string
    {
        return $this->getUrl('centraliza_connector/delivery/index');
    }

    /**
     * The full traffic detail (with the event chain) of the matching row, or null.
     */
    public function getTrafficViewUrl(): ?string
    {
        $traffic = $this->getTraffic();

        return $traffic === null ? null : $this->getUrl('centraliza_connector/traffic/view', ['id' => (int)$traffic['traffic_id']]);
    }

    /**
     * Date and time to the second, in the admin time zone.
     */
    public function displayTime(?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return $this->_localeDate->formatDateTime($value, \IntlDateFormatter::SHORT, \IntlDateFormatter::MEDIUM);
    }
}
