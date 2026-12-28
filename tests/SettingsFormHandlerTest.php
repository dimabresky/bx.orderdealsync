<?php

declare(strict_types=1);

use Bx\OrderDealSync\Admin\SettingsFormHandler;
use Bx\OrderDealSync\Config;
use Bx\OrderDealSync\OrderState;

final class SettingsFormHandlerTest
{
    private int $passed = 0;
    private int $failed = 0;

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, string> */
    private array $store = [];

    public function run(): bool
    {
        $this->testSaveGeneralSettings();
        $this->testParseGeneralSettingsUnchecked();
        $this->testSavePipelineConfig();
        $this->testFindDuplicateStageMappings();
        $this->testSaveDeliveryStatusMapping();
        $this->testSavePipelineReturnsDuplicateWarnings();
        $this->testInvalidPipelineKeysIgnored();

        echo sprintf(
            "SettingsFormHandlerTest: %d passed, %d failed\n",
            $this->passed,
            $this->failed
        );

        foreach ($this->errors as $error) {
            echo "  FAIL: {$error}\n";
        }

        return $this->failed === 0;
    }

    private function makeHandler(): SettingsFormHandler
    {
        $this->store = [];

        $config = new Config(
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

        return new SettingsFormHandler($config);
    }

    private function testSaveGeneralSettings(): void
    {
        $handler = $this->makeHandler();
        $config = $handler->getConfig();

        $handler->saveGeneralSettings([
            'order_to_deal' => '1',
            'deal_to_order' => 'on',
            'logging' => 'true',
        ]);

        $this->assertTrue($config->isOrderToDealEnabled(), 'order→deal on');
        $this->assertTrue($config->isDealToOrderEnabled(), 'deal→order on');
        $this->assertTrue($config->isLoggingEnabled(), 'logging on');

        $handler->saveGeneralSettings([]);
        $this->assertTrue(!$config->isOrderToDealEnabled(), 'order→deal off when missing');
        $this->assertTrue(!$config->isDealToOrderEnabled(), 'deal→order off when missing');
        $this->assertTrue(!$config->isLoggingEnabled(), 'logging off when missing');
    }

    private function testParseGeneralSettingsUnchecked(): void
    {
        $handler = $this->makeHandler();
        $parsed = $handler->parseGeneralSettings([
            'order_to_deal' => '0',
            'logging' => 'no',
        ]);

        $this->assertTrue($parsed['order_to_deal'] === false, 'parse order_to_deal 0');
        $this->assertTrue($parsed['deal_to_order'] === false, 'parse deal_to_order missing');
        $this->assertTrue($parsed['logging'] === false, 'parse logging no');
        $this->assertTrue(!array_key_exists('enabled', $parsed), 'global enabled key removed');
    }

    private function testSavePipelineConfig(): void
    {
        $handler = $this->makeHandler();
        $config = $handler->getConfig();

        $warnings = $handler->savePipelineConfig([
            'pipelines' => [
                '0' => [
                    'enabled' => 'Y',
                    'mapping' => [
                        'status:N' => 'NEW',
                        'state:PAYED_Y' => 'PREPAYMENT_INVOICE',
                        'status:F' => '',
                        'state:CANCELED_Y' => 'LOSE',
                    ],
                ],
                1 => [
                    'enabled' => '',
                    'mapping' => [
                        'status:P' => 'C1:WON',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($warnings === [], 'no duplicate warnings');
        $this->assertTrue($config->isPipelineEnabled(0), 'pipeline 0 enabled');
        $this->assertTrue(!$config->isPipelineEnabled(1), 'pipeline 1 disabled');

        $map0 = $config->getPipelineMapping(0);
        $this->assertTrue(($map0[OrderState::statusKey('N')] ?? null) === 'NEW', 'status N mapped');
        $this->assertTrue(($map0[OrderState::KEY_PAYED_Y] ?? null) === 'PREPAYMENT_INVOICE', 'PAYED mapped');
        $this->assertTrue(($map0[OrderState::KEY_CANCELED_Y] ?? null) === 'LOSE', 'CANCELED mapped');
        $this->assertTrue(!isset($map0[OrderState::statusKey('F')]), 'empty stage dropped');

        $map1 = $config->getPipelineMapping(1);
        $this->assertTrue(($map1[OrderState::statusKey('P')] ?? null) === 'C1:WON', 'pipeline 1 mapping kept');
    }

    private function testFindDuplicateStageMappings(): void
    {
        $handler = $this->makeHandler();

        $duplicates = $handler->findDuplicateStageMappings([
            OrderState::statusKey('N') => 'NEW',
            OrderState::statusKey('P') => 'NEW',
            OrderState::KEY_PAYED_Y => 'PREPAYMENT_INVOICE',
            OrderState::KEY_CANCELED_Y => 'LOSE',
            OrderState::statusKey('F') => '',
        ]);

        $this->assertTrue(isset($duplicates['NEW']), 'NEW has duplicates');
        $this->assertTrue(count($duplicates['NEW']) === 2, 'two keys map to NEW');
        $this->assertTrue(!isset($duplicates['PREPAYMENT_INVOICE']), 'unique stages omitted');
        $this->assertTrue(!isset($duplicates['LOSE']), 'unique lose omitted');

        // Delivery status + order status + system state all point at one stage.
        $duplicates = $handler->findDuplicateStageMappings([
            OrderState::statusKey('N') => 'SHIP',
            OrderState::deliveryStatusKey('DF') => 'SHIP',
            OrderState::KEY_PAYED_Y => 'SHIP',
        ]);
        $this->assertTrue(isset($duplicates['SHIP']), 'SHIP has cross-type duplicates');
        $this->assertTrue(count($duplicates['SHIP']) === 3, 'three keys map to SHIP');
    }

    private function testSaveDeliveryStatusMapping(): void
    {
        $handler = $this->makeHandler();
        $config = $handler->getConfig();

        $handler->savePipelineConfig([
            'pipelines' => [
                0 => [
                    'enabled' => 'Y',
                    'mapping' => [
                        'delivery_status:dn' => 'SHIPPING',
                        'status:N' => 'NEW',
                    ],
                ],
            ],
        ]);

        $map = $config->getPipelineMapping(0);
        $this->assertTrue(
            ($map[OrderState::deliveryStatusKey('DN')] ?? null) === 'SHIPPING',
            'delivery status mapping saved and normalized'
        );
        $this->assertTrue(($map[OrderState::statusKey('N')] ?? null) === 'NEW', 'order status still saved');
    }

    private function testSavePipelineReturnsDuplicateWarnings(): void
    {
        $handler = $this->makeHandler();

        $warnings = $handler->savePipelineConfig([
            'pipelines' => [
                0 => [
                    'enabled' => 'Y',
                    'mapping' => [
                        'status:N' => 'SAME',
                        'state:PAYED_Y' => 'SAME',
                        'status:F' => 'OTHER',
                    ],
                ],
            ],
        ]);

        $this->assertTrue(isset($warnings[0]['SAME']), 'warning for SAME stage');
        $this->assertTrue(count($warnings[0]['SAME']) === 2, 'two keys in warning');
        $this->assertTrue(!isset($warnings[0]['OTHER']), 'unique OTHER not warned');
    }

    private function testInvalidPipelineKeysIgnored(): void
    {
        $handler = $this->makeHandler();
        $config = $handler->getConfig();

        $handler->savePipelineConfig([
            'pipelines' => [
                'abc' => [
                    'enabled' => 'Y',
                    'mapping' => ['status:N' => 'NEW'],
                ],
                '2' => 'not-an-array',
            ],
        ]);

        $this->assertTrue(!$config->isPipelineEnabled(2), 'invalid pipeline payload ignored');
        $this->assertTrue($config->getPipelineMapping(2) === [], 'no mapping for invalid payload');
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
}
