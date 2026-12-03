<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Controller\Adminhtml\Check;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Mconnect\SalableQtyFixer\Model\Compensator;

/**
 * POST only, needs the Create Compensations role resource; the backend form key check runs before execute().
 */
class Compensate extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Mconnect_SalableQtyFixer::compensate';

    /** @var Compensator */
    private $compensator;

    public function __construct(Context $context, Compensator $compensator)
    {
        parent::__construct($context);
        $this->compensator = $compensator;
    }

    public function execute(): ResultInterface
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('*/*/index');
        $ids = $this->getRequest()->getParam('issue_ids');
        if (!is_array($ids) || !$ids) {
            $this->messageManager->addErrorMessage(__('Select at least one row.'));
            return $redirect;
        }
        $user = $this->_auth->getUser();
        $username = $user ? (string)$user->getUserName() : 'unknown';

        $ok = 0;
        foreach ($this->compensator->compensate($ids, $username) as $result) {
            if ($result['ok']) {
                $ok++;
                $this->messageManager->addSuccessMessage($result['message']);
            } else {
                $this->messageManager->addErrorMessage($result['message']);
            }
        }
        if ($ok > 0) {
            $this->messageManager->addNoticeMessage(
                __('%1 compensations created. Salable Quantity in the product grid uses them at once. If a product still shows out of stock on the storefront, reindex inventory and refresh the page cache.', $ok)
            );
        }
        return $redirect;
    }
}
