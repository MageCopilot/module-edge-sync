<?php

/**
 * MageCopilot - AI-Powered Store Operations Platform
 *
 * @category  MageCopilot
 * @package   MageCopilot_EdgeSync
 * @author    MageCopilot Team
 * @copyright Copyright (c) 2026 MageCopilot
 * @license   Proprietary
 */

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service\Mapper;

use MageCopilot\EdgeSync\Service\DynamicAttributeResolver;
use Magento\Catalog\Model\Product;
use Psr\Log\LoggerInterface;

/**
 * Extracts and normalizes dynamic EAV filterable/searchable attributes onto Typesense product documents.
 */
class DynamicAttributeMapper
{
    /**
     * @param ProductAttributeHelper        $attributeHelper
     * @param LoggerInterface               $logger
     * @param DynamicAttributeResolver|null $dynamicAttributeResolver
     */
    public function __construct(
        private readonly ProductAttributeHelper $attributeHelper,
        private readonly LoggerInterface $logger,
        private readonly ?DynamicAttributeResolver $dynamicAttributeResolver = null
    ) {
    }

    /**
     * Clear cached dynamic attribute metadata.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->dynamicAttributeResolver?->resetRuntimeCache();
    }

    /**
     * Append resolved dynamic EAV attributes onto the Typesense product document under attr_*.
     *
     * @param Product $product
     * @param array   $doc
     * @return array
     * @phpstan-param array<string, mixed> $doc
     * @phpstan-return array<string, mixed>
     */
    public function append(Product $product, array $doc): array
    {
        if ($this->dynamicAttributeResolver === null) {
            return $doc;
        }

        foreach ($this->dynamicAttributeResolver->resolveAttributes() as $attr) {
            $code = $attr['attribute_code'];
            if (in_array($code, ['color', 'size', 'brand'], true)) {
                continue;
            }

            $fieldName = $attr['field_name'];
            if (array_key_exists($fieldName, $doc)) {
                continue;
            }

            $value = $this->extractDynamicAttributeValue(
                $product,
                $code,
                $attr['typesense_type'],
                $attr['frontend_input']
            );
            if ($value !== null) {
                $doc[$fieldName] = $value;
            }
        }

        return $doc;
    }

    /**
     * Extract and normalize a dynamic EAV attribute value matching its Typesense schema type.
     *
     * @param Product $product
     * @param string  $code
     * @param string  $typesenseType
     * @param string  $frontendInput
     * @return array|bool|float|string|null
     * @phpstan-return list<string>|bool|float|string|null
     */
    private function extractDynamicAttributeValue(
        Product $product,
        string $code,
        string $typesenseType,
        string $frontendInput
    ): array|bool|float|string|null {
        if ($typesenseType === 'string[]') {
            return $this->extractDynamicOptionLabels($product, $code, $frontendInput);
        }

        if ($typesenseType === 'bool') {
            $raw = $product->getData($code);
            if ($raw === null || $raw === '') {
                return null;
            }
            if (is_bool($raw)) {
                return $raw;
            }
            if (is_numeric($raw)) {
                return ((int) $raw) === 1;
            }
            return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes'], true);
        }

        if ($typesenseType === 'float') {
            $raw = $product->getData($code);
            return is_numeric($raw) ? (float) $raw : null;
        }

        $val = $this->attributeHelper->getAttributeText($product, $code);
        return ($val !== null && trim($val) !== '') ? trim($val) : null;
    }

    /**
     * Extract translated option labels for select, multiselect, and swatch attributes.
     *
     * @param Product $product
     * @param string  $code
     * @param string  $frontendInput
     * @return array|null
     * @phpstan-return list<string>|null
     */
    private function extractDynamicOptionLabels(Product $product, string $code, string $frontendInput): ?array
    {
        $textVal = false;
        try {
            $textVal = $product->getAttributeText($code);
        } catch (\Throwable $e) {
            $this->logger->debug(sprintf(
                '[MageCopilot_EdgeSync] Failed reading attribute text for "%s": %s',
                $code,
                $e->getMessage()
            ));
        }

        $labels = [];
        if (is_array($textVal)) {
            $labels = $textVal;
        } elseif (is_string($textVal) && trim($textVal) !== '') {
            $labels = $frontendInput === 'multiselect' ? explode(',', $textVal) : [$textVal];
        } else {
            $raw = $product->getData($code);
            if (is_array($raw)) {
                $labels = $raw;
            } elseif (is_string($raw) && trim($raw) !== '' && preg_match('/^\d+(,\d+)*$/', trim($raw)) !== 1) {
                $labels = $frontendInput === 'multiselect' ? explode(',', $raw) : [$raw];
            }
        }

        $clean = [];
        foreach ($labels as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $trimmed = trim((string) $item);
            if ($trimmed !== '' && !in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }

        return $clean !== [] ? $clean : null;
    }
}
