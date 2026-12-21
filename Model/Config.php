<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const XML_PATH_ENABLED = 'magecopilot_edgesync/general/enabled';
    private const XML_PATH_HOST = 'magecopilot_edgesync/general/typesense_host';
    private const XML_PATH_NODES = 'magecopilot_edgesync/general/typesense_nodes';
    private const XML_PATH_API_KEY = 'magecopilot_edgesync/general/typesense_api_key';
    private const XML_PATH_COLLECTION = 'magecopilot_edgesync/general/collection_name';
    private const XML_PATH_BATCH_SIZE = 'magecopilot_edgesync/general/batch_size';
    private const XML_PATH_MVIEW_SAFETY_NET_ENABLED = 'magecopilot_edgesync/mview/safety_net_enabled';
    private const XML_PATH_MVIEW_DISPATCH_LIMIT = 'magecopilot_edgesync/mview/dispatch_limit';
    private const XML_PATH_MVIEW_CHUNK_SIZE = 'magecopilot_edgesync/mview/chunk_size';
    private const XML_PATH_MVIEW_MASSIVE_THRESHOLD = 'magecopilot_edgesync/mview/massive_batch_threshold';
    private const XML_PATH_EMBEDDING_ENABLED = 'magecopilot_edgesync/embedding/enabled';
    private const XML_PATH_EMBEDDING_PROVIDER = 'magecopilot_edgesync/embedding/provider';
    private const XML_PATH_EMBEDDING_API_KEY = 'magecopilot_edgesync/embedding/api_key';
    private const XML_PATH_EMBEDDING_MODEL = 'magecopilot_edgesync/embedding/model';
    private const XML_PATH_EMBEDDING_DIMENSIONS = 'magecopilot_edgesync/embedding/dimensions';
    private const XML_PATH_AUTO_DISCOVER_ATTRIBUTES =
        'magecopilot_edgesync/catalog/auto_discover_filterable_attributes';
    private const XML_PATH_EXTRA_FACET_ATTRIBUTES = 'magecopilot_edgesync/catalog/extra_facet_attributes';
    private const XML_PATH_EXCLUDED_ATTRIBUTES = 'magecopilot_edgesync/catalog/excluded_attributes';

    /**
     * Default core attributes excluded from dynamic attr_* export.
     */
    public const DEFAULT_EXCLUDED_ATTRIBUTES = [
        'status',
        'visibility',
        'tax_class_id',
        'price',
        'special_price',
        'weight',
        'sku',
        'name',
        'description',
        'short_description',
        'url_key',
        'image',
        'small_image',
        'thumbnail',
        'media_gallery',
        'tier_price',
    ];

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        private ScopeConfigInterface $scopeConfig,
        private EncryptorInterface $encryptor
    ) {
    }

    public function isEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function getHost(?int $storeId = null): string
    {
        $host = (string) $this->scopeConfig->getValue(self::XML_PATH_HOST, ScopeInterface::SCOPE_STORE, $storeId);
        return rtrim($host ?: 'http://typesense:8108', '/');
    }

    /**
     * Resolve configured Typesense cluster node URLs for multi-node HA failover.
     *
     * @param int|null $storeId
     * @return list<string>
     */
    public function getNodes(?int $storeId = null): array
    {
        $rawNodes = (string) $this->scopeConfig->getValue(
            self::XML_PATH_NODES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $nodes = [];

        if (trim($rawNodes) !== '') {
            $parts = preg_split('/[\s,]+/', trim($rawNodes)) ?: [];
            foreach ($parts as $candidate) {
                $normalized = rtrim(trim($candidate), '/');
                if ($normalized !== '' && !in_array($normalized, $nodes, true)) {
                    $nodes[] = $normalized;
                }
            }
        }

        if ($nodes === []) {
            $nodes[] = $this->getHost($storeId);
        }

        return $nodes;
    }

    public function getApiKey(?int $storeId = null): string
    {
        $raw = (string) $this->scopeConfig->getValue(self::XML_PATH_API_KEY, ScopeInterface::SCOPE_STORE, $storeId);
        if ($raw === '') {
            return '';
        }

        try {
            $decrypted = $this->encryptor->decrypt($raw);
            if ($decrypted !== '') {
                return trim((string) $decrypted);
            }
        } catch (\Throwable) {
            // Return plain string if not encrypted
        }

        return trim($raw);
    }

    public function getCollectionName(?int $storeId = null): string
    {
        $col = (string) $this->scopeConfig->getValue(self::XML_PATH_COLLECTION, ScopeInterface::SCOPE_STORE, $storeId);
        return $col ?: 'products';
    }

    public function getBatchSize(?int $storeId = null): int
    {
        $size = (int) $this->scopeConfig->getValue(self::XML_PATH_BATCH_SIZE, ScopeInterface::SCOPE_STORE, $storeId);
        return $size > 0 ? $size : 250;
    }

    public function isEmbeddingEnabled(?int $storeId = null): bool
    {
        $val = $this->scopeConfig->getValue(self::XML_PATH_EMBEDDING_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
        return $val === null ? true : (bool) $val;
    }

    public function getEmbeddingProvider(?int $storeId = null): string
    {
        $provider = (string) $this->scopeConfig->getValue(self::XML_PATH_EMBEDDING_PROVIDER, ScopeInterface::SCOPE_STORE, $storeId);
        return $provider ?: 'deterministic';
    }

    public function getEmbeddingApiKey(?int $storeId = null): string
    {
        $raw = (string) $this->scopeConfig->getValue(self::XML_PATH_EMBEDDING_API_KEY, ScopeInterface::SCOPE_STORE, $storeId);
        if ($raw !== '') {
            try {
                $decrypted = $this->encryptor->decrypt($raw);
                if ($decrypted !== '') {
                    return trim((string) $decrypted);
                }
            } catch (\Throwable) {
                // Fallback to plain
            }
            return trim($raw);
        }

        return (string) (getenv('OPENAI_API_KEY') ?: (getenv('GEMINI_API_KEY') ?: ''));
    }

    public function getEmbeddingModel(?int $storeId = null): string
    {
        $model = (string) $this->scopeConfig->getValue(self::XML_PATH_EMBEDDING_MODEL, ScopeInterface::SCOPE_STORE, $storeId);
        return $model ?: 'text-embedding-3-small';
    }

    public function getEmbeddingDimensions(?int $storeId = null): int
    {
        $dim = (int) $this->scopeConfig->getValue(self::XML_PATH_EMBEDDING_DIMENSIONS, ScopeInterface::SCOPE_STORE, $storeId);
        return $dim > 0 ? $dim : 512;
    }

    /**
     * Check whether the 1-minute Mview changelog safety-net dispatcher is enabled.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isMviewSafetyNetEnabled(?int $storeId = null): bool
    {
        $val = $this->scopeConfig->getValue(
            self::XML_PATH_MVIEW_SAFETY_NET_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $val === null ? true : (bool) $val;
    }

    /**
     * Maximum number of changelog IDs dispatched per Mview safety-net cron run.
     *
     * @param int|null $storeId
     * @return int
     */
    public function getMviewDispatchLimit(?int $storeId = null): int
    {
        $limit = (int) $this->scopeConfig->getValue(
            self::XML_PATH_MVIEW_DISPATCH_LIMIT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $limit > 0 ? $limit : 500;
    }

    /**
     * Number of product IDs packed per AMQP message by Mview dispatchers.
     *
     * @param int|null $storeId
     * @return int
     */
    public function getMviewChunkSize(?int $storeId = null): int
    {
        $chunkSize = (int) $this->scopeConfig->getValue(
            self::XML_PATH_MVIEW_CHUNK_SIZE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $chunkSize > 0 ? $chunkSize : 100;
    }

    /**
     * Threshold above which failed AMQP dispatches defer to staggered Mview changelog.
     *
     * @param int|null $storeId
     * @return int
     */
    public function getMassiveBatchThreshold(?int $storeId = null): int
    {
        $threshold = (int) $this->scopeConfig->getValue(
            self::XML_PATH_MVIEW_MASSIVE_THRESHOLD,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $threshold > 0 ? $threshold : 5000;
    }

    /**
     * Check whether automatic EAV attribute discovery is enabled.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isAutoDiscoverAttributesEnabled(?int $storeId = null): bool
    {
        $val = $this->scopeConfig->getValue(
            self::XML_PATH_AUTO_DISCOVER_ATTRIBUTES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $val === null ? true : (bool) $val;
    }

    /**
     * Get extra attribute codes configured for forced dynamic facet export.
     *
     * @param int|null $storeId
     * @return list<string>
     */
    public function getExtraFacetAttributes(?int $storeId = null): array
    {
        $raw = (string) $this->scopeConfig->getValue(
            self::XML_PATH_EXTRA_FACET_ATTRIBUTES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $this->parseCsvAttributeCodes($raw);
    }

    /**
     * Get attribute codes excluded from dynamic attr_* export.
     *
     * @param int|null $storeId
     * @return list<string>
     */
    public function getExcludedAttributes(?int $storeId = null): array
    {
        $raw = $this->scopeConfig->getValue(
            self::XML_PATH_EXCLUDED_ATTRIBUTES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($raw === null) {
            return self::DEFAULT_EXCLUDED_ATTRIBUTES;
        }
        return $this->parseCsvAttributeCodes((string) $raw);
    }

    /**
     * Parse a comma-separated list of EAV attribute codes into normalized unique lowercase identifiers.
     *
     * @param string $raw
     * @return list<string>
     */
    private function parseCsvAttributeCodes(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }

        $codes = [];
        foreach (explode(',', $trimmed) as $part) {
            $code = strtolower(trim($part));
            if ($code !== '' && preg_match('/^[a-z][a-z0-9_]*$/', $code) === 1 && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
