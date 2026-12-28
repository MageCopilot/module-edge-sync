<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Model\BrandingConfig;
use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Schema\StorefrontConfigSchema;
use MageCopilot\EdgeSync\Service\StorefrontBrandingPublisher;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StorefrontBrandingPublisherTest extends TestCase
{
    public function testPublishForStoreDeletesExistingDocumentWhenBrandingDisabled(): void
    {
        $storeStub = $this->createStub(StoreInterface::class);
        $storeStub->method('getCode')->willReturn('default');
        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturn($storeStub);

        $configStub = $this->createStub(Config::class);
        $configStub->method('isEnabled')->willReturn(true);

        $scopeConfigStub = $this->createStub(ScopeConfigInterface::class);
        $scopeConfigStub->method('isSetFlag')
            ->with('magecopilot_edgesync/storefront_branding/enabled', ScopeInterface::SCOPE_STORE, 1)
            ->willReturn(false);

        $clientMock = $this->createMock(TypesenseClient::class);
        $clientMock->expects($this->once())
            ->method('collectionExists')
            ->with(StorefrontConfigSchema::COLLECTION_NAME)
            ->willReturn(true);
        $clientMock->expects($this->once())
            ->method('deleteDocument')
            ->with(StorefrontConfigSchema::COLLECTION_NAME, 'default')
            ->willReturn(true);
        $clientMock->expects($this->never())->method('importDocuments');

        $publisher = new StorefrontBrandingPublisher(
            new BrandingConfig($scopeConfigStub),
            $configStub,
            $clientMock,
            new StorefrontConfigSchema(),
            $storeManagerStub,
            $this->createStub(LoggerInterface::class)
        );

        $result = $publisher->publishForStore(1);

        $this->assertFalse($result['published']);
        $this->assertTrue($result['skipped']);
        $this->assertTrue($result['deleted']);
        $this->assertSame('disabled', $result['reason']);
        $this->assertSame('default', $result['store_code']);
    }

    public function testPublishForStoreSkipsTypesenseWhenEdgeSyncDisabled(): void
    {
        $storeStub = $this->createStub(StoreInterface::class);
        $storeStub->method('getCode')->willReturn('default');
        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturn($storeStub);

        $configStub = $this->createStub(Config::class);
        $configStub->method('isEnabled')->willReturn(false);

        $clientMock = $this->createMock(TypesenseClient::class);
        $clientMock->expects($this->never())->method('collectionExists');
        $clientMock->expects($this->never())->method('deleteDocument');

        $publisher = new StorefrontBrandingPublisher(
            new BrandingConfig($this->createStub(ScopeConfigInterface::class)),
            $configStub,
            $clientMock,
            new StorefrontConfigSchema(),
            $storeManagerStub,
            $this->createStub(LoggerInterface::class)
        );

        $result = $publisher->publishForStore(1);
        $this->assertFalse($result['published']);
        $this->assertFalse($result['deleted']);
        $this->assertSame('edgesync_disabled', $result['reason']);
    }

    public function testPublishForStoreCreatesCollectionValidatesHexAndUpsertsDocument(): void
    {
        $storeStub = $this->createStub(StoreInterface::class);
        $storeStub->method('getCode')->willReturn('default');
        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturn($storeStub);

        $configStub = $this->createStub(Config::class);
        $configStub->method('isEnabled')->willReturn(true);

        $configMap = [
            'magecopilot_edgesync/storefront_branding/preset' => 'nordic-outdoor',
            'magecopilot_edgesync/storefront_branding/hero_variant' => 'editorial_banner',
            'magecopilot_edgesync/storefront_branding/brand_name' => 'Nordic Alpine',
            'magecopilot_edgesync/storefront_branding/brand_subtitle' => 'Winter Division',
            'magecopilot_edgesync/storefront_branding/logo_url' => 'https://cdn.example.com/logo.svg',
            'magecopilot_edgesync/storefront_branding/primary_color' => '#1E3A5F',
            'magecopilot_edgesync/storefront_branding/secondary_color' => 'invalid-red;injection',
            'magecopilot_edgesync/storefront_branding/surface_color' => '#FFFFFF',
            'magecopilot_edgesync/storefront_branding/hero_title' => 'Sub-Zero Equipment',
            'magecopilot_edgesync/storefront_branding/hero_subtitle' => 'Technical shells built for altitude.',
            'magecopilot_edgesync/storefront_branding/hero_cta_label' => 'Shop Alpine',
            'magecopilot_edgesync/storefront_branding/hero_banner_url' => 'javascript:alert(1)',
        ];

        $scopeConfigStub = $this->createStub(ScopeConfigInterface::class);
        $scopeConfigStub->method('isSetFlag')
            ->with('magecopilot_edgesync/storefront_branding/enabled', ScopeInterface::SCOPE_STORE, 1)
            ->willReturn(true);
        $scopeConfigStub->method('getValue')
            ->willReturnCallback(static fn (string $path) => $configMap[$path] ?? null);

        $loggerMock = $this->createMock(LoggerInterface::class);
        $loggerMock->expects($this->once())->method('warning');

        $clientMock = $this->createMock(TypesenseClient::class);
        $clientMock->expects($this->once())
            ->method('collectionExists')
            ->with(StorefrontConfigSchema::COLLECTION_NAME)
            ->willReturn(false);

        $clientMock->expects($this->once())
            ->method('createCollection')
            ->with($this->callback(static function (array $schema): bool {
                $fieldNames = array_column($schema['fields'] ?? [], 'name');
                return ($schema['name'] ?? '') === 'storefront_config'
                    && in_array('brand_json', $fieldNames, true)
                    && in_array('store_code', $fieldNames, true);
            }))
            ->willReturn(['name' => 'storefront_config']);

        $clientMock->expects($this->once())
            ->method('importDocuments')
            ->with(
                'storefront_config',
                $this->callback(function (array $docs): bool {
                    $doc = $docs[0] ?? [];
                    $decoded = json_decode((string) ($doc['brand_json'] ?? ''), true);
                    $this->assertSame('default', $doc['id'] ?? null);
                    $this->assertSame('nordic-outdoor', $doc['preset'] ?? null);
                    $this->assertSame('Nordic Alpine', $decoded['identity']['brandName'] ?? null);
                    $this->assertSame('#1E3A5F', $decoded['theme']['primary'] ?? null);
                    $this->assertArrayNotHasKey('secondary', $decoded['theme'] ?? []);
                    $this->assertSame('#FFFFFF', $decoded['theme']['surface'] ?? null);
                    $this->assertSame('editorial_banner', $decoded['hero']['variant'] ?? null);
                    $this->assertArrayNotHasKey('bannerImageUrl', $decoded['hero'] ?? []);
                    return true;
                }),
                'upsert'
            )
            ->willReturn(['success' => true, 'success_count' => 1, 'failed_count' => 0, 'items' => []]);

        $publisher = new StorefrontBrandingPublisher(
            new BrandingConfig($scopeConfigStub),
            $configStub,
            $clientMock,
            new StorefrontConfigSchema(),
            $storeManagerStub,
            $loggerMock
        );

        $res = $publisher->publishForStore(1);
        $this->assertTrue($res['published']);
        $this->assertTrue($res['success']);
        $this->assertSame('nordic-outdoor', $res['preset']);
    }

    public function testIsValidHexColorRejectsInvalidPatterns(): void
    {
        $publisher = new StorefrontBrandingPublisher(
            new BrandingConfig($this->createStub(ScopeConfigInterface::class)),
            $this->createStub(Config::class),
            $this->createStub(TypesenseClient::class),
            new StorefrontConfigSchema(),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $this->assertTrue($publisher->isValidHexColor('#2F4F4F'));
        $this->assertTrue($publisher->isValidHexColor('#fff'));
        $this->assertFalse($publisher->isValidHexColor('red'));
        $this->assertFalse($publisher->isValidHexColor('#12345'));
        $this->assertFalse($publisher->isValidHexColor('#2F4F4F; evil'));
    }
}
