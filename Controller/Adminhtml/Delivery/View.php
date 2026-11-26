<?php

declare(strict_types=1);

namespace Centraliza\Connector\Controller\Adminhtml\Delivery;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

/**
 * One request of the sync history: its metadata and, when the traffic log captured it and the viewer has the bodies
 * permission, the body sent and the answer received.
 */
class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Centraliza_Connector::deliveries';

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        $page = $this->pageFactory->create();
        if (!$page instanceof Page) {
            throw new \LogicException('The admin page result was expected.');
        }
        $page->setActiveMenu('Centraliza_Connector::centraliza_deliveries');
        $page->getConfig()->getTitle()->prepend((string)__('Sync request #%1', (int)$this->getRequest()->getParam('id')));

        return $page;
    }
}
