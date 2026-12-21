<?php

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Model\Queue;

use MageCopilot\EdgeSync\Api\PipelineTelemetryProviderInterface;
use MageCopilot\EdgeSync\Api\TransientBufferInterface;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use MageCopilot\EdgeSync\Model\Schema\ProductSchema;
use MageCopilot\EdgeSync\Observer\CategorySaveCommitAfterObserver;
use MageCopilot\EdgeSync\Service\CategoryIndexerService;
use MageCopilot\EdgeSync\Service\DynamicAttributeResolver;
use MageCopilot\EdgeSync\Service\IndexerService;
use MageCopilot\EdgeSync\Service\ProductDataMapper;
use MageCopilot\EdgeSync\Service\StoreTaxRateResolver;
use Magento\Framework\App\CacheInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ConsumerDiWiringTest extends TestCase
{
    public function testConsumerArgumentsAreExplicitlyWiredInDiXml(): void
    {
        $diPath = dirname(__DIR__, 4) . '/etc/di.xml';
        $this->assertFileExists($diPath);

        $xml = simplexml_load_file($diPath);
        $this->assertNotFalse($xml, 'di.xml must be valid XML');

        $consumerTypes = $xml->xpath(
            sprintf('/config/type[@name="%s"]', Consumer::class)
        );
        $this->assertNotEmpty($consumerTypes, 'Consumer <type> declaration missing in di.xml');

        $arguments = [];
        foreach ($consumerTypes[0]->arguments->argument ?? [] as $arg) {
            $arguments[(string) $arg['name']] = trim((string) $arg);
        }

        $this->assertSame(IndexerService::class, $arguments['indexerService'] ?? null);
        $this->assertSame(StockResolverInterface::class, $arguments['stockResolver'] ?? null);
        $this->assertSame(TransientBufferInterface::class, $arguments['transientBuffer'] ?? null);
        $this->assertSame(StoreManagerInterface::class, $arguments['storeManager'] ?? null);
        $this->assertSame(CacheInterface::class, $arguments['cache'] ?? null);
    }

    public function testTransientBufferPreferenceExistsInEdgeSyncAndCore(): void
    {
        $edgeSyncDi = dirname(__DIR__, 4) . '/etc/di.xml';
        $xml = simplexml_load_file($edgeSyncDi);
        $this->assertNotFalse($xml);

        $prefs = $xml->xpath(
            sprintf('/config/preference[@for="%s"]', TransientBufferInterface::class)
        );
        $this->assertNotEmpty($prefs, 'EdgeSync di.xml must declare default TransientBufferInterface preference');

        $revenueGuardDi = dirname(__DIR__, 5) . '/RevenueGuard/etc/di.xml';
        $coreDi = dirname(__DIR__, 5) . '/Core/etc/di.xml';
        $overrideFiles = array_filter([$revenueGuardDi, $coreDi], 'file_exists');

        if ($overrideFiles !== []) {
            $foundOverride = false;
            foreach ($overrideFiles as $overrideDi) {
                $overrideXml = simplexml_load_file($overrideDi);
                $this->assertNotFalse($overrideXml);
                $overridePrefs = $overrideXml->xpath(
                    sprintf('/config/preference[@for="%s"]', TransientBufferInterface::class)
                );
                if (!empty($overridePrefs)) {
                    $foundOverride = true;
                    break;
                }
            }
            $this->assertTrue(
                $foundOverride,
                'RevenueGuard or Core di.xml must override TransientBufferInterface preference when installed'
            );
        }
    }

    public function testPipelineTelemetryProviderPreferenceExistsInEdgeSyncAndRevenueGuard(): void
    {
        $edgeSyncDi = dirname(__DIR__, 4) . '/etc/di.xml';
        $xml = simplexml_load_file($edgeSyncDi);
        $this->assertNotFalse($xml);

        $prefs = $xml->xpath(
            sprintf('/config/preference[@for="%s"]', PipelineTelemetryProviderInterface::class)
        );
        $this->assertNotEmpty($prefs, 'EdgeSync di.xml must declare default PipelineTelemetryProviderInterface preference');

        $revenueGuardDi = dirname(__DIR__, 5) . '/RevenueGuard/etc/di.xml';
        if (file_exists($revenueGuardDi)) {
            $rgXml = simplexml_load_file($revenueGuardDi);
            $this->assertNotFalse($rgXml);
            $rgPrefs = $rgXml->xpath(
                sprintf('/config/preference[@for="%s"]', PipelineTelemetryProviderInterface::class)
            );
            $this->assertNotEmpty(
                $rgPrefs,
                'RevenueGuard di.xml must override PipelineTelemetryProviderInterface preference when installed'
            );
        }
    }

    public function testIndexerServiceArgumentsAreExplicitlyWiredInDiXml(): void
    {
        $diPath = dirname(__DIR__, 4) . '/etc/di.xml';
        $this->assertFileExists($diPath);

        $xml = simplexml_load_file($diPath);
        $this->assertNotFalse($xml, 'di.xml must be valid XML');

        $indexerTypes = $xml->xpath(
            sprintf('/config/type[@name="%s"]', IndexerService::class)
        );
        $this->assertNotEmpty($indexerTypes, 'IndexerService <type> declaration missing in di.xml');

        $arguments = [];
        foreach ($indexerTypes[0]->arguments->argument ?? [] as $arg) {
            $arguments[(string) $arg['name']] = trim((string) $arg);
        }

        $this->assertSame(\Magento\Framework\App\ResourceConnection::class, $arguments['resourceConnection'] ?? null);
        $this->assertSame(\Magento\Framework\Lock\LockManagerInterface::class, $arguments['lockManager'] ?? null);
        $this->assertSame(\Magento\Store\Model\App\Emulation::class, $arguments['appEmulation'] ?? null);
        $this->assertSame(\Magento\Framework\App\State::class, $arguments['appState'] ?? null);
    }

    public function testDynamicAttributeResolverIsWiredInDiXml(): void
    {
        $diPath = dirname(__DIR__, 4) . '/etc/di.xml';
        $xml = simplexml_load_file($diPath);
        $this->assertNotFalse($xml, 'di.xml must be valid XML');

        $mapperTypes = $xml->xpath(
            sprintf('/config/type[@name="%s"]', ProductDataMapper::class)
        );
        $this->assertNotEmpty($mapperTypes, 'ProductDataMapper <type> declaration missing in di.xml');

        $mapperArgs = [];
        foreach ($mapperTypes[0]->arguments->argument ?? [] as $arg) {
            $mapperArgs[(string) $arg['name']] = trim((string) $arg);
        }
        $this->assertSame(DynamicAttributeResolver::class, $mapperArgs['dynamicAttributeResolver'] ?? null);

        $schemaTypes = $xml->xpath(
            sprintf('/config/type[@name="%s"]', ProductSchema::class)
        );
        $this->assertNotEmpty($schemaTypes, 'ProductSchema <type> declaration missing in di.xml');

        $schemaArgs = [];
        foreach ($schemaTypes[0]->arguments->argument ?? [] as $arg) {
            $schemaArgs[(string) $arg['name']] = trim((string) $arg);
        }
        $this->assertSame(DynamicAttributeResolver::class, $schemaArgs['attributeResolver'] ?? null);
    }

    public function testStoreTaxRateResolverIsWiredInDiXml(): void
    {
        $diPath = dirname(__DIR__, 4) . '/etc/di.xml';
        $xml = simplexml_load_file($diPath);
        $this->assertNotFalse($xml, 'di.xml must be valid XML');

        $mapperTypes = $xml->xpath(
            sprintf('/config/type[@name="%s"]', ProductDataMapper::class)
        );
        $this->assertNotEmpty($mapperTypes);

        $mapperArgs = [];
        foreach ($mapperTypes[0]->arguments->argument ?? [] as $arg) {
            $mapperArgs[(string) $arg['name']] = trim((string) $arg);
        }
        $this->assertSame(StoreTaxRateResolver::class, $mapperArgs['taxRateResolver'] ?? null);

        $taxTypes = $xml->xpath(
            sprintf('/config/type[@name="%s"]', StoreTaxRateResolver::class)
        );
        $this->assertNotEmpty($taxTypes, 'StoreTaxRateResolver <type> declaration missing in di.xml');

        $taxArgs = [];
        foreach ($taxTypes[0]->arguments->argument ?? [] as $arg) {
            $taxArgs[(string) $arg['name']] = trim((string) $arg);
        }
        $this->assertSame(\Magento\Tax\Api\TaxCalculationInterface::class, $taxArgs['taxCalculation'] ?? null);
    }

    public function testCategoryIndexerServiceIsWiredInDiXml(): void
    {
        $diPath = dirname(__DIR__, 4) . '/etc/di.xml';
        $xml = simplexml_load_file($diPath);
        $this->assertNotFalse($xml, 'di.xml must be valid XML');

        $indexerTypes = $xml->xpath(sprintf('/config/type[@name="%s"]', IndexerService::class));
        $this->assertNotEmpty($indexerTypes);
        $indexerArgs = [];
        foreach ($indexerTypes[0]->arguments->argument ?? [] as $arg) {
            $indexerArgs[(string) $arg['name']] = trim((string) $arg);
        }
        $this->assertSame(CategoryIndexerService::class, $indexerArgs['categoryIndexerService'] ?? null);

        $observerTypes = $xml->xpath(sprintf('/config/type[@name="%s"]', CategorySaveCommitAfterObserver::class));
        $this->assertNotEmpty($observerTypes);
        $observerArgs = [];
        foreach ($observerTypes[0]->arguments->argument ?? [] as $arg) {
            $observerArgs[(string) $arg['name']] = trim((string) $arg);
        }
        $this->assertSame(CategoryIndexerService::class, $observerArgs['categoryIndexerService'] ?? null);

        $catTypes = $xml->xpath(sprintf('/config/type[@name="%s"]', CategoryIndexerService::class));
        $this->assertNotEmpty($catTypes);
        $catArgs = [];
        foreach ($catTypes[0]->arguments->argument ?? [] as $arg) {
            $catArgs[(string) $arg['name']] = trim((string) $arg);
        }
        $this->assertSame(\Magento\Framework\App\Config\ScopeConfigInterface::class, $catArgs['scopeConfig'] ?? null);
    }
}
