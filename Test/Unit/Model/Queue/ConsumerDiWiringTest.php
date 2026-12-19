<?php

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Model\Queue;

use MageCopilot\EdgeSync\Api\PipelineTelemetryProviderInterface;
use MageCopilot\EdgeSync\Api\TransientBufferInterface;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use MageCopilot\EdgeSync\Service\IndexerService;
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
}
