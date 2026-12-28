<?php

declare(strict_types=1);

namespace Bx\OrderDealSync;

/**
 * Configuration storage abstraction.
 *
 * Backed by Bitrix\Main\Config\Option (b_option) by default.
 * Storage can be swapped (e.g. to a DataManager ORM table) without changing callers
 * by injecting custom reader/writer callables.
 *
 * Global flags: deal_to_order_enabled, order_to_deal_enabled, logging_enabled.
 * Per deal pipeline (CATEGORY_ID): enabled + compact mapping orderStateKey => dealStageId.
 * Sync activates per pipeline (subject to the two direction toggles); there is no global enable flag.
 */
final class Config
{
    public const MODULE_ID = 'bx.orderdealsync';

    public const OPT_DEAL_TO_ORDER = 'deal_to_order_enabled';
    public const OPT_ORDER_TO_DEAL = 'order_to_deal_enabled';
    public const OPT_LOGGING = 'logging_enabled';

    private const PIPELINE_PREFIX = 'pipeline_';

    /** @var callable(string, string, string=): string */
    private $optionReader;

    /** @var callable(string, string, string): void */
    private $optionWriter;

    /** @var callable(string, string=): void|null */
    private $optionDeleter;

    /**
     * @param callable(string $moduleId, string $name, string $default=): string|null $reader
     * @param callable(string $moduleId, string $name, string $value): void|null $writer
     * @param callable(string $moduleId, string $name=): void|null $deleter
     */
    public function __construct(
        ?callable $reader = null,
        ?callable $writer = null,
        ?callable $deleter = null
    ) {
        $this->optionReader = $reader ?? static function (
            string $moduleId,
            string $name,
            string $default = ''
        ): string {
            if (!class_exists(\Bitrix\Main\Config\Option::class)) {
                return $default;
            }

            return (string)\Bitrix\Main\Config\Option::get($moduleId, $name, $default);
        };

        $this->optionWriter = $writer ?? static function (
            string $moduleId,
            string $name,
            string $value
        ): void {
            if (class_exists(\Bitrix\Main\Config\Option::class)) {
                \Bitrix\Main\Config\Option::set($moduleId, $name, $value);
            }
        };

        $this->optionDeleter = $deleter ?? static function (
            string $moduleId,
            string $name = ''
        ): void {
            if (class_exists(\Bitrix\Main\Config\Option::class)) {
                if ($name === '') {
                    \Bitrix\Main\Config\Option::delete($moduleId);
                } else {
                    \Bitrix\Main\Config\Option::delete($moduleId, ['name' => $name]);
                }
            }
        };
    }

    // -------------------------------------------------------------------------
    // Global flags
    // -------------------------------------------------------------------------

    public function isDealToOrderEnabled(): bool
    {
        return $this->getBool(self::OPT_DEAL_TO_ORDER, true);
    }

    public function setDealToOrderEnabled(bool $value): void
    {
        $this->setBool(self::OPT_DEAL_TO_ORDER, $value);
    }

    public function isOrderToDealEnabled(): bool
    {
        return $this->getBool(self::OPT_ORDER_TO_DEAL, true);
    }

    public function setOrderToDealEnabled(bool $value): void
    {
        $this->setBool(self::OPT_ORDER_TO_DEAL, $value);
    }

    public function isLoggingEnabled(): bool
    {
        return $this->getBool(self::OPT_LOGGING, false);
    }

    public function setLoggingEnabled(bool $value): void
    {
        $this->setBool(self::OPT_LOGGING, $value);
    }

    // -------------------------------------------------------------------------
    // Per-pipeline (CATEGORY_ID) settings
    // -------------------------------------------------------------------------

    /**
     * Whether sync is enabled for a deal pipeline (CATEGORY_ID).
     */
    public function isPipelineEnabled(int $categoryId): bool
    {
        $data = $this->readPipeline($categoryId);

        return (bool)($data['enabled'] ?? false);
    }

    public function setPipelineEnabled(int $categoryId, bool $enabled): void
    {
        $data = $this->readPipeline($categoryId);
        $data['enabled'] = $enabled;
        $this->writePipeline($categoryId, $data);
    }

    /**
     * Compact mapping: orderStateKey => dealStageId for a pipeline.
     *
     * @return array<string, string>
     */
    public function getPipelineMapping(int $categoryId): array
    {
        $data = $this->readPipeline($categoryId);

        /** @var array<string, string> $mapping */
        $mapping = $data['mapping'] ?? [];

        return $mapping;
    }

    /**
     * Save a pipeline mapping. Invalid keys/values are dropped; empty stage IDs remove the row.
     *
     * @param array<string, string|null> $mapping orderStateKey => dealStageId
     */
    public function setPipelineMapping(int $categoryId, array $mapping): void
    {
        $data = $this->readPipeline($categoryId);
        $data['mapping'] = $this->sanitizeMapping($mapping);
        $this->writePipeline($categoryId, $data);
    }

    /**
     * Save full pipeline config (enabled + mapping) atomically.
     *
     * @param array<string, string|null> $mapping
     */
    public function savePipeline(int $categoryId, bool $enabled, array $mapping): void
    {
        $this->writePipeline($categoryId, [
            'enabled' => $enabled,
            'mapping' => $this->sanitizeMapping($mapping),
        ]);
    }

    /**
     * Resolve deal STAGE_ID for a given order-state key within a pipeline.
     */
    public function getDealStageForOrderState(int $categoryId, string $stateKey): ?string
    {
        $normalized = OrderState::normalizeKey($stateKey);
        if ($normalized === null) {
            return null;
        }

        $mapping = $this->getPipelineMapping($categoryId);
        $stage = $mapping[$normalized] ?? null;

        return ($stage !== null && $stage !== '') ? $stage : null;
    }

    /**
     * Resolve order-state key for a given deal STAGE_ID within a pipeline.
     *
     * Deterministic when multiple keys map to the same stage (mirrors forward priority):
     * 1) Prefer system states (state:*), ordered by SYSTEM_STATE_KEYS (CANCELED_Y before PAYED_Y).
     * 2) Prefer delivery statuses (delivery_status:*), lexicographically smallest.
     * 3) Among order statuses (status:*), pick the lexicographically smallest key.
     */
    public function getOrderStateForDealStage(int $categoryId, string $dealStageId): ?string
    {
        $dealStageId = trim($dealStageId);
        if ($dealStageId === '') {
            return null;
        }

        $matches = [];
        foreach ($this->getPipelineMapping($categoryId) as $stateKey => $stageId) {
            if ($stageId === $dealStageId) {
                $matches[] = $stateKey;
            }
        }

        if ($matches === []) {
            return null;
        }

        if (count($matches) === 1) {
            return $matches[0];
        }

        // Prefer known system states in declared order
        foreach (OrderState::SYSTEM_STATE_KEYS as $systemKey) {
            if (in_array($systemKey, $matches, true)) {
                return $systemKey;
            }
        }

        $deliveryMatches = array_values(array_filter(
            $matches,
            static fn(string $k): bool => OrderState::isDeliveryStatusKey($k)
        ));
        sort($deliveryMatches, SORT_STRING);

        if ($deliveryMatches !== []) {
            return $deliveryMatches[0];
        }

        $statusMatches = array_values(array_filter(
            $matches,
            static fn(string $k): bool => OrderState::isStatusKey($k)
        ));
        sort($statusMatches, SORT_STRING);

        if ($statusMatches !== []) {
            return $statusMatches[0];
        }

        sort($matches, SORT_STRING);

        return $matches[0];
    }

    /**
     * Delete all stored options for this module.
     */
    public function deleteAll(): void
    {
        ($this->optionDeleter)(self::MODULE_ID);
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    private function getBool(string $name, bool $default): bool
    {
        $raw = ($this->optionReader)(self::MODULE_ID, $name, $default ? 'Y' : 'N');

        return $raw === 'Y' || $raw === '1' || $raw === 'true';
    }

    private function setBool(string $name, bool $value): void
    {
        ($this->optionWriter)(self::MODULE_ID, $name, $value ? 'Y' : 'N');
    }

    private function pipelineOptionName(int $categoryId): string
    {
        return self::PIPELINE_PREFIX . max(0, $categoryId);
    }

    /**
     * @return array{enabled?: bool, mapping?: array<string, string>}
     */
    private function readPipeline(int $categoryId): array
    {
        $raw = ($this->optionReader)(self::MODULE_ID, $this->pipelineOptionName($categoryId), '');
        if ($raw === '') {
            return ['enabled' => false, 'mapping' => []];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['enabled' => false, 'mapping' => []];
        }

        $mapping = [];
        if (isset($decoded['mapping']) && is_array($decoded['mapping'])) {
            $mapping = $this->sanitizeMapping($decoded['mapping']);
        }

        return [
            'enabled' => (bool)($decoded['enabled'] ?? false),
            'mapping' => $mapping,
        ];
    }

    /**
     * @param array{enabled: bool, mapping: array<string, string>} $data
     */
    private function writePipeline(int $categoryId, array $data): void
    {
        $payload = json_encode(
            [
                'enabled' => (bool)($data['enabled'] ?? false),
                'mapping' => $data['mapping'] ?? [],
            ],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        ($this->optionWriter)(self::MODULE_ID, $this->pipelineOptionName($categoryId), $payload);
    }

    /**
     * Drop invalid keys and empty stage values; normalize keys.
     *
     * @param array<string, mixed> $mapping
     * @return array<string, string>
     */
    private function sanitizeMapping(array $mapping): array
    {
        $clean = [];

        foreach ($mapping as $key => $stageId) {
            if (!is_string($key) && !is_int($key)) {
                continue;
            }

            $normalized = OrderState::normalizeKey((string)$key);
            if ($normalized === null) {
                continue;
            }

            if ($stageId === null || $stageId === false) {
                continue;
            }

            $stage = trim((string)$stageId);
            if ($stage === '') {
                continue;
            }

            // Basic STAGE_ID safety: letters, digits, underscore, colon (e.g. C1:NEW)
            if (!(bool)preg_match('/^[A-Za-z0-9_:]+$/', $stage)) {
                continue;
            }

            $clean[$normalized] = $stage;
        }

        ksort($clean, SORT_STRING);

        return $clean;
    }
}
