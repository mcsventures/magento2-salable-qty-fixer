<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\ViewModel;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Mconnect\SalableQtyFixer\Model\Checker;
use Mconnect\SalableQtyFixer\Model\Compensator;
use Mconnect\SalableQtyFixer\Model\Config;
use Mconnect\SalableQtyFixer\Model\InventoryBridge;
use Mconnect\SalableQtyFixer\Model\Issue;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue as IssueResource;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue\Collection;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue\CollectionFactory;

class Check implements ArgumentInterface
{
    public const PAGE_SIZE = 50;

    /** @var CollectionFactory */
    private $collectionFactory;

    /** @var IssueResource */
    private $issueResource;

    /** @var RequestInterface */
    private $request;

    /** @var UrlInterface */
    private $urlBuilder;

    /** @var TimezoneInterface */
    private $timezone;

    /** @var AuthorizationInterface */
    private $authorization;

    /** @var Config */
    private $config;

    /** @var InventoryBridge */
    private $bridge;

    /** @var Checker */
    private $checker;

    /** @var Compensator */
    private $compensator;

    /** @var Collection|null */
    private $collection;

    public function __construct(
        CollectionFactory $collectionFactory,
        IssueResource $issueResource,
        RequestInterface $request,
        UrlInterface $urlBuilder,
        TimezoneInterface $timezone,
        AuthorizationInterface $authorization,
        Config $config,
        InventoryBridge $bridge,
        Checker $checker,
        Compensator $compensator
    ) {
        $this->collectionFactory = $collectionFactory;
        $this->issueResource = $issueResource;
        $this->request = $request;
        $this->urlBuilder = $urlBuilder;
        $this->timezone = $timezone;
        $this->authorization = $authorization;
        $this->config = $config;
        $this->bridge = $bridge;
        $this->checker = $checker;
        $this->compensator = $compensator;
    }

    public function isModuleEnabled(): bool
    {
        return $this->config->isEnabled();
    }

    public function getUnavailableReason(): string
    {
        return $this->bridge->getUnavailableReason();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLastRun(): ?array
    {
        return $this->checker->getLastRun();
    }

    public function canCompensate(): bool
    {
        return $this->authorization->isAllowed('Mconnect_SalableQtyFixer::compensate')
            && $this->compensator->getBlockReason() === '';
    }

    public function getCompensateBlockReason(): string
    {
        if (!$this->authorization->isAllowed('Mconnect_SalableQtyFixer::compensate')) {
            return (string)__('Your admin role cannot create compensations (Catalog > Inventory > Salable Qty Check > Create Compensations).');
        }
        return $this->compensator->getBlockReason();
    }

    public function getRunUrl(): string
    {
        return $this->urlBuilder->getUrl('mconnect_salableqty/check/run');
    }

    public function getCompensateUrl(): string
    {
        return $this->urlBuilder->getUrl('mconnect_salableqty/check/compensate');
    }

    /** '', 'open' or 'final' */
    public function getOrderFilter(): string
    {
        $value = (string)$this->request->getParam('orders', '');
        return in_array($value, ['open', 'final'], true) ? $value : '';
    }

    /** '', '0' or '1' */
    public function getStatusFilter(): string
    {
        $value = (string)$this->request->getParam('status', '0');
        return in_array($value, ['0', '1', 'all'], true) ? ($value === 'all' ? '' : $value) : '0';
    }

    public function getSkuFilter(): string
    {
        return substr(trim((string)$this->request->getParam('sku', '')), 0, 64);
    }

    public function getCurrentPage(): int
    {
        $page = (int)$this->request->getParam('p', 1);
        $last = $this->getLastPage();
        if ($page < 1) {
            return 1;
        }
        return $page > $last ? $last : $page;
    }

    public function getTotal(): int
    {
        return (int)$this->getBaseCollection()->getSize();
    }

    public function getLastPage(): int
    {
        return max(1, (int)ceil($this->getTotal() / self::PAGE_SIZE));
    }

    public function getRows(): Collection
    {
        $collection = $this->getBaseCollection();
        $collection->setPageSize(self::PAGE_SIZE);
        $collection->setCurPage($this->getCurrentPage());
        return $collection;
    }

    /**
     * @param array<string, string|int> $override
     */
    public function getPageUrl(array $override = []): string
    {
        $status = $this->getStatusFilter();
        $params = [
            'p' => $this->getCurrentPage(),
            'orders' => $this->getOrderFilter(),
            'status' => $status === '' ? 'all' : $status,
            'sku' => $this->getSkuFilter(),
        ];
        foreach ($override as $key => $value) {
            $params[$key] = $value;
        }
        $params = array_filter($params, function ($value) {
            return $value !== '' && $value !== null;
        });
        return $this->urlBuilder->getUrl('mconnect_salableqty/check/index', ['_query' => $params]);
    }

    public function getFilterFormUrl(): string
    {
        return $this->urlBuilder->getUrl('mconnect_salableqty/check/index');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRecentLog(): array
    {
        try {
            return $this->issueResource->getRecentLog(20);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function isOpen(int $status): bool
    {
        return $status === Issue::STATUS_OPEN;
    }

    /**
     * @param mixed $value
     */
    public function formatQty($value): string
    {
        return sprintf('%+g', round((float)$value, 4));
    }

    public function formatDate(?string $utc): string
    {
        if (!$utc) {
            return '';
        }
        try {
            return (string)$this->timezone->formatDateTime(
                new \DateTime($utc, new \DateTimeZone('UTC')),
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::MEDIUM
            );
        } catch (\Throwable $e) {
            return $utc . ' UTC';
        }
    }

    private function getBaseCollection(): Collection
    {
        if ($this->collection === null) {
            $collection = $this->collectionFactory->create();
            $orders = $this->getOrderFilter();
            if ($orders !== '') {
                $collection->addFieldToFilter('order_is_final', $orders === 'final' ? 1 : 0);
            }
            $status = $this->getStatusFilter();
            if ($status !== '') {
                $collection->addFieldToFilter('status', (int)$status);
            }
            $sku = $this->getSkuFilter();
            if ($sku !== '') {
                $collection->addFieldToFilter('sku', ['like' => '%' . addcslashes($sku, '%_\\') . '%']);
            }
            $collection->setOrder('order_increment_id', Collection::SORT_ORDER_ASC);
            $collection->addOrder('issue_id', Collection::SORT_ORDER_ASC);
            $this->collection = $collection;
        }
        return $this->collection;
    }
}
