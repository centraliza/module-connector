<?php

declare(strict_types=1);

namespace Centraliza\Connector\Model\Config\Source;

use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Magento\Framework\Data\OptionSourceInterface;

class TrafficKind implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => TrafficLog::KIND_CAPTURE, 'label' => __('Change captured')],
            ['value' => TrafficLog::KIND_EVENT, 'label' => __('Entity event')],
            ['value' => TrafficLog::KIND_MESSAGE, 'label' => __('WhatsApp message')],
            ['value' => TrafficLog::KIND_API, 'label' => __('Query')],
            ['value' => TrafficLog::KIND_CALLBACK, 'label' => __('Delivery callback')],
            ['value' => TrafficLog::KIND_CART_LINK, 'label' => __('Cart link')],
        ];
    }
}
