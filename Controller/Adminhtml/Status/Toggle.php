<?php

declare(strict_types=1);

namespace Brama\Waf\Controller\Adminhtml\Status;

use Brama\Waf\Model\KillSwitch;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * Turns the kill switch on (`on=1`) or off, as brama:disable and brama:enable do. A POST only,
 * with the session's form key, which Magento checks before this runs.
 */
class Toggle extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = KillSwitch::ACL_RESOURCE;

    public function __construct(Context $context, private readonly KillSwitch $killSwitch)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $on = $this->getRequest()->getPost('on') === '1';
        try {
            if ($on) {
                $this->killSwitch->turnOn();
                $this->messageManager->addSuccessMessage(__('The kill switch is on: the engine lets every request through, unchecked, until it is turned off.'));
            } else {
                $this->killSwitch->turnOff();
                $this->messageManager->addSuccessMessage(__('The kill switch is off: the engine checks requests again.'));
            }
        } catch (\RuntimeException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }

        return $this->resultRedirectFactory->create()->setPath('brama/status/index');
    }
}
