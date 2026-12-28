<?php

declare(strict_types=1);

namespace Bx\OrderDealSync;

/**
 * Resolves CRM deal ↔ sale order bindings via Bitrix\Crm\Binding\OrderEntityTable
 * (table b_crm_order_entity, OWNER_TYPE_ID = CCrmOwnerType::Deal).
 *
 * Optional callables allow unit tests without a Bitrix CRM runtime.
 */
final class BindingResolver
{
    /** @var callable(int): (?int)|null */
    private $dealIdByOrderId;

    /** @var callable(int): list<int>|null */
    private $orderIdsByDealId;

    /**
     * @param callable(int $orderId): (?int)|null $dealIdByOrderId
     * @param callable(int $dealId): list<int>|null $orderIdsByDealId
     */
    public function __construct(
        ?callable $dealIdByOrderId = null,
        ?callable $orderIdsByDealId = null
    ) {
        $this->dealIdByOrderId = $dealIdByOrderId;
        $this->orderIdsByDealId = $orderIdsByDealId;
    }

    /**
     * Return the linked CRM deal ID for an order, or null if unbound / unavailable.
     */
    public function getDealIdByOrderId(int $orderId): ?int
    {
        if ($orderId <= 0) {
            return null;
        }

        if ($this->dealIdByOrderId !== null) {
            $dealId = ($this->dealIdByOrderId)($orderId);

            return ($dealId !== null && (int)$dealId > 0) ? (int)$dealId : null;
        }

        if (!$this->isCrmBindingAvailable()) {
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
        if ($dealId <= 0) {
            return [];
        }

        if ($this->orderIdsByDealId !== null) {
            $ids = ($this->orderIdsByDealId)($dealId);
            if (!is_array($ids)) {
                return [];
            }

            $clean = [];
            foreach ($ids as $id) {
                $orderId = (int)$id;
                if ($orderId > 0) {
                    $clean[] = $orderId;
                }
            }

            return array_values(array_unique($clean));
        }

        if (!$this->isCrmBindingAvailable()) {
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
