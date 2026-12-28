<?php

declare(strict_types=1);

namespace Bx\OrderDealSync\Admin;

use Bx\OrderDealSync\Config;
use Bx\OrderDealSync\OrderState;

/**
 * Parses/sanitizes admin settings POST data and persists via Config.
 *
 * Also detects duplicate stage mappings within a pipeline so the UI can warn
 * (non-blocking) when several order states point at the same deal stage.
 */
final class SettingsFormHandler
{
    private Config $config;

    public function __construct(?Config $config = null)
    {
        $this->config = $config ?? new Config();
    }

    /**
     * Persist global toggles from POST (unchecked checkboxes are treated as off).
     *
     * Expected keys: enabled, order_to_deal, deal_to_order, logging.
     *
     * @param array<string, mixed> $post
     */
    public function saveGeneralSettings(array $post): void
    {
        $parsed = $this->parseGeneralSettings($post);

        $this->config->setEnabled($parsed['enabled']);
        $this->config->setOrderToDealEnabled($parsed['order_to_deal']);
        $this->config->setDealToOrderEnabled($parsed['deal_to_order']);
        $this->config->setLoggingEnabled($parsed['logging']);
    }

    /**
     * @param array<string, mixed> $post
     * @return array{
     *     enabled: bool,
     *     order_to_deal: bool,
     *     deal_to_order: bool,
     *     logging: bool
     * }
     */
    public function parseGeneralSettings(array $post): array
    {
        return [
            'enabled' => $this->isChecked($post, 'enabled'),
            'order_to_deal' => $this->isChecked($post, 'order_to_deal'),
            'deal_to_order' => $this->isChecked($post, 'deal_to_order'),
            'logging' => $this->isChecked($post, 'logging'),
        ];
    }

    /**
     * Persist per-pipeline enabled flag + mapping from POST.
     *
     * Expected shape:
     *   pipelines[<categoryId>][enabled] = 'Y'|1|true
     *   pipelines[<categoryId>][mapping][<orderStateKey>] = <dealStageId>|''
     *
     * @param array<string, mixed> $post
     * @return array<int, array<string, list<string>>> categoryId => stageId => orderStateKeys (duplicates only)
     */
    public function savePipelineConfig(array $post): array
    {
        $pipelines = $post['pipelines'] ?? null;
        if (!is_array($pipelines)) {
            return [];
        }

        $duplicateWarnings = [];

        foreach ($pipelines as $rawCategoryId => $rawData) {
            if (!is_array($rawData)) {
                continue;
            }

            if (!is_int($rawCategoryId) && !is_string($rawCategoryId)) {
                continue;
            }

            if (is_string($rawCategoryId) && !ctype_digit($rawCategoryId) && $rawCategoryId !== '0') {
                continue;
            }

            $categoryId = max(0, (int)$rawCategoryId);
            $enabled = $this->isChecked($rawData, 'enabled');
            $mapping = $this->parsePipelineMapping($rawData['mapping'] ?? null);

            $this->config->savePipeline($categoryId, $enabled, $mapping);

            $saved = $this->config->getPipelineMapping($categoryId);
            $duplicates = $this->findDuplicateStageMappings($saved);
            if ($duplicates !== []) {
                $duplicateWarnings[$categoryId] = $duplicates;
            }
        }

        return $duplicateWarnings;
    }

    /**
     * Detect deal stages mapped from more than one order-state key.
     *
     * @param array<string, string> $mapping orderStateKey => dealStageId
     * @return array<string, list<string>> stageId => list of orderStateKeys (only duplicates)
     */
    public function findDuplicateStageMappings(array $mapping): array
    {
        $byStage = [];

        foreach ($mapping as $stateKey => $stageId) {
            if (!is_string($stateKey) && !is_int($stateKey)) {
                continue;
            }

            $normalized = OrderState::normalizeKey((string)$stateKey);
            if ($normalized === null) {
                continue;
            }

            $stage = trim((string)$stageId);
            if ($stage === '') {
                continue;
            }

            $byStage[$stage][] = $normalized;
        }

        $duplicates = [];
        foreach ($byStage as $stageId => $keys) {
            $unique = array_values(array_unique($keys));
            if (count($unique) > 1) {
                $duplicates[(string)$stageId] = $unique;
            }
        }

        return $duplicates;
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    /**
     * @param mixed $raw
     * @return array<string, string|null>
     */
    private function parsePipelineMapping(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $mapping = [];
        foreach ($raw as $stateKey => $stageId) {
            if (!is_string($stateKey) && !is_int($stateKey)) {
                continue;
            }

            $normalized = OrderState::normalizeKey((string)$stateKey);
            if ($normalized === null) {
                continue;
            }

            if ($stageId === null || $stageId === false) {
                $mapping[$normalized] = null;
                continue;
            }

            $stage = trim((string)$stageId);
            $mapping[$normalized] = $stage === '' ? null : $stage;
        }

        return $mapping;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function isChecked(array $data, string $key): bool
    {
        if (!array_key_exists($key, $data)) {
            return false;
        }

        $value = $data[$key];
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int)$value !== 0;
        }

        if (!is_string($value) && !is_numeric($value)) {
            return false;
        }

        $normalized = strtoupper(trim((string)$value));

        return $normalized === 'Y'
            || $normalized === '1'
            || $normalized === 'ON'
            || $normalized === 'TRUE'
            || $normalized === 'YES';
    }
}
