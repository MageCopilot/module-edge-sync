<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Model\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use MageCopilot\EdgeSync\Exception\TransientSyncException;
use MageCopilot\EdgeSync\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * HTTP client for Typesense cluster operations, aliases, documents, and search rules.
 */
class TypesenseClient
{
    /**
     * @param Config $config
     * @param LoggerInterface $logger
     * @param Client|null $httpClient
     */
    public function __construct(
        private Config $config,
        private LoggerInterface $logger,
        private ?Client $httpClient = null
    ) {
    }

    /**
     * Check whether the Typesense node reports healthy status.
     *
     * @return bool
     */
    public function isHealthy(): bool
    {
        try {
            $response = $this->request('GET', '/health');
            return isset($response['data']['ok']) && $response['data']['ok'] === true;
        } catch (\Throwable $e) {
            $this->logger->error('[MageCopilot_EdgeSync] Healthcheck failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Check whether a collection or alias resolves in Typesense.
     *
     * @param string $collectionName
     * @return bool
     */
    public function collectionExists(string $collectionName): bool
    {
        try {
            $response = $this->request('GET', '/collections/' . urlencode($collectionName));
            return $response['status'] === 200;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Retrieve collection metadata and schema from Typesense.
     *
     * @param string $collectionName
     * @return array<string, mixed>|null
     */
    public function getCollection(string $collectionName): ?array
    {
        try {
            $response = $this->request('GET', '/collections/' . urlencode($collectionName));
            return $response['status'] === 200 ? $response['data'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Create a new Typesense collection from a schema definition.
     *
     * @param array $schema
     * @phpstan-param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function createCollection(array $schema): array
    {
        $response = $this->request('POST', '/collections', $schema);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new \RuntimeException(
                sprintf('Failed to create collection "%s": %s', $schema['name'] ?? '', json_encode($response['data']))
            );
        }
        return $response['data'];
    }

    /**
     * Retrieve a collection alias definition by name, or null when missing (HTTP 404).
     *
     * @param string $aliasName
     * @return array<string, mixed>|null
     * @throws TransientSyncException
     */
    public function getAlias(string $aliasName): ?array
    {
        $response = $this->request('GET', '/aliases/' . urlencode($aliasName));
        if ($response['status'] === 200) {
            return $response['data'];
        }
        if ($response['status'] === 404) {
            return null;
        }
        if ($response['status'] >= 500 || $response['status'] === 429) {
            throw new TransientSyncException(
                __('Typesense alias lookup failed with transient HTTP status %1.', $response['status'])
            );
        }

        throw new \RuntimeException(
            sprintf(
                'Failed to retrieve alias "%s" (HTTP %d): %s',
                $aliasName,
                $response['status'],
                (string) json_encode($response['data'])
            )
        );
    }

    /**
     * Create or atomically update a Typesense collection alias.
     *
     * @param string $aliasName
     * @param string $collectionName
     * @return array<string, mixed>
     * @throws TransientSyncException
     */
    public function upsertAlias(string $aliasName, string $collectionName): array
    {
        $response = $this->request(
            'PUT',
            '/aliases/' . urlencode($aliasName),
            ['collection_name' => $collectionName]
        );
        if ($response['status'] >= 500 || $response['status'] === 429) {
            throw new TransientSyncException(
                __('Typesense alias upsert failed with transient HTTP status %1.', $response['status'])
            );
        }
        if ($response['status'] !== 200 && $response['status'] !== 201) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to upsert alias "%s" -> "%s" (HTTP %d): %s',
                    $aliasName,
                    $collectionName,
                    $response['status'],
                    (string) json_encode($response['data'])
                )
            );
        }

        return $response['data'];
    }

    /**
     * List all configured collection aliases in Typesense.
     *
     * @return list<array<string, mixed>>
     */
    public function getAliases(): array
    {
        try {
            $response = $this->request('GET', '/aliases');
            if ($response['status'] !== 200) {
                return [];
            }

            $aliases = $response['data']['aliases'] ?? [];
            return is_array($aliases) ? array_values($aliases) : [];
        } catch (\Throwable $e) {
            $this->logger->warning('[MageCopilot_EdgeSync] Failed to list aliases: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Delete a Typesense collection alias by name.
     *
     * @param string $aliasName
     * @return bool
     */
    public function deleteAlias(string $aliasName): bool
    {
        try {
            $response = $this->request('DELETE', '/aliases/' . urlencode($aliasName));
            return $response['status'] === 200 || $response['status'] === 404;
        } catch (\Throwable $e) {
            $this->logger->warning('[MageCopilot_EdgeSync] Failed to delete alias: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Resolve the underlying physical collection name for a logical alias or collection name.
     *
     * @param string $logicalName
     * @return string
     */
    public function resolvePhysicalCollectionName(string $logicalName): string
    {
        try {
            $alias = $this->getAlias($logicalName);
            if ($alias !== null
                && isset($alias['collection_name'])
                && is_string($alias['collection_name'])
                && $alias['collection_name'] !== ''
            ) {
                return $alias['collection_name'];
            }
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                '[MageCopilot_EdgeSync] Failed to resolve alias "%s", falling back to logical name: %s',
                $logicalName,
                $e->getMessage()
            ));
        }

        return $logicalName;
    }

    /**
     * Copy per-collection synonyms and curation overrides from one physical collection to another.
     *
     * @param string $sourcePhysicalCollection
     * @param string $targetPhysicalCollection
     * @return array{synonyms: int, overrides: int}
     */
    public function copyCollectionRules(string $sourcePhysicalCollection, string $targetPhysicalCollection): array
    {
        if ($sourcePhysicalCollection === $targetPhysicalCollection) {
            return ['synonyms' => 0, 'overrides' => 0];
        }

        $copiedSynonyms = 0;
        foreach ($this->getSynonyms($sourcePhysicalCollection) as $synonym) {
            if (!is_array($synonym)) {
                continue;
            }
            $id = isset($synonym['id']) && is_string($synonym['id']) ? trim($synonym['id']) : '';
            if ($id === '') {
                continue;
            }
            $payload = $synonym;
            unset($payload['id']);
            $this->upsertSynonym($targetPhysicalCollection, $id, $payload);
            $copiedSynonyms++;
        }

        $copiedOverrides = 0;
        foreach ($this->getOverrides($sourcePhysicalCollection) as $override) {
            if (!is_array($override)) {
                continue;
            }
            $id = isset($override['id']) && is_string($override['id']) ? trim($override['id']) : '';
            if ($id === '') {
                continue;
            }
            $payload = $override;
            unset($payload['id']);
            $this->upsertOverride($targetPhysicalCollection, $id, $payload);
            $copiedOverrides++;
        }

        return [
            'synonyms' => $copiedSynonyms,
            'overrides' => $copiedOverrides,
        ];
    }

    /**
     * Delete a physical collection from Typesense.
     *
     * @param string $collectionName
     * @return bool
     */
    public function deleteCollection(string $collectionName): bool
    {
        try {
            $response = $this->request('DELETE', '/collections/' . urlencode($collectionName));
            return $response['status'] === 200 || $response['status'] === 404;
        } catch (\Throwable $e) {
            $this->logger->warning('[MageCopilot_EdgeSync] Failed to delete collection: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Upsert a batch of documents into Typesense using JSONL import endpoint.
     *
     * @param string $collectionName
     * @param array $documents
     * @phpstan-param list<array<string, mixed>> $documents
     * @param string $action
     * @return array{success: bool, success_count: int, failed_count: int, items: list<mixed>}
     */
    public function importDocuments(string $collectionName, array $documents, string $action = 'upsert'): array
    {
        if (empty($documents)) {
            return ['success' => true, 'success_count' => 0, 'failed_count' => 0, 'items' => []];
        }

        $lines = [];
        foreach ($documents as $doc) {
            $lines[] = json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }
        $jsonlBody = implode("\n", $lines);

        $endpoint = sprintf(
            '/collections/%s/documents/import?action=%s',
            urlencode($collectionName),
            urlencode($action)
        );
        $response = $this->rawRequest('POST', $endpoint, $jsonlBody, 'text/plain');

        if ($response['status'] >= 500 || $response['status'] === 429) {
            throw new TransientSyncException(
                __('Typesense import failed with transient HTTP status %1.', $response['status'])
            );
        }

        $results = [];
        $successCount = 0;
        $failedCount = 0;

        foreach (explode("\n", trim($response['body'])) as $line) {
            if (empty($line)) {
                continue;
            }
            $res = json_decode($line, true);
            $results[] = $res;
            if (isset($res['success']) && $res['success'] === true) {
                $successCount++;
            } else {
                $failedCount++;
                if (isset($res['error'])) {
                    $this->logger->warning('[MageCopilot_EdgeSync] Import item error: ' . $res['error']);
                }
            }
        }

        return [
            'success' => $failedCount === 0,
            'success_count' => $successCount,
            'failed_count' => $failedCount,
            'items' => $results
        ];
    }

    /**
     * Update specific documents by ID or in batch.
     *
     * @param string $collectionName
     * @param array $documents
     * @phpstan-param list<array<string, mixed>> $documents
     * @return array{success: bool, success_count: int, failed_count: int, items: list<mixed>}
     */
    public function updateDocuments(string $collectionName, array $documents): array
    {
        return $this->importDocuments($collectionName, $documents, 'update');
    }

    /**
     * Update a single document by ID.
     *
     * @param string $collectionName
     * @param string $id
     * @param array $document
     * @phpstan-param array<string, mixed> $document
     * @return array{success: bool, success_count: int, failed_count: int, items: list<mixed>}
     */
    public function updateDocument(string $collectionName, string $id, array $document): array
    {
        $document['id'] = $id;
        return $this->importDocuments($collectionName, [$document], 'update');
    }

    /**
     * Delete a single document by ID from a collection.
     *
     * @param string $collectionName
     * @param string $id
     * @return bool
     */
    public function deleteDocument(string $collectionName, string $id): bool
    {
        try {
            $endpoint = sprintf('/collections/%s/documents/%s', urlencode($collectionName), urlencode($id));
            $response = $this->request('DELETE', $endpoint);
            return $response['status'] === 200 || $response['status'] === 404;
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                '[MageCopilot_EdgeSync] Failed to delete document %s from collection %s: %s',
                $id,
                $collectionName,
                $e->getMessage()
            ));
            return false;
        }
    }

    /**
     * Delete multiple documents by filter_by query.
     *
     * @param string $collectionName
     * @param string $filterBy
     * @return int Number of deleted documents
     */
    public function deleteDocumentsByFilter(string $collectionName, string $filterBy): int
    {
        try {
            $endpoint = sprintf(
                '/collections/%s/documents?filter_by=%s',
                urlencode($collectionName),
                urlencode($filterBy)
            );
            $response = $this->request('DELETE', $endpoint);
            if ($response['status'] === 200 && isset($response['data']['num_deleted'])) {
                return (int) $response['data']['num_deleted'];
            }
            return 0;
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                '[MageCopilot_EdgeSync] Failed to delete documents by filter "%s" in collection %s: %s',
                $filterBy,
                $collectionName,
                $e->getMessage()
            ));
            return 0;
        }
    }

    /**
     * Search documents in Typesense.
     *
     * @param string $collectionName
     * @param array $queryParams
     * @phpstan-param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    public function search(string $collectionName, array $queryParams): array
    {
        $queryString = http_build_query($queryParams);
        $endpoint = sprintf('/collections/%s/documents/search?%s', urlencode($collectionName), $queryString);
        $response = $this->request('GET', $endpoint);

        if ($response['status'] !== 200) {
            throw new \RuntimeException('Typesense search failed: ' . json_encode($response['data']));
        }

        return $response['data'];
    }

    /**
     * Retrieve a single document by ID.
     *
     * @param string $collectionName
     * @param string $id
     * @return array<string, mixed>|null
     */
    public function getDocument(string $collectionName, string $id): ?array
    {
        try {
            $endpoint = sprintf('/collections/%s/documents/%s', urlencode($collectionName), urlencode($id));
            $response = $this->request('GET', $endpoint);
            return $response['status'] === 200 ? $response['data'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Upsert a synonym rule into a Typesense collection.
     *
     * @param string $collectionName
     * @param string $id
     * @param array $synonymData
     * @phpstan-param array<string, mixed> $synonymData
     * @return array<string, mixed>
     */
    public function upsertSynonym(string $collectionName, string $id, array $synonymData): array
    {
        $endpoint = sprintf('/collections/%s/synonyms/%s', urlencode($collectionName), urlencode($id));
        $response = $this->request('PUT', $endpoint, $synonymData);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new \RuntimeException(
                sprintf('Failed to upsert synonym "%s": %s', $id, json_encode($response['data']))
            );
        }
        return $response['data'];
    }

    /**
     * Retrieve all configured synonyms for a collection.
     *
     * @param string $collectionName
     * @return list<array<string, mixed>>
     */
    public function getSynonyms(string $collectionName): array
    {
        try {
            $endpoint = sprintf('/collections/%s/synonyms', urlencode($collectionName));
            $response = $this->request('GET', $endpoint);
            return $response['status'] === 200 ? ($response['data']['synonyms'] ?? []) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Delete a synonym rule from a Typesense collection by ID.
     *
     * @param string $collectionName
     * @param string $id
     * @return bool
     */
    public function deleteSynonym(string $collectionName, string $id): bool
    {
        try {
            $endpoint = sprintf('/collections/%s/synonyms/%s', urlencode($collectionName), urlencode($id));
            $response = $this->request('DELETE', $endpoint);
            return $response['status'] === 200 || $response['status'] === 404;
        } catch (\Throwable $e) {
            $this->logger->warning('[MageCopilot_EdgeSync] Failed to delete synonym: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Upsert a curation override rule into a Typesense collection.
     *
     * @param string $collectionName
     * @param string $id
     * @param array $overrideData
     * @phpstan-param array<string, mixed> $overrideData
     * @return array<string, mixed>
     */
    public function upsertOverride(string $collectionName, string $id, array $overrideData): array
    {
        $endpoint = sprintf('/collections/%s/overrides/%s', urlencode($collectionName), urlencode($id));
        $response = $this->request('PUT', $endpoint, $overrideData);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new \RuntimeException(
                sprintf('Failed to upsert override "%s": %s', $id, json_encode($response['data']))
            );
        }
        return $response['data'];
    }

    /**
     * Retrieve a specific curation override by ID.
     *
     * @param string $collectionName
     * @param string $id
     * @return array<string, mixed>|null
     */
    public function getOverride(string $collectionName, string $id): ?array
    {
        try {
            $endpoint = sprintf('/collections/%s/overrides/%s', urlencode($collectionName), urlencode($id));
            $response = $this->request('GET', $endpoint);
            return $response['status'] === 200 ? $response['data'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Delete a curation override by ID.
     *
     * @param string $collectionName
     * @param string $id
     * @return bool
     */
    public function deleteOverride(string $collectionName, string $id): bool
    {
        try {
            $endpoint = sprintf('/collections/%s/overrides/%s', urlencode($collectionName), urlencode($id));
            $response = $this->request('DELETE', $endpoint);
            return $response['status'] === 200 || $response['status'] === 404;
        } catch (\Throwable $e) {
            $this->logger->warning('[MageCopilot_EdgeSync] Failed to delete override: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Retrieve all configured curation overrides for a collection.
     *
     * @param string $collectionName
     * @return list<array<string, mixed>>
     */
    public function getOverrides(string $collectionName): array
    {
        try {
            $endpoint = sprintf('/collections/%s/overrides', urlencode($collectionName));
            $response = $this->request('GET', $endpoint);
            return $response['status'] === 200 ? ($response['data']['overrides'] ?? []) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Execute a JSON HTTP request against Typesense.
     *
     * @param string $method
     * @param string $path
     * @param array|null $jsonPayload
     * @phpstan-param array<string, mixed>|null $jsonPayload
     * @return array{status: int, data: array<string, mixed>}
     */
    protected function request(string $method, string $path, ?array $jsonPayload = null): array
    {
        $encoded = $jsonPayload !== null
            ? json_encode($jsonPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;
        $body = ($encoded !== false) ? $encoded : null;
        $raw = $this->rawRequest($method, $path, $body, 'application/json');

        return [
            'status' => $raw['status'],
            'data' => json_decode($raw['body'], true) ?? []
        ];
    }

    /**
     * Execute a raw HTTP request via persistent Guzzle client with automatic multi-node failover.
     *
     * @param string $method
     * @param string $path
     * @param string|null $body
     * @param string $contentType
     * @return array{status: int, body: string}
     * @throws TransientSyncException
     */
    protected function rawRequest(string $method, string $path, ?string $body, string $contentType): array
    {
        $nodes = $this->config->getNodes();
        if ($nodes === []) {
            $nodes = [$this->config->getHost()];
        }

        $apiKey = $this->config->getApiKey();
        $options = [
            'headers' => [
                'X-TYPESENSE-API-KEY' => $apiKey,
                'Content-Type' => $contentType,
            ],
            'http_errors' => false,
            'timeout' => 30.0,
            'connect_timeout' => 5.0,
        ];

        if ($body !== null) {
            $options['body'] = $body;
        }

        $lastException = null;
        $lastUrl = $nodes[0];
        $lastServerErrorResponse = null;

        foreach ($nodes as $index => $nodeBase) {
            $url = rtrim($nodeBase, '/') . $path;
            $lastUrl = $url;

            try {
                $response = $this->getHttpClient()->request($method, $url, $options);
                $status = $response->getStatusCode();
                $resBody = (string) $response->getBody();

                if ($status >= 500 || $status === 429) {
                    $lastServerErrorResponse = ['status' => $status, 'body' => $resBody];
                    if ($index < count($nodes) - 1) {
                        $this->logger->warning(sprintf(
                            '[MageCopilot_EdgeSync] Typesense node %s returned HTTP %d; failing over to next node.',
                            $nodeBase,
                            $status
                        ));
                    }
                    continue;
                }

                return [
                    'status' => $status,
                    'body' => $resBody,
                ];
            } catch (GuzzleException $e) {
                $lastException = $e;
                if ($index < count($nodes) - 1) {
                    $this->logger->warning(sprintf(
                        '[MageCopilot_EdgeSync] Typesense node %s failed (%s); failing over to next node.',
                        $nodeBase,
                        $e->getMessage()
                    ));
                }
            }
        }

        if ($lastServerErrorResponse !== null) {
            return $lastServerErrorResponse;
        }

        $message = $lastException !== null ? $lastException->getMessage() : 'No Typesense nodes reachable';
        $cause = $lastException instanceof \Exception
            ? $lastException
            : new \RuntimeException($message);

        throw new TransientSyncException(
            __('Typesense HTTP request failed to %1: %2', $lastUrl, $message),
            $cause
        );
    }

    /**
     * Return or lazily initialize the reusable Guzzle HTTP client.
     *
     * @return Client
     */
    private function getHttpClient(): Client
    {
        if ($this->httpClient === null) {
            $this->httpClient = new Client([
                'http_errors' => false,
                'timeout' => 30.0,
                'connect_timeout' => 5.0,
            ]);
        }

        return $this->httpClient;
    }
}
