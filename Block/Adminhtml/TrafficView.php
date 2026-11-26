<?php

declare(strict_types=1);

namespace Centraliza\Connector\Block\Adminhtml;

use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Centraliza\Connector\Model\Config\Source\TrafficDirection;
use Centraliza\Connector\Model\Config\Source\TrafficKind;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;

/**
 * One row of the traffic log and the chain of its event: the capture, every attempt and what came of it.
 */
class TrafficView extends Template
{
    public const BODIES_RESOURCE = 'Centraliza_Connector::traffic_bodies';

    private const CHAIN_LIMIT = 50;

    /** @var array<string, mixed>|false|null false until read */
    private array|false|null $row = false;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly ResourceConnection $resource,
        private readonly TrafficDirection $directions,
        private readonly TrafficKind $kinds,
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
                    ->from($this->resource->getTableName(TrafficLog::TABLE))
                    ->where('traffic_id = ?', (int)$this->getRequest()->getParam('id'))
            );
            $this->row = $row === false ? null : $row;
        }

        return $this->row;
    }

    /**
     * Every row of the same event, oldest first, without bodies.
     *
     * @return list<array<string, mixed>>
     */
    public function getChain(): array
    {
        $row = $this->getRow();
        if ($row === null || (string)$row['idempotency_key'] === '') {
            return [];
        }
        $connection = $this->resource->getConnection();

        return array_values($connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName(TrafficLog::TABLE), [
                    'traffic_id', 'created_at', 'direction', 'kind', 'type', 'origin', 'outcome', 'action',
                    'http_status', 'duration_ms', 'detail',
                ])
                ->where('idempotency_key = ?', (string)$row['idempotency_key'])
                ->order('traffic_id ASC')
                ->limit(self::CHAIN_LIMIT)
        ));
    }

    public function canSeeBodies(): bool
    {
        return $this->_authorization->isAllowed(self::BODIES_RESOURCE);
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

    public function directionLabel(string $value): string
    {
        return $this->label($this->directions->toOptionArray(), $value);
    }

    public function kindLabel(string $value): string
    {
        return $this->label($this->kinds->toOptionArray(), $value);
    }

    public function getViewUrl(int $trafficId): string
    {
        return $this->getUrl('centraliza_connector/traffic/view', ['id' => $trafficId]);
    }

    public function getLiveUrl(): string
    {
        return $this->getUrl('centraliza_connector/traffic/index');
    }

    /**
     * Date and time to the second, in the admin time zone: the chain of one event happens within seconds.
     */
    public function displayTime(string $value): string
    {
        return $this->_localeDate->formatDateTime($value, \IntlDateFormatter::SHORT, \IntlDateFormatter::MEDIUM);
    }

    /**
     * @param array<int, array{value: string, label: \Magento\Framework\Phrase}> $options
     */
    private function label(array $options, string $value): string
    {
        foreach ($options as $option) {
            if ($option['value'] === $value) {
                return (string)$option['label'];
            }
        }

        return $value;
    }
}
