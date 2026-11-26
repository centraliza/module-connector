<?php

declare(strict_types=1);

namespace Centraliza\Connector\Ui\Component\Listing\Column;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * "View" on each row of the traffic log, in a new tab: the grid keeps refreshing, and would take the row away.
 */
class TrafficActions extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource)
    {
        foreach ($dataSource['data']['items'] ?? [] as $index => $item) {
            $dataSource['data']['items'][$index][$this->getData('name')] = [
                'view' => [
                    'href' => $this->urlBuilder->getUrl('centraliza_connector/traffic/view', ['id' => $item['traffic_id']]),
                    'label' => __('See details'),
                    'target' => '_blank',
                ],
            ];
        }

        return $dataSource;
    }
}
