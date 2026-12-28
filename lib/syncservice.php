<?php

declare(strict_types=1);

namespace Bx\OrderDealSync;

/**
 * Bidirectional order ↔ deal synchronization engine.
 *
 * Dependencies are constructor-injectable (with Bitrix defaults when null)
 * so sync flows stay unit-testable in CLI without a Bitrix runtime.
 */
final class SyncService
{
    private Config $config;
    private BindingResolver $bindings;
    private Logger $logger;

    /**
     * Read deal STAGE_ID / CATEGORY_ID.
     *
     * @var callable(int): (?array{STAGE_ID?: string, CATEGORY_ID?: int|string})
     */
    private $dealReader;

    /**
     * Update deal STAGE_ID. Must return ['success' => bool, 'errors' => list<string>].
     *
     * @var callable(int, string): array{success: bool, errors?: list<string>}
     */
    private $dealUpdater;

    /**
     * Load order snapshot for deal→order sync.
     *
     * @var callable(int): (?array{
     *     STATUS_ID?: string,
     *     PAYED?: string,
     *     CANCELED?: string,
     *     shipment_status?: string|null,
     *     has_non_system_shipment?: bool,
     *     payments?: list<array{paid?: bool}>
     * })
     */
    private $orderReader;

    /**
     * Apply an order-state key to an order.
     * Must return ['success' => bool, 'skipped' => bool, 'errors' => list<string>].
     *
     * @var callable(int, string, array): array{success: bool, skipped?: bool, errors?: list<string>}
     */
    private $orderUpdater;

    /**
     * @param callable(int): (?array{STAGE_ID?: string, CATEGORY_ID?: int|string})|null $dealReader
     * @param callable(int, string): array{success: bool, errors?: list<string>}|null $dealUpdater
     * @param callable(int): (?array)|null $orderReader
     * @param callable(int, string, array): array{success: bool, skipped?: bool, errors?: list<string>}|null $orderUpdater
     */
    public function __construct(
        ?Config $config = null,
        ?BindingResolver $bindings = null,
        ?Logger $logger = null,
        ?callable $dealReader = null,
        ?callable $dealUpdater = null,
        ?callable $orderReader = null,
        ?callable $orderUpdater = null
    ) {
        $this->config = $config ?? new Config();
        $this->bindings = $bindings ?? new BindingResolver();
        $this->logger = $logger ?? new Logger($this->config);
        $this->dealReader = $dealReader ?? $this->defaultDealReader();
        $this->dealUpdater = $dealUpdater ?? $this->defaultDealUpdater();
        $this->orderReader = $orderReader ?? $this->defaultOrderReader();
        $this->orderUpdater = $orderUpdater ?? $this->defaultOrderUpdater();
    }

    /**
     * Push order STATUS_ID / PAYED / CANCELED / delivery STATUS_ID changes to the linked deal STAGE_ID.
     *
     * @param object $order Duck-typed order: getId(): int|string, getField(string): mixed
     * @param array<string, mixed> $oldValues Previous values of modified fields (OnSaleOrderSaved VALUES)
     */
    public function syncOrderToDeal(object $order, array $oldValues = []): void
    {
        if (SyncGuard::isActive()) {
            return;
        }

        if (!$this->config->isOrderToDealEnabled()) {
            return;
        }

        if (!method_exists($order, 'getId') || !method_exists($order, 'getField')) {
            $this->logger->warning('syncOrderToDeal: order missing getId/getField');

            return;
        }

        $orderId = (int)$order->getId();
        if ($orderId <= 0) {
            return;
        }

        $changedKeys = $this->detectChangedOrderStateKeys($order, $oldValues);
        if ($changedKeys === []) {
            return;
        }

        $this->applyOrderStateKeysToDeal($orderId, $changedKeys);
    }

    /**
     * Push a non-system shipment STATUS_ID change to the linked deal STAGE_ID.
     *
     * Used by sale:OnSaleShipmentEntitySaved. System shipments are ignored.
     *
     * @param object $shipment Duck-typed shipment: isSystem(), getField(), getOrder()
     * @param array<string, mixed> $oldValues Previous field values (VALUES from the event)
     */
    public function syncShipmentToDeal(object $shipment, array $oldValues = []): void
    {
        if (SyncGuard::isActive()) {
            return;
        }

        if (!$this->config->isOrderToDealEnabled()) {
            return;
        }

        if (method_exists($shipment, 'isSystem') && $shipment->isSystem()) {
            $this->logger->debug('syncShipmentToDeal: system shipment ignored');

            return;
        }

        if (!method_exists($shipment, 'getField')) {
            $this->logger->warning('syncShipmentToDeal: shipment missing getField');

            return;
        }

        if (!array_key_exists('STATUS_ID', $oldValues)) {
            return;
        }

        $statusId = (string)$shipment->getField('STATUS_ID');
        if ($statusId === '') {
            return;
        }

        if (strtoupper((string)$oldValues['STATUS_ID']) === strtoupper($statusId)) {
            return;
        }

        $order = null;
        if (method_exists($shipment, 'getOrder')) {
            $candidate = $shipment->getOrder();
            if (is_object($candidate)) {
                $order = $candidate;
            }
        }

        if ($order === null || !method_exists($order, 'getId')) {
            $this->logger->warning('syncShipmentToDeal: parent order unavailable');

            return;
        }

        $orderId = (int)$order->getId();
        if ($orderId <= 0) {
            return;
        }

        $this->applyOrderStateKeysToDeal($orderId, [OrderState::deliveryStatusKey($statusId)]);
    }

    /**
     * Push deal STAGE_ID change to linked order status / system state / shipment status.
     *
     * @param array<string, mixed> $fields Updated deal fields (STAGE_ID, optionally CATEGORY_ID)
     */
    public function syncDealToOrder(
        int $dealId,
        array $fields,
        ?string $previousStageId = null,
        ?int $categoryId = null
    ): void {
        if (SyncGuard::isActive()) {
            return;
        }

        if (!$this->config->isDealToOrderEnabled()) {
            return;
        }

        if ($dealId <= 0) {
            return;
        }

        $newStageId = isset($fields['STAGE_ID']) ? trim((string)$fields['STAGE_ID']) : '';
        if ($newStageId === '') {
            return;
        }

        // Require a known previous stage that actually differs from the new one.
        // Handlers pass previousStageId from OnBeforeCrmDealUpdate.
        if ($previousStageId === null || $previousStageId === $newStageId) {
            $this->logger->debug('syncDealToOrder: STAGE_ID unchanged or previous unknown', [
                'dealId' => $dealId,
                'previousStageId' => $previousStageId,
                'stageId' => $newStageId,
            ]);

            return;
        }

        if ($categoryId === null && array_key_exists('CATEGORY_ID', $fields)) {
            $categoryId = (int)$fields['CATEGORY_ID'];
        }

        if ($categoryId === null) {
            $deal = ($this->dealReader)($dealId);
            if ($deal === null) {
                $this->logger->warning('syncDealToOrder: deal not found', ['dealId' => $dealId]);

                return;
            }
            $categoryId = (int)($deal['CATEGORY_ID'] ?? 0);
        }

        if (!$this->config->isPipelineEnabled($categoryId)) {
            $this->logger->debug('syncDealToOrder: pipeline disabled', [
                'dealId' => $dealId,
                'categoryId' => $categoryId,
            ]);

            return;
        }

        $stateKey = $this->config->getOrderStateForDealStage($categoryId, $newStageId);
        if ($stateKey === null) {
            $this->logger->debug('syncDealToOrder: stage not mapped', [
                'dealId' => $dealId,
                'categoryId' => $categoryId,
                'stageId' => $newStageId,
            ]);

            return;
        }

        $orderIds = $this->bindings->getOrderIdsByDealId($dealId);
        if ($orderIds === []) {
            $this->logger->debug('syncDealToOrder: no linked orders', ['dealId' => $dealId]);

            return;
        }

        foreach ($orderIds as $orderId) {
            SyncGuard::run(function () use ($dealId, $orderId, $stateKey, $newStageId): void {
                $snapshot = ($this->orderReader)($orderId);
                if ($snapshot === null) {
                    $this->logger->warning('syncDealToOrder: order not found', [
                        'dealId' => $dealId,
                        'orderId' => $orderId,
                    ]);

                    return;
                }

                if (OrderState::isDeliveryStatusKey($stateKey)
                    && empty($snapshot['has_non_system_shipment'])
                ) {
                    $this->logger->warning('syncDealToOrder: no non-system shipment to update', [
                        'dealId' => $dealId,
                        'orderId' => $orderId,
                        'stateKey' => $stateKey,
                    ]);

                    return;
                }

                if ($this->orderAlreadyMatchesState($snapshot, $stateKey)) {
                    $this->logger->debug('syncDealToOrder: order already in target state', [
                        'dealId' => $dealId,
                        'orderId' => $orderId,
                        'stateKey' => $stateKey,
                    ]);

                    return;
                }

                $result = ($this->orderUpdater)($orderId, $stateKey, $snapshot);
                $success = (bool)($result['success'] ?? false);
                $skipped = (bool)($result['skipped'] ?? false);
                $errors = $result['errors'] ?? [];

                if ($skipped) {
                    $this->logger->debug('syncDealToOrder: order updater skipped', [
                        'dealId' => $dealId,
                        'orderId' => $orderId,
                        'stateKey' => $stateKey,
                    ]);

                    return;
                }

                if ($success) {
                    $this->logger->info('syncDealToOrder: applied', [
                        'dealId' => $dealId,
                        'orderId' => $orderId,
                        'stateKey' => $stateKey,
                        'stageId' => $newStageId,
                    ]);

                    return;
                }

                $this->logger->error('syncDealToOrder: order save failed', [
                    'dealId' => $dealId,
                    'orderId' => $orderId,
                    'stateKey' => $stateKey,
                    'errors' => $errors,
                ]);
            });
        }
    }

    /**
     * @param list<string> $changedKeys
     */
    private function applyOrderStateKeysToDeal(int $orderId, array $changedKeys): void
    {
        $dealId = $this->bindings->getDealIdByOrderId($orderId);
        if ($dealId === null) {
            $this->logger->debug('syncOrderToDeal: unbound order', ['orderId' => $orderId]);

            return;
        }

        $deal = ($this->dealReader)($dealId);
        if ($deal === null) {
            $this->logger->warning('syncOrderToDeal: deal not found', [
                'orderId' => $orderId,
                'dealId' => $dealId,
            ]);

            return;
        }

        $categoryId = (int)($deal['CATEGORY_ID'] ?? 0);
        $currentStageId = (string)($deal['STAGE_ID'] ?? '');

        if (!$this->config->isPipelineEnabled($categoryId)) {
            $this->logger->debug('syncOrderToDeal: pipeline disabled', [
                'orderId' => $orderId,
                'dealId' => $dealId,
                'categoryId' => $categoryId,
            ]);

            return;
        }

        $targetStageId = null;
        $matchedKey = null;
        foreach ($changedKeys as $stateKey) {
            $stage = $this->config->getDealStageForOrderState($categoryId, $stateKey);
            if ($stage !== null && $stage !== '') {
                $targetStageId = $stage;
                $matchedKey = $stateKey;
                break;
            }
        }

        if ($targetStageId === null || $matchedKey === null) {
            $this->logger->debug('syncOrderToDeal: no mapped stage for changed keys', [
                'orderId' => $orderId,
                'dealId' => $dealId,
                'categoryId' => $categoryId,
                'changedKeys' => $changedKeys,
            ]);

            return;
        }

        if ($currentStageId === $targetStageId) {
            $this->logger->debug('syncOrderToDeal: deal already on target stage', [
                'orderId' => $orderId,
                'dealId' => $dealId,
                'stageId' => $targetStageId,
            ]);

            return;
        }

        SyncGuard::run(function () use ($orderId, $dealId, $matchedKey, $targetStageId, $currentStageId): void {
            $result = ($this->dealUpdater)($dealId, $targetStageId);
            $success = (bool)($result['success'] ?? false);
            $errors = $result['errors'] ?? [];

            if ($success) {
                $this->logger->info('syncOrderToDeal: applied', [
                    'orderId' => $orderId,
                    'dealId' => $dealId,
                    'stateKey' => $matchedKey,
                    'fromStage' => $currentStageId,
                    'toStage' => $targetStageId,
                ]);

                return;
            }

            $this->logger->error('syncOrderToDeal: deal update failed', [
                'orderId' => $orderId,
                'dealId' => $dealId,
                'stateKey' => $matchedKey,
                'toStage' => $targetStageId,
                'errors' => $errors,
            ]);
        });
    }

    /**
     * Detect changed order-state keys in priority order:
     * CANCELED_Y → PAYED_Y → delivery_status:<CODE> → STATUS_ID.
     *
     * @param array<string, mixed> $oldValues
     * @return list<string>
     */
    private function detectChangedOrderStateKeys(object $order, array $oldValues): array
    {
        $keys = [];

        if (array_key_exists('CANCELED', $oldValues)
            && (string)$order->getField('CANCELED') === 'Y'
            && (string)$oldValues['CANCELED'] !== 'Y'
        ) {
            $keys[] = OrderState::KEY_CANCELED_Y;
        }

        if (array_key_exists('PAYED', $oldValues)
            && (string)$order->getField('PAYED') === 'Y'
            && (string)$oldValues['PAYED'] !== 'Y'
        ) {
            $keys[] = OrderState::KEY_PAYED_Y;
        }

        $deliveryKey = $this->detectChangedDeliveryStatusKey($order, $oldValues);
        if ($deliveryKey !== null) {
            $keys[] = $deliveryKey;
        }

        if (array_key_exists('STATUS_ID', $oldValues)) {
            $statusId = (string)$order->getField('STATUS_ID');
            if ($statusId !== ''
                && strtoupper((string)$oldValues['STATUS_ID']) !== strtoupper($statusId)
            ) {
                $keys[] = OrderState::statusKey($statusId);
            }
        }

        return $keys;
    }

    /**
     * Detect a changed non-system shipment STATUS_ID.
     *
     * Prefers an explicit test/helper hint in oldValues['_delivery_status_changed'],
     * then inspects the order shipment collection (original VALUES / field originals).
     *
     * @param array<string, mixed> $oldValues
     */
    private function detectChangedDeliveryStatusKey(object $order, array $oldValues): ?string
    {
        if (isset($oldValues['_delivery_status_changed'])
            && is_string($oldValues['_delivery_status_changed'])
            && $oldValues['_delivery_status_changed'] !== ''
        ) {
            return OrderState::deliveryStatusKey($oldValues['_delivery_status_changed']);
        }

        if (!method_exists($order, 'getShipmentCollection')) {
            return null;
        }

        try {
            $collection = $order->getShipmentCollection();
        } catch (\Throwable) {
            return null;
        }

        if (!is_iterable($collection)) {
            return null;
        }

        foreach ($collection as $shipment) {
            if (!is_object($shipment) || !method_exists($shipment, 'getField')) {
                continue;
            }

            if (method_exists($shipment, 'isSystem') && $shipment->isSystem()) {
                continue;
            }

            $statusId = (string)$shipment->getField('STATUS_ID');
            if ($statusId === '') {
                continue;
            }

            $oldStatus = $this->readShipmentPreviousStatusId($shipment, $oldValues);
            if ($oldStatus === null) {
                continue;
            }

            if (strtoupper($oldStatus) !== strtoupper($statusId)) {
                // Prefer the first changed non-system shipment.
                return OrderState::deliveryStatusKey($statusId);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $oldValues
     */
    private function readShipmentPreviousStatusId(object $shipment, array $oldValues): ?string
    {
        if (method_exists($shipment, 'getFields')) {
            try {
                $fields = $shipment->getFields();
                if (is_object($fields) && method_exists($fields, 'getOriginalValues')) {
                    $original = $fields->getOriginalValues();
                    if (is_array($original) && array_key_exists('STATUS_ID', $original)) {
                        return (string)$original['STATUS_ID'];
                    }
                }
            } catch (\Throwable) {
                // Fall through.
            }
        }

        $shipmentId = method_exists($shipment, 'getId') ? (string)$shipment->getId() : '';
        if ($shipmentId !== ''
            && isset($oldValues['SHIPMENT'])
            && is_array($oldValues['SHIPMENT'])
            && isset($oldValues['SHIPMENT'][$shipmentId])
            && is_array($oldValues['SHIPMENT'][$shipmentId])
            && array_key_exists('STATUS_ID', $oldValues['SHIPMENT'][$shipmentId])
        ) {
            return (string)$oldValues['SHIPMENT'][$shipmentId]['STATUS_ID'];
        }

        return null;
    }

    /**
     * @param array{
     *     STATUS_ID?: string,
     *     PAYED?: string,
     *     CANCELED?: string,
     *     shipment_status?: string|null,
     *     has_non_system_shipment?: bool
     * } $snapshot
     */
    private function orderAlreadyMatchesState(array $snapshot, string $stateKey): bool
    {
        if ($stateKey === OrderState::KEY_CANCELED_Y) {
            return (string)($snapshot['CANCELED'] ?? 'N') === 'Y';
        }

        if ($stateKey === OrderState::KEY_PAYED_Y) {
            return (string)($snapshot['PAYED'] ?? 'N') === 'Y';
        }

        $deliveryStatusId = OrderState::parseDeliveryStatusId($stateKey);
        if ($deliveryStatusId !== null) {
            return strtoupper((string)($snapshot['shipment_status'] ?? '')) === $deliveryStatusId;
        }

        $statusId = OrderState::parseStatusId($stateKey);
        if ($statusId !== null) {
            return strtoupper((string)($snapshot['STATUS_ID'] ?? '')) === $statusId;
        }

        return false;
    }

    /**
     * @return callable(int): (?array{STAGE_ID?: string, CATEGORY_ID?: int|string})
     */
    private function defaultDealReader(): callable
    {
        return static function (int $dealId): ?array {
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
        };
    }

    /**
     * @return callable(int, string): array{success: bool, errors?: list<string>}
     */
    private function defaultDealUpdater(): callable
    {
        return static function (int $dealId, string $stageId): array {
            if ($dealId <= 0 || $stageId === '' || !class_exists(\Bitrix\Main\Loader::class)) {
                return ['success' => false, 'errors' => ['CRM unavailable']];
            }

            try {
                if (!\Bitrix\Main\Loader::includeModule('crm')) {
                    return ['success' => false, 'errors' => ['CRM module not loaded']];
                }
            } catch (\Throwable $e) {
                return ['success' => false, 'errors' => [$e->getMessage()]];
            }

            if (!class_exists(\CCrmDeal::class)) {
                return ['success' => false, 'errors' => ['CCrmDeal not available']];
            }

            try {
                // Bypass current-user permission checks so 1C / cron / anonymous storefront saves work.
                // CCrmDeal::Update takes $arFields by reference — array literals fatal on PHP 8.3.
                $deal = new \CCrmDeal(false);
                $updateFields = ['STAGE_ID' => $stageId];
                $ok = $deal->Update(
                    $dealId,
                    $updateFields,
                    true,
                    true,
                    [
                        'DISABLE_USER_FIELD_CHECK' => true,
                        'CURRENT_USER' => 0,
                    ]
                );

                if ($ok) {
                    return ['success' => true, 'errors' => []];
                }

                $error = isset($deal->LAST_ERROR) ? (string)$deal->LAST_ERROR : 'CCrmDeal::Update failed';

                return ['success' => false, 'errors' => [$error !== '' ? $error : 'CCrmDeal::Update failed']];
            } catch (\Throwable $e) {
                return ['success' => false, 'errors' => [$e->getMessage()]];
            }
        };
    }

    /**
     * @return callable(int): (?array)
     */
    private function defaultOrderReader(): callable
    {
        return static function (int $orderId): ?array {
            if ($orderId <= 0 || !class_exists(\Bitrix\Main\Loader::class)) {
                return null;
            }

            try {
                if (!\Bitrix\Main\Loader::includeModule('sale')) {
                    return null;
                }
            } catch (\Throwable) {
                return null;
            }

            if (!class_exists(\Bitrix\Sale\Order::class)) {
                return null;
            }

            try {
                $order = \Bitrix\Sale\Order::load($orderId);
                if ($order === null) {
                    return null;
                }

                $payments = [];
                if (method_exists($order, 'getPaymentCollection')) {
                    foreach ($order->getPaymentCollection() as $payment) {
                        $payments[] = [
                            'paid' => method_exists($payment, 'isPaid')
                                ? (bool)$payment->isPaid()
                                : ((string)$payment->getField('PAID') === 'Y'),
                        ];
                    }
                }

                $shipmentStatus = null;
                $hasNonSystemShipment = false;
                if (method_exists($order, 'getShipmentCollection')) {
                    foreach ($order->getShipmentCollection() as $shipment) {
                        if (method_exists($shipment, 'isSystem') && $shipment->isSystem()) {
                            continue;
                        }
                        $hasNonSystemShipment = true;
                        $shipmentStatus = (string)$shipment->getField('STATUS_ID');
                        break;
                    }
                }

                return [
                    'STATUS_ID' => (string)$order->getField('STATUS_ID'),
                    'PAYED' => (string)$order->getField('PAYED'),
                    'CANCELED' => (string)$order->getField('CANCELED'),
                    'shipment_status' => $shipmentStatus,
                    'has_non_system_shipment' => $hasNonSystemShipment,
                    'payments' => $payments,
                    '_entity' => $order,
                ];
            } catch (\Throwable) {
                return null;
            }
        };
    }

    /**
     * @return callable(int, string, array): array{success: bool, skipped?: bool, errors?: list<string>}
     */
    private function defaultOrderUpdater(): callable
    {
        return static function (int $orderId, string $stateKey, array $snapshot): array {
            if ($orderId <= 0 || !class_exists(\Bitrix\Main\Loader::class)) {
                return ['success' => false, 'skipped' => false, 'errors' => ['Sale unavailable']];
            }

            try {
                if (!\Bitrix\Main\Loader::includeModule('sale')) {
                    return ['success' => false, 'skipped' => false, 'errors' => ['Sale module not loaded']];
                }
            } catch (\Throwable $e) {
                return ['success' => false, 'skipped' => false, 'errors' => [$e->getMessage()]];
            }

            if (!class_exists(\Bitrix\Sale\Order::class)) {
                return ['success' => false, 'skipped' => false, 'errors' => ['Order class not available']];
            }

            try {
                $order = $snapshot['_entity'] ?? \Bitrix\Sale\Order::load($orderId);
                if ($order === null) {
                    return ['success' => false, 'skipped' => false, 'errors' => ['Order not found']];
                }

                if ($stateKey === OrderState::KEY_CANCELED_Y) {
                    if ((string)$order->getField('CANCELED') === 'Y') {
                        return ['success' => true, 'skipped' => true, 'errors' => []];
                    }
                    $order->setField('CANCELED', 'Y');
                } elseif ($stateKey === OrderState::KEY_PAYED_Y) {
                    if ((string)$order->getField('PAYED') === 'Y') {
                        return ['success' => true, 'skipped' => true, 'errors' => []];
                    }

                    $hasPayments = false;
                    if (method_exists($order, 'getPaymentCollection')) {
                        foreach ($order->getPaymentCollection() as $payment) {
                            $hasPayments = true;
                            $isPaid = method_exists($payment, 'isPaid')
                                ? (bool)$payment->isPaid()
                                : ((string)$payment->getField('PAID') === 'Y');
                            if (!$isPaid && method_exists($payment, 'setPaid')) {
                                $payment->setPaid('Y');
                            }
                        }
                    }

                    if (!$hasPayments) {
                        $order->setField('PAYED', 'Y');
                    }
                } else {
                    $deliveryStatusId = OrderState::parseDeliveryStatusId($stateKey);
                    if ($deliveryStatusId !== null) {
                        $shipment = null;
                        if (method_exists($order, 'getShipmentCollection')) {
                            foreach ($order->getShipmentCollection() as $item) {
                                if (method_exists($item, 'isSystem') && $item->isSystem()) {
                                    continue;
                                }
                                $shipment = $item;
                                break;
                            }
                        }

                        if ($shipment === null) {
                            return [
                                'success' => false,
                                'skipped' => true,
                                'errors' => ['No non-system shipment on order'],
                            ];
                        }

                        if (strtoupper((string)$shipment->getField('STATUS_ID')) === $deliveryStatusId) {
                            return ['success' => true, 'skipped' => true, 'errors' => []];
                        }

                        $shipment->setField('STATUS_ID', $deliveryStatusId);
                    } else {
                        $statusId = OrderState::parseStatusId($stateKey);
                        if ($statusId === null) {
                            return ['success' => false, 'skipped' => false, 'errors' => ['Unknown state key: ' . $stateKey]];
                        }

                        if (strtoupper((string)$order->getField('STATUS_ID')) === $statusId) {
                            return ['success' => true, 'skipped' => true, 'errors' => []];
                        }

                        $order->setField('STATUS_ID', $statusId);
                    }
                }

                $saveResult = $order->save();
                if (is_object($saveResult) && method_exists($saveResult, 'isSuccess') && $saveResult->isSuccess()) {
                    return ['success' => true, 'skipped' => false, 'errors' => []];
                }

                $errors = [];
                if (is_object($saveResult) && method_exists($saveResult, 'getErrorMessages')) {
                    $errors = array_map('strval', (array)$saveResult->getErrorMessages());
                }

                if ($errors === []) {
                    $errors = ['Order save failed'];
                }

                return ['success' => false, 'skipped' => false, 'errors' => $errors];
            } catch (\Throwable $e) {
                return ['success' => false, 'skipped' => false, 'errors' => [$e->getMessage()]];
            }
        };
    }
}
