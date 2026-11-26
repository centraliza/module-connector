<?php

declare(strict_types=1);

namespace Centraliza\Connector\Block\Adminhtml;

use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

/**
 * Tells on the traffic log whether traffic is being recorded, and for how long it is kept.
 */
class TrafficNotice extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly TrafficLog $traffic,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isRecording(): bool
    {
        return $this->traffic->isOn();
    }

    public function getRetentionHours(): int
    {
        return $this->traffic->retentionHours();
    }

    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'centraliza_connector']);
    }
}
