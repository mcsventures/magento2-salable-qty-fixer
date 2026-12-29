<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Model;

use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue as IssueResource;
use Psr\Log\LoggerInterface;

/**
 * Runs the core reservation check and saves the result as the current snapshot.
 * Read-only towards inventory: it never writes to inventory_reservation.
 */
class Checker
{
    public const FLAG_CODE = 'mconnect_salable_qty_last_run';
    public const MAX_ROWS = 5000;
    public const LOCK_NAME = 'mconnect_salable_qty_check';

    /** Order statuses the core treats as final (GetCompleteOrderStateList). */
    private const FINAL_STATUSES = ['complete', 'closed', 'canceled'];

    /** @var InventoryBridge */
    private $bridge;

    /** @var ReservationReader */
    private $reader;

    /** @var IssueResource */
    private $issueResource;

    /** @var FlagManager */
    private $flagManager;

    /** @var LockManagerInterface */
    private $lockManager;

    /** @var Config */
    private $config;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        InventoryBridge $bridge,
        ReservationReader $reader,
        IssueResource $issueResource,
        FlagManager $flagManager,
        LockManagerInterface $lockManager,
        Config $config,
        LoggerInterface $logger
    ) {
        $this->bridge = $bridge;
        $this->reader = $reader;
        $this->issueResource = $issueResource;
        $this->flagManager = $flagManager;
        $this->lockManager = $lockManager;
        $this->config = $config;
        $this->logger = $logger;
    }

    /**
     * @param string $trigger admin, cron or cli
     * @param int|null $bunchSize null = configured value
     * @param int|null $timeLimit seconds, 0 = none, null = configured value
     * @return array<string, mixed> summary (same structure as getLastRun())
     * @throws \RuntimeException when MSI is missing or another check is running
     */
    public function run(string $trigger, ?int $bunchSize = null, ?int $timeLimit = null): array
    {
        $reason = $this->bridge->getUnavailableReason();
        if ($reason !== '') {
            throw new \RuntimeException($reason);
        }
        if (!$this->lockManager->lock(self::LOCK_NAME, 0)) {
            throw new \RuntimeException((string)__('Another salable quantity check is running. Try again later.'));
        }
        try {
            return $this->doRun(
                $trigger,
                $bunchSize !== null && $bunchSize > 0 ? $bunchSize : $this->config->getBunchSize(),
                $timeLimit !== null ? max(0, $timeLimit) : $this->config->getTimeLimit()
            );
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLastRun(): ?array
    {
        $data = $this->flagManager->getFlagData(self::FLAG_CODE);
        return is_array($data) ? $data : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function doRun(string $trigger, int $bunchSize, int $timeLimit): array
    {
        $start = microtime(true);
        $startedAt = $this->reader->getUtcNow();
        $rows = [];
        $partial = false;
        $truncated = false;
        $total = 0;

        foreach ($this->bridge->iterateInconsistencies($bunchSize) as $batch) {
            foreach ($batch as $item) {
                $total++;
                if (count($rows) >= self::MAX_ROWS) {
                    $truncated = true;
                    continue;
                }
                $rows[] = $this->buildRow($item, $startedAt);
            }
            if ($timeLimit > 0 && (microtime(true) - $start) > $timeLimit) {
                $partial = true;
                break;
            }
        }

        $found = count($rows);
        $rows = $this->withoutChangedOrders($rows, $startedAt);
        $changed = $found - count($rows);
        $total -= $changed;

        $this->issueResource->replaceAll($rows);

        $orders = [];
        foreach ($rows as $row) {
            $orders[$row['order_increment_id'] . '-' . $row['stock_id']] = true;
        }
        $summary = [
            'started_at' => $startedAt,
            'finished_at' => gmdate('Y-m-d H:i:s'),
            'seconds' => round(microtime(true) - $start, 1),
            'trigger' => $trigger,
            'rows' => $total,
            'saved_rows' => count($rows),
            'orders' => count($orders),
            'changed_during_check' => $changed,
            'partial' => $partial,
            'truncated' => $truncated,
            'bunch_size' => $bunchSize,
        ];
        $this->flagManager->saveFlag(self::FLAG_CODE, $summary);
        $this->logger->info('Salable quantity check finished', $summary);
        return $summary;
    }

    /**
     * The core detector loads all reservations once and the orders page by page. An order placed, shipped or
     * canceled in between looks wrong although it is fine, and an order leaving the open states moves the next
     * pages, so an untouched open order can be missed (it then has no status). Both kinds are left out.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function withoutChangedOrders(array $rows, string $startedAt): array
    {
        $read = [];
        foreach ($rows as $row) {
            if ($row['order_status'] !== '') {
                $read[$row['order_increment_id']] = true;
            }
        }
        $orders = $this->reader->getOrderChanges(array_column($rows, 'order_increment_id'));
        return array_values(array_filter($rows, static function (array $row) use ($read, $orders, $startedAt): bool {
            $order = $orders[$row['order_increment_id']] ?? null;
            if ($order === null) {
                return true;
            }
            if ($order['changed_at'] >= $startedAt) {
                return false;
            }
            return isset($read[$row['order_increment_id']])
                || in_array($order['state'], self::FINAL_STATUSES, true);
        }));
    }

    /**
     * @param array<string, mixed> $item row from InventoryBridge::iterateInconsistencies()
     * @return array<string, mixed>
     */
    private function buildRow(array $item, string $detectedAt): array
    {
        $difference = round((float)$item['difference'], 4);
        $reserved = $this->reader->getOrderReservationSum(
            (int)$item['stock_id'],
            (string)$item['sku'],
            (string)$item['order_increment_id'],
            (int)$item['order_id']
        );
        $status = (string)$item['order_status'];
        return [
            'order_id' => $item['order_id'] > 0 ? (int)$item['order_id'] : null,
            'order_increment_id' => substr((string)$item['order_increment_id'], 0, 50),
            'order_status' => substr($status, 0, 32),
            'order_is_final' => in_array($status, self::FINAL_STATUSES, true) ? 1 : 0,
            'stock_id' => (int)$item['stock_id'],
            'sku' => substr((string)$item['sku'], 0, 64),
            'expected_qty' => round($reserved - $difference, 4),
            'reserved_qty' => $reserved,
            'difference' => $difference,
            'compensation_qty' => -$difference,
            'status' => Issue::STATUS_OPEN,
            'detected_at' => $detectedAt,
        ];
    }
}
