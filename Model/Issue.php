<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Model;

use Magento\Framework\Model\AbstractModel;

class Issue extends AbstractModel
{
    public const STATUS_OPEN = 0;
    public const STATUS_COMPENSATED = 1;

    protected function _construct()
    {
        $this->_init(ResourceModel\Issue::class);
    }
}
