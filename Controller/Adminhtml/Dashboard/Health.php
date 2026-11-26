<?php

declare(strict_types=1);

namespace Centraliza\Connector\Controller\Adminhtml\Dashboard;

use Centraliza\Connector\Infra\Health\HealthReport;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The health panel of the dashboard asks this every few seconds: the verdict, the state now and the activity of the
 * chosen range, as JSON. Reads only.
 */
class Health extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Centraliza_Connector::manage';

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly HealthReport $report,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        $result->setHeader('Cache-Control', 'no-store', true);
        try {
            return $result->setData($this->report->build((string)$this->getRequest()->getParam('range', '')));
        } catch (Throwable $e) {
            $this->logger->error('Centraliza Connector could not build its health report.', ['exception' => $e]);

            return $result->setHttpResponseCode(500)->setData(['error' => (string)__('The health of the module could not be read.')]);
        }
    }
}
