<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Model;

use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;

/**
 * The only class that touches Magento Inventory (MSI) code.
 *
 * MSI classes are referenced by name and created through the object manager after a class and module check,
 * so the module installs and compiles on stores where the Inventory modules are removed or disabled.
 */
class InventoryBridge
{
    private const DETECTOR = 'Magento\InventoryReservationCli\Model\GetSalableQuantityInconsistencies';
    private const BUILDER = 'Magento\InventoryReservationsApi\Model\ReservationBuilderInterface';
    private const APPENDER = 'Magento\InventoryReservationsApi\Model\AppendReservationsInterface';

    private const MODULES = [
        'Magento_InventoryReservationCli',
        'Magento_InventoryReservations',
        'Magento_InventorySales',
    ];

    /** @var ObjectManagerInterface */
    private $objectManager;

    /** @var ModuleManager */
    private $moduleManager;

    public function __construct(ObjectManagerInterface $objectManager, ModuleManager $moduleManager)
    {
        $this->objectManager = $objectManager;
        $this->moduleManager = $moduleManager;
    }

    public function isAvailable(): bool
    {
        return $this->getUnavailableReason() === '';
    }

    /**
     * Empty string when MSI can be used.
     */
    public function getUnavailableReason(): string
    {
        foreach (self::MODULES as $module) {
            if (!$this->moduleManager->isEnabled($module)) {
                return (string)__(
                    'Magento Inventory (MSI) is not available: module %1 is not installed or disabled.',
                    $module
                );
            }
        }
        foreach ([self::DETECTOR, self::BUILDER, self::APPENDER] as $class) {
            if (!class_exists($class) && !interface_exists($class)) {
                return (string)__('Magento Inventory (MSI) is not available: class %1 was not found.', $class);
            }
        }
        return '';
    }

    /**
     * Runs the core detector and yields one array of rows per batch of orders.
     *
     * Each row: order_id, order_increment_id, order_status, stock_id, sku, difference.
     * difference is the net reservation quantity the core reports; the compensation is minus that value.
     *
     * @param int $bunchSize
     * @return \Generator
     */
    public function iterateInconsistencies(int $bunchSize): \Generator
    {
        $detector = $this->objectManager->create(self::DETECTOR);
        $result = $detector->execute($bunchSize);
        if (!is_iterable($result)) {
            return;
        }
        if (is_array($result)) {
            $result = [$result];
        }
        foreach ($result as $batch) {
            $rows = [];
            foreach ((array)$batch as $inconsistency) {
                if (!is_object($inconsistency) || !method_exists($inconsistency, 'getItems')) {
                    continue;
                }
                $orderId = 0;
                try {
                    $orderId = (int)$inconsistency->getObjectId();
                } catch (\Throwable $e) {
                    $orderId = 0;
                }
                $status = method_exists($inconsistency, 'getOrderStatus')
                    ? (string)$inconsistency->getOrderStatus()
                    : '';
                foreach ((array)$inconsistency->getItems() as $sku => $qty) {
                    $qty = (float)$qty;
                    if (abs($qty) < 0.00005) {
                        continue;
                    }
                    $rows[] = [
                        'order_id' => $orderId,
                        'order_increment_id' => (string)$inconsistency->getOrderIncrementId(),
                        'order_status' => $status,
                        'stock_id' => (int)$inconsistency->getStockId(),
                        'sku' => (string)$sku,
                        'difference' => $qty,
                    ];
                }
            }
            yield $rows;
        }
    }

    /**
     * Saves one compensation reservation with the same metadata the core
     * inventory:reservation:create-compensations command writes.
     *
     * @throws \Exception when MSI refuses to save
     */
    public function appendCompensation(
        string $sku,
        float $quantity,
        int $stockId,
        int $orderId,
        string $orderIncrementId
    ): void {
        $builder = $this->objectManager->create(self::BUILDER);
        $metadata = json_encode([
            'event_type' => 'manual_compensation',
            'object_type' => 'order',
            'object_id' => $orderId,
            'object_increment_id' => $orderIncrementId,
        ]);
        $reservation = $builder
            ->setSku($sku)
            ->setQuantity($quantity)
            ->setStockId($stockId)
            ->setMetadata($metadata === false ? null : $metadata)
            ->build();
        $this->objectManager->get(self::APPENDER)->execute([$reservation]);
    }
}
