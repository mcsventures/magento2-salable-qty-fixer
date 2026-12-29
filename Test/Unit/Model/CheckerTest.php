<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Test\Unit\Model;

use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Mconnect\SalableQtyFixer\Model\Checker;
use Mconnect\SalableQtyFixer\Model\Config;
use Mconnect\SalableQtyFixer\Model\InventoryBridge;
use Mconnect\SalableQtyFixer\Model\ReservationReader;
use Mconnect\SalableQtyFixer\Model\ResourceModel\Issue;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CheckerTest extends TestCase
{
    public function testOrdersThatChangedOrWereNotReadAreLeftOut(): void
    {
        $item = static function (string $increment, string $status): array {
            return ['order_id' => 1, 'order_increment_id' => $increment, 'order_status' => $status,
                'stock_id' => 1, 'sku' => 'A', 'difference' => -1.0];
        };
        $bridge = $this->createMock(InventoryBridge::class);
        $bridge->method('getUnavailableReason')->willReturn('');
        $bridge->method('iterateInconsistencies')->willReturnCallback(static function () use ($item) {
            yield [$item('broken', 'processing'), $item('placed', 'processing')];
            yield [$item('unread', ''), $item('deleted', ''), $item('finished', '')];
        });
        $old = '2026-12-01 00:00:00';
        $reader = $this->createMock(ReservationReader::class);
        $reader->method('getUtcNow')->willReturn('2026-12-02 00:00:00');
        $reader->method('getOrderChanges')->willReturn([
            'broken' => ['state' => 'processing', 'changed_at' => $old],
            'placed' => ['state' => 'processing', 'changed_at' => '2026-12-02 00:00:00'],
            'unread' => ['state' => 'processing', 'changed_at' => $old],
            'finished' => ['state' => 'complete', 'changed_at' => $old],
        ]);
        $issues = $this->createMock(Issue::class);
        $issues->expects($this->once())->method('replaceAll')->with($this->callback(static function (array $rows): bool {
            return array_column($rows, 'order_increment_id') === ['broken', 'deleted', 'finished'];
        }));
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $checker = new Checker(
            $bridge,
            $reader,
            $issues,
            $this->createMock(FlagManager::class),
            $lock,
            $this->createMock(Config::class),
            new NullLogger()
        );
        $summary = $checker->run('cli', 50, 0);
        $this->assertSame(3, $summary['rows']);
        $this->assertSame(2, $summary['changed_during_check']);
    }
}
