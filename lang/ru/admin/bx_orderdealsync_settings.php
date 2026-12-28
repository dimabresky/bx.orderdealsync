<?php

$MESS['BX_ORDERDEALSYNC_SETTINGS_TITLE'] = 'Синхронизация статусов заказов и стадий сделок';
$MESS['BX_ORDERDEALSYNC_SETTINGS_ACCESS_DENIED'] = 'Доступ запрещён';
$MESS['BX_ORDERDEALSYNC_SETTINGS_MODULE_ERROR'] = 'Не удалось подключить модуль bx.orderdealsync (требуются также sale и crm).';
$MESS['BX_ORDERDEALSYNC_SETTINGS_SAVED'] = 'Настройки сохранены.';
$MESS['BX_ORDERDEALSYNC_SETTINGS_TAB_GENERAL'] = 'Основные настройки';
$MESS['BX_ORDERDEALSYNC_SETTINGS_TAB_GENERAL_TITLE'] = 'Глобальные флаги синхронизации';
$MESS['BX_ORDERDEALSYNC_SETTINGS_TAB_MAPPING'] = 'Маппинг статусов и стадий';
$MESS['BX_ORDERDEALSYNC_SETTINGS_TAB_MAPPING_TITLE'] = 'Соответствие статусов/состояний заказов стадиям сделок по воронкам';
$MESS['BX_ORDERDEALSYNC_SETTINGS_ORDER_TO_DEAL'] = 'Заказ → Сделка';
$MESS['BX_ORDERDEALSYNC_SETTINGS_DEAL_TO_ORDER'] = 'Сделка → Заказ';
$MESS['BX_ORDERDEALSYNC_SETTINGS_LOGGING'] = 'Включить логирование';
$MESS['BX_ORDERDEALSYNC_SETTINGS_LOG_FILE'] = 'Файл лога';
$MESS['BX_ORDERDEALSYNC_SETTINGS_PIPELINE_ENABLED'] = 'Включить синхронизацию для этой воронки';
$MESS['BX_ORDERDEALSYNC_SETTINGS_PIPELINE_DEFAULT'] = 'Общая воронка';
$MESS['BX_ORDERDEALSYNC_SETTINGS_COL_ORDER_STATE'] = 'Статус / состояние заказа';
$MESS['BX_ORDERDEALSYNC_SETTINGS_COL_DEAL_STAGE'] = 'Стадия сделки';
$MESS['BX_ORDERDEALSYNC_SETTINGS_STAGE_NONE'] = '— Не синхронизировать —';
$MESS['BX_ORDERDEALSYNC_SETTINGS_STATE_PAYED_Y'] = 'Оплачено (PAYED = Y)';
$MESS['BX_ORDERDEALSYNC_SETTINGS_STATE_CANCELED_Y'] = 'Отменено (CANCELED = Y)';
$MESS['BX_ORDERDEALSYNC_SETTINGS_PRIORITY_HINT'] = 'Приоритет при одновременном изменении нескольких признаков: CANCELED = Y → PAYED = Y → STATUS_ID (актуально для обмена с 1С).';
$MESS['BX_ORDERDEALSYNC_SETTINGS_DUP_WARNING'] = 'Внимание: несколько состояний заказа сопоставлены с одной стадией сделки. При синхронизации «сделка → заказ» будет выбрано одно состояние по правилам приоритета.';
$MESS['BX_ORDERDEALSYNC_SETTINGS_DUP_ITEM'] = 'Стадия «#STAGE#»: #KEYS#';
$MESS['BX_ORDERDEALSYNC_SETTINGS_NO_CATEGORIES'] = 'Воронки сделок CRM не найдены.';
$MESS['BX_ORDERDEALSYNC_SETTINGS_NO_STATUSES'] = 'Статусы заказов не найдены.';
$MESS['BX_ORDERDEALSYNC_SETTINGS_READ_ONLY'] = 'Режим только для чтения. Для изменения настроек нужны права на запись.';
$MESS['BX_ORDERDEALSYNC_SETTINGS_SAVE'] = 'Сохранить';
$MESS['BX_ORDERDEALSYNC_SETTINGS_APPLY'] = 'Применить';
