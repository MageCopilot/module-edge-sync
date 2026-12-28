<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Typed configuration reader for Storefront Branding Edge overrides.
 */
class BrandingConfig
{
    private const XML_PREFIX = 'magecopilot_edgesync/storefront_branding/';
    private const ALLOWED_PRESETS = ['default', 'nordic-outdoor', 'apex-industrial'];
    private const ALLOWED_HERO_VARIANTS = ['tech_showcase', 'editorial_banner', 'b2b_portal'];

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Check whether storefront branding sync is enabled for the store.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PREFIX . 'enabled',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Get the base preset identifier configured for the store.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getPreset(?int $storeId = null): string
    {
        $preset = trim($this->getStoreString('preset', $storeId));
        return in_array($preset, self::ALLOWED_PRESETS, true) ? $preset : 'default';
    }

    /**
     * Get the configured hero layout variant for the store.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getHeroVariant(?int $storeId = null): string
    {
        $variant = trim($this->getStoreString('hero_variant', $storeId));
        return in_array($variant, self::ALLOWED_HERO_VARIANTS, true)
            ? $variant
            : 'tech_showcase';
    }

    /**
     * Return all raw storefront branding fields for a store.
     *
     * @param int|null $storeId
     * @return array<string, string>
     */
    public function getStoreSettings(?int $storeId = null): array
    {
        $fields = [
            'brand_name',
            'brand_subtitle',
            'logo_url',
            'primary_color',
            'secondary_color',
            'surface_color',
            'hero_title',
            'hero_subtitle',
            'hero_cta_label',
            'hero_banner_url',
        ];

        $settings = [
            'preset' => $this->getPreset($storeId),
            'hero_variant' => $this->getHeroVariant($storeId),
        ];

        foreach ($fields as $field) {
            $settings[$field] = trim($this->getStoreString($field, $storeId));
        }

        return $settings;
    }

    /**
     * Read a store-scoped configuration value as string.
     *
     * @param string $field
     * @param int|null $storeId
     * @return string
     */
    private function getStoreString(string $field, ?int $storeId): string
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PREFIX . $field,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return is_scalar($value) ? (string) $value : '';
    }
}
