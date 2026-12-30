<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Controller\Adminhtml\Check;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Mconnect\SalableQtyFixer\Model\Checker;
use Mconnect\SalableQtyFixer\Model\Config;

/**
 * POST only; the backend form key check runs before execute().
 */
class Run extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Mconnect_SalableQtyFixer::check';

    /** @var Checker */
    private $checker;

    /** @var Config */
    private $config;

    public function __construct(Context $context, Checker $checker, Config $config)
    {
        parent::__construct($context);
        $this->checker = $checker;
        $this->config = $config;
    }

    public function execute(): ResultInterface
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('*/*/index');
        if (!$this->config->isEnabled()) {
            $this->messageManager->addErrorMessage(__('Salable Qty Fixer is disabled.'));
            return $redirect;
        }
        try {
            $summary = $this->checker->run('admin');
            if ((int)$summary['rows'] === 0 && !empty($summary['partial'])) {
                $this->messageManager->addWarningMessage(
                    __('The check stopped at the time limit after %1 seconds. No reservation problems found so far, but not all orders were checked.', $summary['seconds'])
                );
            } elseif ((int)$summary['rows'] === 0) {
                $this->messageManager->addSuccessMessage(
                    __('Check finished in %1 seconds. No reservation problems found.', $summary['seconds'])
                );
            } else {
                $this->messageManager->addWarningMessage(
                    __('Check finished in %1 seconds. %2 rows in %3 orders need attention.', $summary['seconds'], $summary['rows'], $summary['orders'])
                );
            }
        } catch (\RuntimeException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__('The check failed: %1', $e->getMessage()));
        }
        return $redirect;
    }
}
