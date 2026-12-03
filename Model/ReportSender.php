<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Model;

use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Framework\Escaper;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Store\Model\Store;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue\CollectionFactory;
use Psr\Log\LoggerInterface;

class ReportSender
{
    public const TEMPLATE_ID = 'mconnect_salable_qty_fixer_report';
    private const MAX_ROWS_IN_EMAIL = 20;

    /** @var TransportBuilder */
    private $transportBuilder;

    /** @var Config */
    private $config;

    /** @var CollectionFactory */
    private $collectionFactory;

    /** @var Escaper */
    private $escaper;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        TransportBuilder $transportBuilder,
        Config $config,
        CollectionFactory $collectionFactory,
        Escaper $escaper,
        LoggerInterface $logger
    ) {
        $this->transportBuilder = $transportBuilder;
        $this->config = $config;
        $this->collectionFactory = $collectionFactory;
        $this->escaper = $escaper;
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $summary from Checker::run()
     */
    public function send(array $summary): bool
    {
        $recipients = $this->config->getRecipients();
        if (!$recipients) {
            $this->logger->warning('No report recipient configured and no General Contact email set');
            return false;
        }

        $collection = $this->collectionFactory->create();
        $collection->setOrder('order_increment_id', 'ASC');
        $collection->setPageSize(self::MAX_ROWS_IN_EMAIL);
        $collection->setCurPage(1);

        $lines = '';
        foreach ($collection as $row) {
            $lines .= '<tr>'
                . '<td>' . $this->escaper->escapeHtml((string)$row->getData('order_increment_id')) . '</td>'
                . '<td>' . $this->escaper->escapeHtml((string)$row->getData('order_status')) . '</td>'
                . '<td>' . (int)$row->getData('stock_id') . '</td>'
                . '<td>' . $this->escaper->escapeHtml((string)$row->getData('sku')) . '</td>'
                . '<td>' . $this->escaper->escapeHtml($this->formatQty((float)$row->getData('compensation_qty'))) . '</td>'
                . '</tr>';
        }

        try {
            $this->transportBuilder
                ->setTemplateIdentifier(self::TEMPLATE_ID)
                ->setTemplateOptions([
                    'area' => FrontNameResolver::AREA_CODE,
                    'store' => Store::DEFAULT_STORE_ID,
                ])
                ->setTemplateVars([
                    'rows' => (string)(int)($summary['rows'] ?? 0),
                    'orders' => (string)(int)($summary['orders'] ?? 0),
                    'checked_at' => (string)($summary['finished_at'] ?? '') . ' UTC',
                    'shown' => (string)min(self::MAX_ROWS_IN_EMAIL, (int)($summary['saved_rows'] ?? 0)),
                    'partial' => !empty($summary['partial']) ? 'yes' : 'no',
                    'table_rows' => $lines,
                ])
                ->setFromByScope($this->config->getSenderIdentity(), Store::DEFAULT_STORE_ID);
            foreach ($recipients as $email) {
                $this->transportBuilder->addTo($email);
            }
            $this->transportBuilder->getTransport()->sendMessage();
            $this->logger->info('Report email sent', ['to' => implode(',', $recipients), 'rows' => $summary['rows'] ?? 0]);
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Report email failed: ' . $e->getMessage());
            return false;
        }
    }

    private function formatQty(float $qty): string
    {
        return sprintf('%+g', round($qty, 4));
    }
}
