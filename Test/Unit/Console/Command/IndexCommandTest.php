<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Console\Command;

use MageCopilot\EdgeSync\Console\Command\IndexCommand;
use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Service\IndexerService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class IndexCommandTest extends TestCase
{
    public function testHealthOptionReturnsSuccessWhenTypesenseIsHealthy(): void
    {
        $indexerStub = $this->createStub(IndexerService::class);
        $clientMock = $this->createMock(TypesenseClient::class);
        $clientMock->expects($this->once())->method('isHealthy')->willReturn(true);

        $command = new IndexCommand($indexerStub, $clientMock);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['--health' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('[OK] Typesense is healthy and connected.', $tester->getDisplay());
    }

    public function testHealthOptionReturnsFailureWhenTypesenseIsUnreachable(): void
    {
        $indexerStub = $this->createStub(IndexerService::class);
        $clientMock = $this->createMock(TypesenseClient::class);
        $clientMock->expects($this->once())->method('isHealthy')->willReturn(false);

        $command = new IndexCommand($indexerStub, $clientMock);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['--health' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('[ERROR] Typesense is unreachable', $tester->getDisplay());
    }

    public function testExecuteOutputsThroughputAliasSwapAndPeakMemoryMetrics(): void
    {
        $indexerMock = $this->createMock(IndexerService::class);
        $indexerMock->expects($this->once())
            ->method('reindexAll')
            ->with(true, 'default')
            ->willReturn([
                'total' => 500,
                'indexed' => 500,
                'failed' => 0,
                'duration_seconds' => 2.5,
                'alias_swap_ms' => 14.35,
                'cleanup_ms' => 120.5,
                'peak_memory_mb' => 42.5,
            ]);
        $clientStub = $this->createStub(TypesenseClient::class);

        $command = new IndexCommand($indexerMock, $clientStub);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            '--recreate' => true,
            '--store' => 'default',
        ]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Total: 500, Indexed: 500, Failed: 0 in 2.5 seconds', $display);
        $this->assertStringContainsString('200 docs/sec', $display);
        $this->assertStringContainsString('alias_swap_ms=14.35', $display);
        $this->assertStringContainsString('cleanup_ms=120.5', $display);
        $this->assertStringContainsString('peak_memory_mb=42.5', $display);
    }

    public function testExecuteReturnsFailureWhenIndexerThrows(): void
    {
        $indexerStub = $this->createStub(IndexerService::class);
        $indexerStub->method('reindexAll')->willThrowException(new \RuntimeException('Connection refused'));
        $clientStub = $this->createStub(TypesenseClient::class);

        $command = new IndexCommand($indexerStub, $clientStub);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['--recreate' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Indexation failed: Connection refused', $tester->getDisplay());
    }
}
