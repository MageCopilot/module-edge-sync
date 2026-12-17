<?php

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Block\Adminhtml\Product;

use MageCopilot\EdgeSync\Api\PipelineTelemetryProviderInterface;
use MageCopilot\EdgeSync\Block\Adminhtml\Product\SyncInspector;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Model\Product;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class SyncInspectorTest extends TestCase
{
    private Context&Stub $contextStub;
    private Registry&Stub $registryStub;
    private UrlInterface&Stub $urlBuilderStub;
    private SyncInspector $block;

    protected function setUp(): void
    {
        $omStub = $this->createStub(\Magento\Framework\App\ObjectManager::class);
        \Magento\Framework\App\ObjectManager::setInstance($omStub);

        $this->contextStub = $this->createStub(Context::class);
        $this->registryStub = $this->createStub(Registry::class);
        $this->urlBuilderStub = $this->createStub(UrlInterface::class);

        $this->contextStub->method('getUrlBuilder')->willReturn($this->urlBuilderStub);

        $this->block = new SyncInspector(
            $this->contextStub,
            $this->registryStub
        );
    }

    public function testGetProductReturnsProductFromRegistry(): void
    {
        $productStub = $this->createStub(Product::class);
        $productStub->method('getId')->willReturn(101);
        $productStub->method('getSku')->willReturn('SKU-101');

        $this->registryStub->method('registry')->with('current_product')->willReturn($productStub);

        $this->assertSame($productStub, $this->block->getProduct());
        $this->assertSame(101, $this->block->getProductId());
        $this->assertSame('SKU-101', $this->block->getProductSku());
    }

    public function testGetProductReturnsNullWhenNotInRegistry(): void
    {
        $this->registryStub->method('registry')->with('current_product')->willReturn(null);

        $this->assertNull($this->block->getProduct());
        $this->assertNull($this->block->getProductId());
        $this->assertNull($this->block->getProductSku());
    }

    public function testActionUrls(): void
    {
        $this->urlBuilderStub->method('getUrl')->willReturnMap([
            ['magecopilot_edgesync/product/surgicalSync', [], 'https://admin.test/surgicalSync'],
            ['magecopilot/product/generatePreviewToken', [], 'https://admin.test/generatePreviewToken']
        ]);

        $this->assertSame('https://admin.test/surgicalSync', $this->block->getSurgicalSyncUrl());
        $this->assertSame('https://admin.test/generatePreviewToken', $this->block->getGeneratePreviewTokenUrl());
    }

    public function testGetPipelineTelemetryReturnsProviderSnapshotOrUnavailableFallback(): void
    {
        $fallback = $this->block->getPipelineTelemetry();
        $this->assertFalse($fallback['telemetry_available']);
        $this->assertSame('unavailable', $fallback['sla_status']);

        $providerStub = $this->createStub(PipelineTelemetryProviderInterface::class);
        $providerStub->method('getSnapshot')->willReturn([
            'telemetry_available' => true,
            'sla_status' => 'healthy',
            'queue_depth' => 3,
            'oldest_message_age_ms' => 140,
            'dlq_depth' => 0,
            'product_consumers' => 1,
            'stock_consumers' => 1,
            'last_processed_ms_product' => 1797440000000,
            'last_processed_ms_stock' => 1797440000000,
            'checked_at_ms' => 1797440000100,
        ]);

        $blockWithTelemetry = new SyncInspector(
            $this->contextStub,
            $this->registryStub,
            [],
            $providerStub
        );

        $snapshot = $blockWithTelemetry->getPipelineTelemetry();
        $this->assertTrue($snapshot['telemetry_available']);
        $this->assertSame('healthy', $snapshot['sla_status']);
        $this->assertSame(3, $snapshot['queue_depth']);
        $this->assertSame(0, $snapshot['dlq_depth']);
    }
}
