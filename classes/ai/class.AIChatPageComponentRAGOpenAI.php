<?php

/**
 * This file is part of the AIChatPageComponent plugin for ILIAS.
 *
 * Copyright (c) University of Cologne, CompetenceCenter E-Learning
 *
 * The plugin is licensed with the GPL-3.0,
 * see https://www.gnu.org/licenses/gpl-3.0.en.html
 * You should have received a copy of said license along with the
 * source code, too.
 */

declare(strict_types=1);

namespace ai;

use platform\AIChatPageComponentConfig;
use platform\AIChatPageComponentException;

/**
 * Third-party RAG provider that uses the de-facto OpenAI-compatible conventions:
 * the Files API and Vector Stores with file search. Many RAG gateways and
 * hosted services offer these endpoints, so the administrator only needs to
 * enter a base URL and an API key (and optionally a vector store ID).
 *
 * Endpoints, all with "Authorization: Bearer <api key>":
 * - POST   /v1/vector_stores                        create the store (only if none is configured)
 * - POST   /v1/files                                upload, multipart, purpose "assistants"
 * - POST   /v1/vector_stores/{id}/files             attach an uploaded file with attribute entity_id
 * - GET    /v1/vector_stores/{id}/files/{file_id}   processing status
 * - DELETE /v1/vector_stores/{id}/files/{file_id}   detach a file
 * - DELETE /v1/files/{file_id}                      delete the file
 * - POST   /v1/vector_stores/{id}/search            retrieval, filtered by entity_id
 *
 * One vector store serves all chats. A chat is a collection that is identified by its
 * entity_id attribute, so retrieval only returns passages of the chat's own files.
 * Remote IDs carry the prefix "openai:", so files of this provider are recognised
 * after a switch of the provider.
 */
class AIChatPageComponentRAGOpenAI
{
    public const PREFIX = 'openai:';

    public const ATTRIBUTE_ENTITY = 'entity_id';

    /** @var int Number of chunks requested by probeFile() */
    public const PROBE_TOP_K = 20;

    /** @var int Largest number of results the search endpoint accepts */
    public const MAX_RESULTS = 50;

    private const DEFAULT_STORE_NAME = 'ILIAS AI Chat';

    private \ilLogger $logger;

    public function __construct()
    {
        global $DIC;
        $this->logger = $DIC->logger()->pcaic();
    }

    // ---------------------------------------------------------------- configuration

    public static function getBaseUrl(): string
    {
        $url = AIChatPageComponentConfig::get('rag_generic_base_url');
        $url = rtrim(is_string($url) ? trim($url) : '', '/');
        // Accept base URLs that already end with /v1
        return str_ends_with($url, '/v1') ? substr($url, 0, -3) : $url;
    }

    public static function getApiKey(): string
    {
        $key = AIChatPageComponentConfig::get('rag_generic_api_key');
        return is_string($key) ? trim($key) : '';
    }

    public static function getVectorStoreId(): string
    {
        $id = AIChatPageComponentConfig::get('rag_generic_vector_store_id');
        return is_string($id) ? trim($id) : '';
    }

    public static function getProviderName(): string
    {
        $name = AIChatPageComponentConfig::get('rag_generic_name');
        $name = is_string($name) ? trim($name) : '';
        return $name !== '' ? $name : 'Third-party RAG';
    }

    public static function isConfigured(): bool
    {
        return self::getBaseUrl() !== '' && self::getApiKey() !== '';
    }

    // ---------------------------------------------------------------- IDs

    public static function isRemoteId(string $id): bool
    {
        return str_starts_with($id, self::PREFIX);
    }

    public static function toCollectionId(string $entity_id): string
    {
        return self::PREFIX . $entity_id;
    }

    /**
     * Entity of a collection ID, null if the collection belongs to another provider
     */
    public static function entityOfCollection(string $collection_id): ?string
    {
        if (!self::isRemoteId($collection_id)) {
            return null;
        }
        $entity = substr($collection_id, strlen(self::PREFIX));
        return $entity !== '' ? $entity : null;
    }

    private static function bareId(string $remote_id): string
    {
        return self::isRemoteId($remote_id) ? substr($remote_id, strlen(self::PREFIX)) : $remote_id;
    }

    // ---------------------------------------------------------------- pure helpers (tested)

    /**
     * Maps the processing status of a vector store file to the states of the plugin
     */
    public static function mapStatus(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            'completed' => AIChatPageComponentRAG::STATUS_COMPLETED,
            'failed', 'cancelled' => AIChatPageComponentRAG::STATUS_FAILED,
            'in_progress' => AIChatPageComponentRAG::STATUS_PROCESSING,
            default => AIChatPageComponentRAG::STATUS_PENDING,
        };
    }

    /**
     * Filter that limits the search to the files of the given chats
     *
     * @param string[] $entities
     */
    public static function buildFilter(array $entities): array
    {
        $conditions = array_map(
            fn(string $entity) => ['type' => 'eq', 'key' => self::ATTRIBUTE_ENTITY, 'value' => $entity],
            array_values($entities)
        );

        return count($conditions) === 1 ? $conditions[0] : ['type' => 'or', 'filters' => $conditions];
    }

    /**
     * Converts a search result into the chunk format of the RAG (see AIChatPageComponentRAG::chunksToSources())
     */
    public static function toChunk(array $result, int $index): array
    {
        $texts = [];
        foreach (is_array($result['content'] ?? null) ? $result['content'] : [] as $part) {
            if (is_array($part) && ($part['type'] ?? 'text') === 'text' && is_string($part['text'] ?? null)) {
                $texts[] = $part['text'];
            }
        }

        $file_id = isset($result['file_id']) && $result['file_id'] !== '' ? self::PREFIX . $result['file_id'] : null;
        $entity = $result['attributes'][self::ATTRIBUTE_ENTITY] ?? null;

        return [
            'reference_index' => $index,
            'filename' => (string) ($result['filename'] ?? 'unknown'),
            'text' => implode("\n", $texts),
            'file_id' => $file_id,
            'collection_id' => $entity !== null ? self::toCollectionId((string) $entity) : null,
            'metadata' => ['page_numbers' => [], 'url' => null],
            'score' => $result['score'] ?? null,
        ];
    }

    /**
     * Passages as system message in front of the last user message, numbered with the
     * citation markers that the answer rules of the RAG expect ([cit-0], [cit-1], ...)
     */
    public static function insertContext(array $messages, array $chunks): array
    {
        $passages = [];
        foreach ($chunks as $i => $chunk) {
            $passages[] = "[cit-$i] (" . $chunk['filename'] . ")\n" . $chunk['text'];
        }

        $context = [
            'role' => 'system',
            'content' => "Passages of the knowledge base. Cite them with their markers.\n\n"
                . implode("\n---\n", $passages),
        ];

        $position = count($messages) - 1;
        array_splice($messages, max(0, $position), 0, [$context]);
        return $messages;
    }

    /**
     * Text of the last user message, empty if there is none
     */
    public static function lastUserText(array $messages): string
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $message = $messages[$i];
            if (!is_array($message) || ($message['role'] ?? '') !== 'user') {
                continue;
            }
            $content = $message['content'] ?? '';
            if (is_string($content)) {
                return trim($content);
            }
            $texts = [];
            foreach (is_array($content) ? $content : [] as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
                    $texts[] = $part['text'];
                }
            }
            return trim(implode("\n", $texts));
        }
        return '';
    }

    // ---------------------------------------------------------------- RAG operations

    /**
     * @param string $entity_id Chat ID for background files, session ID for chat uploads
     * @return array{collection_id: string, remote_file_id: string}
     * @throws AIChatPageComponentException
     */
    public function uploadFile(string $filepath, string $entity_id, ?string $filename = null): array
    {
        $this->assertConfigured();
        if (!file_exists($filepath)) {
            throw new AIChatPageComponentException("File not found: $filepath");
        }

        $filename = ($filename !== null && trim($filename) !== '') ? basename(trim($filename)) : basename($filepath);
        if (pathinfo($filename, PATHINFO_EXTENSION) === '') {
            $filename = basename($filepath);
        }

        $store_id = $this->ensureVectorStore();

        [$response, $code, $error] = $this->request('POST', '/v1/files', null, [
            'file' => curl_file_create($filepath, $this->mimeType($filepath, $filename), $filename),
            'purpose' => 'assistants',
        ], 120);
        $file = $this->decodeOk($response, $code, $error, 'RAG file upload failed');
        $file_id = (string) ($file['id'] ?? '');
        if ($file_id === '') {
            throw new AIChatPageComponentException('Invalid RAG response: missing file id');
        }

        [$response, $code, $error] = $this->request('POST', "/v1/vector_stores/$store_id/files", [
            'file_id' => $file_id,
            'attributes' => [self::ATTRIBUTE_ENTITY => $entity_id],
        ], null, 60);
        if ($response === false || $code < 200 || $code >= 300) {
            // Do not leave an unattached file behind
            $this->request('DELETE', "/v1/files/$file_id", null, null, 30);
            $this->decodeOk($response, $code, $error, 'RAG file attach failed');
        }

        $this->logger->info("File uploaded to third-party RAG: store=$store_id | file=$file_id");
        return [
            'collection_id' => self::toCollectionId($entity_id),
            'remote_file_id' => self::PREFIX . $file_id,
        ];
    }

    /**
     * @return bool True if the file is deleted or already unknown, false if it is still being processed
     */
    public function deleteFile(string $remote_file_id, string $entity_id, int $timeout = 60): bool
    {
        $store_id = self::getVectorStoreId();
        if ($store_id === '') {
            return true; // No store, so nothing of this provider can be stored
        }

        $file_id = self::bareId($remote_file_id);
        [$response, $code] = $this->request('DELETE', "/v1/vector_stores/$store_id/files/$file_id", null, null, $timeout);
        if ($response === false || ($code !== 404 && ($code < 200 || $code >= 300))) {
            $this->logger->warning("Third-party RAG deletion failed: HTTP $code | file=$file_id");
            return false;
        }

        // Detached: the file itself is removed too, a failure here is not critical
        $this->request('DELETE', "/v1/files/$file_id", null, null, 30);
        return true;
    }

    /**
     * @return array{status: string, error: string|null, chunks: null}|null Null if unknown or not reachable
     */
    public function getFileStatus(string $remote_file_id, string $entity_id, int $timeout = 30): ?array
    {
        $store_id = self::getVectorStoreId();
        if (!self::isConfigured() || $store_id === '') {
            return null;
        }

        $file_id = self::bareId($remote_file_id);
        [$response, $code] = $this->request('GET', "/v1/vector_stores/$store_id/files/$file_id", null, null, $timeout);
        if ($response === false || $code !== 200) {
            $this->logger->debug("Third-party RAG status of $file_id not available: HTTP $code");
            return null;
        }

        $data = json_decode((string) $response, true);
        if (!is_array($data) || !isset($data['status'])) {
            return null;
        }

        $status = self::mapStatus((string) $data['status']);
        $error = $data['last_error']['message'] ?? null;
        return [
            'status' => $status,
            'error' => is_string($error) && $error !== '' ? $error : null,
            'chunks' => null,
        ];
    }

    /**
     * @param string[] $collection_ids
     * @return array{messages: array, chunks: array}
     * @throws AIChatPageComponentException
     */
    public function augment(array $messages, array $collection_ids): array
    {
        $this->assertConfigured();
        $query = self::lastUserText($messages);
        $top_k = (int) (AIChatPageComponentConfig::get('rag_top_k') ?: AIChatPageComponentRAG::DEFAULT_TOP_K);

        $chunks = $query === '' ? [] : $this->search($query, $collection_ids, $top_k, 120);
        if ($chunks === []) {
            return ['messages' => $messages, 'chunks' => []];
        }

        return ['messages' => self::insertContext($messages, $chunks), 'chunks' => $chunks];
    }

    /**
     * Whether a passage of the file is found by a search (see AIChatPageComponentRAG::probeFile())
     */
    public function probeFile(string $remote_file_id, string $collection_id, string $query, int $timeout = 30): ?bool
    {
        if (!self::isConfigured() || self::entityOfCollection($collection_id) === null) {
            return null;
        }

        try {
            $chunks = $this->search($query, [$collection_id], self::PROBE_TOP_K, max(1, $timeout));
        } catch (AIChatPageComponentException $e) {
            return null;
        }

        return AIChatPageComponentRAG::evaluateProbe($chunks, $remote_file_id, self::PROBE_TOP_K);
    }

    // ---------------------------------------------------------------- internals

    /**
     * @param string[] $collection_ids
     * @return array<int, array> Chunks, best first
     * @throws AIChatPageComponentException
     */
    private function search(string $query, array $collection_ids, int $top_k, int $timeout): array
    {
        $entities = array_values(array_filter(array_map(
            fn($id) => self::entityOfCollection((string) $id),
            $collection_ids
        )));
        $store_id = self::getVectorStoreId();
        if ($entities === [] || $store_id === '') {
            return [];
        }

        [$response, $code, $error] = $this->request('POST', "/v1/vector_stores/$store_id/search", [
            'query' => $query,
            'filters' => self::buildFilter($entities),
            'max_num_results' => max(1, min(self::MAX_RESULTS, $top_k)),
        ], null, $timeout);

        if ($response === false || $code === 0 || $code >= 500) {
            $this->logger->error("Third-party RAG search failed: HTTP $code $error");
            throw new AIChatPageComponentException(AIChatPageComponentRAG::UNAVAILABLE, $code);
        }
        $data = $this->decodeOk($response, $code, $error, 'RAG retrieval failed');

        $chunks = [];
        foreach (is_array($data['data'] ?? null) ? $data['data'] : [] as $i => $result) {
            if (is_array($result)) {
                $chunks[] = self::toChunk($result, $i);
            }
        }
        return $chunks;
    }

    private function ensureVectorStore(): string
    {
        $store_id = self::getVectorStoreId();
        if ($store_id !== '') {
            return $store_id;
        }

        [$response, $code, $error] = $this->request('POST', '/v1/vector_stores', ['name' => self::DEFAULT_STORE_NAME], null, 60);
        $store = $this->decodeOk($response, $code, $error, 'RAG vector store creation failed');
        $store_id = (string) ($store['id'] ?? '');
        if ($store_id === '') {
            throw new AIChatPageComponentException('Invalid RAG response: missing vector store id');
        }

        AIChatPageComponentConfig::set('rag_generic_vector_store_id', $store_id);
        $this->logger->info("Created vector store of third-party RAG: $store_id");
        return $store_id;
    }

    /**
     * @return array<string, mixed> Decoded JSON body of a successful response
     * @throws AIChatPageComponentException
     */
    private function decodeOk($response, int $code, string $error, string $message): array
    {
        if ($response === false) {
            throw new AIChatPageComponentException("$message: cURL error - $error");
        }
        if ($code < 200 || $code >= 300) {
            $this->logger->error("$message: HTTP $code | " . substr((string) $response, 0, 300));
            throw new AIChatPageComponentException("$message: HTTP $code", $code);
        }
        $data = json_decode((string) $response, true);
        return is_array($data) ? $data : [];
    }

    private function mimeType(string $filepath, string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $known = [
            'pdf' => 'application/pdf', 'txt' => 'text/plain', 'csv' => 'text/csv',
            'html' => 'text/html', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        ];
        if (isset($known[$ext])) {
            return $known[$ext];
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $filepath);
        finfo_close($finfo);
        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    private function assertConfigured(): void
    {
        if (!self::isConfigured()) {
            throw new AIChatPageComponentException('Third-party RAG is not configured');
        }
    }

    /**
     * @param array|null $json JSON body, or null
     * @param array|null $multipart Multipart fields, or null
     * @return array{0: string|false, 1: int, 2: string} Response, HTTP status, cURL error
     */
    private function request(string $method, string $path, ?array $json, ?array $multipart, int $timeout): array
    {
        $curl = curl_init(self::getBaseUrl() . $path);
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 30);
        curl_setopt($curl, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);

        $headers = ['Authorization: Bearer ' . self::getApiKey()];
        if ($multipart !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $multipart);
        } elseif ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($json));
        }
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

        // Same CA file and proxy handling as the other RAG requests
        $plugin = \ilAIChatPageComponentPlugin::getInstance();
        $ca_cert_path = realpath($plugin->getDirectory()) . '/certs/RAMSES.pem';
        if (file_exists($ca_cert_path)) {
            curl_setopt($curl, CURLOPT_CAINFO, $ca_cert_path);
        }
        AIChatPageComponentLLM::applyProxySettings($curl);

        $response = curl_exec($curl);
        $http_code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        return [$response, $http_code, $error];
    }
}
