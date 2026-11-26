<?php

declare(strict_types=1);

namespace Centraliza\Connector\Model\Config\Source;

use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Magento\Framework\Data\OptionSourceInterface;

class TrafficDirection implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => TrafficLog::IN, 'label' => __('↓ In')],
            ['value' => TrafficLog::OUT, 'label' => __('↑ Out')],
        ];
    }
}
