<?php

namespace Tests\Unit;

use Configuration;
use Db;
use Miguel;
use Miguel\Utils\MiguelErrorReporter;
use Miguel\Utils\MiguelSettings;
use Order;
use Product;
use Tests\Unit\Utility\DatabaseTestCase;
use Tests\Unit\Utility\MiguelStubServer;

/**
 * The module tells Miguel at once when an order is cancelled or refunded: a state change (actionOrderStatusUpdate) or
 * a credit slip (actionOrderSlipAdd) that removes the order sends DELETE /v2/orders/{reference}.
 */
class OrderRemovalPushTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        error_reporting(E_ALL ^ E_WARNING ^ E_DEPRECATED);
        include dirname(__DIR__, 2) . '/src/sql/install.php';
        Configuration::deleteByName(MiguelSettings::REMOVING_ORDER_STATES_KEY);
        MiguelStubServer::reset();
    }

    /**
     * @param array<string,array{0:int,1:int,2?:float}> $lines reference => [quantity, refunded, refunded amount (the whole line's when every piece is refunded)]
     */
    private function order(array $lines = ['9788024271101' => [1, 0]])
    {
        $order = $this->entityCreator->createOrder();
        $order->reference = 'PUSH' . mt_rand(1000, 9999);
        $order->current_state = (int) Configuration::get('PS_OS_PAYMENT');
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
            'idempotency_key' => 'push-' . (int) $order->id,
            'id_order' => (int) $order->id,
            'finalized' => 1,
        ]);
    }

    private function changeState(Order $order, $stateName)
    {
        $state = new \OrderState((int) Configuration::get($stateName));
        (new Miguel())->hookActionOrderStatusUpdate(['id_order' => $order->id, 'newOrderStatus' => $state]);
    }

    private function calls()
    {
        return array_map(function ($request) {
            return $request['method'] . ' ' . $request['uri'];
        }, MiguelStubServer::requests());
    }

    public function testCancelledOrderIsDeleted()
    {
        $order = $this->order();

        $this->changeState($order, 'PS_OS_CANCELED');

        $this->assertSame(['DELETE /v2/orders/' . $order->reference], $this->calls());
    }

    public function testCancelledOrderWithoutMiguelProductsSendsNothing()
    {
        $order = $this->order(['' => [1, 0]]);

        $this->changeState($order, 'PS_OS_CANCELED');
        $this->changeState($order, 'PS_OS_ERROR');

        $this->assertSame([], $this->calls(), 'Miguel never had the order');
    }

    public function testReinstatedOrderIsSentAgain()
    {
        $order = $this->order();
        $order->current_state = (int) Configuration::get('PS_OS_CANCELED');
        $order->save();

        $this->changeState($order, 'PS_OS_PAYMENT');

        $this->assertSame(['POST /v2/orders'], $this->calls(), 'the new state decides, not the saved one');
    }

    public function testPaidOrderIsStillSent()
    {
        $order = $this->order();

        $this->changeState($order, 'PS_OS_PAYMENT');

        $this->assertSame(['POST /v2/orders'], $this->calls());
    }

    public function testCancelledAppOrderIsDeleted()
    {
        $order = $this->order();
        $this->markOutbound($order);

        $this->changeState($order, 'PS_OS_REFUND');

        $this->assertSame(['DELETE /v2/orders/' . $order->reference], $this->calls());
    }

    public function testPaidAppOrderIsNotSentBack()
    {
        $order = $this->order();
        $this->markOutbound($order);

        $this->changeState($order, 'PS_OS_PAYMENT');

        $this->assertSame([], $this->calls());
    }

    public function testCreditSlipRefundingTheLastLineDeletesTheOrder()
    {
        $order = $this->order(['9788024271101' => [1, 1]]);

        (new Miguel())->hookActionOrderSlipAdd(['order' => $order]);

        $this->assertSame(['DELETE /v2/orders/' . $order->reference], $this->calls());
    }

    public function testCreditSlipRefundingOneLineSendsTheRest()
    {
        $order = $this->order(['9788024271101' => [1, 1], '9788024271102' => [1, 0]]);

        (new Miguel())->hookActionOrderSlipAdd(['order' => $order]);

        $requests = MiguelStubServer::requests();
        $this->assertSame(['POST /v2/orders'], $this->calls());
        $body = json_decode($requests[0]['body'], true);
        $this->assertSame(['9788024271102'], array_column($body['items'], 'code'));
    }

    public function testCreditSlipOnAnAppOrderThatKeepsLinesSendsNothing()
    {
        $order = $this->order(['9788024271101' => [1, 1], '9788024271102' => [1, 0]]);
        $this->markOutbound($order);

        (new Miguel())->hookActionOrderSlipAdd(['order' => $order]);

        $this->assertSame([], $this->calls());
    }

    public function testCreditSlipHookIsRegistered()
    {
        $this->assertContains('actionOrderSlipAdd', Miguel::HOOKS);
    }

    public function testUpgradeRegistersTheCreditSlipHook()
    {
        require_once __DIR__ . '/../../upgrade/upgrade-1.6.0.php';
        $module = new class extends Miguel {
            public $registered = [];

            public function registerHook($hook_name, $shop_list = null)
            {
                $this->registered[] = $hook_name;

                return true;
            }
        };

        $this->assertTrue((bool) upgrade_module_1_6_0($module));
        $this->assertSame(['actionOrderSlipAdd'], $module->registered);
    }

    public function testCreditSlipSendsNothingWhileTheModuleIsDisabled()
    {
        $order = $this->order(['9788024271101' => [1, 1]]);
        MiguelSettings::setEnabled(false);

        (new Miguel())->hookActionOrderSlipAdd(['order' => $order]);

        $this->assertSame([], $this->calls());
    }

    public function testCreditSlipSendsNothingDuringMiguelsOwnChange()
    {
        $order = $this->order(['9788024271101' => [1, 1]]);
        $suppress = new \ReflectionProperty(Miguel::class, 'suppressOutboundOrderSync');
        $suppress->setAccessible(true);
        $suppress->setValue(null, true);
        try {
            (new Miguel())->hookActionOrderSlipAdd(['order' => $order]);
        } finally {
            $suppress->setValue(null, false);
        }

        $this->assertSame([], $this->calls());
    }

    public function testFailedDeleteLeavesTheStateChangeAndIsReported()
    {
        Configuration::deleteByName(MiguelErrorReporter::BUFFER_KEY);
        $order = $this->order();
        MiguelStubServer::respond(500, '{"code":"boom"}');

        // No exception reaches the shop: its own state change goes on.
        $this->changeState($order, 'PS_OS_CANCELED');

        $this->assertSame(['DELETE /v2/orders/' . $order->reference], $this->calls());
        $statuses = array_map(function ($entry) {
            return isset($entry['report']['httpStatus']) ? $entry['report']['httpStatus'] : null;
        }, MiguelErrorReporter::getBuffer());
        $this->assertContains(500, $statuses, 'the failed call is buffered for the error report');
    }
}
