<?php

declare(strict_types=1);

namespace Centraliza\Connector\Controller\Adminhtml\Traffic;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

/**
 * One row of the traffic log: its metadata, the chain of its event and, with "See bodies", what was sent and answered.
 */
class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Centraliza_Connector::traffic';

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
        $page->setActiveMenu('Centraliza_Connector::centraliza_traffic');
        $page->getConfig()->getTitle()->prepend((string)__('Traffic #%1', (int)$this->getRequest()->getParam('id')));

        return $page;
    }
}
