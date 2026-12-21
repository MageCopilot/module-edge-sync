<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Observer;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Review\Model\Review;
use Psr\Log\LoggerInterface;

/**
 * Publishes incremental product delta syncs when product reviews are saved, approved, or deleted.
 */
class ReviewSaveCommitAfterObserver implements ObserverInterface
{
    private const PRODUCT_ENTITY_ID = 1;

    /**
     * @param Config $config
     * @param ProductDeltaDispatcher $deltaDispatcher
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly ProductDeltaDispatcher $deltaDispatcher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Dispatch product delta sync on product review commit-after events.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }

        $event = $observer->getEvent();
        $review = $event->getData('object')
            ?? $event->getData('data_object')
            ?? $event->getData('review');

        if (!$review instanceof Review) {
            return;
        }

        if ((int) $review->getEntityId() !== self::PRODUCT_ENTITY_ID) {
            return;
        }

        $productId = (int) $review->getEntityPkValue();
        if ($productId <= 0) {
            return;
        }

        $reason = (string) $event->getName() === 'review_delete_commit_after'
            ? 'review_delete'
            : 'review_save';

        try {
            $this->deltaDispatcher->dispatchIds(
                [$productId],
                $reason,
                ['review_id' => (int) $review->getId()]
            );
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                '[MageCopilot_EdgeSync] Review CDC failed for product ID %d (%s): %s',
                $productId,
                $reason,
                $e->getMessage()
            ));
        }
    }
}
