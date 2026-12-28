<?php

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\EventManager;
use Bitrix\Main\Application;
use Bitrix\Main\IO\File;

Loc::loadMessages(__FILE__);

class bx_orderdealsync extends CModule
{
    public $MODULE_ID = 'bx.orderdealsync';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME;
    public $MODULE_DESCRIPTION;
    public $MODULE_GROUP_RIGHTS = 'Y';
    public $PARTNER_NAME;
    public $PARTNER_URI;

    /** @var list<array{fromModule: string, event: string, method: string}> */
    private array $eventHandlers = [
        [
            'fromModule' => 'sale',
            'event' => 'OnSaleOrderSaved',
            'method' => 'onSaleOrderSaved',
        ],
        [
            'fromModule' => 'sale',
            'event' => 'OnSaleShipmentEntitySaved',
            'method' => 'onSaleShipmentEntitySaved',
        ],
        [
            'fromModule' => 'crm',
            'event' => 'OnBeforeCrmDealUpdate',
            'method' => 'onBeforeCrmDealUpdate',
        ],
        [
            'fromModule' => 'crm',
            'event' => 'OnAfterCrmDealUpdate',
            'method' => 'onAfterCrmDealUpdate',
        ],
        [
            'fromModule' => 'main',
            'event' => 'OnBuildGlobalMenu',
            'method' => 'onBuildGlobalMenu',
        ],
    ];

    public function __construct()
    {
        $arModuleVersion = [];
        include __DIR__ . '/version.php';

        $this->MODULE_VERSION = $arModuleVersion['VERSION'] ?? '0.0.0';
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'] ?? '';
        $this->MODULE_NAME = Loc::getMessage('BX_ORDERDEALSYNC_MODULE_NAME');
        $this->MODULE_DESCRIPTION = Loc::getMessage('BX_ORDERDEALSYNC_MODULE_DESC');
        $this->PARTNER_NAME = Loc::getMessage('BX_ORDERDEALSYNC_PARTNER_NAME');
        $this->PARTNER_URI = Loc::getMessage('BX_ORDERDEALSYNC_PARTNER_URI');
    }

    public function DoInstall(): bool
    {
        global $APPLICATION;

        ModuleManager::registerModule($this->MODULE_ID);
        $this->InstallEvents();
        $this->InstallFiles();

        $APPLICATION->IncludeAdminFile(
            Loc::getMessage('BX_ORDERDEALSYNC_INSTALL_TITLE'),
            __DIR__ . '/step.php'
        );

        return true;
    }

    public function DoUninstall(): bool
    {
        global $APPLICATION, $step;

        $step = (int)($step ?? 0);

        if ($step < 2) {
            $APPLICATION->IncludeAdminFile(
                Loc::getMessage('BX_ORDERDEALSYNC_UNINSTALL_TITLE'),
                __DIR__ . '/unstep1.php'
            );

            return true;
        }

        $request = Application::getInstance()->getContext()->getRequest();
        $saveData = $request->get('savedata') === 'Y';

        $this->UnInstallEvents();
        $this->UnInstallFiles();

        if (!$saveData) {
            \Bitrix\Main\Config\Option::delete($this->MODULE_ID);
        }

        ModuleManager::unRegisterModule($this->MODULE_ID);

        $APPLICATION->IncludeAdminFile(
            Loc::getMessage('BX_ORDERDEALSYNC_UNINSTALL_TITLE'),
            __DIR__ . '/unstep2.php'
        );

        return true;
    }

    public function InstallEvents(): bool
    {
        $eventManager = EventManager::getInstance();
        $handlerClass = \Bx\OrderDealSync\Event\Handlers::class;

        foreach ($this->eventHandlers as $handler) {
            $eventManager->registerEventHandler(
                $handler['fromModule'],
                $handler['event'],
                $this->MODULE_ID,
                $handlerClass,
                $handler['method']
            );
        }

        return true;
    }

    public function UnInstallEvents(): bool
    {
        $eventManager = EventManager::getInstance();
        $handlerClass = \Bx\OrderDealSync\Event\Handlers::class;

        foreach ($this->eventHandlers as $handler) {
            $eventManager->unRegisterEventHandler(
                $handler['fromModule'],
                $handler['event'],
                $this->MODULE_ID,
                $handlerClass,
                $handler['method']
            );
        }

        return true;
    }

    public function InstallFiles(): bool
    {
        $adminSource = __DIR__ . '/../admin';
        if (!is_dir($adminSource)) {
            return true;
        }

        $docRoot = Application::getDocumentRoot();
        $adminTarget = $docRoot . '/bitrix/admin';

        foreach (glob($adminSource . '/*.php') ?: [] as $file) {
            $name = basename($file);
            $wrapper = $adminTarget . '/' . $name;
            if (!File::isFileExists($wrapper)) {
                File::putFileContents($wrapper, $this->buildAdminWrapper($name));
            }
        }

        return true;
    }

    public function UnInstallFiles(): bool
    {
        $adminSource = __DIR__ . '/../admin';
        if (!is_dir($adminSource)) {
            return true;
        }

        $docRoot = Application::getDocumentRoot();
        $adminTarget = $docRoot . '/bitrix/admin';

        foreach (glob($adminSource . '/*.php') ?: [] as $file) {
            $name = basename($file);
            $wrapper = $adminTarget . '/' . $name;
            if (File::isFileExists($wrapper)) {
                File::deleteFile($wrapper);
            }
        }

        return true;
    }

    /**
     * Admin wrapper that works for both /bitrix/modules and /local/modules,
     * including multi-site boxes where /bitrix is a shared symlink.
     */
    private function buildAdminWrapper(string $name): string
    {
        $adminRelative = '/' . $this->MODULE_ID . '/admin/' . $name;

        return <<<PHP
<?php
\$candidates = [
    \$_SERVER['DOCUMENT_ROOT'] . '/local/modules{$adminRelative}',
    \$_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules{$adminRelative}',
    dirname(__DIR__) . '/modules{$adminRelative}',
    dirname(__DIR__, 2) . '/local/modules{$adminRelative}',
];
\$moduleAdmin = null;
foreach (\$candidates as \$candidate) {
    if (is_file(\$candidate)) {
        \$moduleAdmin = \$candidate;
        break;
    }
}
if (\$moduleAdmin === null) {
    throw new RuntimeException('bx.orderdealsync admin page not found: {$name}');
}
require \$moduleAdmin;

PHP;
    }
}
