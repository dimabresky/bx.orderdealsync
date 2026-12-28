<?php

/**
 * Standard Bitrix module options page
 * (/bitrix/admin/settings.php?lang=ru&mid=bx.orderdealsync).
 *
 * Shows general toggles, a link to the full mapping admin page,
 * and the group access rights tab.
 */

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bx\OrderDealSync\Admin\SettingsFormHandler;
use Bx\OrderDealSync\Config;
use Bx\OrderDealSync\Logger;

/** @var CMain $APPLICATION */

// Literal IDs — Config is unavailable until Loader::includeModule() succeeds.
// group_rights.php expects $module_id (snake_case).
$module_id = 'bx.orderdealsync';
$moduleId = $module_id;
$mid = isset($mid) ? (string)$mid : $module_id;

Loc::loadMessages(__FILE__);

$RIGHT = $APPLICATION->GetGroupRight($module_id);
if ($RIGHT < 'R') {
    $APPLICATION->AuthForm(Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_ACCESS_DENIED'));
}

$canWrite = $RIGHT >= 'W';

if (!Loader::includeModule($module_id)) {
    return;
}

$config = new Config();
$formHandler = new SettingsFormHandler($config);

$requestMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$update = (string)($_POST['Update'] ?? ($Update ?? ''));
$apply = (string)($_POST['Apply'] ?? ($Apply ?? ''));
$restoreDefaults = (string)($_POST['RestoreDefaults'] ?? ($RestoreDefaults ?? ''));

if (
    $requestMethod === 'POST'
    && $canWrite
    && check_bitrix_sessid()
    && ($update !== '' || $apply !== '' || $restoreDefaults !== '')
) {
    if ($restoreDefaults !== '') {
        // Keep rights; reset only general sync flags to defaults.
        $config->setEnabled(false);
        $config->setOrderToDealEnabled(true);
        $config->setDealToOrderEnabled(true);
        $config->setLoggingEnabled(false);
    } else {
        $formHandler->saveGeneralSettings($_POST);
    }
}

$langId = defined('LANGUAGE_ID') ? (string)LANGUAGE_ID : 'ru';
$mappingUrl = '/bitrix/admin/bx_orderdealsync_settings.php?lang=' . rawurlencode($langId);
$logFile = (new Logger($config))->getLogFile();
$disabledAttr = $canWrite ? '' : ' disabled="disabled"';

$h = static function (string $value): string {
    if (function_exists('htmlspecialcharsbx')) {
        return htmlspecialcharsbx($value);
    }

    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
};

$aTabs = [
    [
        'DIV' => 'edit1',
        'TAB' => Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_TAB_GENERAL'),
        'ICON' => '',
        'TITLE' => Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_TAB_GENERAL_TITLE'),
    ],
    [
        'DIV' => 'edit2',
        'TAB' => Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_TAB_RIGHTS'),
        'ICON' => '',
        'TITLE' => Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_TAB_RIGHTS_TITLE'),
    ],
];

$tabControl = new CAdminTabControl('tabControl', $aTabs);
$tabControl->Begin();
?>
<form method="post" action="<?= $h($APPLICATION->GetCurPage()) ?>?mid=<?= $h($mid) ?>&lang=<?= $h($langId) ?>">
    <?= bitrix_sessid_post() ?>
    <?php $tabControl->BeginNextTab(); ?>
    <tr>
        <td colspan="2">
            <div style="margin: 12px 0; padding: 12px 16px; border: 1px solid #c4c4c4; background: #f5f9fc;">
                <p style="margin: 0 0 8px 0;"><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_MAPPING_HINT')) ?></p>
                <p style="margin: 0;">
                    <a class="adm-btn adm-btn-green" href="<?= $h($mappingUrl) ?>">
                        <?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_MAPPING_LINK')) ?>
                    </a>
                </p>
            </div>
        </td>
    </tr>
    <tr>
        <td width="40%"><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_ENABLED')) ?>:</td>
        <td width="60%">
            <input type="checkbox" name="enabled" value="Y"<?= $config->isEnabled() ? ' checked="checked"' : '' ?><?= $disabledAttr ?>>
        </td>
    </tr>
    <tr>
        <td><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_ORDER_TO_DEAL')) ?>:</td>
        <td>
            <input type="checkbox" name="order_to_deal" value="Y"<?= $config->isOrderToDealEnabled() ? ' checked="checked"' : '' ?><?= $disabledAttr ?>>
        </td>
    </tr>
    <tr>
        <td><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_DEAL_TO_ORDER')) ?>:</td>
        <td>
            <input type="checkbox" name="deal_to_order" value="Y"<?= $config->isDealToOrderEnabled() ? ' checked="checked"' : '' ?><?= $disabledAttr ?>>
        </td>
    </tr>
    <tr>
        <td><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_LOGGING')) ?>:</td>
        <td>
            <input type="checkbox" name="logging" value="Y"<?= $config->isLoggingEnabled() ? ' checked="checked"' : '' ?><?= $disabledAttr ?>>
        </td>
    </tr>
    <tr>
        <td><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_OPTIONS_LOG_FILE')) ?>:</td>
        <td><code><?= $h($logFile) ?></code></td>
    </tr>

    <?php $tabControl->BeginNextTab(); ?>
    <?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/admin/group_rights.php'; ?>

    <?php
    $tabControl->Buttons();
    ?>
    <input
        type="submit"
        name="Update"
        value="<?= $h((string)(function_exists('GetMessage') ? GetMessage('MAIN_SAVE') : 'Save')) ?>"
        title="<?= $h((string)(function_exists('GetMessage') ? GetMessage('MAIN_OPT_SAVE_TITLE') : '')) ?>"
        class="adm-btn-save"
        <?= $canWrite ? '' : 'disabled="disabled"' ?>
    >
    <input
        type="submit"
        name="Apply"
        value="<?= $h((string)(function_exists('GetMessage') ? GetMessage('MAIN_OPT_APPLY') : 'Apply')) ?>"
        title="<?= $h((string)(function_exists('GetMessage') ? GetMessage('MAIN_OPT_APPLY_TITLE') : '')) ?>"
        <?= $canWrite ? '' : 'disabled="disabled"' ?>
    >
    <?php
    $tabControl->End();
    ?>
</form>
