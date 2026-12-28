<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Console\Command;

use MageCopilot\EdgeSync\Console\Command\SyncBrandingCommand;
use MageCopilot\EdgeSync\Service\StorefrontBrandingPublisher;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class SyncBrandingCommandTest extends TestCase
{
    private StorefrontBrandingPublisher&MockObject $publisherMock;
    private SyncBrandingCommand $command;

    protected function setUp(): void
    {
        $this->publisherMock = $this->createMock(StorefrontBrandingPublisher::class);
        $this->command = new SyncBrandingCommand($this->publisherMock);
    }

    public function testExecutePublishesBrandingAndReturnsSuccess(): void
    {
        $this->publisherMock->expects($this->once())
            ->method('publishAllStores')
            ->willReturn(['published_count' => 2, 'skipped_count' => 1, 'stores' => []]);

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('published: 2, skipped: 1', $tester->getDisplay());
    }

    public function testExecuteReturnsFailureOnException(): void
    {
        $this->publisherMock->expects($this->once())
            ->method('publishAllStores')
            ->willThrowException(new \RuntimeException('Typesense offline'));

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Typesense offline', $tester->getDisplay());
    }
}
