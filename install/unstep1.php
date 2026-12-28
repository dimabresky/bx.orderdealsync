<?php

use Bitrix\Main\Localization\Loc;

if (!check_bitrix_sessid()) {
    return;
}

/** @var CMain $APPLICATION */
?>
<form action="<?= $APPLICATION->GetCurPage() ?>">
    <?= bitrix_sessid_post() ?>
    <input type="hidden" name="lang" value="<?= LANGUAGE_ID ?>">
    <input type="hidden" name="id" value="bx.orderdealsync">
    <input type="hidden" name="uninstall" value="Y">
    <input type="hidden" name="step" value="2">
    <?= CAdminMessage::ShowMessage(Loc::getMessage('MOD_UNINST_WARN')) ?>
    <p>
        <label>
            <input type="radio" name="savedata" value="Y" checked>
            <?= Loc::getMessage('BX_ORDERDEALSYNC_UNINSTALL_SAVE_OPTIONS') ?>
        </label>
    </p>
    <p>
        <label>
            <input type="radio" name="savedata" value="N">
            <?= Loc::getMessage('BX_ORDERDEALSYNC_UNINSTALL_DELETE_OPTIONS') ?>
        </label>
    </p>
    <input type="submit" name="inst" value="<?= Loc::getMessage('MOD_UNINST_DEL') ?>">
</form>
