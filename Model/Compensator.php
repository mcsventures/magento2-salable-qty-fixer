<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Model;

use Magento\Framework\Lock\LockManagerInterface;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue as IssueResource;
use Psr\Log\LoggerInterface;

/**
 * Creates compensation reservations for selected rows of the last check, after re-checking each row.
 */
class Compensator
{
    public const MAX_CHECK_AGE_SECONDS = 86400;
    public const MAX_ROWS_PER_REQUEST = 200;
    private const LOCK_WAIT_SECONDS = 10;

    /** @var InventoryBridge */
    private $bridge;

    /** @var ReservationReader */
    private $reader;

    /** @var IssueResource */
    private $issueResource;

    /** @var Checker */
    private $checker;

    /** @var Config */
    private $config;

    /** @var LoggerInterface */
    private $logger;

    /** @var LockManagerInterface */
    private $lockManager;

    public function __construct(
        InventoryBridge $bridge,
        ReservationReader $reader,
        IssueResource $issueResource,
        Checker $checker,
        Config $config,
        LoggerInterface $logger,
        LockManagerInterface $lockManager
    ) {
        $this->bridge = $bridge;
        $this->reader = $reader;
        $this->issueResource = $issueResource;
        $this->checker = $checker;
        $this->config = $config;
        $this->logger = $logger;
        $this->lockManager = $lockManager;
    }

    /**
     * Empty string when compensations may be created right now, otherwise the reason.
     */
    public function getBlockReason(): string
    {
        if (!$this->config->isCompensationEnabled()) {
            return (string)__('Creating compensations is switched off in Stores > Configuration > M-Connect Media > Salable Qty Fixer.');
        }
        $reason = $this->bridge->getUnavailableReason();
        if ($reason !== '') {
            return $reason;
        }
        $last = $this->checker->getLastRun();
        if (!$last || empty($last['finished_at'])) {
            return (string)__('Run the check first.');
        }
        if (!empty($last['partial'])) {
            return (string)__('The last check stopped at the time limit. Run a full check (for example with bin/magento mconnect:salable-qty:check) before creating compensations.');
        }
        $age = time() - (int)strtotime($last['finished_at'] . ' UTC');
        if ($age > self::MAX_CHECK_AGE_SECONDS) {
            return (string)__('The last check is older than 24 hours. Run the check again before creating compensations.');
        }
        return '';
    }

    /**
     * @param int[] $issueIds
     * @param string $adminUser
     * @return array<int, array{issue_id:int, ok:bool, message:string}>
     */
    public function compensate(array $issueIds, string $adminUser): array
    {
        $results = [];
        $block = $this->getBlockReason();
        if ($block !== '') {
            return [['issue_id' => 0, 'ok' => false, 'message' => $block]];
        }
        $issueIds = array_slice(array_values(array_unique(array_filter(array_map('intval', $issueIds)))), 0, self::MAX_ROWS_PER_REQUEST);
        if (!$this->lockManager->lock(Checker::LOCK_NAME, self::LOCK_WAIT_SECONDS)) {
            return [[
                'issue_id' => 0,
                'ok' => false,
                'message' => (string)__('A check or another compensation is running. Try again later.'),
            ]];
        }
        try {
            foreach ($this->issueResource->getRowsByIds($issueIds) as $row) {
                $results[] = $this->compensateRow($row, $adminUser);
            }
        } finally {
            $this->lockManager->unlock(Checker::LOCK_NAME);
        }
        return $results;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{issue_id:int, ok:bool, message:string}
     */
    private function compensateRow(array $row, string $adminUser): array
    {
        $issueId = (int)$row['issue_id'];
        $increment = (string)$row['order_increment_id'];
        $sku = (string)$row['sku'];
        $stockId = (int)$row['stock_id'];
        $quantity = round((float)$row['compensation_qty'], 4);
        $label = sprintf('#%s / %s / stock %d', $increment, $sku, $stockId);

        if ((int)$row['status'] !== Issue::STATUS_OPEN) {
            return $this->result($issueId, false, (string)__('%1: already compensated.', $label));
        }
        if (abs($quantity) < 0.00005) {
            return $this->result($issueId, false, (string)__('%1: nothing to compensate.', $label));
        }
        try {
            $orders = $this->reader->findOrdersByIncrementId($increment);
            if (!$orders) {
                return $this->result($issueId, false, (string)__('%1: order no longer exists. Skipped.', $label));
            }
            if (count($orders) > 1) {
                return $this->result($issueId, false, (string)__('%1: more than one order has this number. Skipped, fix it by hand.', $label));
            }
            $orderId = (int)$orders[0]['entity_id'];

            $change = $this->reader->getOrderChanges([$increment])[$increment] ?? null;
            if ($change !== null && $change['changed_at'] >= (string)$row['detected_at']) {
                return $this->result($issueId, false, (string)__('%1: the order changed since the check. Run the check again.', $label));
            }

            $currentSum = $this->reader->getOrderReservationSum($stockId, $sku, $increment, $orderId);
            if (abs($currentSum - round((float)$row['reserved_qty'], 4)) > 0.00005) {
                return $this->result($issueId, false, (string)__('%1: reservations changed since the check. Run the check again.', $label));
            }

            $maxId = $this->reader->getMaxReservationId();
            $this->bridge->appendCompensation($sku, $quantity, $stockId, $orderId, $increment);
            if (!$this->reader->hasReservationAfter($maxId, $stockId, $sku)) {
                return $this->result($issueId, false, (string)__('%1: Magento did not save the reservation. The product may not manage stock, or Decrease Stock When Order is Placed is set to No.', $label));
            }

            $now = gmdate('Y-m-d H:i:s');
            $this->issueResource->markCompensated($issueId, $adminUser, $now);
            $this->issueResource->addLog([
                'order_id' => $orderId,
                'order_increment_id' => $increment,
                'stock_id' => $stockId,
                'sku' => $sku,
                'quantity' => $quantity,
                'admin_user' => substr($adminUser, 0, 255),
                'created_at' => $now,
            ]);
            $this->logger->info('Compensation created', [
                'order' => $increment,
                'sku' => $sku,
                'stock_id' => $stockId,
                'quantity' => $quantity,
                'admin' => $adminUser,
            ]);
            return $this->result($issueId, true, (string)__('%1: compensated by %2.', $label, sprintf('%+g', $quantity)));
        } catch (\Throwable $e) {
            $this->logger->error('Compensation failed: ' . $e->getMessage(), ['order' => $increment, 'sku' => $sku]);
            return $this->result($issueId, false, (string)__('%1: failed: %2', $label, $e->getMessage()));
        }
    }

    /**
     * @return array{issue_id:int, ok:bool, message:string}
     */
    private function result(int $issueId, bool $ok, string $message): array
    {
        return ['issue_id' => $issueId, 'ok' => $ok, 'message' => $message];
    }
}
