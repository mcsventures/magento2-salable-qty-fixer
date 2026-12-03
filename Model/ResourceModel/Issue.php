<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Mconnect\SalableQtyFixer\Model\Issue as IssueModel;

/**
 * mconnect_salable_qty_issue holds only the result of the last check. Every check replaces all rows.
 * Dates are written as UTC strings.
 */
class Issue extends AbstractDb
{
    public const TABLE = 'mconnect_salable_qty_issue';
    public const LOG_TABLE = 'mconnect_salable_qty_compensation';

    protected function _construct()
    {
        $this->_init(self::TABLE, 'issue_id');
    }

    /**
     * Replace the snapshot with new rows in one transaction.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function replaceAll(array $rows): void
    {
        $connection = $this->getConnection();
        $table = $this->getMainTable();
        $connection->beginTransaction();
        try {
            $connection->delete($table);
            foreach (array_chunk($rows, 500) as $chunk) {
                $connection->insertMultiple($table, $chunk);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * @param int[] $ids
     * @return array<int, array<string, mixed>>
     */
    public function getRowsByIds(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $connection = $this->getConnection();
        return $connection->fetchAll(
            $connection->select()->from($this->getMainTable())->where('issue_id IN (?)', $ids)->order('issue_id ASC')
        );
    }

    /**
     * Mark one row compensated. Returns false when the row was no longer open (another admin was faster).
     */
    public function markCompensated(int $issueId, string $adminUser, string $nowUtc): bool
    {
        return (bool)$this->getConnection()->update(
            $this->getMainTable(),
            [
                'status' => IssueModel::STATUS_COMPENSATED,
                'compensated_at' => $nowUtc,
                'compensated_by' => $adminUser,
            ],
            ['issue_id = ?' => $issueId, 'status = ?' => IssueModel::STATUS_OPEN]
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function addLog(array $row): void
    {
        $this->getConnection()->insert($this->getTable(self::LOG_TABLE), $row);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRecentLog(int $limit = 20): array
    {
        $connection = $this->getConnection();
        return $connection->fetchAll(
            $connection->select()
                ->from($this->getTable(self::LOG_TABLE))
                ->order('log_id DESC')
                ->limit($limit)
        );
    }

    /**
     * Delete log rows older than the cutoff in batches. Returns the number of deleted rows.
     */
    public function deleteLogOlderThan(string $beforeUtc, int $batchSize = 1000, int $maxBatches = 1000): int
    {
        $connection = $this->getConnection();
        $table = $this->getTable(self::LOG_TABLE);
        $deleted = 0;
        for ($i = 0; $i < $maxBatches; $i++) {
            $ids = $connection->fetchCol(
                $connection->select()
                    ->from($table, ['log_id'])
                    ->where('created_at < ?', $beforeUtc)
                    ->order('log_id ASC')
                    ->limit($batchSize)
            );
            if (!$ids) {
                break;
            }
            $deleted += (int)$connection->delete($table, ['log_id IN (?)' => $ids]);
            if (count($ids) < $batchSize) {
                break;
            }
        }
        return $deleted;
    }
}
