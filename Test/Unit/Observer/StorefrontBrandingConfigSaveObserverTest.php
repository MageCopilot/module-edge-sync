<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Observer;

use MageCopilot\EdgeSync\Observer\StorefrontBrandingConfigSaveObserver;
use MageCopilot\EdgeSync\Service\StorefrontBrandingPublisher;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StorefrontBrandingConfigSaveObserverTest extends TestCase
{
    public function testExecutePublishesBrandingOnConfigSave(): void
    {
        $publisherMock = $this->createMock(StorefrontBrandingPublisher::class);
        $publisherMock->expects($this->once())
            ->method('publishAllStores')
            ->willReturn(['published_count' => 1, 'skipped_count' => 0, 'stores' => []]);

        $loggerMock = $this->createMock(LoggerInterface::class);
        $loggerMock->expects($this->never())->method('warning');

        $observer = new StorefrontBrandingConfigSaveObserver($publisherMock, $loggerMock);
        $observer->execute($this->createStub(Observer::class));
    }

    public function testExecuteLogsWarningAndDoesNotThrowWhenTypesenseFails(): void
    {
        $publisherMock = $this->createMock(StorefrontBrandingPublisher::class);
        $publisherMock->expects($this->once())
            ->method('publishAllStores')
            ->willThrowException(new \RuntimeException('Typesense connection timeout'));

        $loggerMock = $this->createMock(LoggerInterface::class);
        $loggerMock->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('Typesense connection timeout'));

        $observer = new StorefrontBrandingConfigSaveObserver($publisherMock, $loggerMock);
        $observer->execute($this->createStub(Observer::class));
    }
}
