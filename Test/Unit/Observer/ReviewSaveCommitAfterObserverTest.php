<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Observer;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Observer\ReviewSaveCommitAfterObserver;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Review\Model\Review;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReviewSaveCommitAfterObserverTest extends TestCase
{
    private Config&Stub $configStub;
    private ProductDeltaDispatcher&MockObject $deltaDispatcherMock;
    private LoggerInterface $loggerStub;
    private ReviewSaveCommitAfterObserver $observer;

    protected function setUp(): void
    {
        $this->configStub = $this->createStub(Config::class);
        $this->deltaDispatcherMock = $this->createMock(ProductDeltaDispatcher::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);

        $this->observer = new ReviewSaveCommitAfterObserver(
            $this->configStub,
            $this->deltaDispatcherMock,
            $this->loggerStub
        );
    }

    private function createReviewModel(int $reviewId, int $entityId, int $entityPkValue): Review
    {
        $review = new class extends Review {
            public function __construct()
            {
            }
        };
        $review->setId($reviewId);
        $review->setData('entity_id', $entityId);
        $review->setData('entity_pk_value', $entityPkValue);

        return $review;
    }

    public function testExecuteDispatchesProductUpdateOnProductReviewSave(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $review = $this->createReviewModel(88, 1, 42);

        $this->deltaDispatcherMock->expects($this->once())
            ->method('dispatchIds')
            ->with([42], 'review_save', ['review_id' => 88])
            ->willReturn([
                'status' => 'ok',
                'total' => 1,
                'published_chunks' => 1,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ]);

        $eventStub = $this->createStub(Event::class);
        $eventStub->method('getName')->willReturn('review_save_commit_after');
        $eventStub->method('getData')->willReturnCallback(
            static fn(string $key): mixed => $key === 'object' ? $review : null
        );

        $observerStub = $this->createStub(Observer::class);
        $observerStub->method('getEvent')->willReturn($eventStub);

        $this->observer->execute($observerStub);
    }

    public function testExecuteSkipsNonProductReviews(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $review = $this->createReviewModel(89, 2, 42); // Customer review, not product

        $this->deltaDispatcherMock->expects($this->never())->method('dispatchIds');

        $eventStub = $this->createStub(Event::class);
        $eventStub->method('getName')->willReturn('review_save_commit_after');
        $eventStub->method('getData')->willReturnCallback(
            static fn(string $key): mixed => $key === 'object' ? $review : null
        );

        $observerStub = $this->createStub(Observer::class);
        $observerStub->method('getEvent')->willReturn($eventStub);

        $this->observer->execute($observerStub);
    }

    public function testExecuteDispatchesProductUpdateOnProductReviewDelete(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $review = $this->createReviewModel(99, 1, 77);

        $this->deltaDispatcherMock->expects($this->once())
            ->method('dispatchIds')
            ->with([77], 'review_delete', ['review_id' => 99])
            ->willReturn([
                'status' => 'ok',
                'total' => 1,
                'published_chunks' => 1,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ]);

        $eventStub = $this->createStub(Event::class);
        $eventStub->method('getName')->willReturn('review_delete_commit_after');
        $eventStub->method('getData')->willReturnCallback(
            static fn(string $key): mixed => $key === 'object' ? $review : null
        );

        $observerStub = $this->createStub(Observer::class);
        $observerStub->method('getEvent')->willReturn($eventStub);

        $this->observer->execute($observerStub);
    }
}
