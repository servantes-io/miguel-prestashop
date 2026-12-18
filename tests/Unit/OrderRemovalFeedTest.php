<?php

namespace Tests\Unit;

use Configuration;
use Db;
use Miguel;
use Miguel\Utils\MiguelSettings;
use Order;
use Product;
use Tests\Unit\Utility\DatabaseTestCase;

/**
 * The change feed Miguel pulls (`orders` resource): each order says whether Miguel must remove it.
 */
class OrderRemovalFeedTest extends DatabaseTestCase
{
    private const SINCE = '2020-01-01T00:00:00+00:00';

    protected function setUp(): void
    {
        parent::setUp();
        error_reporting(E_ALL ^ E_WARNING ^ E_DEPRECATED);
        include dirname(__DIR__, 2) . '/src/sql/install.php';
        Configuration::deleteByName(MiguelSettings::REMOVING_ORDER_STATES_KEY);
    }

    /**
     * @param array<string,array{0:int,1:int,2?:float}> $lines reference => [quantity, refunded, refunded amount (the whole line's when every piece is refunded)]
     */
    private function order($state, array $lines = ['9788024271101' => [1, 0]])
    {
        $order = $this->entityCreator->createOrder();
        $order->reference = 'FEED' . mt_rand(1000, 9999);
        $order->current_state = (int) $state;
        $order->save();

        foreach ($lines as $reference => $line) {
            list($quantity, $refunded) = $line;
            $product = new Product();
            $product->name = 'Test product';
            $product->reference = $reference;
            $product->save();

            $detail = $this->entityCreator->createOrderDetail($order, $product);
            $detail->product_quantity = $quantity;
            $detail->product_quantity_refunded = $refunded;
            $detail->total_refunded_tax_incl = isset($line[2]) ? $line[2] : ($refunded >= $quantity ? $detail->total_price_tax_incl : 0);
            $detail->save();
        }

        return $order;
    }

    private function markOutbound(Order $order)
    {
        Db::getInstance()->insert('miguel_outbound_order', [
            'idempotency_key' => 'feed-' . (int) $order->id,
            'id_order' => (int) $order->id,
            'finalized' => 1,
        ]);
    }

    private function setDateUpd(Order $order, $date)
    {
        Db::getInstance()->update('orders', ['date_upd' => $date], '`id_order` = ' . (int) $order->id);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function feedEntry(Order $order, $since = self::SINCE)
    {
        foreach ((new Miguel())->getUpdatedOrders($since) as $entry) {
            if ((int) $entry['id'] === (int) $order->id) {
                return $entry;
            }
        }

        return null;
    }

    private function state($name)
    {
        return (int) Configuration::get($name);
    }

    public function testPaidOrderIsNotDeleted()
    {
        $entry = $this->feedEntry($this->order($this->state('PS_OS_PAYMENT')));

        $this->assertNotNull($entry);
        $this->assertFalse($entry['deleted']);
    }

    public function testCancelledOrderIsDeleted()
    {
        $entry = $this->feedEntry($this->order($this->state('PS_OS_CANCELED')));

        $this->assertNotNull($entry);
        $this->assertTrue($entry['deleted']);
    }

    public function testRefundedStateIsDeleted()
    {
        $entry = $this->feedEntry($this->order($this->state('PS_OS_REFUND')));

        $this->assertTrue($entry['deleted']);
    }

    public function testOrderWithEveryLineRefundedIsDeletedAndKeepsItsProducts()
    {
        $entry = $this->feedEntry($this->order($this->state('PS_OS_PAYMENT'), ['9788024271101' => [1, 1]]));

        $this->assertNotNull($entry, 'a removed order must stay in the feed though no line is left');
        $this->assertTrue($entry['deleted']);
        // An older Miguel ignores `deleted` and reads the order as before.
        $this->assertSame(['9788024271101'], array_column($entry['products'], 'code'));
    }

    /**
     * An older Miguel ignores `deleted` and re-creates an order its push removed; sent unpaid, it is never processed
     * (Miguel processes only paid orders by default), so the reader does not get the books back.
     */
    public function testRemovedOrderIsSentUnpaidThoughItWasPaid()
    {
        $refunded = $this->order($this->state('PS_OS_REFUND'));
        $slipped = $this->order($this->state('PS_OS_PAYMENT'), ['9788024271101' => [1, 1]]);
        foreach ([$refunded, $slipped] as $order) {
            Db::getInstance()->insert('order_history', [
                'id_order' => (int) $order->id,
                'id_order_state' => $this->state('PS_OS_PAYMENT'),
                'id_employee' => 0,
                'date_add' => date('Y-m-d H:i:s'),
            ]);
            $this->assertTrue((bool) (new Order($order->id))->hasBeenPaid(), 'the fixture must look paid');
        }

        $this->assertFalse($this->feedEntry($refunded)['paid']);
        $this->assertFalse($this->feedEntry($slipped)['paid']);
    }

    public function testRefundedLineIsLeftOut()
    {
        $entry = $this->feedEntry($this->order($this->state('PS_OS_PAYMENT'), [
            '9788024271101' => [1, 1],
            '9788024271102' => [1, 0],
        ]));

        $this->assertFalse($entry['deleted']);
        $this->assertSame(['9788024271102'], array_column($entry['products'], 'code'));
        $this->assertSame(['9788024271101'], $entry['refunded_products']);
    }

    public function testOrderWithoutRefundsListsNoRefundedProducts()
    {
        $entry = $this->feedEntry($this->order($this->state('PS_OS_PAYMENT'), [
            '9788024271101' => [2, 1],
            '9788024271102' => [1, 0],
        ]));

        $this->assertSame([], $entry['refunded_products'], 'a line refunded in part is still the customer\'s');
    }

    public function testLineRefundedForPartOfItsPriceIsNotListedAsRefunded()
    {
        $entry = $this->feedEntry($this->order($this->state('PS_OS_PAYMENT'), [
            '9788024271101' => [1, 1, 0.5],
        ]));

        $this->assertFalse($entry['deleted']);
        $this->assertSame(['9788024271101'], array_column($entry['products'], 'code'));
        $this->assertSame([], $entry['refunded_products']);
    }

    /**
     * Miguel does not take an app order back from the feed, so a line refunded in full reaches it only as
     * `refunded_products`.
     */
    public function testAppOrderWithALineRefundedInFullIsSentWithItsRefundedProducts()
    {
        $order = $this->order($this->state('PS_OS_PAYMENT'), [
            '9788024271101' => [1, 1],
            '9788024271102' => [1, 0],
        ]);
        $this->markOutbound($order);

        $entry = $this->feedEntry($order);

        $this->assertNotNull($entry);
        $this->assertFalse($entry['deleted']);
        $this->assertSame(['9788024271101'], $entry['refunded_products']);
    }

    public function testAppOrderWithALineRefundedInPartIsLeftOut()
    {
        $order = $this->order($this->state('PS_OS_PAYMENT'), [
            '9788024271101' => [2, 1],
            '9788024271102' => [1, 0],
        ]);
        $this->markOutbound($order);

        $this->assertNull($this->feedEntry($order));
    }

    /** A product on two lines stays the customer's while one of them is not refunded. */
    public function testProductStillOnAnotherLineIsNotListedAsRefunded()
    {
        $order = $this->order($this->state('PS_OS_PAYMENT'), ['9788024271101' => [1, 1]]);
        $product = new Product();
        $product->name = 'Same product';
        $product->reference = '9788024271101';
        $product->save();
        $kept = $this->entityCreator->createOrderDetail($order, $product);
        $kept->product_quantity = 1;
        $kept->product_quantity_refunded = 0;
        $kept->save();

        $this->assertSame([], $this->feedEntry($order)['refunded_products']);
    }

    public function testAppOrderIsLeftOutUnlessRemoved()
    {
        $paid = $this->order($this->state('PS_OS_PAYMENT'));
        $this->markOutbound($paid);
        $cancelled = $this->order($this->state('PS_OS_CANCELED'));
        $this->markOutbound($cancelled);

        $this->assertNull($this->feedEntry($paid), 'Miguel created it; sending it back would duplicate it');
        $entry = $this->feedEntry($cancelled);
        $this->assertNotNull($entry, 'cancelled in the shop, Miguel must remove it');
        $this->assertTrue($entry['deleted']);
    }

    public function testCreditSlipCountsAsAChange()
    {
        $order = $this->order($this->state('PS_OS_PAYMENT'), ['9788024271101' => [1, 1]]);
        $this->setDateUpd($order, '2021-01-01 10:00:00');
        Db::getInstance()->insert('order_slip', [
            'id_customer' => (int) $order->id_customer,
            'id_order' => (int) $order->id,
            'conversion_rate' => 1,
            'date_add' => '2021-06-01 12:00:00',
            'date_upd' => '2021-06-01 12:00:00',
        ]);

        $entry = $this->feedEntry($order, '2021-03-01T00:00:00+00:00');

        $this->assertNotNull($entry, 'the refund came after the order last changed');
        $this->assertTrue($entry['deleted']);
        $this->assertSame(date(DATE_ISO8601, strtotime('2021-06-01 12:00:00')), $entry['update_date']);
    }

    public function testCancelledOrderWithoutMiguelProductsIsLeftOut()
    {
        $this->assertNull($this->feedEntry($this->order($this->state('PS_OS_CANCELED'), ['' => [1, 0]])),
            'Miguel never had the order');
    }
}
