<?php

declare(strict_types=1);

use Bx\OrderDealSync\Config;
use Bx\OrderDealSync\OrderState;

final class ConfigTest
{
    private int $passed = 0;
    private int $failed = 0;

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, string> */
    private array $store = [];

    public function run(): bool
    {
        $this->testGlobalFlags();
        $this->testPipelineMappingSanitize();
        $this->testBidirectionalLookup();
        $this->testDeterministicCollision();
        $this->testDeliveryStatusMapping();
        $this->testMultiPipelineIsolation();
        $this->testSystemStatesInMapping();

        echo sprintf(
            "ConfigTest: %d passed, %d failed\n",
            $this->passed,
            $this->failed
        );

        foreach ($this->errors as $error) {
            echo "  FAIL: {$error}\n";
        }

        return $this->failed === 0;
    }

    private function makeConfig(): Config
    {
        $this->store = [];

        return new Config(
            reader: function (string $moduleId, string $name, string $default = '') {
                $key = $moduleId . '|' . $name;

                return $this->store[$key] ?? $default;
            },
            writer: function (string $moduleId, string $name, string $value): void {
                $this->store[$moduleId . '|' . $name] = $value;
            },
            deleter: function (string $moduleId, string $name = ''): void {
                if ($name === '') {
                    foreach (array_keys($this->store) as $key) {
                        if (str_starts_with($key, $moduleId . '|')) {
                            unset($this->store[$key]);
                        }
                    }

                    return;
                }
                unset($this->store[$moduleId . '|' . $name]);
            }
        );
    }

    private function testGlobalFlags(): void
    {
        $config = $this->makeConfig();

        $this->assertFalse($config->isLoggingEnabled(), 'logging default false');
        $this->assertTrue($config->isDealToOrderEnabled(), 'deal→order default true');
        $this->assertTrue($config->isOrderToDealEnabled(), 'order→deal default true');

        $config->setLoggingEnabled(true);
        $config->setDealToOrderEnabled(false);
        $config->setOrderToDealEnabled(false);

        $this->assertTrue($config->isLoggingEnabled(), 'logging set');
        $this->assertFalse($config->isDealToOrderEnabled(), 'deal→order off');
        $this->assertFalse($config->isOrderToDealEnabled(), 'order→deal off');
    }

    private function testPipelineMappingSanitize(): void
    {
        $config = $this->makeConfig();

        $config->setPipelineMapping(0, [
            'status:n' => 'NEW',
            'state:payed_y' => 'PREPAYMENT_INVOICE',
            'state:UNKNOWN' => 'X',          // invalid system state
            'status:F' => '',                 // empty stage dropped
            'status:P' => 'WON!!!',           // invalid stage chars
            'bogus' => 'STAGE',               // bare → status:BOGUS ok actually
            'status:D' => null,               // null dropped
        ]);

        $mapping = $config->getPipelineMapping(0);

        $this->assertSame('NEW', $mapping['status:N'] ?? null, 'normalized status key');
        $this->assertSame('PREPAYMENT_INVOICE', $mapping[OrderState::KEY_PAYED_Y] ?? null, 'normalized PAYED');
        $this->assertFalse(isset($mapping['state:UNKNOWN']), 'unknown state dropped');
        $this->assertFalse(isset($mapping['status:F']), 'empty stage dropped');
        $this->assertFalse(isset($mapping['status:P']), 'bad stage chars dropped');
        $this->assertSame('STAGE', $mapping['status:BOGUS'] ?? null, 'bare code → status');
        $this->assertFalse(isset($mapping['status:D']), 'null stage dropped');
    }

    private function testBidirectionalLookup(): void
    {
        $config = $this->makeConfig();
        $config->savePipeline(1, true, [
            'status:N' => 'C1:NEW',
            'status:P' => 'C1:PREPARATION',
            OrderState::KEY_PAYED_Y => 'C1:PREPAYMENT_INVOICE',
            OrderState::KEY_CANCELED_Y => 'C1:LOSE',
        ]);

        $this->assertTrue($config->isPipelineEnabled(1), 'pipeline enabled');
        $this->assertSame(
            'C1:PREPAYMENT_INVOICE',
            $config->getDealStageForOrderState(1, 'state:PAYED_Y'),
            'order→deal PAYED'
        );
        $this->assertSame(
            'C1:NEW',
            $config->getDealStageForOrderState(1, 'N'),
            'order→deal bare status normalized'
        );
        $this->assertSame(
            OrderState::KEY_CANCELED_Y,
            $config->getOrderStateForDealStage(1, 'C1:LOSE'),
            'deal→order CANCELED'
        );
        $this->assertSame(
            'status:P',
            $config->getOrderStateForDealStage(1, 'C1:PREPARATION'),
            'deal→order status P'
        );
        $this->assertNull($config->getDealStageForOrderState(1, 'status:Z'), 'missing forward');
        $this->assertNull($config->getOrderStateForDealStage(1, 'C1:MISSING'), 'missing reverse');
    }

    private function testDeterministicCollision(): void
    {
        $config = $this->makeConfig();
        // Two statuses and a system state map to the same stage — prefer system state
        $config->setPipelineMapping(2, [
            'status:F' => 'SAME',
            'status:D' => 'SAME',
            OrderState::KEY_PAYED_Y => 'SAME',
        ]);

        $this->assertSame(
            OrderState::KEY_PAYED_Y,
            $config->getOrderStateForDealStage(2, 'SAME'),
            'collision prefers PAYED_Y over statuses'
        );

        $config->setPipelineMapping(2, [
            OrderState::KEY_PAYED_Y => 'SAME',
            OrderState::KEY_CANCELED_Y => 'SAME',
        ]);

        $this->assertSame(
            OrderState::KEY_CANCELED_Y,
            $config->getOrderStateForDealStage(2, 'SAME'),
            'collision prefers CANCELED_Y over PAYED_Y'
        );

        $config->setPipelineMapping(2, [
            'status:F' => 'SAME',
            'status:D' => 'SAME',
        ]);

        $this->assertSame(
            'status:D',
            $config->getOrderStateForDealStage(2, 'SAME'),
            'collision among statuses picks lexicographically smallest'
        );

        // Delivery status preferred over order status when both map to SAME.
        $config->setPipelineMapping(2, [
            'status:F' => 'SAME',
            'delivery_status:DF' => 'SAME',
        ]);
        $this->assertSame(
            'delivery_status:DF',
            $config->getOrderStateForDealStage(2, 'SAME'),
            'collision prefers delivery_status over status'
        );

        // System state still wins over delivery.
        $config->setPipelineMapping(2, [
            'delivery_status:DF' => 'SAME',
            OrderState::KEY_PAYED_Y => 'SAME',
        ]);
        $this->assertSame(
            OrderState::KEY_PAYED_Y,
            $config->getOrderStateForDealStage(2, 'SAME'),
            'collision prefers PAYED_Y over delivery_status'
        );
    }

    private function testDeliveryStatusMapping(): void
    {
        $config = $this->makeConfig();
        $config->savePipeline(0, true, [
            'delivery_status:dn' => 'SHIPPING',
            'status:N' => 'NEW',
        ]);

        $this->assertSame(
            'SHIPPING',
            $config->getDealStageForOrderState(0, 'delivery_status:DN'),
            'forward delivery lookup'
        );
        $this->assertSame(
            'delivery_status:DN',
            $config->getOrderStateForDealStage(0, 'SHIPPING'),
            'reverse delivery lookup'
        );
    }

    private function testMultiPipelineIsolation(): void
    {
        $config = $this->makeConfig();
        $config->savePipeline(0, true, ['status:N' => 'NEW0', OrderState::KEY_PAYED_Y => 'PAY0']);
        $config->savePipeline(5, true, ['status:N' => 'NEW5', OrderState::KEY_CANCELED_Y => 'LOSE5']);

        $this->assertSame('NEW0', $config->getDealStageForOrderState(0, 'status:N'), 'pipeline 0 status');
        $this->assertSame('NEW5', $config->getDealStageForOrderState(5, 'status:N'), 'pipeline 5 status');
        $this->assertSame('PAY0', $config->getDealStageForOrderState(0, OrderState::KEY_PAYED_Y), 'pipeline 0 PAYED');
        $this->assertNull($config->getDealStageForOrderState(5, OrderState::KEY_PAYED_Y), 'pipeline 5 no PAYED');
        $this->assertSame('LOSE5', $config->getDealStageForOrderState(5, OrderState::KEY_CANCELED_Y), 'pipeline 5 CANCELED');
        $this->assertNull($config->getDealStageForOrderState(0, OrderState::KEY_CANCELED_Y), 'pipeline 0 no CANCELED');

        // Disabled pipeline still stores mapping but flag is independent
        $config->setPipelineEnabled(0, false);
        $this->assertFalse($config->isPipelineEnabled(0), 'pipeline 0 disabled');
        $this->assertTrue($config->isPipelineEnabled(5), 'pipeline 5 still enabled');
        $this->assertSame('NEW0', $config->getDealStageForOrderState(0, 'status:N'), 'mapping retained when disabled');
    }

    private function testSystemStatesInMapping(): void
    {
        $config = $this->makeConfig();
        $config->setPipelineMapping(0, [
            OrderState::KEY_PAYED_Y => 'WON',
            OrderState::KEY_CANCELED_Y => 'LOSE',
        ]);

        $this->assertSame('WON', $config->getDealStageForOrderState(0, 'PAYED_Y'), 'bare PAYED_Y');
        $this->assertSame('LOSE', $config->getDealStageForOrderState(0, 'CANCELED_Y'), 'bare CANCELED_Y');
        $this->assertSame(OrderState::KEY_PAYED_Y, $config->getOrderStateForDealStage(0, 'WON'), 'reverse PAYED');
        $this->assertSame(OrderState::KEY_CANCELED_Y, $config->getOrderStateForDealStage(0, 'LOSE'), 'reverse CANCELED');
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
