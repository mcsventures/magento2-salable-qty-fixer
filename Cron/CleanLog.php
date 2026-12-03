<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Cron;

use Mconnect\SalableQtyFixer\Model\Config;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue as IssueResource;
use Psr\Log\LoggerInterface;

class CleanLog
{
    /** @var Config */
    private $config;

    /** @var IssueResource */
    private $resource;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(Config $config, IssueResource $resource, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->resource = $resource;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }
        try {
            $beforeUtc = gmdate('Y-m-d H:i:s', time() - $this->config->getRetentionDays() * 86400);
            $deleted = $this->resource->deleteLogOlderThan($beforeUtc);
            if ($deleted > 0) {
                $this->logger->info('Old compensation log rows removed', ['rows' => $deleted, 'before_utc' => $beforeUtc]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Compensation log cleanup failed: ' . $e->getMessage());
        }
    }
}
