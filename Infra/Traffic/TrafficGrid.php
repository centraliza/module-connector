<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Traffic;

use Magento\Framework\Data\Collection\Db\FetchStrategyInterface as FetchStrategy;
use Magento\Framework\Data\Collection\EntityFactoryInterface as EntityFactory;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Psr\Log\LoggerInterface as Logger;

/**
 * The rows of the traffic log without their bodies: the grid reloads every few seconds, and a body can be 256 KB.
 * The detail page reads the bodies of one row.
 */
class TrafficGrid extends SearchResult
{
    private const COLUMNS = [
        'traffic_id', 'created_at', 'direction', 'kind', 'type', 'record_key', 'idempotency_key', 'website_id',
        'origin', 'outcome', 'action', 'http_status', 'duration_ms', 'mode', 'environment', 'detail',
    ];

    public function __construct(
        EntityFactory $entityFactory,
        Logger $logger,
        FetchStrategy $fetchStrategy,
        EventManager $eventManager,
        $mainTable = TrafficLog::TABLE,
        $resourceModel = null,
        $identifierName = 'traffic_id',
        $connectionName = null
    ) {
        parent::__construct(
            $entityFactory,
            $logger,
            $fetchStrategy,
            $eventManager,
            $mainTable,
            $resourceModel,
            $identifierName,
            $connectionName
        );
    }

    protected function _initSelect()
    {
        $this->getSelect()->from(['main_table' => $this->getMainTable()], self::COLUMNS);
    }
}
