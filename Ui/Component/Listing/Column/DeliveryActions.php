<?php

declare(strict_types=1);

namespace Centraliza\Connector\Ui\Component\Listing\Column;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * "See details" on each row of the sync history, opening its metadata and, with the "See bodies" permission, the body
 * sent and the answer received (from the traffic log, when it was recorded).
 */
class DeliveryActions extends Column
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
                    'href' => $this->urlBuilder->getUrl('centraliza_connector/delivery/view', ['id' => $item['log_id']]),
                    'label' => __('See details'),
                ],
            ];
        }

        return $dataSource;
    }
}
