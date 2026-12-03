<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Model\ResourceModel\Issue;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Mconnect\SalableQtyFixer\Model\Issue;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue as IssueResource;

class Collection extends AbstractCollection
{
    /**
     * @var string
     */
    protected $_idFieldName = 'issue_id';

    protected function _construct()
    {
        $this->_init(Issue::class, IssueResource::class);
    }
}
