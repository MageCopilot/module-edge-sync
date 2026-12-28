<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use MageCopilot\EdgeSync\Model\BrandingConfig;
use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Schema\StorefrontConfigSchema;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Publishes Magento Admin storefront branding overrides into Typesense RAM.
 */
class StorefrontBrandingPublisher
{
    private const HEX_COLOR_REGEX = '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/';

    /**
     * @param BrandingConfig $brandingConfig
     * @param Config $config
     * @param TypesenseClient $typesenseClient
     * @param StorefrontConfigSchema $schema
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly BrandingConfig $brandingConfig,
        private readonly Config $config,
        private readonly TypesenseClient $typesenseClient,
        private readonly StorefrontConfigSchema $schema,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Validate whether a CSS hex color string matches 3 or 6 digit hex format.
     *
     * @param string $color
     * @return bool
     */
    public function isValidHexColor(string $color): bool
    {
        return preg_match(self::HEX_COLOR_REGEX, trim($color)) === 1;
    }

    /**
     * Ensure the storefront_config collection exists in Typesense.
     *
     * @return void
     */
    public function ensureCollection(): void
    {
        if (!$this->typesenseClient->collectionExists(StorefrontConfigSchema::COLLECTION_NAME)) {
            $this->typesenseClient->createCollection(
                $this->schema->getSchema(StorefrontConfigSchema::COLLECTION_NAME)
            );
        }
    }

    /**
     * Build the partial BrandConfig JSON override array for a given store view.
     *
     * @param int $storeId
     * @return array<string, mixed>
     */
    public function buildBrandPayload(int $storeId): array
    {
        $settings = $this->brandingConfig->getStoreSettings($storeId);
        $payload = [];

        $identity = array_filter([
            'brandName' => $settings['brand_name'],
            'brandSubtitle' => $settings['brand_subtitle'],
        ], static fn (string $v): bool => $v !== '');
        if ($this->isSafeUrl($settings['logo_url'])) {
            $identity['logoLightUrl'] = $settings['logo_url'];
            $identity['logoDarkUrl'] = $settings['logo_url'];
        }
        if ($identity !== []) {
            $payload['identity'] = $identity;
        }

        $theme = [];
        $colorMap = [
            'primary_color' => 'primary',
            'secondary_color' => 'secondary',
            'surface_color' => 'surface',
        ];
        foreach ($colorMap as $cfgKey => $themeKey) {
            $rawColor = $settings[$cfgKey];
            if ($rawColor === '') {
                continue;
            }
            if (!$this->isValidHexColor($rawColor)) {
                $this->logger->warning(
                    sprintf('[MageCopilot_EdgeSync] Invalid hex for "%s" on store %d: %s', $cfgKey, $storeId, $rawColor)
                );
                continue;
            }
            $theme[$themeKey] = $rawColor;
        }
        if ($theme !== []) {
            $payload['theme'] = $theme;
        }

        $hero = ['variant' => $settings['hero_variant']];
        $heroFields = [
            'hero_title' => 'titleLine1',
            'hero_subtitle' => 'subtitle',
            'hero_cta_label' => 'primaryCtaLabel',
        ];
        foreach ($heroFields as $cfgKey => $heroKey) {
            if ($settings[$cfgKey] !== '') {
                $hero[$heroKey] = $settings[$cfgKey];
            }
        }
        if ($this->isSafeUrl($settings['hero_banner_url'])) {
            $hero['bannerImageUrl'] = $settings['hero_banner_url'];
        }
        $payload['hero'] = $hero;

        return $payload;
    }

    /**
     * Publish storefront branding document for a single store view.
     *
     * @param int $storeId
     * @return array<string, mixed>
     */
    public function publishForStore(int $storeId): array
    {
        $storeCode = (string) $this->storeManager->getStore($storeId)->getCode();
        if (!$this->config->isEnabled($storeId)) {
            return [
                'store_code' => $storeCode,
                'published' => false,
                'skipped' => true,
                'deleted' => false,
                'reason' => 'edgesync_disabled',
            ];
        }

        if (!$this->brandingConfig->isEnabled($storeId)) {
            $deleted = false;
            if ($this->typesenseClient->collectionExists(StorefrontConfigSchema::COLLECTION_NAME)) {
                $deleted = $this->typesenseClient->deleteDocument(
                    StorefrontConfigSchema::COLLECTION_NAME,
                    $storeCode
                );
            }
            return [
                'store_code' => $storeCode,
                'published' => false,
                'skipped' => true,
                'deleted' => $deleted,
                'reason' => 'disabled',
            ];
        }

        $this->ensureCollection();
        $preset = $this->brandingConfig->getPreset($storeId);
        $brandJson = json_encode($this->buildBrandPayload($storeId), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($brandJson === false) {
            throw new \RuntimeException('Failed to encode storefront branding payload as JSON.');
        }

        $document = [
            'id' => $storeCode,
            'store_code' => $storeCode,
            'preset' => $preset,
            'brand_json' => $brandJson,
            'updated_at_ms' => (int) round(microtime(true) * 1000),
        ];
        $result = $this->typesenseClient->importDocuments(
            StorefrontConfigSchema::COLLECTION_NAME,
            [$document],
            'upsert'
        );

        return [
            'store_code' => $storeCode,
            'published' => true,
            'skipped' => false,
            'preset' => $preset,
            'success' => (bool) ($result['success'] ?? false),
        ];
    }

    /**
     * Publish storefront branding configuration for all active store views.
     *
     * @return array<string, mixed>
     */
    public function publishAllStores(): array
    {
        $publishedCount = 0;
        $skippedCount = 0;
        $stores = [];

        foreach ($this->storeManager->getStores(false) as $store) {
            $storeId = (int) $store->getId();
            if ($storeId <= 0) {
                continue;
            }
            $res = $this->publishForStore($storeId);
            $stores[] = $res;
            !empty($res['published']) ? $publishedCount++ : $skippedCount++;
        }

        return ['published_count' => $publishedCount, 'skipped_count' => $skippedCount, 'stores' => $stores];
    }

    /**
     * Validate HTTPS/HTTP or relative media URL without dangerous URI schemes.
     *
     * @param string $url
     * @return bool
     */
    private function isSafeUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/\s/', $trimmed) === 1) {
            return false;
        }
        return str_starts_with($trimmed, '/') || preg_match('#^https?://#i', $trimmed) === 1;
    }
}
