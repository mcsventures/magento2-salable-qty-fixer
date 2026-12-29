<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Read-only SQL on inventory_reservation and sales_order.
 */
class ReservationReader
{
    /** @var ResourceConnection */
    private $resource;

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * Sum of the reservations that belong to one order for one SKU and stock.
     *
     * Uses the same matching rule as the core Collector: object_type order and the same increment ID,
     * or the same object_id when the reservation has no increment ID.
     */
    public function getOrderReservationSum(int $stockId, string $sku, string $incrementId, int $orderId): float
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('inventory_reservation'), ['quantity', 'metadata'])
            ->where('stock_id = ?', $stockId)
            ->where('sku = ?', $sku);
        $sum = 0.0;
        foreach ($connection->fetchAll($select) as $row) {
            $metadata = json_decode((string)$row['metadata'], true);
            if (!is_array($metadata) || ($metadata['object_type'] ?? '') !== 'order') {
                continue;
            }
            $rowIncrement = isset($metadata['object_increment_id']) ? (string)$metadata['object_increment_id'] : '';
            $rowObjectId = isset($metadata['object_id']) ? (int)$metadata['object_id'] : 0;
            $matches = $rowIncrement !== ''
                ? $rowIncrement === $incrementId
                : ($orderId > 0 && $rowObjectId === $orderId);
            if ($matches) {
                $sum += (float)$row['quantity'];
            }
        }
        return round($sum, 4);
    }

    public function getMaxReservationId(): int
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('inventory_reservation'), ['max_id' => 'MAX(reservation_id)']);
        return (int)$connection->fetchOne($select);
    }

    /**
     * True when a manual compensation row for this SKU and stock was added after $afterId.
     */
    public function hasReservationAfter(int $afterId, int $stockId, string $sku): bool
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('inventory_reservation'), ['reservation_id'])
            ->where('reservation_id > ?', $afterId)
            ->where('stock_id = ?', $stockId)
            ->where('sku = ?', $sku)
            ->where('metadata LIKE ?', '%"manual_compensation"%')
            ->limit(1);
        return (bool)$connection->fetchOne($select);
    }

    public function getUtcNow(): string
    {
        return (string)$this->resource->getConnection()->fetchOne('SELECT UTC_TIMESTAMP()');
    }

    /**
     * State and last change (order or order item) of the given orders.
     *
     * @param string[] $incrementIds
     * @return array<string, array{state: string, changed_at: string}> keyed by increment ID
     */
    public function getOrderChanges(array $incrementIds): array
    {
        $connection = $this->resource->getConnection();
        $result = [];
        foreach (array_chunk(array_values(array_unique($incrementIds)), 500) as $chunk) {
            $select = $connection->select()
                ->from(['o' => $this->resource->getTableName('sales_order')], [
                    'increment_id' => 'o.increment_id',
                    'state' => 'MAX(o.state)',
                    'changed_at' => 'MAX(GREATEST(o.created_at, o.updated_at, COALESCE(i.updated_at, o.updated_at)))',
                ])
                ->joinLeft(['i' => $this->resource->getTableName('sales_order_item')], 'i.order_id = o.entity_id', [])
                ->where('o.increment_id IN (?)', $chunk)
                ->group('o.increment_id');
            foreach ($connection->fetchAll($select) as $row) {
                $result[(string)$row['increment_id']] = [
                    'state' => (string)$row['state'],
                    'changed_at' => (string)$row['changed_at'],
                ];
            }
        }
        return $result;
    }

    /**
     * Orders with this increment ID: list of ['entity_id' => int, 'status' => string].
     *
     * @return array<int, array<string, mixed>>
     */
    public function findOrdersByIncrementId(string $incrementId): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('sales_order'), ['entity_id', 'status'])
            ->where('increment_id = ?', $incrementId)
            ->limit(2);
        return $connection->fetchAll($select);
    }
}
