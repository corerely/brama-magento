<?php

declare(strict_types=1);

namespace Brama\Waf\Controller\Adminhtml\Status;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

/** Stores › Brama › Status: the agent's state and the kill switch (Block\Adminhtml\Status). */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Brama_Waf::status';

    public function __construct(Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        $page = $this->pages->create();
        $page->setActiveMenu('Brama_Waf::status');
        $page->getConfig()->getTitle()->prepend(__('Brama'));

        return $page;
    }
}
