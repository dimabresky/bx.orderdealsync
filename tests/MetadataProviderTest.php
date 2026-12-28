<?php

declare(strict_types=1);

use Bx\OrderDealSync\Admin\MetadataProvider;

final class MetadataProviderTest
{
    private int $passed = 0;
    private int $failed = 0;

    /** @var list<string> */
    private array $errors = [];

    public function run(): bool
    {
        $this->testInjectableLoaders();
        $this->testDealStagesReceivesCategoryId();
        $this->testDefaultBitrixLoadersReturnArraysWithoutRuntime();

        echo sprintf(
            "MetadataProviderTest: %d passed, %d failed\n",
            $this->passed,
            $this->failed
        );

        foreach ($this->errors as $error) {
            echo "  FAIL: {$error}\n";
        }

        return $this->failed === 0;
    }

    private function testInjectableLoaders(): void
    {
        $provider = new MetadataProvider(
            orderStatusesLoader: static fn(): array => ['N' => 'Новый', 'F' => 'Выполнен'],
            dealCategoriesLoader: static fn(): array => [0 => 'Общая', 1 => 'Опт'],
            dealStagesLoader: static fn(int $categoryId): array => $categoryId === 1
                ? ['C1:NEW' => 'Новая', 'C1:WON' => 'Успех']
                : ['NEW' => 'Новая', 'WON' => 'Успех'],
            deliveryStatusesLoader: static fn(): array => ['DN' => 'Ожидает', 'DF' => 'Отгружен']
        );

        $statuses = $provider->getOrderStatuses();
        $this->assertTrue($statuses['N'] === 'Новый', 'order status N');
        $this->assertTrue($statuses['F'] === 'Выполнен', 'order status F');

        $delivery = $provider->getDeliveryStatuses();
        $this->assertTrue($delivery['DN'] === 'Ожидает', 'delivery status DN');
        $this->assertTrue($delivery['DF'] === 'Отгружен', 'delivery status DF');

        $categories = $provider->getDealCategories();
        $this->assertTrue($categories[0] === 'Общая', 'category 0');
        $this->assertTrue($categories[1] === 'Опт', 'category 1');

        $stages0 = $provider->getDealStages(0);
        $this->assertTrue($stages0['NEW'] === 'Новая', 'default pipeline stage');

        $stages1 = $provider->getDealStages(1);
        $this->assertTrue($stages1['C1:NEW'] === 'Новая', 'custom pipeline stage');
    }

    private function testDealStagesReceivesCategoryId(): void
    {
        $seen = null;
        $provider = new MetadataProvider(
            orderStatusesLoader: static fn(): array => [],
            dealCategoriesLoader: static fn(): array => [],
            dealStagesLoader: static function (int $categoryId) use (&$seen): array {
                $seen = $categoryId;

                return ['X' => 'Y'];
            }
        );

        $provider->getDealStages(-5);
        $this->assertTrue($seen === 0, 'negative category clamped to 0 by public API via loader arg');

        // Public API passes max(0, id) into the default loader; injected loader receives the clamped value
        // from getDealStages — verify positive id is forwarded as-is.
        $provider->getDealStages(7);
        $this->assertTrue($seen === 7, 'positive category forwarded');
    }

    private function testDefaultBitrixLoadersReturnArraysWithoutRuntime(): void
    {
        $provider = new MetadataProvider();

        $statuses = $provider->getOrderStatuses();
        $delivery = $provider->getDeliveryStatuses();
        $categories = $provider->getDealCategories();
        $stages = $provider->getDealStages(0);

        $this->assertTrue(is_array($statuses), 'statuses array without Bitrix');
        $this->assertTrue(is_array($delivery), 'delivery statuses array without Bitrix');
        $this->assertTrue(is_array($categories), 'categories array without Bitrix');
        $this->assertTrue(is_array($stages), 'stages array without Bitrix');

        // Without Bitrix CRM, default category fallback is category 0.
        $this->assertTrue(isset($categories[0]), 'default category 0 present');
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
