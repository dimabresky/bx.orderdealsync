<?php

/**
 * Admin settings page: global sync flags + per-pipeline bidirectional mapping.
 *
 * Installed under /bitrix/admin/ via module InstallFiles() wrappers.
 */

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bx\OrderDealSync\Admin\MetadataProvider;
use Bx\OrderDealSync\Admin\SettingsFormHandler;
use Bx\OrderDealSync\Config;
use Bx\OrderDealSync\Logger;
use Bx\OrderDealSync\OrderState;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';

Loc::loadMessages(__FILE__);

/** @var CMain $APPLICATION */
/** @var CUser $USER */

// Literal module ID — Config is unavailable until Loader::includeModule() succeeds.
$moduleId = 'bx.orderdealsync';
$RIGHT = $APPLICATION->GetGroupRight($moduleId);

if ($RIGHT < 'R') {
    $APPLICATION->AuthForm(Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_ACCESS_DENIED'));
}

$canWrite = $RIGHT >= 'W';
$modulesOk = Loader::includeModule($moduleId)
    && Loader::includeModule('sale')
    && Loader::includeModule('crm');

$message = null;
$duplicateWarnings = [];
$config = null;
$formHandler = null;
$metadata = null;

if ($modulesOk) {
    $config = new Config();
    $formHandler = new SettingsFormHandler($config);
    $metadata = new MetadataProvider();

    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && check_bitrix_sessid()
        && $canWrite
        && (isset($_POST['save']) || isset($_POST['apply']))
    ) {
        $formHandler->saveGeneralSettings($_POST);
        $duplicateWarnings = $formHandler->savePipelineConfig($_POST);
        $message = new CAdminMessage([
            'MESSAGE' => Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_SAVED'),
            'TYPE' => 'OK',
        ]);
    }
}

$APPLICATION->SetTitle((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_TITLE'));

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

if (!$modulesOk || $config === null || $formHandler === null || $metadata === null) {
    CAdminMessage::ShowMessage([
        'MESSAGE' => Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_MODULE_ERROR'),
        'TYPE' => 'ERROR',
    ]);
    require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
    return;
}

if ($message instanceof CAdminMessage) {
    echo $message->Show();
}

if (!$canWrite) {
    CAdminMessage::ShowMessage([
        'MESSAGE' => Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_READ_ONLY'),
        'TYPE' => 'OK',
        'HTML' => true,
    ]);
}

$disabledAttr = $canWrite ? '' : ' disabled="disabled"';
$langId = defined('LANGUAGE_ID') ? (string)LANGUAGE_ID : 'ru';

$aTabs = [
    [
        'DIV' => 'edit1',
        'TAB' => Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_TAB_GENERAL'),
        'TITLE' => Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_TAB_GENERAL_TITLE'),
    ],
    [
        'DIV' => 'edit2',
        'TAB' => Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_TAB_MAPPING'),
        'TITLE' => Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_TAB_MAPPING_TITLE'),
    ],
];

$tabControl = new CAdminTabControl('tabControl', $aTabs);

$orderStatuses = $metadata->getOrderStatuses();
$deliveryStatuses = $metadata->getDeliveryStatuses();
$categories = $metadata->getDealCategories();
$systemStateLabels = [
    OrderState::KEY_PAYED_Y => (string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_STATE_PAYED_Y'),
    OrderState::KEY_CANCELED_Y => (string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_STATE_CANCELED_Y'),
];

$logFile = (new Logger($config))->getLogFile();

/**
 * Escape dynamic output for admin HTML.
 */
$h = static function (string $value): string {
    if (function_exists('htmlspecialcharsbx')) {
        return htmlspecialcharsbx($value);
    }

    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
};

?>
<form method="post" action="<?= $h($APPLICATION->GetCurPage()) ?>?lang=<?= $h($langId) ?>">
    <?= bitrix_sessid_post() ?>
    <?php $tabControl->Begin(); ?>

    <?php $tabControl->BeginNextTab(); ?>
    <tr>
        <td width="40%"><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_ORDER_TO_DEAL')) ?>:</td>
        <td width="60%">
            <input type="checkbox" name="order_to_deal" value="Y"<?= $config->isOrderToDealEnabled() ? ' checked="checked"' : '' ?><?= $disabledAttr ?>>
        </td>
    </tr>
    <tr>
        <td><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_DEAL_TO_ORDER')) ?>:</td>
        <td>
            <input type="checkbox" name="deal_to_order" value="Y"<?= $config->isDealToOrderEnabled() ? ' checked="checked"' : '' ?><?= $disabledAttr ?>>
        </td>
    </tr>
    <tr>
        <td><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_LOGGING')) ?>:</td>
        <td>
            <input type="checkbox" name="logging" value="Y"<?= $config->isLoggingEnabled() ? ' checked="checked"' : '' ?><?= $disabledAttr ?>>
        </td>
    </tr>
    <tr>
        <td><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_LOG_FILE')) ?>:</td>
        <td><code><?= $h($logFile) ?></code></td>
    </tr>

    <?php $tabControl->BeginNextTab(); ?>
    <tr>
        <td colspan="2">
            <p><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_PRIORITY_HINT')) ?></p>
        </td>
    </tr>
    <?php if ($orderStatuses === []): ?>
        <tr>
            <td colspan="2">
                <?php
                CAdminMessage::ShowMessage([
                    'MESSAGE' => Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_NO_STATUSES'),
                    'TYPE' => 'ERROR',
                ]);
                ?>
            </td>
        </tr>
    <?php endif; ?>
    <?php if ($categories === []): ?>
        <tr>
            <td colspan="2">
                <?php
                CAdminMessage::ShowMessage([
                    'MESSAGE' => Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_NO_CATEGORIES'),
                    'TYPE' => 'ERROR',
                ]);
                ?>
            </td>
        </tr>
    <?php endif; ?>

    <?php foreach ($categories as $categoryId => $categoryName): ?>
        <?php
        $categoryId = (int)$categoryId;
        $categoryName = (string)$categoryName;
        if ($categoryName === '') {
            $categoryName = (string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_PIPELINE_DEFAULT') . ' (#' . $categoryId . ')';
        }
        $pipelineEnabled = $config->isPipelineEnabled($categoryId);
        $mapping = $config->getPipelineMapping($categoryId);
        $stages = $metadata->getDealStages($categoryId);
        $duplicates = $formHandler->findDuplicateStageMappings($mapping);
        if (isset($duplicateWarnings[$categoryId]) && is_array($duplicateWarnings[$categoryId])) {
            $duplicates = $duplicateWarnings[$categoryId];
        }
        ?>
        <tr class="heading">
            <td colspan="2"><?= $h($categoryName) ?> (CATEGORY_ID=<?= (int)$categoryId ?>)</td>
        </tr>
        <tr>
            <td width="40%"><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_PIPELINE_ENABLED')) ?>:</td>
            <td width="60%">
                <input
                    type="checkbox"
                    name="pipelines[<?= (int)$categoryId ?>][enabled]"
                    value="Y"
                    <?= $pipelineEnabled ? ' checked="checked"' : '' ?>
                    <?= $disabledAttr ?>
                >
            </td>
        </tr>
        <?php if ($duplicates !== []): ?>
            <tr>
                <td colspan="2">
                    <?php
                    $dupLines = [];
                    foreach ($duplicates as $stageId => $keys) {
                        $stageLabel = $stages[(string)$stageId] ?? (string)$stageId;
                        $keyLabels = [];
                        foreach ($keys as $key) {
                            if (isset($systemStateLabels[$key])) {
                                $keyLabels[] = $systemStateLabels[$key];
                                continue;
                            }
                            $deliveryStatusId = OrderState::parseDeliveryStatusId($key);
                            if ($deliveryStatusId !== null) {
                                $keyLabels[] = (string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_DELIVERY_PREFIX')
                                    . ' '
                                    . ($deliveryStatuses[$deliveryStatusId] ?? $deliveryStatusId)
                                    . ' [D:' . $deliveryStatusId . ']';
                                continue;
                            }
                            $statusId = OrderState::parseStatusId($key);
                            if ($statusId !== null) {
                                $keyLabels[] = ($orderStatuses[$statusId] ?? $statusId)
                                    . ' [O:' . $statusId . ']';
                                continue;
                            }
                            $keyLabels[] = $key;
                        }
                        $dupLines[] = str_replace(
                            ['#STAGE#', '#KEYS#'],
                            [$stageLabel, implode(', ', $keyLabels)],
                            (string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_DUP_ITEM')
                        );
                    }
                    CAdminMessage::ShowMessage([
                        'MESSAGE' => (string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_DUP_WARNING')
                            . '<br>' . $h(implode('; ', $dupLines)),
                        'TYPE' => 'ERROR',
                        'HTML' => true,
                    ]);
                    ?>
                </td>
            </tr>
        <?php endif; ?>
        <tr>
            <td colspan="2">
                <table class="internal" style="width:100%;">
                    <tr class="heading">
                        <td><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_COL_ORDER_STATE')) ?></td>
                        <td><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_COL_DEAL_STAGE')) ?></td>
                    </tr>
                    <tr class="heading">
                        <td colspan="2"><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_GROUP_ORDER_STATUSES')) ?></td>
                    </tr>
                    <?php foreach ($orderStatuses as $statusId => $statusName): ?>
                        <?php
                        $stateKey = OrderState::statusKey((string)$statusId);
                        $selected = $mapping[$stateKey] ?? '';
                        $rowLabel = (string)$statusName . ' [O:' . (string)$statusId . ']';
                        ?>
                        <tr>
                            <td><?= $h($rowLabel) ?></td>
                            <td>
                                <select
                                    name="pipelines[<?= (int)$categoryId ?>][mapping][<?= $h($stateKey) ?>]"
                                    <?= $disabledAttr ?>
                                >
                                    <option value=""><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_STAGE_NONE')) ?></option>
                                    <?php foreach ($stages as $stageId => $stageName): ?>
                                        <option
                                            value="<?= $h((string)$stageId) ?>"
                                            <?= ((string)$stageId === (string)$selected) ? ' selected="selected"' : '' ?>
                                        ><?= $h((string)$stageName . ' [' . (string)$stageId . ']') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="heading">
                        <td colspan="2"><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_GROUP_DELIVERY_STATUSES')) ?></td>
                    </tr>
                    <?php if ($deliveryStatuses === []): ?>
                        <tr>
                            <td colspan="2"><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_NO_DELIVERY_STATUSES')) ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($deliveryStatuses as $statusId => $statusName): ?>
                        <?php
                        $stateKey = OrderState::deliveryStatusKey((string)$statusId);
                        $selected = $mapping[$stateKey] ?? '';
                        $rowLabel = (string)$statusName . ' [D:' . (string)$statusId . ']';
                        ?>
                        <tr>
                            <td><?= $h($rowLabel) ?></td>
                            <td>
                                <select
                                    name="pipelines[<?= (int)$categoryId ?>][mapping][<?= $h($stateKey) ?>]"
                                    <?= $disabledAttr ?>
                                >
                                    <option value=""><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_STAGE_NONE')) ?></option>
                                    <?php foreach ($stages as $stageId => $stageName): ?>
                                        <option
                                            value="<?= $h((string)$stageId) ?>"
                                            <?= ((string)$stageId === (string)$selected) ? ' selected="selected"' : '' ?>
                                        ><?= $h((string)$stageName . ' [' . (string)$stageId . ']') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="heading">
                        <td colspan="2"><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_GROUP_SYSTEM_STATES')) ?></td>
                    </tr>
                    <?php foreach ($systemStateLabels as $stateKey => $stateLabel): ?>
                        <?php $selected = $mapping[$stateKey] ?? ''; ?>
                        <tr>
                            <td><strong><?= $h($stateLabel) ?></strong></td>
                            <td>
                                <select
                                    name="pipelines[<?= (int)$categoryId ?>][mapping][<?= $h($stateKey) ?>]"
                                    <?= $disabledAttr ?>
                                >
                                    <option value=""><?= $h((string)Loc::getMessage('BX_ORDERDEALSYNC_SETTINGS_STAGE_NONE')) ?></option>
                                    <?php foreach ($stages as $stageId => $stageName): ?>
                                        <option
                                            value="<?= $h((string)$stageId) ?>"
                                            <?= ((string)$stageId === (string)$selected) ? ' selected="selected"' : '' ?>
                                        ><?= $h((string)$stageName . ' [' . (string)$stageId . ']') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </td>
        </tr>
    <?php endforeach; ?>

    <?php
    $tabControl->Buttons([
        'disabled' => !$canWrite,
        'btnSave' => $canWrite,
        'btnApply' => $canWrite,
        'btnCancel' => false,
    ]);
    $tabControl->End();
    ?>
</form>
<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
