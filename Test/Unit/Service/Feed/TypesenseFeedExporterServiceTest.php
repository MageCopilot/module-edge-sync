<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service\Feed;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\Feed\TypesenseFeedExporterService;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Escaper;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TypesenseFeedExporterServiceTest extends TestCase
{
    private Config&Stub $configStub;
    private Filesystem&MockObject $filesystemMock;
    private WriteInterface&Stub $mediaDirectoryStub;
    private StoreManagerInterface&Stub $storeManagerStub;
    private Escaper&Stub $escaperStub;
    private LoggerInterface&Stub $loggerStub;

    private TypesenseFeedExporterService $service;

    protected function setUp(): void
    {
        $this->configStub = $this->createStub(Config::class);
        $this->filesystemMock = $this->createMock(Filesystem::class);
        $this->mediaDirectoryStub = $this->createStub(WriteInterface::class);
        $this->storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $this->escaperStub = $this->createStub(Escaper::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);

        $this->filesystemMock->expects($this->once())
            ->method('getDirectoryWrite')
            ->with(DirectoryList::MEDIA)
            ->willReturn($this->mediaDirectoryStub);

        $this->service = new TypesenseFeedExporterService(
            $this->configStub,
            $this->filesystemMock,
            $this->storeManagerStub,
            $this->escaperStub,
            $this->loggerStub
        );
    }

    public function testExportThrowsExceptionForUnsupportedChannel(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported feed channel "unsupported_channel"');

        $this->service->export('unsupported_channel');
    }

    public function testSupportedChannelsList(): void
    {
        $channels = TypesenseFeedExporterService::SUPPORTED_CHANNELS;
        $this->assertContains(TypesenseFeedExporterService::CHANNEL_GOOGLE, $channels);
        $this->assertContains(TypesenseFeedExporterService::CHANNEL_META, $channels);
        $this->assertContains(TypesenseFeedExporterService::CHANNEL_TIKTOK, $channels);
    }
}
