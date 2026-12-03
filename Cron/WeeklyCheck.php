<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Cron;

use Mconnect\SalableQtyFixer\Model\Checker;
use Mconnect\SalableQtyFixer\Model\Config;
use Mconnect\SalableQtyFixer\Model\InventoryBridge;
use Mconnect\SalableQtyFixer\Model\ReportSender;
use Psr\Log\LoggerInterface;

class WeeklyCheck
{
    /** @var Config */
    private $config;

    /** @var InventoryBridge */
    private $bridge;

    /** @var Checker */
    private $checker;

    /** @var ReportSender */
    private $reportSender;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        Config $config,
        InventoryBridge $bridge,
        Checker $checker,
        ReportSender $reportSender,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->bridge = $bridge;
        $this->checker = $checker;
        $this->reportSender = $reportSender;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        if (!$this->config->isScheduleEnabled() || !$this->bridge->isAvailable()) {
            return;
        }
        try {
            $summary = $this->checker->run('cron');
            if ((int)$summary['rows'] > 0 && $this->config->isReportEnabled()) {
                $this->reportSender->send($summary);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Weekly salable quantity check failed: ' . $e->getMessage());
        }
    }
}
