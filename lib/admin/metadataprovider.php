<?php

declare(strict_types=1);

namespace Bx\OrderDealSync\Admin;

/**
 * Loads Bitrix sale order/delivery statuses and CRM deal categories/stages for admin UI.
 *
 * Loaders are injectable so CLI unit tests can run without a Bitrix runtime.
 * When loaders are omitted, Bitrix D7 APIs are used with legacy fallbacks.
 */
final class MetadataProvider
{
    /** @var callable(): array<string, string> */
    private $orderStatusesLoader;

    /** @var callable(): array<string, string> */
    private $deliveryStatusesLoader;

    /** @var callable(): array<int, string> */
    private $dealCategoriesLoader;

    /** @var callable(int): array<string, string> */
    private $dealStagesLoader;

    /**
     * @param callable(): array<string, string>|null $orderStatusesLoader STATUS_ID => name (TYPE = 'O')
     * @param callable(): array<string, string>|null $deliveryStatusesLoader STATUS_ID => name (TYPE = 'D')
     * @param callable(): array<int, string>|null $dealCategoriesLoader CATEGORY_ID => name
     * @param callable(int): array<string, string>|null $dealStagesLoader STAGE_ID => name
     */
    public function __construct(
        ?callable $orderStatusesLoader = null,
        ?callable $dealCategoriesLoader = null,
        ?callable $dealStagesLoader = null,
        ?callable $deliveryStatusesLoader = null
    ) {
        $this->orderStatusesLoader = $orderStatusesLoader ?? [$this, 'loadOrderStatusesFromBitrix'];
        $this->deliveryStatusesLoader = $deliveryStatusesLoader ?? [$this, 'loadDeliveryStatusesFromBitrix'];
        $this->dealCategoriesLoader = $dealCategoriesLoader ?? [$this, 'loadDealCategoriesFromBitrix'];
        $this->dealStagesLoader = $dealStagesLoader ?? [$this, 'loadDealStagesFromBitrix'];
    }

    /**
     * Order statuses (TYPE = 'O') for the current language.
     *
     * @return array<string, string> STATUS_ID => localized name
     */
    public function getOrderStatuses(): array
    {
        /** @var array<string, string> $result */
        $result = ($this->orderStatusesLoader)();

        return $result;
    }

    /**
     * Delivery/shipment statuses (TYPE = 'D') for the current language.
     *
     * @return array<string, string> STATUS_ID => localized name
     */
    public function getDeliveryStatuses(): array
    {
        /** @var array<string, string> $result */
        $result = ($this->deliveryStatusesLoader)();

        return $result;
    }

    /**
     * CRM deal pipelines (categories), including the default category 0 when available.
     *
     * @return array<int, string> CATEGORY_ID => name
     */
    public function getDealCategories(): array
    {
        /** @var array<int, string> $result */
        $result = ($this->dealCategoriesLoader)();

        return $result;
    }

    /**
     * Deal stages for a CRM deal category.
     *
     * @return array<string, string> STAGE_ID => name
     */
    public function getDealStages(int $categoryId): array
    {
        /** @var array<string, string> $result */
        $result = ($this->dealStagesLoader)(max(0, $categoryId));

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function loadOrderStatusesFromBitrix(): array
    {
        return $this->loadSaleStatusesByType('O');
    }

    /**
     * @return array<string, string>
     */
    private function loadDeliveryStatusesFromBitrix(): array
    {
        return $this->loadSaleStatusesByType('D');
    }

    /**
     * @return array<string, string>
     */
    private function loadSaleStatusesByType(string $type): array
    {
        $this->includeModule('sale');

        $langId = defined('LANGUAGE_ID') ? (string)LANGUAGE_ID : 'ru';
        $result = [];

        try {
            if (
                class_exists(\Bitrix\Sale\Internals\StatusTable::class)
                && class_exists(\Bitrix\Sale\Internals\StatusLangTable::class)
            ) {
                $statusRows = \Bitrix\Sale\Internals\StatusTable::getList([
                    'select' => ['ID'],
                    'filter' => ['=TYPE' => $type],
                    'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
                ]);

                $ids = [];
                while ($row = $statusRows->fetch()) {
                    $ids[] = (string)$row['ID'];
                }

                if ($ids === []) {
                    return [];
                }

                $names = [];
                $langRows = \Bitrix\Sale\Internals\StatusLangTable::getList([
                    'select' => ['STATUS_ID', 'NAME', 'LID'],
                    'filter' => [
                        '@STATUS_ID' => $ids,
                        '=LID' => $langId,
                    ],
                ]);
                while ($row = $langRows->fetch()) {
                    $names[(string)$row['STATUS_ID']] = (string)$row['NAME'];
                }

                if (count($names) < count($ids)) {
                    $missing = array_values(array_diff($ids, array_keys($names)));
                    $fallback = \Bitrix\Sale\Internals\StatusLangTable::getList([
                        'select' => ['STATUS_ID', 'NAME'],
                        'filter' => ['@STATUS_ID' => $missing],
                    ]);
                    while ($row = $fallback->fetch()) {
                        $sid = (string)$row['STATUS_ID'];
                        if (!isset($names[$sid])) {
                            $names[$sid] = (string)$row['NAME'];
                        }
                    }
                }

                foreach ($ids as $id) {
                    $result[$id] = $names[$id] ?? $id;
                }

                return $result;
            }
        } catch (\Throwable) {
            // Fall through to legacy API.
        }

        try {
            if (class_exists(\CSaleStatus::class)) {
                $db = \CSaleStatus::GetList(
                    ['SORT' => 'ASC'],
                    ['LID' => $langId],
                    false,
                    false,
                    ['ID', 'NAME', 'TYPE']
                );
                while ($row = $db->Fetch()) {
                    if (($row['TYPE'] ?? '') !== $type) {
                        continue;
                    }
                    $id = (string)$row['ID'];
                    $result[$id] = (string)($row['NAME'] ?? $id);
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $result;
    }

    /**
     * @return array<int, string>
     */
    private function loadDealCategoriesFromBitrix(): array
    {
        $this->includeModule('crm');

        try {
            if (class_exists(\Bitrix\Crm\Category\DealCategory::class)) {
                $all = \Bitrix\Crm\Category\DealCategory::getAll(true);
                if (is_array($all) && $all !== []) {
                    $result = [];
                    foreach ($all as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $id = (int)($item['ID'] ?? 0);
                        $name = (string)($item['NAME'] ?? ('#' . $id));
                        $result[$id] = $name;
                    }
                    if ($result !== []) {
                        ksort($result, SORT_NUMERIC);

                        return $result;
                    }
                }
            }
        } catch (\Throwable) {
            // Fall through to default category.
        }

        return [0 => 'Default'];
    }

    /**
     * @return array<string, string>
     */
    private function loadDealStagesFromBitrix(int $categoryId): array
    {
        $this->includeModule('crm');
        $categoryId = max(0, $categoryId);

        try {
            if (class_exists(\Bitrix\Crm\Category\DealCategory::class)) {
                $list = \Bitrix\Crm\Category\DealCategory::getStageList($categoryId);
                if (is_array($list) && $list !== []) {
                    $result = [];
                    foreach ($list as $stageId => $name) {
                        $result[(string)$stageId] = (string)$name;
                    }

                    return $result;
                }
            }
        } catch (\Throwable) {
            // Fall through to legacy API.
        }

        try {
            if (class_exists(\CCrmDeal::class) && method_exists(\CCrmDeal::class, 'GetStages')) {
                $list = \CCrmDeal::GetStages($categoryId);
                if (is_array($list) && $list !== []) {
                    $result = [];
                    foreach ($list as $stageId => $row) {
                        if (is_array($row)) {
                            $result[(string)$stageId] = (string)($row['NAME'] ?? $stageId);
                        } else {
                            $result[(string)$stageId] = (string)$row;
                        }
                    }

                    return $result;
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return [];
    }

    private function includeModule(string $moduleId): void
    {
        if (!class_exists(\Bitrix\Main\Loader::class)) {
            return;
        }

        try {
            \Bitrix\Main\Loader::includeModule($moduleId);
        } catch (\Throwable) {
            // Keep class_exists fallbacks below.
        }
    }
}
