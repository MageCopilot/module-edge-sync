<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Model;

use MageCopilot\EdgeSync\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    private ScopeConfigInterface&MockObject $scopeConfigMock;
    private EncryptorInterface&Stub $encryptorStub;
    private Config $config;

    protected function setUp(): void
    {
        $this->scopeConfigMock = $this->createMock(ScopeConfigInterface::class);
        $this->encryptorStub = $this->createStub(EncryptorInterface::class);
        $this->config = new Config($this->scopeConfigMock, $this->encryptorStub);
    }

    public function testIsEnabledReturnsTrueWhenConfigured(): void
    {
        $this->scopeConfigMock->expects($this->once())
            ->method('isSetFlag')
            ->with('magecopilot_edgesync/general/enabled', ScopeInterface::SCOPE_STORE, 1)
            ->willReturn(true);

        $this->assertTrue($this->config->isEnabled(1));
    }

    public function testGetHostReturnsDefaultWhenEmpty(): void
    {
        $this->scopeConfigMock->expects($this->once())
            ->method('getValue')
            ->with('magecopilot_edgesync/general/typesense_host', ScopeInterface::SCOPE_STORE, null)
            ->willReturn(null);

        $this->assertSame('http://typesense:8108', $this->config->getHost());
    }

    public function testGetHostStripsTrailingSlash(): void
    {
        $this->scopeConfigMock->expects($this->once())
            ->method('getValue')
            ->with('magecopilot_edgesync/general/typesense_host', ScopeInterface::SCOPE_STORE, null)
            ->willReturn('http://typesense:8108/');

        $this->assertSame('http://typesense:8108', $this->config->getHost());
    }

    public function testGetApiKeyReturnsEmptyWhenNotConfigured(): void
    {
        $this->scopeConfigMock->expects($this->once())
            ->method('getValue')
            ->with('magecopilot_edgesync/general/typesense_api_key', ScopeInterface::SCOPE_STORE, null)
            ->willReturn(null);

        $this->assertSame('', $this->config->getApiKey());
    }

    public function testGetApiKeyDecryptsEncryptedValue(): void
    {
        $encryptorMock = $this->createMock(\Magento\Framework\Encryption\EncryptorInterface::class);
        $encryptorMock->expects($this->once())
            ->method('decrypt')
            ->with('0:3:encrypted_secret')
            ->willReturn('decrypted_admin_secret');

        $this->scopeConfigMock->expects($this->once())
            ->method('getValue')
            ->with('magecopilot_edgesync/general/typesense_api_key', ScopeInterface::SCOPE_STORE, null)
            ->willReturn('0:3:encrypted_secret');

        $configWithEncryptor = new Config($this->scopeConfigMock, $encryptorMock);
        $this->assertSame('decrypted_admin_secret', $configWithEncryptor->getApiKey());
    }

    public function testGetCollectionNameReturnsDefault(): void
    {
        $this->scopeConfigMock->expects($this->once())
            ->method('getValue')
            ->with('magecopilot_edgesync/general/collection_name', ScopeInterface::SCOPE_STORE, null)
            ->willReturn(null);

        $this->assertSame('products', $this->config->getCollectionName());
    }

    public function testGetBatchSizeReturnsConfiguredOrFallback(): void
    {
        $this->scopeConfigMock->expects($this->exactly(2))
            ->method('getValue')
            ->with('magecopilot_edgesync/general/batch_size', ScopeInterface::SCOPE_STORE, null)
            ->willReturnOnConsecutiveCalls(0, 500);

        $this->assertSame(250, $this->config->getBatchSize());
        $this->assertSame(500, $this->config->getBatchSize());
    }

    public function testGetMassiveBatchThresholdReturnsConfiguredOrDefault(): void
    {
        $this->scopeConfigMock->expects($this->exactly(2))
            ->method('getValue')
            ->with('magecopilot_edgesync/mview/massive_batch_threshold', ScopeInterface::SCOPE_STORE, null)
            ->willReturnOnConsecutiveCalls(0, 2500);

        $this->assertSame(5000, $this->config->getMassiveBatchThreshold());
        $this->assertSame(2500, $this->config->getMassiveBatchThreshold());
    }

    public function testGetNodesParsesCommaListAndFallsBackToHost(): void
    {
        $this->scopeConfigMock->expects($this->once())
            ->method('getValue')
            ->willReturnMap([
                ['magecopilot_edgesync/general/typesense_nodes', ScopeInterface::SCOPE_STORE, null, 'https://ts1.example.com/, https://ts2.example.com, https://ts1.example.com'],
            ]);

        $nodes = $this->config->getNodes();
        $this->assertSame(['https://ts1.example.com', 'https://ts2.example.com'], $nodes);

        $fallbackConfig = new Config($this->createStub(ScopeConfigInterface::class), $this->encryptorStub);
        $this->assertSame(['http://typesense:8108'], $fallbackConfig->getNodes());
    }

    public function testCatalogDynamicAttributeGettersParseCsvAndRespectDefaults(): void
    {
        $this->scopeConfigMock->expects($this->exactly(4))
            ->method('getValue')
            ->willReturnMap([
                ['magecopilot_edgesync/catalog/auto_discover_filterable_attributes', ScopeInterface::SCOPE_STORE, 2, null],
                ['magecopilot_edgesync/catalog/extra_facet_attributes', ScopeInterface::SCOPE_STORE, 2, ' Material, voltage, bad-code!, material '],
                ['magecopilot_edgesync/catalog/excluded_attributes', ScopeInterface::SCOPE_STORE, 1, null],
                ['magecopilot_edgesync/catalog/excluded_attributes', ScopeInterface::SCOPE_STORE, 2, 'status, sku'],
            ]);

        $this->assertTrue($this->config->isAutoDiscoverAttributesEnabled(2));
        $this->assertSame(['material', 'voltage'], $this->config->getExtraFacetAttributes(2));
        $this->assertSame(Config::DEFAULT_EXCLUDED_ATTRIBUTES, $this->config->getExcludedAttributes(1));
        $this->assertSame(['status', 'sku'], $this->config->getExcludedAttributes(2));
    }
}
