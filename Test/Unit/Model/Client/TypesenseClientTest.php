<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Model\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use MageCopilot\EdgeSync\Exception\TransientSyncException;
use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Config;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TypesenseClientTest extends TestCase
{
    private Config $configMock;
    private LoggerInterface $loggerMock;
    private TypesenseClient $client;

    protected function setUp(): void
    {
        $this->configMock = $this->createStub(Config::class);
        $this->loggerMock = $this->createStub(LoggerInterface::class);

        $this->configMock->method('getHost')->willReturn('http://127.0.0.1:8108');
        $this->configMock->method('getApiKey')->willReturn('test_key');

        $this->client = new TypesenseClient($this->configMock, $this->loggerMock);
    }

    public function testIsHealthyReturnsBoolean(): void
    {
        // Typesense is running in Docker on port 8108 in this environment
        $isHealthy = $this->client->isHealthy();
        $this->assertIsBool($isHealthy);
    }

    public function testCollectionExistsReturnsBoolean(): void
    {
        $exists = $this->client->collectionExists('products');
        $this->assertIsBool($exists);
    }

    public function testDeleteDocumentReturnsBoolean(): void
    {
        $deleted = $this->client->deleteDocument('products', '999999');
        $this->assertIsBool($deleted);
    }

    public function testDeleteDocumentsByFilterReturnsInt(): void
    {
        $count = $this->client->deleteDocumentsByFilter('products', 'id:=non_existent');
        $this->assertIsInt($count);
    }

    public function testUpsertAliasCreatesAndUpdatesAlias(): void
    {
        $client = $this->createPartialClientMock();
        $client->expects($this->once())
            ->method('request')
            ->with('PUT', '/aliases/products', ['collection_name' => 'products_1797355200'])
            ->willReturn([
                'status' => 200,
                'data' => ['name' => 'products', 'collection_name' => 'products_1797355200'],
            ]);

        $res = $client->upsertAlias('products', 'products_1797355200');
        $this->assertSame('products', $res['name']);
        $this->assertSame('products_1797355200', $res['collection_name']);
    }

    public function testUpsertAliasThrowsOnConflict(): void
    {
        $client = $this->createPartialClientMock();
        $client->expects($this->once())
            ->method('request')
            ->with('PUT', '/aliases/products', ['collection_name' => 'products_1797355200'])
            ->willReturn([
                'status' => 409,
                'data' => ['message' => 'A collection already exists with name products'],
            ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('409');
        $client->upsertAlias('products', 'products_1797355200');
    }

    public function testUpsertAliasThrowsTransientOnServerError(): void
    {
        $client = $this->createPartialClientMock();
        $client->expects($this->once())
            ->method('request')
            ->willReturn(['status' => 503, 'data' => ['message' => 'Service Unavailable']]);

        $this->expectException(TransientSyncException::class);
        $client->upsertAlias('products', 'products_1797355200');
    }

    public function testGetAliasReturnsArrayOrNullOnNotFound(): void
    {
        $client = $this->createPartialClientMock();
        $client->expects($this->exactly(2))
            ->method('request')
            ->willReturnOnConsecutiveCalls(
                [
                    'status' => 200,
                    'data' => ['name' => 'products', 'collection_name' => 'products_1797355200'],
                ],
                [
                    'status' => 404,
                    'data' => ['message' => 'Not Found'],
                ]
            );

        $found = $client->getAlias('products');
        $this->assertSame(['name' => 'products', 'collection_name' => 'products_1797355200'], $found);
        $this->assertNull($client->getAlias('missing_alias'));
    }

    public function testGetAliasesAndDeleteAlias(): void
    {
        $client = $this->createPartialClientMock();
        $client->expects($this->exactly(2))
            ->method('request')
            ->willReturnOnConsecutiveCalls(
                [
                    'status' => 200,
                    'data' => [
                        'aliases' => [
                            ['name' => 'products', 'collection_name' => 'products_100'],
                            ['name' => 'products_es', 'collection_name' => 'products_es_100'],
                        ],
                    ],
                ],
                [
                    'status' => 200,
                    'data' => ['name' => 'products_es', 'collection_name' => 'products_es_100'],
                ]
            );

        $aliases = $client->getAliases();
        $this->assertCount(2, $aliases);
        $this->assertSame('products_100', $aliases[0]['collection_name']);
        $this->assertTrue($client->deleteAlias('products_es'));
    }

    public function testResolvePhysicalCollectionName(): void
    {
        $client = $this->createPartialClientMock();
        $client->expects($this->exactly(2))
            ->method('request')
            ->willReturnOnConsecutiveCalls(
                ['status' => 200, 'data' => ['name' => 'products', 'collection_name' => 'products_1797355200']],
                ['status' => 404, 'data' => ['message' => 'Not Found']]
            );

        $this->assertSame('products_1797355200', $client->resolvePhysicalCollectionName('products'));
        $this->assertSame('products_legacy', $client->resolvePhysicalCollectionName('products_legacy'));
    }

    public function testCopyCollectionRulesMigratesSynonymsAndOverrides(): void
    {
        $client = $this->createPartialClientMock();
        $calls = [];
        $client->expects($this->exactly(4))
            ->method('request')
            ->willReturnCallback(function (string $method, string $path, ?array $payload = null) use (&$calls): array {
                $calls[] = [$method, $path, $payload];
                if ($method === 'GET' && $path === '/collections/products_100/synonyms') {
                    return [
                        'status' => 200,
                        'data' => [
                            'synonyms' => [
                                ['id' => 'syn_sneakers', 'synonyms' => ['sneakers', 'trainers']],
                            ],
                        ],
                    ];
                }
                if ($method === 'GET' && $path === '/collections/products_100/overrides') {
                    return [
                        'status' => 200,
                        'data' => [
                            'overrides' => [
                                [
                                    'id' => 'cur_sale',
                                    'rule' => ['query' => 'sale', 'match' => 'exact'],
                                    'includes' => [['id' => '42', 'position' => 1]],
                                ],
                            ],
                        ],
                    ];
                }
                return ['status' => 200, 'data' => ['id' => 'ok']];
            });

        $stats = $client->copyCollectionRules('products_100', 'products_200');
        $this->assertSame(['synonyms' => 1, 'overrides' => 1], $stats);

        $this->assertSame(
            ['PUT', '/collections/products_200/synonyms/syn_sneakers', ['synonyms' => ['sneakers', 'trainers']]],
            $calls[1]
        );
        $this->assertSame(
            [
                'PUT',
                '/collections/products_200/overrides/cur_sale',
                [
                    'rule' => ['query' => 'sale', 'match' => 'exact'],
                    'includes' => [['id' => '42', 'position' => 1]],
                ],
            ],
            $calls[3]
        );
    }

    /**
     * @return TypesenseClient&MockObject
     */
    private function createPartialClientMock(): TypesenseClient&MockObject
    {
        return $this->getMockBuilder(TypesenseClient::class)
            ->setConstructorArgs([$this->configMock, $this->loggerMock])
            ->onlyMethods(['request'])
            ->getMock();
    }

    public function testGuzzleTransportSendsApiKeyAndMapsNetworkErrorToTransientSyncException(): void
    {
        $mockHandler = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
            new ConnectException('Connection timed out', new Request('GET', 'http://127.0.0.1:8108/aliases/products')),
        ]);
        $guzzleClient = new Client([
            'handler' => HandlerStack::create($mockHandler),
            'http_errors' => false,
        ]);

        $client = new TypesenseClient($this->configMock, $this->loggerMock, $guzzleClient);

        $this->assertTrue($client->isHealthy());

        $this->expectException(TransientSyncException::class);
        $client->getAlias('products');
    }

    public function testMultiNodeFailoverRetriesNextNodeOnTimeoutAndHttp503(): void
    {
        $haConfig = $this->createStub(Config::class);
        $haConfig->method('getNodes')->willReturn([
            'https://ts1.example.com',
            'https://ts2.example.com',
            'https://ts3.example.com',
        ]);
        $haConfig->method('getApiKey')->willReturn('ha_key');

        $mockHandler = new MockHandler([
            new ConnectException('Connection timed out', new Request('GET', 'https://ts1.example.com/aliases/products')),
            new Response(503, [], '{"message":"Node 2 warming"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"name":"products","collection_name":"products_v2"}'),
        ]);
        $guzzleClient = new Client([
            'handler' => HandlerStack::create($mockHandler),
            'http_errors' => false,
        ]);

        $client = new TypesenseClient($haConfig, $this->loggerMock, $guzzleClient);
        $alias = $client->getAlias('products');

        $this->assertSame(['name' => 'products', 'collection_name' => 'products_v2'], $alias);
    }

    public function testMultiNodeFailoverThrowsTransientOnlyWhenAllNodesFailNetwork(): void
    {
        $haConfig = $this->createStub(Config::class);
        $haConfig->method('getNodes')->willReturn([
            'https://ts1.example.com',
            'https://ts2.example.com',
        ]);
        $haConfig->method('getApiKey')->willReturn('ha_key');

        $mockHandler = new MockHandler([
            new ConnectException('Timeout 1', new Request('GET', 'https://ts1.example.com/health')),
            new ConnectException('Timeout 2', new Request('GET', 'https://ts2.example.com/health')),
        ]);
        $guzzleClient = new Client([
            'handler' => HandlerStack::create($mockHandler),
            'http_errors' => false,
        ]);

        $client = new TypesenseClient($haConfig, $this->loggerMock, $guzzleClient);
        $this->assertFalse($client->isHealthy());

        // Direct alias call after network outage across all nodes throws TransientSyncException
        $mockHandler2 = new MockHandler([
            new ConnectException('Timeout 1', new Request('GET', 'https://ts1.example.com/aliases/products')),
            new ConnectException('Timeout 2', new Request('GET', 'https://ts2.example.com/aliases/products')),
        ]);
        $client2 = new TypesenseClient($haConfig, $this->loggerMock, new Client([
            'handler' => HandlerStack::create($mockHandler2),
            'http_errors' => false,
        ]));

        $this->expectException(TransientSyncException::class);
        $client2->getAlias('products');
    }
}
