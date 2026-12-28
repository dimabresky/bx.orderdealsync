<?php

declare(strict_types=1);

namespace Bx\OrderDealSync;

/**
 * Canonical representation of order statuses, delivery statuses, and system states.
 *
 * Key format:
 * - status:<CODE>           — Bitrix sale order STATUS_ID (TYPE = 'O')
 * - delivery_status:<CODE>  — Bitrix sale shipment STATUS_ID (TYPE = 'D')
 * - state:PAYED_Y           — system flag PAYED=Y ("Оплачен")
 * - state:CANCELED_Y        — system flag CANCELED=Y ("Отменён")
 *
 * System states are NOT Bitrix order statuses; they are boolean flags
 * that can be set by 1C exchange or admin UI without changing STATUS_ID.
 * Delivery status codes can overlap with order status codes, so they use
 * a distinct prefix to avoid collisions.
 */
final class OrderState
{
    public const PREFIX_STATUS = 'status:';
    public const PREFIX_DELIVERY_STATUS = 'delivery_status:';
    public const PREFIX_STATE = 'state:';

    public const STATE_PAYED_Y = 'PAYED_Y';
    public const STATE_CANCELED_Y = 'CANCELED_Y';

    public const KEY_PAYED_Y = self::PREFIX_STATE . self::STATE_PAYED_Y;
    public const KEY_CANCELED_Y = self::PREFIX_STATE . self::STATE_CANCELED_Y;

    /**
     * Priority order when resolving collisions (canceled wins over paid).
     *
     * @var list<string>
     */
    public const SYSTEM_STATE_KEYS = [
        self::KEY_CANCELED_Y,
        self::KEY_PAYED_Y,
    ];

    /** @var array<string, string> code => human label (RU fallback) */
    private const SYSTEM_STATE_LABELS = [
        self::STATE_PAYED_Y => 'Оплачен',
        self::STATE_CANCELED_Y => 'Отменён',
    ];

    /**
     * Build a status key from a STATUS_ID code (TYPE = 'O').
     */
    public static function statusKey(string $statusId): string
    {
        return self::PREFIX_STATUS . strtoupper(trim($statusId));
    }

    /**
     * Build a delivery/shipment status key from a STATUS_ID code (TYPE = 'D').
     */
    public static function deliveryStatusKey(string $statusId): string
    {
        return self::PREFIX_DELIVERY_STATUS . strtoupper(trim($statusId));
    }

    /**
     * Build a system-state key from a state code (e.g. PAYED_Y).
     */
    public static function stateKey(string $stateCode): string
    {
        return self::PREFIX_STATE . strtoupper(trim($stateCode));
    }

    /**
     * Whether the key is a valid mappable key (status:*, delivery_status:*, or known state:*).
     */
    public static function isValidKey(string $key): bool
    {
        $key = trim($key);
        if ($key === '') {
            return false;
        }

        if (str_starts_with($key, self::PREFIX_DELIVERY_STATUS)) {
            $code = substr($key, strlen(self::PREFIX_DELIVERY_STATUS));

            return $code !== '' && (bool)preg_match('/^[A-Za-z0-9_]+$/', $code);
        }

        if (str_starts_with($key, self::PREFIX_STATUS)) {
            $code = substr($key, strlen(self::PREFIX_STATUS));

            return $code !== '' && (bool)preg_match('/^[A-Za-z0-9_]+$/', $code);
        }

        if (str_starts_with($key, self::PREFIX_STATE)) {
            $code = substr($key, strlen(self::PREFIX_STATE));

            return isset(self::SYSTEM_STATE_LABELS[$code]);
        }

        return false;
    }

    /**
     * Whether the key refers to a Bitrix order STATUS_ID (TYPE = 'O').
     */
    public static function isStatusKey(string $key): bool
    {
        $key = trim($key);

        return str_starts_with($key, self::PREFIX_STATUS)
            && !str_starts_with($key, self::PREFIX_DELIVERY_STATUS)
            && self::isValidKey($key);
    }

    /**
     * Whether the key refers to a Bitrix shipment/delivery STATUS_ID (TYPE = 'D').
     */
    public static function isDeliveryStatusKey(string $key): bool
    {
        return str_starts_with(trim($key), self::PREFIX_DELIVERY_STATUS) && self::isValidKey($key);
    }

    /**
     * Whether the key refers to a system state (PAYED_Y / CANCELED_Y).
     */
    public static function isSystemStateKey(string $key): bool
    {
        return str_starts_with(trim($key), self::PREFIX_STATE) && self::isValidKey($key);
    }

    /**
     * Extract STATUS_ID from a status:* key, or null if not a status key.
     */
    public static function parseStatusId(string $key): ?string
    {
        $key = trim($key);
        if (!self::isStatusKey($key)) {
            return null;
        }

        return strtoupper(substr($key, strlen(self::PREFIX_STATUS)));
    }

    /**
     * Extract STATUS_ID from a delivery_status:* key, or null.
     */
    public static function parseDeliveryStatusId(string $key): ?string
    {
        $key = trim($key);
        if (!self::isDeliveryStatusKey($key)) {
            return null;
        }

        return strtoupper(substr($key, strlen(self::PREFIX_DELIVERY_STATUS)));
    }

    /**
     * Extract system state code from a state:* key, or null.
     */
    public static function parseStateCode(string $key): ?string
    {
        $key = trim($key);
        if (!self::isSystemStateKey($key)) {
            return null;
        }

        return substr($key, strlen(self::PREFIX_STATE));
    }

    /**
     * Normalize an arbitrary key: trim, validate, uppercase codes.
     * Returns null if the key is invalid.
     */
    public static function normalizeKey(string $key): ?string
    {
        $key = trim($key);
        if ($key === '') {
            return null;
        }

        if (str_starts_with($key, self::PREFIX_DELIVERY_STATUS)) {
            $code = strtoupper(substr($key, strlen(self::PREFIX_DELIVERY_STATUS)));
            $normalized = self::PREFIX_DELIVERY_STATUS . $code;

            return self::isValidKey($normalized) ? $normalized : null;
        }

        if (str_starts_with($key, self::PREFIX_STATUS)) {
            $code = strtoupper(substr($key, strlen(self::PREFIX_STATUS)));
            $normalized = self::PREFIX_STATUS . $code;

            return self::isValidKey($normalized) ? $normalized : null;
        }

        if (str_starts_with($key, self::PREFIX_STATE)) {
            $code = strtoupper(substr($key, strlen(self::PREFIX_STATE)));
            $normalized = self::PREFIX_STATE . $code;

            return self::isValidKey($normalized) ? $normalized : null;
        }

        // Bare STATUS_ID / system-state code → status:<CODE> or state:<CODE>
        // (bare codes never become delivery_status:* — that prefix is required).
        if ((bool)preg_match('/^[A-Za-z0-9_]+$/', $key)) {
            $upper = strtoupper($key);
            if (isset(self::SYSTEM_STATE_LABELS[$upper])) {
                return self::PREFIX_STATE . $upper;
            }

            return self::statusKey($upper);
        }

        return null;
    }

    /**
     * Human-readable label for a system state code.
     */
    public static function getSystemStateLabel(string $stateCode): ?string
    {
        $stateCode = strtoupper(trim($stateCode));
        if (!isset(self::SYSTEM_STATE_LABELS[$stateCode])) {
            return null;
        }

        self::loadMessages();

        $messageKey = 'BX_ORDERDEALSYNC_STATE_' . $stateCode;
        if (class_exists(\Bitrix\Main\Localization\Loc::class)) {
            $localized = \Bitrix\Main\Localization\Loc::getMessage($messageKey);
            if (is_string($localized) && $localized !== '') {
                return $localized;
            }
        }

        return self::SYSTEM_STATE_LABELS[$stateCode];
    }

    /**
     * All known system-state entries as [key => label].
     *
     * @return array<string, string>
     */
    public static function getSystemStates(): array
    {
        $result = [];
        foreach (self::SYSTEM_STATE_KEYS as $key) {
            $code = self::parseStateCode($key);
            if ($code === null) {
                continue;
            }
            $label = self::getSystemStateLabel($code);
            if ($label !== null) {
                $result[$key] = $label;
            }
        }

        return $result;
    }

    /**
     * Fetch available order statuses (TYPE = 'O') from Bitrix.
     * Returns [statusKey => name]. Graceful empty array when Bitrix ORM is unavailable.
     *
     * @return array<string, string>
     */
    public static function getAvailableOrderStatuses(?string $langId = null): array
    {
        return self::loadStatusesByType('O', self::PREFIX_STATUS, $langId);
    }

    /**
     * Fetch available delivery/shipment statuses (TYPE = 'D') from Bitrix.
     * Returns [delivery_status:<CODE> => name]. Empty when Bitrix ORM is unavailable.
     *
     * @return array<string, string>
     */
    public static function getAvailableDeliveryStatuses(?string $langId = null): array
    {
        return self::loadStatusesByType('D', self::PREFIX_DELIVERY_STATUS, $langId);
    }

    /**
     * Combined map of all mappable keys: order statuses + delivery statuses + system states.
     *
     * @return array<string, string> key => label
     */
    public static function getAllMappableStates(?string $langId = null): array
    {
        return array_merge(
            self::getAvailableOrderStatuses($langId),
            self::getAvailableDeliveryStatuses($langId),
            self::getSystemStates()
        );
    }

    /**
     * @return array<string, string> prefixedKey => name
     */
    private static function loadStatusesByType(string $type, string $prefix, ?string $langId): array
    {
        self::includeSaleModule();

        if (
            !class_exists(\Bitrix\Sale\Internals\StatusTable::class)
            || !class_exists(\Bitrix\Sale\Internals\StatusLangTable::class)
        ) {
            return [];
        }

        $langId = $langId ?? (defined('LANGUAGE_ID') ? (string)LANGUAGE_ID : 'ru');
        $result = [];

        try {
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

            // Fallback to any language if preferred LID missing
            if (count($names) < count($ids)) {
                $missing = array_diff($ids, array_keys($names));
                $fallback = \Bitrix\Sale\Internals\StatusLangTable::getList([
                    'select' => ['STATUS_ID', 'NAME'],
                    'filter' => ['@STATUS_ID' => array_values($missing)],
                ]);
                while ($row = $fallback->fetch()) {
                    $sid = (string)$row['STATUS_ID'];
                    if (!isset($names[$sid])) {
                        $names[$sid] = (string)$row['NAME'];
                    }
                }
            }

            foreach ($ids as $id) {
                $result[$prefix . strtoupper($id)] = $names[$id] ?? $id;
            }
        } catch (\Throwable) {
            return [];
        }

        return $result;
    }

    /**
     * Load sale module when Bitrix Loader is available (unit tests run without it).
     */
    private static function includeSaleModule(): void
    {
        if (!class_exists(\Bitrix\Main\Loader::class)) {
            return;
        }

        try {
            \Bitrix\Main\Loader::includeModule('sale');
        } catch (\Throwable) {
            // Keep class_exists fallback below.
        }
    }

    private static function loadMessages(): void
    {
        if (class_exists(\Bitrix\Main\Localization\Loc::class)) {
            \Bitrix\Main\Localization\Loc::loadMessages(__FILE__);
        }
    }
}
