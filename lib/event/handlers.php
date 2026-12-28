<?php

declare(strict_types=1);

namespace Bx\OrderDealSync\Event;

use Bitrix\Main\Event;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\Order;
use Bx\OrderDealSync\Config;
use Bx\OrderDealSync\Logger;
use Bx\OrderDealSync\SyncGuard;
use Bx\OrderDealSync\SyncService;

/**
 * Event handlers registered by the module installer.
 *
 * Sync entry points wrap SyncService and never throw out of Bitrix event flows
 * (checkout, 1C exchange, CRM saves must stay intact).
 */
final class Handlers
{
    /**
     * Snapshot of deal STAGE_ID / CATEGORY_ID captured in OnBeforeCrmDealUpdate.
     *
     * @var array<int, array{STAGE_ID: string, CATEGORY_ID: int}>
     */
    private static array $dealBefore = [];

    /**
     * sale:OnSaleOrderSaved — order persisted; sync to linked deal.
     *
     * @param Event|Order|object $event Or legacy order entity depending on Bitrix version
     */
    public static function onSaleOrderSaved($event): void
    {
        try {
            if (SyncGuard::isActive()) {
                return;
            }

            $order = null;
            $oldValues = [];

            if (is_object($event) && method_exists($event, 'getParameter')) {
                /** @var Event $event */
                $entity = $event->getParameter('ENTITY');
                if (is_object($entity)) {
                    $order = $entity;
                }
                $values = $event->getParameter('VALUES');
                if (is_array($values)) {
                    $oldValues = $values;
                }
            } elseif (is_object($event) && method_exists($event, 'getId') && method_exists($event, 'getField')) {
                $order = $event;
            }

            if ($order === null) {
                return;
            }

            (new SyncService())->syncOrderToDeal($order, $oldValues);
        } catch (\Throwable $e) {
            self::logHandlerError('onSaleOrderSaved', $e);
        }
    }

    /**
     * sale:OnSaleShipmentEntitySaved — non-system shipment STATUS_ID changed; sync to linked deal.
     *
     * @param Event|object $event
     */
    public static function onSaleShipmentEntitySaved($event): void
    {
        try {
            if (SyncGuard::isActive()) {
                return;
            }

            $shipment = null;
            $oldValues = [];

            if (is_object($event) && method_exists($event, 'getParameter')) {
                /** @var Event $event */
                $entity = $event->getParameter('ENTITY');
                if (is_object($entity)) {
                    $shipment = $entity;
                }
                $values = $event->getParameter('VALUES');
                if (is_array($values)) {
                    $oldValues = $values;
                }
            } elseif (is_object($event) && method_exists($event, 'getField')) {
                $shipment = $event;
            }

            if ($shipment === null) {
                return;
            }

            (new SyncService())->syncShipmentToDeal($shipment, $oldValues);
        } catch (\Throwable $e) {
            self::logHandlerError('onSaleShipmentEntitySaved', $e);
        }
    }

    /**
     * crm:OnBeforeCrmDealUpdate — capture previous STAGE_ID / CATEGORY_ID for change detection.
     *
     * @param array<string, mixed> $fields
     */
    public static function onBeforeCrmDealUpdate(array &$fields): void
    {
        try {
            if (SyncGuard::isActive()) {
                return;
            }

            if (!isset($fields['ID']) || !array_key_exists('STAGE_ID', $fields)) {
                return;
            }

            $dealId = (int)$fields['ID'];
            if ($dealId <= 0) {
                return;
            }

            $snapshot = self::fetchDealSnapshot($dealId);
            if ($snapshot === null) {
                return;
            }

            self::$dealBefore[$dealId] = $snapshot;
        } catch (\Throwable $e) {
            self::logHandlerError('onBeforeCrmDealUpdate', $e);
        }
    }

    /**
     * crm:OnAfterCrmDealUpdate — deal stage changed; sync to linked order(s).
     *
     * @param array<string, mixed> $fields
     */
    public static function onAfterCrmDealUpdate(array &$fields): void
    {
        $dealId = isset($fields['ID']) ? (int)$fields['ID'] : 0;
        $before = null;

        try {
            if ($dealId > 0 && isset(self::$dealBefore[$dealId])) {
                $before = self::$dealBefore[$dealId];
                unset(self::$dealBefore[$dealId]);
            }

            if (SyncGuard::isActive()) {
                return;
            }

            if ($dealId <= 0 || !array_key_exists('STAGE_ID', $fields)) {
                return;
            }

            $previousStageId = $before['STAGE_ID'] ?? null;
            $categoryId = $before['CATEGORY_ID'] ?? null;
            if ($categoryId === null && array_key_exists('CATEGORY_ID', $fields)) {
                $categoryId = (int)$fields['CATEGORY_ID'];
            }

            (new SyncService())->syncDealToOrder(
                $dealId,
                $fields,
                $previousStageId,
                $categoryId
            );
        } catch (\Throwable $e) {
            if ($dealId > 0) {
                unset(self::$dealBefore[$dealId]);
            }
            self::logHandlerError('onAfterCrmDealUpdate', $e);
        }
    }

    /**
     * main:OnBuildGlobalMenu — inject module settings under Store menu.
     *
     * Visible to admins / users with at least 'R' right on bx.orderdealsync.
     *
     * @param array<string, mixed> $aGlobalMenu
     * @param array<string, mixed> $aModuleMenu
     */
    public static function onBuildGlobalMenu(array &$aGlobalMenu, array &$aModuleMenu): void
    {
        global $APPLICATION;

        try {
            if (!is_object($APPLICATION) || !method_exists($APPLICATION, 'GetGroupRight')) {
                return;
            }

            $right = (string)$APPLICATION->GetGroupRight(Config::MODULE_ID);
            if ($right < 'R') {
                return;
            }

            Loc::loadMessages(__FILE__);

            $langId = defined('LANGUAGE_ID') ? (string)LANGUAGE_ID : 'ru';
            $text = Loc::getMessage('BX_ORDERDEALSYNC_MENU_TEXT');
            $title = Loc::getMessage('BX_ORDERDEALSYNC_MENU_TITLE');

            $aModuleMenu[] = [
                'parent_menu' => 'global_menu_store',
                'section' => 'bx_orderdealsync',
                'sort' => 500,
                'text' => is_string($text) && $text !== ''
                    ? $text
                    : 'Синхронизация заказов и сделок',
                'title' => is_string($title) && $title !== ''
                    ? $title
                    : 'Настройки синхронизации статусов заказов и стадий сделок',
                'url' => 'bx_orderdealsync_settings.php?lang=' . urlencode($langId),
                'icon' => 'sale_menu_icon_orders',
                'page_icon' => 'sale_page_icon_orders',
                'items_id' => 'menu_bx_orderdealsync',
                'items' => [],
            ];
        } catch (\Throwable $e) {
            self::logHandlerError('onBuildGlobalMenu', $e);
        }
    }

    /**
     * Reset the in-memory before-cache (unit tests only).
     */
    public static function resetDealBeforeCache(): void
    {
        self::$dealBefore = [];
    }

    /**
     * @return array{STAGE_ID: string, CATEGORY_ID: int}|null
     */
    private static function fetchDealSnapshot(int $dealId): ?array
    {
        if ($dealId <= 0 || !class_exists(\Bitrix\Main\Loader::class)) {
            return null;
        }

        try {
            if (!\Bitrix\Main\Loader::includeModule('crm')) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        try {
            if (class_exists(\Bitrix\Crm\DealTable::class)) {
                $row = \Bitrix\Crm\DealTable::getList([
                    'select' => ['STAGE_ID', 'CATEGORY_ID'],
                    'filter' => ['=ID' => $dealId],
                    'limit' => 1,
                ])->fetch();

                if (is_array($row)) {
                    return [
                        'STAGE_ID' => (string)($row['STAGE_ID'] ?? ''),
                        'CATEGORY_ID' => (int)($row['CATEGORY_ID'] ?? 0),
                    ];
                }
            }

            if (class_exists(\CCrmDeal::class)) {
                $row = \CCrmDeal::GetByID($dealId, false);
                if (is_array($row)) {
                    return [
                        'STAGE_ID' => (string)($row['STAGE_ID'] ?? ''),
                        'CATEGORY_ID' => (int)($row['CATEGORY_ID'] ?? 0),
                    ];
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private static function logHandlerError(string $handler, \Throwable $e): void
    {
        try {
            (new Logger())->error('Event handler failed: ' . $handler, [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        } catch (\Throwable) {
            // Never let logging break the Bitrix event chain.
        }
    }
}
