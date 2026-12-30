<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Console\Command;

use Magento\Framework\Console\Cli;
use Mconnect\SalableQtyFixer\Model\Checker;
use Mconnect\SalableQtyFixer\Model\Config;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue\CollectionFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento mconnect:salable-qty:check [--bunch-size=50] [--time-limit=0]
 *
 * Exit code 0 when nothing was found (or MSI is not available), 2 when rows were found, 1 on error.
 */
class CheckCommand extends Command
{
    public const RETURN_FOUND = 2;
    private const MAX_PRINTED = 200;

    /** @var Checker */
    private $checker;

    /** @var Config */
    private $config;

    /** @var CollectionFactory */
    private $collectionFactory;

    public function __construct(
        Checker $checker,
        Config $config,
        CollectionFactory $collectionFactory,
        ?string $name = null
    ) {
        $this->checker = $checker;
        $this->config = $config;
        $this->collectionFactory = $collectionFactory;
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('mconnect:salable-qty:check')
            ->setDescription('Find reservations that make salable quantity wrong (read-only) and save them for the admin page.')
            ->addOption('bunch-size', 'b', InputOption::VALUE_REQUIRED, 'Orders loaded per batch', '')
            ->addOption('time-limit', 't', InputOption::VALUE_REQUIRED, 'Stop after this many seconds, 0 = no limit', '0');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->config->isEnabled()) {
            $output->writeln('<comment>Salable Qty Fixer is disabled in Stores > Configuration > M-Connect Media > Salable Qty Fixer.</comment>');
            return Cli::RETURN_SUCCESS;
        }
        $bunch = (int)$input->getOption('bunch-size');
        $limit = (int)$input->getOption('time-limit');
        try {
            $summary = $this->checker->run('cli', $bunch > 0 ? $bunch : null, max(0, $limit));
        } catch (\RuntimeException $e) {
            $output->writeln('<comment>' . $e->getMessage() . '</comment>');
            return Cli::RETURN_SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Cli::RETURN_FAILURE;
        }

        if ((int)$summary['rows'] === 0 && !empty($summary['partial'])) {
            $output->writeln(sprintf('<comment>Stopped at the time limit (%.1fs). No reservation problems found so far, but not all orders were checked.</comment>', $summary['seconds']));
            return Cli::RETURN_SUCCESS;
        }
        if ((int)$summary['rows'] === 0) {
            $output->writeln(sprintf('<info>No reservation problems found (%.1fs).</info>', $summary['seconds']));
            return Cli::RETURN_SUCCESS;
        }

        $collection = $this->collectionFactory->create();
        $collection->setOrder('order_increment_id', 'ASC');
        $collection->setPageSize(self::MAX_PRINTED);
        $collection->setCurPage(1);

        $table = new Table($output);
        $table->setHeaders(['Order', 'Status', 'Stock', 'SKU', 'Expected', 'Found', 'Difference', 'Compensation']);
        foreach ($collection as $row) {
            $table->addRow([
                (string)$row->getData('order_increment_id'),
                (string)$row->getData('order_status'),
                (string)$row->getData('stock_id'),
                (string)$row->getData('sku'),
                $this->qty($row->getData('expected_qty')),
                $this->qty($row->getData('reserved_qty')),
                $this->qty($row->getData('difference')),
                $this->qty($row->getData('compensation_qty')),
            ]);
        }
        $table->render();

        $output->writeln(sprintf(
            '%d rows, %d orders, %.1fs.%s%s',
            (int)$summary['rows'],
            (int)$summary['orders'],
            $summary['seconds'],
            !empty($summary['truncated']) ? ' Only the first ' . Checker::MAX_ROWS . ' rows were saved.' : '',
            !empty($summary['partial']) ? ' Stopped at the time limit, the result is partial.' : ''
        ));
        if ((int)$summary['saved_rows'] > self::MAX_PRINTED) {
            $output->writeln('Only the first ' . self::MAX_PRINTED . ' rows are printed. See Catalog > Inventory > Salable Qty Check for all rows.');
        }
        $output->writeln('Nothing was changed. Review and compensate in Catalog > Inventory > Salable Qty Check.');
        return self::RETURN_FOUND;
    }

    /**
     * @param mixed $value
     */
    private function qty($value): string
    {
        return sprintf('%+g', round((float)$value, 4));
    }
}
