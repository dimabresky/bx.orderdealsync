<?php

declare(strict_types=1);

namespace Bx\OrderDealSync;

/**
 * Resolves CRM deal ↔ sale order bindings via Bitrix\Crm\Binding\OrderEntityTable
 * (table b_crm_order_entity, OWNER_TYPE_ID = CCrmOwnerType::Deal).
 */
final class BindingResolver
{
    /**
     * Return the linked CRM deal ID for an order, or null if unbound / unavailable.
     */
    public function getDealIdByOrderId(int $orderId): ?int
    {
        if ($orderId <= 0 || !$this->isCrmBindingAvailable()) {
            return null;
        }

        try {
            $row = \Bitrix\Crm\Binding\OrderEntityTable::getList([
                'select' => ['OWNER_ID'],
                'filter' => [
                    '=ORDER_ID' => $orderId,
                    '=OWNER_TYPE_ID' => $this->dealOwnerTypeId(),
                ],
                'limit' => 1,
            ])->fetch();

            if (!$row || !isset($row['OWNER_ID'])) {
                return null;
            }

            $dealId = (int)$row['OWNER_ID'];

            return $dealId > 0 ? $dealId : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Return all linked order IDs for a CRM deal.
     *
     * @return list<int>
     */
    public function getOrderIdsByDealId(int $dealId): array
    {
        if ($dealId <= 0 || !$this->isCrmBindingAvailable()) {
            return [];
        }

        try {
            $result = \Bitrix\Crm\Binding\OrderEntityTable::getList([
                'select' => ['ORDER_ID'],
                'filter' => [
                    '=OWNER_ID' => $dealId,
                    '=OWNER_TYPE_ID' => $this->dealOwnerTypeId(),
                ],
                'order' => ['ORDER_ID' => 'ASC'],
            ]);

            $ids = [];
            while ($row = $result->fetch()) {
                $orderId = (int)($row['ORDER_ID'] ?? 0);
                if ($orderId > 0) {
                    $ids[] = $orderId;
                }
            }

            return array_values(array_unique($ids));
        } catch (\Throwable) {
            return [];
        }
    }

    private function isCrmBindingAvailable(): bool
    {
        if (class_exists(\Bitrix\Main\Loader::class)) {
            try {
                if (!\Bitrix\Main\Loader::includeModule('crm')) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return class_exists(\Bitrix\Crm\Binding\OrderEntityTable::class);
    }

    private function dealOwnerTypeId(): int
    {
        if (class_exists(\CCrmOwnerType::class)) {
            return (int)constant(\CCrmOwnerType::class . '::Deal');
        }

        // CCrmOwnerType::Deal === 2 in Bitrix CRM
        return 2;
    }
}
