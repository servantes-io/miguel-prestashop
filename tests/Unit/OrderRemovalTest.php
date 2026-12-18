<?php

namespace Tests\Unit;

use Configuration;
use Miguel\Utils\MiguelApiCreateOrderRequest;
use Miguel\Utils\MiguelOrderRemoval;
use Miguel\Utils\MiguelSettings;
use Order;
use OrderDetail;
use Product;
use Tests\Unit\Utility\DatabaseTestCase;

class OrderRemovalTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        error_reporting(E_ALL ^ E_WARNING ^ E_DEPRECATED);
        Configuration::deleteByName(MiguelSettings::REMOVING_ORDER_STATES_KEY);
    }

    protected function tearDown(): void
    {
        Configuration::deleteByName(MiguelSettings::REMOVING_ORDER_STATES_KEY);
        parent::tearDown();
    }

    /**
     * @param array<string,array{0:int,1:int,2?:float}> $lines reference => [quantity, refunded, refunded amount (the whole line's when every piece is refunded)]
     *
     * @return Order
     */
    private function orderWithLines(array $lines)
    {
        $order = $this->entityCreator->createOrder();
        $order->reference = 'REMOVAL';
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

    private function codes(Order $order, $includeRefunded = false)
    {
        return array_column(
            MiguelApiCreateOrderRequest::createProductsArray($order, OrderDetail::getList($order->id), $includeRefunded),
            'code'
        );
    }

    public function testDefaultRemovingStatesAreCancelledRefundedAndPaymentError()
    {
        $states = MiguelSettings::getRemovingOrderStates();

        sort($states);
        $expected = [
            (int) Configuration::get('PS_OS_CANCELED'),
            (int) Configuration::get('PS_OS_REFUND'),
            (int) Configuration::get('PS_OS_ERROR'),
        ];
        sort($expected);
        $this->assertSame($expected, $states);
        $this->assertTrue(MiguelOrderRemoval::isRemovingState((int) Configuration::get('PS_OS_REFUND')));
        $this->assertFalse(MiguelOrderRemoval::isRemovingState((int) Configuration::get('PS_OS_PAYMENT')));
    }

    public function testSavedEmptyRemovesNothing()
    {
        MiguelSettings::setRemovingOrderStates([]);

        $this->assertSame([], MiguelSettings::getRemovingOrderStates());
        $this->assertFalse(MiguelOrderRemoval::isRemovingState((int) Configuration::get('PS_OS_CANCELED')));
    }

    public function testSavedEmptySurvivesTheNextRequest()
    {
        MiguelSettings::setRemovingOrderStates([]);
        // The next request reads the configuration from the database, not this request's cache.
        Configuration::clearConfigurationCacheForTesting();
        Configuration::loadConfiguration();

        $this->assertSame([], MiguelSettings::getRemovingOrderStates());
    }

    public function testSavedStatesReplaceTheDefault()
    {
        MiguelSettings::setRemovingOrderStates([42, '7']);

        $this->assertSame([42, 7], MiguelSettings::getRemovingOrderStates());
        $this->assertTrue(MiguelOrderRemoval::isRemovingState(42));
        $this->assertFalse(MiguelOrderRemoval::isRemovingState((int) Configuration::get('PS_OS_CANCELED')));
    }

    public function testSavingTheFormKeepsTheSelectedStates()
    {
        $_POST[MiguelSettings::REMOVING_ORDER_STATES_KEY] = ['7', '42'];
        $this->saveForm();
        $this->assertSame([7, 42], MiguelSettings::getRemovingOrderStates());

        unset($_POST[MiguelSettings::REMOVING_ORDER_STATES_KEY]);
        $this->saveForm();
        $this->assertSame([], MiguelSettings::getRemovingOrderStates(), 'nothing selected means nothing removes an order');
    }

    private function saveForm()
    {
        $module = new class extends \Miguel {
            public function save()
            {
                $this->postProcess();
            }
        };
        $module->save();
    }

    public function testRemovingStateRemovesTheOrder()
    {
        $order = $this->orderWithLines(['9788024271101' => [1, 0]]);

        $this->assertTrue(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_CANCELED')));
        $this->assertFalse(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_PAYMENT')));
    }

    public function testEveryLineRefundedRemovesTheOrder()
    {
        $order = $this->orderWithLines(['9788024271101' => [1, 1]]);

        $this->assertTrue(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_PAYMENT')));
        $this->assertSame([], $this->codes($order));
        $this->assertSame(['9788024271101'], $this->codes($order, true));
    }

    /**
     * PrestaShop 1.7.8 fires actionOrderSlipAdd before it raises product_quantity_refunded; the slip's own lines are
     * already written then.
     */
    public function testLineOnACreditSlipIsRefundedBeforeItsQuantityIsUpdated()
    {
        $order = $this->orderWithLines(['9788024271101' => [1, 0]]);
        $detail = OrderDetail::getList($order->id)[0];
        \Db::getInstance()->insert('order_slip_detail', [
            'id_order_slip' => 999,
            'id_order_detail' => (int) $detail['id_order_detail'],
            'product_quantity' => 1,
            'amount_tax_incl' => 1,
        ]);

        $this->assertTrue(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_PAYMENT')));
    }

    /** PrestaShop's partial refund needs a quantity even when the merchant gives back only part of the price. */
    public function testLineRefundedForPartOfItsPriceIsKept()
    {
        $order = $this->orderWithLines(['9788024271101' => [1, 1, 0.5]]);

        $this->assertFalse(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_PAYMENT')));
        $this->assertSame(['9788024271101'], $this->codes($order));
    }

    public function testCreditSlipForPartOfTheLinesPriceKeepsItBeforeItsQuantityIsUpdated()
    {
        $order = $this->orderWithLines(['9788024271101' => [1, 0]]);
        $detail = OrderDetail::getList($order->id)[0];
        \Db::getInstance()->insert('order_slip_detail', [
            'id_order_slip' => 998,
            'id_order_detail' => (int) $detail['id_order_detail'],
            'product_quantity' => 1,
            'amount_tax_incl' => 0.5,
        ]);

        $this->assertFalse(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_PAYMENT')));
    }

    public function testOneOfTwoLinesRefundedKeepsTheOrderWithoutThatLine()
    {
        $order = $this->orderWithLines(['9788024271101' => [1, 1], '9788024271102' => [1, 0]]);

        $this->assertFalse(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_PAYMENT')));
        $this->assertSame(['9788024271102'], $this->codes($order));
    }

    public function testPartlyRefundedLineIsKeptWhole()
    {
        $order = $this->orderWithLines(['9788024271101' => [2, 1]]);

        $this->assertFalse(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_PAYMENT')));
        $products = MiguelApiCreateOrderRequest::createProductsArray($order, OrderDetail::getList($order->id));
        $this->assertSame(2, $products[0]['quantity']);
    }

    public function testOrderWithoutSendableLinesIsNotRemovedByRefunds()
    {
        $order = $this->orderWithLines(['' => [1, 1]]);

        $this->assertFalse(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_PAYMENT')));
    }

    public function testTwoCreditSlipsEachForHalfOfALineRefundItWhole()
    {
        $order = $this->orderWithLines(['9788024271101' => [2, 0]]);
        $detail = OrderDetail::getList($order->id)[0];
        foreach ([996, 997] as $slip) {
            \Db::getInstance()->insert('order_slip_detail', [
                'id_order_slip' => $slip,
                'id_order_detail' => (int) $detail['id_order_detail'],
                'product_quantity' => 1,
                'amount_tax_incl' => (float) $detail['total_price_tax_incl'] / 2,
            ]);
        }

        $this->assertTrue(MiguelOrderRemoval::isRemoved(
            $order, OrderDetail::getList($order->id), (int) Configuration::get('PS_OS_PAYMENT')));
    }
}
