<?php

declare(strict_types=1);

use Bx\OrderDealSync\BindingResolver;
use Bx\OrderDealSync\Config;
use Bx\OrderDealSync\Logger;
use Bx\OrderDealSync\OrderState;
use Bx\OrderDealSync\SyncGuard;
use Bx\OrderDealSync\SyncService;

/**
 * Unit tests for SyncService with injectable gateways (no Bitrix runtime).
 */
final class SyncServiceTest
{
    private int $passed = 0;
    private int $failed = 0;

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, string> */
    private array $store = [];

    /** @var array<int, int> orderId => dealId */
    private array $orderToDeal = [];

    /** @var array<int, list<int>> dealId => orderIds */
    private array $dealToOrders = [];

    /** @var array<int, array{STAGE_ID: string, CATEGORY_ID: int}> */
    private array $deals = [];

    /**
     * @var array<int, array{
     *     STATUS_ID: string,
     *     PAYED: string,
     *     CANCELED: string,
     *     shipment_status?: string|null,
     *     has_non_system_shipment?: bool,
     *     payments?: list<array{paid?: bool}>
     * }>
     */
    private array $orders = [];

    /** @var list<array{dealId: int, stageId: string}> */
    private array $dealUpdates = [];

    /** @var list<array{orderId: int, stateKey: string}> */
    private array $orderUpdates = [];

    /** @var array<int, bool> dealId => fail next update */
    private array $failDealUpdates = [];

    /** @var array<int, bool> orderId => fail next update */
    private array $failOrderUpdates = [];

    private string $logFile = '';

    public function run(): bool
    {
        SyncGuard::reset();

        $this->testOrderToDealStatusChange();
        $this->testOrderToDealPayedWithoutStatus();
        $this->testOrderToDealCanceledWithoutStatus();
        $this->testOrderToDealPriorityCanceledOverPayedOverStatus();
        $this->testOrderToDealFallbackWhenHigherPriorityUnmapped();
        $this->testOrderToDealDeliveryStatusChange();
        $this->testOrderToDealPriorityDeliveryOverOrderStatus();
        $this->testOrderToDealPriorityCanceledOverDelivery();
        $this->testShipmentToDealStatusChange();
        $this->testShipmentToDealIgnoresSystemShipment();
        $this->testShipmentToDealNoOpWhenUnchanged();
        $this->testOrderToDealNoOpWhenAlreadyOnTargetStage();
        $this->testOrderToDealNoOpWhenOldValuesUnchanged();
        $this->testOrderToDealDisabledFlags();
        $this->testOrderToDealUnboundOrder();
        $this->testOrderToDealSyncGuardBlocks();

        $this->testDealToOrderStageToStatus();
        $this->testDealToOrderStageToPayed();
        $this->testDealToOrderStageToCanceled();
        $this->testDealToOrderStageToDeliveryStatus();
        $this->testDealToOrderDeliveryMissingShipmentSkips();
        $this->testDealToOrderDeliveryNoOpWhenAlreadyMatches();
        $this->testDealToOrderMultipleLinkedOrders();
        $this->testDealToOrderNoOpWhenAlreadyInTargetState();
        $this->testDealToOrderUnchangedStageSkips();
        $this->testDealToOrderSyncGuardBlocks();
        $this->testDealToOrderRecursionGuardDuringSave();
        $this->testErrorLoggingOnFailedDealUpdate();
        $this->testErrorLoggingOnFailedOrderSave();

        SyncGuard::reset();
        @unlink($this->logFile);

        echo sprintf("SyncServiceTest: %d passed, %d failed\n", $this->passed, $this->failed);
        foreach ($this->errors as $error) {
            echo "  FAIL: {$error}\n";
        }

        return $this->failed === 0;
    }

    // -------------------------------------------------------------------------
    // Order → Deal
    // -------------------------------------------------------------------------

    private function testOrderToDealStatusChange(): void
    {
        $service = $this->makeService([
            'status:N' => 'NEW',
            'status:P' => 'PREPAYMENT_INVOICE',
            'state:PAYED_Y' => 'PREPAYMENT_INVOICE',
            'state:CANCELED_Y' => 'LOSE',
        ]);

        $this->deals[10] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[1] = 10;

        $order = $this->fakeOrder(1, ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $service->syncOrderToDeal($order, ['STATUS_ID' => 'N']);

        $this->assertSame(1, count($this->dealUpdates), 'status change updates deal once');
        $this->assertSame(10, $this->dealUpdates[0]['dealId'] ?? null, 'status change targets deal 10');
        $this->assertSame('PREPAYMENT_INVOICE', $this->dealUpdates[0]['stageId'] ?? null, 'status P → PREPAYMENT_INVOICE');
        $this->assertSame('PREPAYMENT_INVOICE', $this->deals[10]['STAGE_ID'], 'deal stage persisted');
    }

    private function testOrderToDealPayedWithoutStatus(): void
    {
        $service = $this->makeService([
            'status:N' => 'NEW',
            'state:PAYED_Y' => 'WON',
        ]);

        $this->deals[20] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[2] = 20;

        // 1C scenario: PAYED=Y without STATUS_ID change
        $order = $this->fakeOrder(2, ['STATUS_ID' => 'N', 'PAYED' => 'Y', 'CANCELED' => 'N']);
        $service->syncOrderToDeal($order, ['PAYED' => 'N']);

        $this->assertSame(1, count($this->dealUpdates), 'PAYED=Y updates deal');
        $this->assertSame('WON', $this->dealUpdates[0]['stageId'] ?? null, 'PAYED=Y → WON');
    }

    private function testOrderToDealCanceledWithoutStatus(): void
    {
        $service = $this->makeService([
            'status:N' => 'NEW',
            'state:CANCELED_Y' => 'LOSE',
        ]);

        $this->deals[30] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[3] = 30;

        $order = $this->fakeOrder(3, ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'Y']);
        $service->syncOrderToDeal($order, ['CANCELED' => 'N']);

        $this->assertSame(1, count($this->dealUpdates), 'CANCELED=Y updates deal');
        $this->assertSame('LOSE', $this->dealUpdates[0]['stageId'] ?? null, 'CANCELED=Y → LOSE');
    }

    private function testOrderToDealPriorityCanceledOverPayedOverStatus(): void
    {
        $service = $this->makeService([
            'status:F' => 'WON',
            'state:PAYED_Y' => 'PREPAYMENT_INVOICE',
            'state:CANCELED_Y' => 'LOSE',
        ]);

        $this->deals[40] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[4] = 40;

        $order = $this->fakeOrder(4, ['STATUS_ID' => 'F', 'PAYED' => 'Y', 'CANCELED' => 'Y']);
        $service->syncOrderToDeal($order, [
            'STATUS_ID' => 'N',
            'PAYED' => 'N',
            'CANCELED' => 'N',
        ]);

        $this->assertSame(1, count($this->dealUpdates), 'priority picks one stage');
        $this->assertSame('LOSE', $this->dealUpdates[0]['stageId'] ?? null, 'CANCELED_Y wins over PAYED_Y and STATUS');
    }

    private function testOrderToDealFallbackWhenHigherPriorityUnmapped(): void
    {
        // CANCELED_Y not mapped → fall through to PAYED_Y
        $service = $this->makeService([
            'status:P' => 'EXECUTING',
            'state:PAYED_Y' => 'WON',
        ]);

        $this->deals[50] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[5] = 50;

        $order = $this->fakeOrder(5, ['STATUS_ID' => 'P', 'PAYED' => 'Y', 'CANCELED' => 'Y']);
        $service->syncOrderToDeal($order, [
            'STATUS_ID' => 'N',
            'PAYED' => 'N',
            'CANCELED' => 'N',
        ]);

        $this->assertSame(1, count($this->dealUpdates), 'fallback updates deal');
        $this->assertSame('WON', $this->dealUpdates[0]['stageId'] ?? null, 'falls back to PAYED_Y when CANCELED unmapped');

        // Reset and map only STATUS — both system states unmapped
        $this->resetRuntime();
        $service = $this->makeService([
            'status:P' => 'EXECUTING',
        ]);
        $this->deals[51] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[51] = 51;

        $order = $this->fakeOrder(51, ['STATUS_ID' => 'P', 'PAYED' => 'Y', 'CANCELED' => 'Y']);
        $service->syncOrderToDeal($order, [
            'STATUS_ID' => 'N',
            'PAYED' => 'N',
            'CANCELED' => 'N',
        ]);

        $this->assertSame(1, count($this->dealUpdates), 'status fallback updates deal');
        $this->assertSame('EXECUTING', $this->dealUpdates[0]['stageId'] ?? null, 'falls back to STATUS when system states unmapped');
    }

    private function testOrderToDealDeliveryStatusChange(): void
    {
        $service = $this->makeService([
            'status:N' => 'NEW',
            'delivery_status:DF' => 'SHIPPING',
        ]);

        $this->deals[55] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[55] = 55;

        $order = $this->fakeOrder(55, ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $service->syncOrderToDeal($order, ['_delivery_status_changed' => 'DF']);

        $this->assertSame(1, count($this->dealUpdates), 'delivery status change updates deal');
        $this->assertSame('SHIPPING', $this->dealUpdates[0]['stageId'] ?? null, 'delivery DF → SHIPPING');
    }

    private function testOrderToDealPriorityDeliveryOverOrderStatus(): void
    {
        $service = $this->makeService([
            'status:P' => 'EXECUTING',
            'delivery_status:DF' => 'SHIPPING',
        ]);

        $this->deals[56] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[56] = 56;

        $order = $this->fakeOrder(56, ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $service->syncOrderToDeal($order, [
            'STATUS_ID' => 'N',
            '_delivery_status_changed' => 'DF',
        ]);

        $this->assertSame(1, count($this->dealUpdates), 'priority picks one stage');
        $this->assertSame('SHIPPING', $this->dealUpdates[0]['stageId'] ?? null, 'delivery wins over order status');
    }

    private function testOrderToDealPriorityCanceledOverDelivery(): void
    {
        $service = $this->makeService([
            'delivery_status:DF' => 'SHIPPING',
            'state:CANCELED_Y' => 'LOSE',
        ]);

        $this->deals[57] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[57] = 57;

        $order = $this->fakeOrder(57, ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'Y']);
        $service->syncOrderToDeal($order, [
            'CANCELED' => 'N',
            '_delivery_status_changed' => 'DF',
        ]);

        $this->assertSame(1, count($this->dealUpdates), 'canceled + delivery → one update');
        $this->assertSame('LOSE', $this->dealUpdates[0]['stageId'] ?? null, 'CANCELED wins over delivery');
    }

    private function testShipmentToDealStatusChange(): void
    {
        $service = $this->makeService([
            'delivery_status:DF' => 'SHIPPING',
        ]);

        $this->deals[58] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[58] = 58;

        $order = $this->fakeOrder(58, ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $shipment = $this->fakeShipment('DF', false, $order);
        $service->syncShipmentToDeal($shipment, ['STATUS_ID' => 'DN']);

        $this->assertSame(1, count($this->dealUpdates), 'shipment STATUS_ID change updates deal');
        $this->assertSame('SHIPPING', $this->dealUpdates[0]['stageId'] ?? null, 'shipment DF → SHIPPING');
    }

    private function testShipmentToDealIgnoresSystemShipment(): void
    {
        $service = $this->makeService([
            'delivery_status:DF' => 'SHIPPING',
        ]);

        $this->deals[59] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[59] = 59;

        $order = $this->fakeOrder(59, ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $shipment = $this->fakeShipment('DF', true, $order);
        $service->syncShipmentToDeal($shipment, ['STATUS_ID' => 'DN']);

        $this->assertSame(0, count($this->dealUpdates), 'system shipment ignored');
    }

    private function testShipmentToDealNoOpWhenUnchanged(): void
    {
        $service = $this->makeService([
            'delivery_status:DF' => 'SHIPPING',
        ]);

        $this->deals[591] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[591] = 591;

        $order = $this->fakeOrder(591, ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $shipment = $this->fakeShipment('DF', false, $order);
        $service->syncShipmentToDeal($shipment, ['STATUS_ID' => 'DF']);

        $this->assertSame(0, count($this->dealUpdates), 'unchanged shipment STATUS_ID skips');
    }

    private function testOrderToDealNoOpWhenAlreadyOnTargetStage(): void
    {
        $service = $this->makeService([
            'status:P' => 'PREPAYMENT_INVOICE',
        ]);

        $this->deals[60] = ['STAGE_ID' => 'PREPAYMENT_INVOICE', 'CATEGORY_ID' => 0];
        $this->orderToDeal[6] = 60;

        $order = $this->fakeOrder(6, ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $service->syncOrderToDeal($order, ['STATUS_ID' => 'N']);

        $this->assertSame(0, count($this->dealUpdates), 'no-op when deal already on target stage');
    }

    private function testOrderToDealNoOpWhenOldValuesUnchanged(): void
    {
        $service = $this->makeService([
            'status:P' => 'PREPAYMENT_INVOICE',
            'state:PAYED_Y' => 'WON',
            'state:CANCELED_Y' => 'LOSE',
        ]);

        $this->deals[61] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[61] = 61;

        // VALUES present but old === current → not a real change
        $order = $this->fakeOrder(61, ['STATUS_ID' => 'P', 'PAYED' => 'Y', 'CANCELED' => 'Y']);
        $service->syncOrderToDeal($order, [
            'STATUS_ID' => 'P',
            'PAYED' => 'Y',
            'CANCELED' => 'Y',
        ]);

        $this->assertSame(0, count($this->dealUpdates), 'no-op when oldValues match current fields');
    }

    private function testOrderToDealDisabledFlags(): void
    {
        // Direction disabled
        $service = $this->makeService(
            ['status:P' => 'WON'],
            orderToDeal: false
        );
        $this->deals[71] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[71] = 71;
        $order = $this->fakeOrder(71, ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $service->syncOrderToDeal($order, ['STATUS_ID' => 'N']);
        $this->assertSame(0, count($this->dealUpdates), 'order→deal direction disabled skips');

        // Pipeline disabled
        $this->resetRuntime();
        $service = $this->makeService(
            ['status:P' => 'WON'],
            pipelineEnabled: false
        );
        $this->deals[72] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[72] = 72;
        $order = $this->fakeOrder(72, ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $service->syncOrderToDeal($order, ['STATUS_ID' => 'N']);
        $this->assertSame(0, count($this->dealUpdates), 'pipeline disabled skips order→deal');
    }

    private function testOrderToDealUnboundOrder(): void
    {
        $service = $this->makeService(['status:P' => 'WON']);
        $this->deals[80] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        // no binding for order 8

        $order = $this->fakeOrder(8, ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $service->syncOrderToDeal($order, ['STATUS_ID' => 'N']);

        $this->assertSame(0, count($this->dealUpdates), 'unbound order skips sync');
    }

    private function testOrderToDealSyncGuardBlocks(): void
    {
        $service = $this->makeService(['status:P' => 'WON']);
        $this->deals[90] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[9] = 90;

        SyncGuard::enter();
        try {
            $order = $this->fakeOrder(9, ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N']);
            $service->syncOrderToDeal($order, ['STATUS_ID' => 'N']);
        } finally {
            SyncGuard::leave();
        }

        $this->assertSame(0, count($this->dealUpdates), 'SyncGuard active blocks order→deal');
    }

    // -------------------------------------------------------------------------
    // Deal → Order
    // -------------------------------------------------------------------------

    private function testDealToOrderStageToStatus(): void
    {
        $service = $this->makeService([
            'status:P' => 'PREPAYMENT_INVOICE',
            'state:PAYED_Y' => 'WON',
            'state:CANCELED_Y' => 'LOSE',
        ]);

        $this->dealToOrders[100] = [11];
        $this->orders[11] = ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N'];

        $service->syncDealToOrder(
            100,
            ['STAGE_ID' => 'PREPAYMENT_INVOICE'],
            'NEW',
            0
        );

        $this->assertSame(1, count($this->orderUpdates), 'stage→status updates order once');
        $this->assertSame(OrderState::statusKey('P'), $this->orderUpdates[0]['stateKey'] ?? null, 'maps to status:P');
        $this->assertSame('P', $this->orders[11]['STATUS_ID'], 'order STATUS_ID updated');
    }

    private function testDealToOrderStageToPayed(): void
    {
        $service = $this->makeService([
            'state:PAYED_Y' => 'WON',
        ]);

        $this->dealToOrders[110] = [12];
        $this->orders[12] = [
            'STATUS_ID' => 'N',
            'PAYED' => 'N',
            'CANCELED' => 'N',
            'payments' => [['paid' => false]],
        ];

        $service->syncDealToOrder(110, ['STAGE_ID' => 'WON'], 'NEW', 0);

        $this->assertSame(1, count($this->orderUpdates), 'stage→PAYED_Y updates order');
        $this->assertSame(OrderState::KEY_PAYED_Y, $this->orderUpdates[0]['stateKey'] ?? null, 'maps to state:PAYED_Y');
        $this->assertSame('Y', $this->orders[12]['PAYED'], 'order marked paid');
    }

    private function testDealToOrderStageToCanceled(): void
    {
        $service = $this->makeService([
            'state:CANCELED_Y' => 'LOSE',
        ]);

        $this->dealToOrders[120] = [13];
        $this->orders[13] = ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N'];

        $service->syncDealToOrder(120, ['STAGE_ID' => 'LOSE'], 'NEW', 0);

        $this->assertSame(1, count($this->orderUpdates), 'stage→CANCELED_Y updates order');
        $this->assertSame(OrderState::KEY_CANCELED_Y, $this->orderUpdates[0]['stateKey'] ?? null, 'maps to state:CANCELED_Y');
        $this->assertSame('Y', $this->orders[13]['CANCELED'], 'order marked canceled');
    }

    private function testDealToOrderStageToDeliveryStatus(): void
    {
        $service = $this->makeService([
            'delivery_status:DF' => 'SHIPPING',
        ]);

        $this->dealToOrders[125] = [125];
        $this->orders[125] = [
            'STATUS_ID' => 'N',
            'PAYED' => 'N',
            'CANCELED' => 'N',
            'shipment_status' => 'DN',
            'has_non_system_shipment' => true,
        ];

        $service->syncDealToOrder(125, ['STAGE_ID' => 'SHIPPING'], 'NEW', 0);

        $this->assertSame(1, count($this->orderUpdates), 'stage→delivery updates order');
        $this->assertSame(
            OrderState::deliveryStatusKey('DF'),
            $this->orderUpdates[0]['stateKey'] ?? null,
            'maps to delivery_status:DF'
        );
        $this->assertSame('DF', $this->orders[125]['shipment_status'] ?? null, 'shipment status updated');
    }

    private function testDealToOrderDeliveryMissingShipmentSkips(): void
    {
        $service = $this->makeService(
            ['delivery_status:DF' => 'SHIPPING'],
            logging: true
        );

        $this->dealToOrders[126] = [126];
        $this->orders[126] = [
            'STATUS_ID' => 'N',
            'PAYED' => 'N',
            'CANCELED' => 'N',
            'shipment_status' => null,
            'has_non_system_shipment' => false,
        ];

        $service->syncDealToOrder(126, ['STAGE_ID' => 'SHIPPING'], 'NEW', 0);

        $this->assertSame(0, count($this->orderUpdates), 'missing shipment skips update');
        $log = (string)@file_get_contents($this->logFile);
        $this->assertTrue(
            str_contains($log, 'no non-system shipment to update'),
            'logs missing non-system shipment'
        );
    }

    private function testDealToOrderDeliveryNoOpWhenAlreadyMatches(): void
    {
        $service = $this->makeService([
            'delivery_status:DF' => 'SHIPPING',
        ]);

        $this->dealToOrders[127] = [127];
        $this->orders[127] = [
            'STATUS_ID' => 'N',
            'PAYED' => 'N',
            'CANCELED' => 'N',
            'shipment_status' => 'DF',
            'has_non_system_shipment' => true,
        ];

        $service->syncDealToOrder(127, ['STAGE_ID' => 'SHIPPING'], 'NEW', 0);
        $this->assertSame(0, count($this->orderUpdates), 'no-op when shipment already DF');
    }

    private function testDealToOrderMultipleLinkedOrders(): void
    {
        $service = $this->makeService([
            'status:F' => 'WON',
        ]);

        $this->dealToOrders[130] = [14, 15];
        $this->orders[14] = ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N'];
        $this->orders[15] = ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N'];

        $service->syncDealToOrder(130, ['STAGE_ID' => 'WON'], 'NEW', 0);

        $this->assertSame(2, count($this->orderUpdates), 'updates every linked order');
        $this->assertSame('F', $this->orders[14]['STATUS_ID'], 'order 14 status set');
        $this->assertSame('F', $this->orders[15]['STATUS_ID'], 'order 15 status set');
    }

    private function testDealToOrderNoOpWhenAlreadyInTargetState(): void
    {
        $service = $this->makeService([
            'status:P' => 'PREPAYMENT_INVOICE',
            'state:PAYED_Y' => 'WON',
            'state:CANCELED_Y' => 'LOSE',
        ]);

        // Already on status
        $this->dealToOrders[140] = [16];
        $this->orders[16] = ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N'];
        $service->syncDealToOrder(140, ['STAGE_ID' => 'PREPAYMENT_INVOICE'], 'NEW', 0);
        $this->assertSame(0, count($this->orderUpdates), 'no-op when STATUS_ID already matches');

        // Already paid
        $this->resetRuntime();
        $service = $this->makeService(['state:PAYED_Y' => 'WON']);
        $this->dealToOrders[141] = [17];
        $this->orders[17] = ['STATUS_ID' => 'N', 'PAYED' => 'Y', 'CANCELED' => 'N'];
        $service->syncDealToOrder(141, ['STAGE_ID' => 'WON'], 'NEW', 0);
        $this->assertSame(0, count($this->orderUpdates), 'no-op when already PAYED=Y');

        // Already canceled
        $this->resetRuntime();
        $service = $this->makeService(['state:CANCELED_Y' => 'LOSE']);
        $this->dealToOrders[142] = [18];
        $this->orders[18] = ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'Y'];
        $service->syncDealToOrder(142, ['STAGE_ID' => 'LOSE'], 'NEW', 0);
        $this->assertSame(0, count($this->orderUpdates), 'no-op when already CANCELED=Y');
    }

    private function testDealToOrderUnchangedStageSkips(): void
    {
        $service = $this->makeService(['status:P' => 'PREPAYMENT_INVOICE']);
        $this->dealToOrders[150] = [19];
        $this->orders[19] = ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N'];

        $service->syncDealToOrder(150, ['STAGE_ID' => 'PREPAYMENT_INVOICE'], 'PREPAYMENT_INVOICE', 0);
        $this->assertSame(0, count($this->orderUpdates), 'unchanged STAGE_ID skips sync');

        $service->syncDealToOrder(150, ['STAGE_ID' => 'PREPAYMENT_INVOICE'], null, 0);
        $this->assertSame(0, count($this->orderUpdates), 'unknown previous STAGE_ID skips sync');
    }

    private function testDealToOrderSyncGuardBlocks(): void
    {
        $service = $this->makeService(['status:P' => 'PREPAYMENT_INVOICE']);
        $this->dealToOrders[160] = [20];
        $this->orders[20] = ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N'];

        SyncGuard::enter();
        try {
            $service->syncDealToOrder(160, ['STAGE_ID' => 'PREPAYMENT_INVOICE'], 'NEW', 0);
        } finally {
            SyncGuard::leave();
        }

        $this->assertSame(0, count($this->orderUpdates), 'SyncGuard active blocks deal→order');
    }

    private function testDealToOrderRecursionGuardDuringSave(): void
    {
        // While order updater runs inside SyncGuard, a nested order→deal must no-op.
        $nestedDealUpdates = 0;

        $config = $this->makeConfig(
            mapping: [
                'status:P' => 'PREPAYMENT_INVOICE',
            ],
            pipelineEnabled: true
        );

        $bindings = new BindingResolver(
            dealIdByOrderId: fn(int $orderId): ?int => $this->orderToDeal[$orderId] ?? null,
            orderIdsByDealId: fn(int $dealId): array => $this->dealToOrders[$dealId] ?? []
        );

        $logger = new Logger($config, $this->ensureLogFile());

        $this->dealToOrders[170] = [21];
        $this->orders[21] = ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N'];
        $this->orderToDeal[21] = 170;
        $this->deals[170] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];

        $service = new SyncService(
            config: $config,
            bindings: $bindings,
            logger: $logger,
            dealReader: fn(int $dealId): ?array => $this->deals[$dealId] ?? null,
            dealUpdater: function (int $dealId, string $stageId) use (&$nestedDealUpdates): array {
                $nestedDealUpdates++;
                $this->deals[$dealId]['STAGE_ID'] = $stageId;
                $this->dealUpdates[] = ['dealId' => $dealId, 'stageId' => $stageId];

                return ['success' => true, 'errors' => []];
            },
            orderReader: fn(int $orderId): ?array => $this->orders[$orderId] ?? null,
            orderUpdater: function (int $orderId, string $stateKey, array $snapshot) use (&$service): array {
                // Simulate Bitrix firing OnSaleOrderSaved during order save while guard is active.
                $this->assertTrue(SyncGuard::isActive(), 'guard active inside order updater');
                $fake = $this->fakeOrder($orderId, [
                    'STATUS_ID' => 'P',
                    'PAYED' => 'N',
                    'CANCELED' => 'N',
                ]);
                $service->syncOrderToDeal($fake, ['STATUS_ID' => 'N']);

                $statusId = OrderState::parseStatusId($stateKey);
                if ($statusId !== null) {
                    $this->orders[$orderId]['STATUS_ID'] = $statusId;
                }
                $this->orderUpdates[] = ['orderId' => $orderId, 'stateKey' => $stateKey];

                return ['success' => true, 'skipped' => false, 'errors' => []];
            }
        );

        $service->syncDealToOrder(170, ['STAGE_ID' => 'PREPAYMENT_INVOICE'], 'NEW', 0);

        $this->assertSame(1, count($this->orderUpdates), 'deal→order applied once');
        $this->assertSame(0, $nestedDealUpdates, 'nested order→deal blocked by SyncGuard during save');
        $this->assertFalse(SyncGuard::isActive(), 'guard restored after deal→order');
    }

    private function testErrorLoggingOnFailedDealUpdate(): void
    {
        $service = $this->makeService(
            ['status:P' => 'WON'],
            logging: true
        );

        $this->deals[180] = ['STAGE_ID' => 'NEW', 'CATEGORY_ID' => 0];
        $this->orderToDeal[22] = 180;
        $this->failDealUpdates[180] = true;

        $order = $this->fakeOrder(22, ['STATUS_ID' => 'P', 'PAYED' => 'N', 'CANCELED' => 'N']);
        $service->syncOrderToDeal($order, ['STATUS_ID' => 'N']);

        $log = (string)@file_get_contents($this->logFile);
        $this->assertTrue(str_contains($log, 'ERROR: syncOrderToDeal: deal update failed'), 'logs deal update failure');
        $this->assertTrue(str_contains($log, 'forced deal failure'), 'logs deal error message');
    }

    private function testErrorLoggingOnFailedOrderSave(): void
    {
        $service = $this->makeService(
            ['status:P' => 'PREPAYMENT_INVOICE'],
            logging: true
        );

        $this->dealToOrders[190] = [23];
        $this->orders[23] = ['STATUS_ID' => 'N', 'PAYED' => 'N', 'CANCELED' => 'N'];
        $this->failOrderUpdates[23] = true;

        $service->syncDealToOrder(190, ['STAGE_ID' => 'PREPAYMENT_INVOICE'], 'NEW', 0);

        $log = (string)@file_get_contents($this->logFile);
        $this->assertTrue(str_contains($log, 'ERROR: syncDealToOrder: order save failed'), 'logs order save failure');
        $this->assertTrue(str_contains($log, 'forced order failure'), 'logs order error message');
    }

    // -------------------------------------------------------------------------
    // Fixtures / helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, string> $mapping
     */
    private function makeService(
        array $mapping,
        bool $orderToDeal = true,
        bool $dealToOrder = true,
        bool $pipelineEnabled = true,
        bool $logging = false
    ): SyncService {
        $this->resetRuntime();

        $config = $this->makeConfig(
            mapping: $mapping,
            orderToDeal: $orderToDeal,
            dealToOrder: $dealToOrder,
            pipelineEnabled: $pipelineEnabled,
            logging: $logging
        );

        $bindings = new BindingResolver(
            dealIdByOrderId: fn(int $orderId): ?int => $this->orderToDeal[$orderId] ?? null,
            orderIdsByDealId: fn(int $dealId): array => $this->dealToOrders[$dealId] ?? []
        );

        $logger = new Logger($config, $this->ensureLogFile());

        return new SyncService(
            config: $config,
            bindings: $bindings,
            logger: $logger,
            dealReader: fn(int $dealId): ?array => $this->deals[$dealId] ?? null,
            dealUpdater: function (int $dealId, string $stageId): array {
                if (!empty($this->failDealUpdates[$dealId])) {
                    unset($this->failDealUpdates[$dealId]);

                    return ['success' => false, 'errors' => ['forced deal failure']];
                }

                if (!isset($this->deals[$dealId])) {
                    return ['success' => false, 'errors' => ['deal missing']];
                }

                $this->deals[$dealId]['STAGE_ID'] = $stageId;
                $this->dealUpdates[] = ['dealId' => $dealId, 'stageId' => $stageId];

                return ['success' => true, 'errors' => []];
            },
            orderReader: fn(int $orderId): ?array => $this->orders[$orderId] ?? null,
            orderUpdater: function (int $orderId, string $stateKey, array $snapshot): array {
                if (!empty($this->failOrderUpdates[$orderId])) {
                    unset($this->failOrderUpdates[$orderId]);

                    return ['success' => false, 'skipped' => false, 'errors' => ['forced order failure']];
                }

                if (!isset($this->orders[$orderId])) {
                    return ['success' => false, 'skipped' => false, 'errors' => ['order missing']];
                }

                if ($stateKey === OrderState::KEY_CANCELED_Y) {
                    $this->orders[$orderId]['CANCELED'] = 'Y';
                } elseif ($stateKey === OrderState::KEY_PAYED_Y) {
                    $this->orders[$orderId]['PAYED'] = 'Y';
                    if (isset($this->orders[$orderId]['payments']) && is_array($this->orders[$orderId]['payments'])) {
                        foreach ($this->orders[$orderId]['payments'] as $i => $payment) {
                            $this->orders[$orderId]['payments'][$i]['paid'] = true;
                        }
                    }
                } else {
                    $deliveryStatusId = OrderState::parseDeliveryStatusId($stateKey);
                    if ($deliveryStatusId !== null) {
                        if (empty($this->orders[$orderId]['has_non_system_shipment'])) {
                            return [
                                'success' => false,
                                'skipped' => true,
                                'errors' => ['No non-system shipment on order'],
                            ];
                        }
                        $this->orders[$orderId]['shipment_status'] = $deliveryStatusId;
                    } else {
                        $statusId = OrderState::parseStatusId($stateKey);
                        if ($statusId === null) {
                            return ['success' => false, 'skipped' => false, 'errors' => ['bad key']];
                        }
                        $this->orders[$orderId]['STATUS_ID'] = $statusId;
                    }
                }

                $this->orderUpdates[] = ['orderId' => $orderId, 'stateKey' => $stateKey];

                return ['success' => true, 'skipped' => false, 'errors' => []];
            }
        );
    }

    /**
     * @param array<string, string> $mapping
     */
    private function makeConfig(
        array $mapping,
        bool $orderToDeal = true,
        bool $dealToOrder = true,
        bool $pipelineEnabled = true,
        bool $logging = false
    ): Config {
        $this->store = [];

        $config = new Config(
            reader: function (string $moduleId, string $name, string $default = '') {
                return $this->store[$moduleId . '|' . $name] ?? $default;
            },
            writer: function (string $moduleId, string $name, string $value): void {
                $this->store[$moduleId . '|' . $name] = $value;
            }
        );

        $config->setOrderToDealEnabled($orderToDeal);
        $config->setDealToOrderEnabled($dealToOrder);
        $config->setLoggingEnabled($logging);
        $config->savePipeline(0, $pipelineEnabled, $mapping);

        return $config;
    }

    private function resetRuntime(): void
    {
        SyncGuard::reset();
        $this->orderToDeal = [];
        $this->dealToOrders = [];
        $this->deals = [];
        $this->orders = [];
        $this->dealUpdates = [];
        $this->orderUpdates = [];
        $this->failDealUpdates = [];
        $this->failOrderUpdates = [];
        if ($this->logFile !== '' && is_file($this->logFile)) {
            @unlink($this->logFile);
        }
    }

    private function ensureLogFile(): string
    {
        if ($this->logFile === '') {
            $this->logFile = sys_get_temp_dir() . '/bx.orderdealsync.syncservice.' . getmypid() . '.log';
        }
        @unlink($this->logFile);

        return $this->logFile;
    }

    /**
     * @param array{STATUS_ID?: string, PAYED?: string, CANCELED?: string} $fields
     */
    private function fakeOrder(int $id, array $fields): object
    {
        return new class ($id, $fields) {
            /** @param array<string, string> $fields */
            public function __construct(
                private int $id,
                private array $fields
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }

            public function getField(string $name): mixed
            {
                return $this->fields[$name] ?? null;
            }
        };
    }

    private function fakeShipment(string $statusId, bool $isSystem, object $order): object
    {
        return new class ($statusId, $isSystem, $order) {
            public function __construct(
                private string $statusId,
                private bool $isSystem,
                private object $order
            ) {
            }

            public function isSystem(): bool
            {
                return $this->isSystem;
            }

            public function getField(string $name): mixed
            {
                return $name === 'STATUS_ID' ? $this->statusId : null;
            }

            public function getOrder(): object
            {
                return $this->order;
            }
        };
    }

    private function assertTrue(bool $cond, string $msg): void
    {
        if ($cond) {
            $this->passed++;
        } else {
            $this->failed++;
            $this->errors[] = $msg;
        }
    }

    private function assertFalse(bool $cond, string $msg): void
    {
        $this->assertTrue(!$cond, $msg);
    }

    private function assertSame(mixed $expected, mixed $actual, string $msg): void
    {
        if ($expected === $actual) {
            $this->passed++;
        } else {
            $this->failed++;
            $this->errors[] = $msg . ' (expected ' . var_export($expected, true)
                . ', got ' . var_export($actual, true) . ')';
        }
    }
}
