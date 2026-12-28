<?php

declare(strict_types=1);

use Bx\OrderDealSync\OrderState;

final class OrderStateTest
{
    private int $passed = 0;
    private int $failed = 0;

    /** @var list<string> */
    private array $errors = [];

    public function run(): bool
    {
        $this->testKeyFormats();
        $this->testValidation();
        $this->testParsing();
        $this->testNormalize();
        $this->testSystemStates();
        $this->testStatusesFallbackWithoutBitrix();
        $this->testDeliveryStatusKeysDoNotCollideWithOrderStatuses();

        echo sprintf(
            "OrderStateTest: %d passed, %d failed\n",
            $this->passed,
            $this->failed
        );

        foreach ($this->errors as $error) {
            echo "  FAIL: {$error}\n";
        }

        return $this->failed === 0;
    }

    private function testKeyFormats(): void
    {
        $this->assertSame('status:N', OrderState::statusKey('n'), 'statusKey uppercases');
        $this->assertSame('delivery_status:DN', OrderState::deliveryStatusKey('dn'), 'deliveryStatusKey uppercases');
        $this->assertSame('state:PAYED_Y', OrderState::stateKey('payed_y'), 'stateKey uppercases');
        $this->assertSame(OrderState::KEY_PAYED_Y, 'state:PAYED_Y', 'KEY_PAYED_Y constant');
        $this->assertSame(OrderState::KEY_CANCELED_Y, 'state:CANCELED_Y', 'KEY_CANCELED_Y constant');
    }

    private function testValidation(): void
    {
        $this->assertTrue(OrderState::isValidKey('status:N'), 'valid status key');
        $this->assertTrue(OrderState::isValidKey('status:F'), 'valid status F');
        $this->assertTrue(OrderState::isValidKey('delivery_status:DN'), 'valid delivery status');
        $this->assertTrue(OrderState::isValidKey('state:PAYED_Y'), 'valid PAYED_Y');
        $this->assertTrue(OrderState::isValidKey('state:CANCELED_Y'), 'valid CANCELED_Y');
        $this->assertFalse(OrderState::isValidKey('state:UNKNOWN'), 'unknown system state');
        $this->assertFalse(OrderState::isValidKey('status:'), 'empty status code');
        $this->assertFalse(OrderState::isValidKey('delivery_status:'), 'empty delivery code');
        $this->assertFalse(OrderState::isValidKey(''), 'empty key');
        $this->assertFalse(OrderState::isValidKey('foo:bar'), 'unknown prefix');

        $this->assertTrue(OrderState::isStatusKey('status:N'), 'isStatusKey');
        $this->assertFalse(OrderState::isStatusKey('delivery_status:DN'), 'delivery is not order status');
        $this->assertFalse(OrderState::isStatusKey('state:PAYED_Y'), 'PAYED is not status');
        $this->assertTrue(OrderState::isDeliveryStatusKey('delivery_status:DN'), 'isDeliveryStatusKey');
        $this->assertFalse(OrderState::isDeliveryStatusKey('status:N'), 'order status is not delivery');
        $this->assertTrue(OrderState::isSystemStateKey('state:PAYED_Y'), 'isSystemStateKey');
        $this->assertFalse(OrderState::isSystemStateKey('status:N'), 'status is not system state');
        $this->assertFalse(OrderState::isSystemStateKey('delivery_status:DN'), 'delivery is not system state');
    }

    private function testParsing(): void
    {
        $this->assertSame('N', OrderState::parseStatusId('status:N'), 'parseStatusId');
        $this->assertNull(OrderState::parseStatusId('state:PAYED_Y'), 'parseStatusId rejects state');
        $this->assertNull(OrderState::parseStatusId('delivery_status:DN'), 'parseStatusId rejects delivery');
        $this->assertSame('DN', OrderState::parseDeliveryStatusId('delivery_status:DN'), 'parseDeliveryStatusId');
        $this->assertNull(OrderState::parseDeliveryStatusId('status:N'), 'parseDeliveryStatusId rejects status');
        $this->assertSame('PAYED_Y', OrderState::parseStateCode('state:PAYED_Y'), 'parseStateCode PAYED');
        $this->assertSame('CANCELED_Y', OrderState::parseStateCode('state:CANCELED_Y'), 'parseStateCode CANCELED');
        $this->assertNull(OrderState::parseStateCode('status:N'), 'parseStateCode rejects status');
    }

    private function testNormalize(): void
    {
        $this->assertSame('status:N', OrderState::normalizeKey('status:n'), 'normalize status');
        $this->assertSame(
            'delivery_status:DN',
            OrderState::normalizeKey('delivery_status:dn'),
            'normalize delivery status'
        );
        $this->assertSame('state:PAYED_Y', OrderState::normalizeKey('state:payed_y'), 'normalize state');
        $this->assertSame('status:F', OrderState::normalizeKey('F'), 'bare status code');
        $this->assertSame('state:PAYED_Y', OrderState::normalizeKey('PAYED_Y'), 'bare system state code');
        $this->assertNull(OrderState::normalizeKey('state:NOPE'), 'normalize rejects unknown state');
        $this->assertNull(OrderState::normalizeKey(''), 'normalize rejects empty');
        // Bare codes never become delivery_status:* — prefix is required.
        $this->assertSame('status:DN', OrderState::normalizeKey('DN'), 'bare DN → status, not delivery');
    }

    private function testSystemStates(): void
    {
        $states = OrderState::getSystemStates();
        $this->assertTrue(isset($states[OrderState::KEY_PAYED_Y]), 'system map has PAYED_Y');
        $this->assertTrue(isset($states[OrderState::KEY_CANCELED_Y]), 'system map has CANCELED_Y');
        $this->assertSame(
            [OrderState::KEY_CANCELED_Y, OrderState::KEY_PAYED_Y],
            OrderState::SYSTEM_STATE_KEYS,
            'canceled has priority over paid'
        );
        $this->assertSame(
            [OrderState::KEY_CANCELED_Y, OrderState::KEY_PAYED_Y],
            array_keys($states),
            'system states listed canceled then paid'
        );
        $this->assertSame('Оплачен', OrderState::getSystemStateLabel('PAYED_Y'), 'label PAYED');
        $this->assertSame('Отменён', OrderState::getSystemStateLabel('CANCELED_Y'), 'label CANCELED');
        $this->assertNull(OrderState::getSystemStateLabel('X'), 'unknown label');
    }

    private function testStatusesFallbackWithoutBitrix(): void
    {
        $statuses = OrderState::getAvailableOrderStatuses();
        $this->assertTrue(is_array($statuses) && $statuses === [], 'no Bitrix → empty order statuses');

        $delivery = OrderState::getAvailableDeliveryStatuses();
        $this->assertTrue(is_array($delivery) && $delivery === [], 'no Bitrix → empty delivery statuses');

        $all = OrderState::getAllMappableStates();
        $this->assertTrue(isset($all[OrderState::KEY_PAYED_Y]), 'all mappable includes PAYED');
        $this->assertTrue(isset($all[OrderState::KEY_CANCELED_Y]), 'all mappable includes CANCELED');
    }

    private function testDeliveryStatusKeysDoNotCollideWithOrderStatuses(): void
    {
        $orderKey = OrderState::statusKey('DF');
        $deliveryKey = OrderState::deliveryStatusKey('DF');

        $this->assertTrue($orderKey !== $deliveryKey, 'same code → different keys');
        $this->assertTrue(OrderState::isValidKey($orderKey), 'order key valid');
        $this->assertTrue(OrderState::isValidKey($deliveryKey), 'delivery key valid');
        $this->assertTrue(OrderState::isStatusKey($orderKey), 'order key is status');
        $this->assertTrue(OrderState::isDeliveryStatusKey($deliveryKey), 'delivery key is delivery');
        $this->assertSame('DF', OrderState::parseStatusId($orderKey), 'parse order DF');
        $this->assertSame('DF', OrderState::parseDeliveryStatusId($deliveryKey), 'parse delivery DF');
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
            $this->errors[] = $msg . sprintf(' (expected %s, got %s)', var_export($expected, true), var_export($actual, true));
        }
    }

    private function assertNull(mixed $actual, string $msg): void
    {
        $this->assertSame(null, $actual, $msg);
    }
}
