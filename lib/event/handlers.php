<?php

declare(strict_types=1);

namespace Bx\OrderDealSync\Event;

use Bitrix\Main\Event;
use Bitrix\Sale\Order;
use Bx\OrderDealSync\SyncGuard;

/**
 * Event handler stubs registered by the module installer.
 *
 * Full bidirectional sync logic will be implemented in a follow-up PR.
 * Methods must remain safe no-ops so install/runtime never fatals.
 */
final class Handlers
{
    /**
     * sale:OnSaleOrderSaved — order persisted; sync to linked deal (future).
     *
     * @param Event|Order $event Or legacy order entity depending on Bitrix version
     */
    public static function onSaleOrderSaved($event): void
    {
        if (SyncGuard::isActive()) {
            return;
        }

        // PR #2: detect STATUS_ID / PAYED / CANCELED changes and push to deal STAGE_ID
    }

    /**
     * crm:OnBeforeCrmDealUpdate — capture previous STAGE_ID if needed (future).
     *
     * @param array<string, mixed> $fields
     */
    public static function onBeforeCrmDealUpdate(array &$fields): void
    {
        if (SyncGuard::isActive()) {
            return;
        }

        // PR #2: remember previous stage for change detection
    }

    /**
     * crm:OnAfterCrmDealUpdate — deal stage changed; sync to linked order (future).
     *
     * @param array<string, mixed> $fields
     */
    public static function onAfterCrmDealUpdate(array &$fields): void
    {
        if (SyncGuard::isActive()) {
            return;
        }

        // PR #2: map STAGE_ID → order state and apply with SyncGuard + no-op checks
    }

    /**
     * main:OnBuildGlobalMenu — inject module settings into admin menu (future).
     *
     * @param array<string, mixed> $globalMenu
     * @param array<string, mixed> $moduleMenu
     */
    public static function onBuildGlobalMenu(array &$globalMenu, array &$moduleMenu): void
    {
        // PR #2 / admin UI: add settings page link under CRM or Settings
    }
}
