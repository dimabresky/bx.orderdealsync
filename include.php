<?php

declare(strict_types=1);

/**
 * Module bootstrap for bx.orderdealsync.
 *
 * On Linux, Bitrix D7 resolves lib/ class files in lowercase
 * (lib/orderstate.php, lib/event/handlers.php). Class files follow that
 * convention; the explicit map below keeps autoload independent of
 * implicit path guessing.
 */

use Bitrix\Main\Loader;

if (class_exists(Loader::class)) {
    Loader::registerAutoLoadClasses('bx.orderdealsync', [
        'Bx\\OrderDealSync\\OrderState' => 'lib/orderstate.php',
        'Bx\\OrderDealSync\\Config' => 'lib/config.php',
        'Bx\\OrderDealSync\\BindingResolver' => 'lib/bindingresolver.php',
        'Bx\\OrderDealSync\\Logger' => 'lib/logger.php',
        'Bx\\OrderDealSync\\SyncGuard' => 'lib/syncguard.php',
        'Bx\\OrderDealSync\\SyncService' => 'lib/syncservice.php',
        'Bx\\OrderDealSync\\Event\\Handlers' => 'lib/event/handlers.php',
        'Bx\\OrderDealSync\\Admin\\MetadataProvider' => 'lib/admin/metadataprovider.php',
        'Bx\\OrderDealSync\\Admin\\SettingsFormHandler' => 'lib/admin/settingsformhandler.php',
    ]);
}
