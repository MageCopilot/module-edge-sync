<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Service\CatalogRulePriceResolver;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CatalogRulePriceResolverTest extends TestCase
{
    public function testPrefetchRulePricesExecutesSingleQueryAndCachesHitsAndMissesIncludingGroupZero(): void
    {
        $selectStub = $this->createStub(Select::class);
        $selectStub->method('from')->willReturnSelf();
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('group')->willReturnSelf();

        $connectionMock = $this->createMock(AdapterInterface::class);
        $connectionMock->method('select')->willReturn($selectStub);
        $connectionMock->expects($this->once())
            ->method('fetchAll')
            ->with($selectStub)
            ->willReturn([
                [
                    'product_id' => '101',
                    'customer_group_id' => '0',
                    'min_rule_price' => '79.5000',
                ],
                [
                    'product_id' => '101',
                    'customer_group_id' => '2',
                    'min_rule_price' => '64.0000',
                ],
            ]);
        $connectionMock->expects($this->never())->method('fetchOne');

        $resourceStub = $this->createStub(ResourceConnection::class);
        $resourceStub->method('getConnection')->willReturn($connectionMock);
        $resourceStub->method('getTableName')->willReturnArgument(0);

        $timezoneStub = $this->createStub(TimezoneInterface::class);
        $timezoneStub->method('date')->willReturn(new \DateTime('2026-12-18'));

        $loggerStub = $this->createStub(LoggerInterface::class);

        $resolver = new CatalogRulePriceResolver($resourceStub, $timezoneStub, $loggerStub);

        // Prefetch 2 products x 3 groups (including group 0) in 1 query
        $resolver->prefetchRulePrices([101, 102, 101, 0, -5], 1, [0, 1, 2]);

        // Subsequent getRulePrice calls must hit in-memory cache (0 SQL queries)
        $this->assertSame(79.5, $resolver->getRulePrice(101, 1, 0));
        $this->assertNull($resolver->getRulePrice(101, 1, 1));
        $this->assertSame(64.0, $resolver->getRulePrice(101, 1, 2));
        $this->assertNull($resolver->getRulePrice(102, 1, 0));
        $this->assertNull($resolver->getRulePrice(102, 1, 2));

        // Re-prefetching already-cached combinations must execute 0 queries
        $resolver->prefetchRulePrices([101, 102], 1, [0, 1, 2]);
    }

    public function testPrefetchRulePricesSkipsQueryWhenEmptyAndRefetchesAfterClearCache(): void
    {
        $selectStub = $this->createStub(Select::class);
        $selectStub->method('from')->willReturnSelf();
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('group')->willReturnSelf();

        $connectionMock = $this->createMock(AdapterInterface::class);
        $connectionMock->method('select')->willReturn($selectStub);
        $connectionMock->expects($this->exactly(2))
            ->method('fetchAll')
            ->willReturnOnConsecutiveCalls(
                [['product_id' => 55, 'customer_group_id' => 0, 'min_rule_price' => 45.0]],
                [['product_id' => 55, 'customer_group_id' => 0, 'min_rule_price' => 39.0]]
            );

        $resourceStub = $this->createStub(ResourceConnection::class);
        $resourceStub->method('getConnection')->willReturn($connectionMock);
        $resourceStub->method('getTableName')->willReturnArgument(0);

        $timezoneStub = $this->createStub(TimezoneInterface::class);
        $timezoneStub->method('date')->willReturn(new \DateTime('2026-12-18'));

        $loggerStub = $this->createStub(LoggerInterface::class);

        $resolver = new CatalogRulePriceResolver($resourceStub, $timezoneStub, $loggerStub);

        // Invalid IDs / empty groups -> 0 SQL queries
        $resolver->prefetchRulePrices([0, -1], 1, [0]);
        $resolver->prefetchRulePrices([55], 1, []);

        $resolver->prefetchRulePrices([55], 1, [0], '2026-12-18');
        $this->assertSame(45.0, $resolver->getRulePrice(55, 1, 0, '2026-12-18'));

        $resolver->clearCache();
        $resolver->prefetchRulePrices([55], 1, [0], '2026-12-18');
        $this->assertSame(39.0, $resolver->getRulePrice(55, 1, 0, '2026-12-18'));
    }
}
