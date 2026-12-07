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

/**
 * Entry point of the RAG for the rest of the plugin
 *
 * The administrator selects the provider for new uploads and chats: OSKI-RAG
 * (AIChatPageComponentRAG) or a third-party service with OpenAI-compatible
 * conventions (AIChatPageComponentRAGOpenAI). Files remember their provider in
 * their remote ID, so operations on stored files always reach the right provider.
 */
class AIChatPageComponentRAGService
{
    public const PROVIDER_OSKI = 'oski';
    public const PROVIDER_THIRD_PARTY = 'third_party';
    public const PROVIDER_AZURE = 'azure_search';

    public static function getProvider(): string
    {
        $provider = AIChatPageComponentConfig::get('rag_provider');
        if ($provider === self::PROVIDER_THIRD_PARTY || $provider === self::PROVIDER_AZURE) {
            return $provider;
        }
        return self::PROVIDER_OSKI;
    }

    public static function isThirdPartyActive(): bool
    {
        return self::getProvider() === self::PROVIDER_THIRD_PARTY;
    }

    public static function isAzureActive(): bool
    {
        return self::getProvider() === self::PROVIDER_AZURE;
    }

    public static function isAvailable(): bool
    {
        if (self::isAzureActive()) {
            return (AIChatPageComponentConfig::get('rag_service_enabled') ?? '0') === '1'
                && AIChatPageComponentRAGAzure::isConfigured();
        }
        if (self::isThirdPartyActive()) {
            return (AIChatPageComponentConfig::get('rag_service_enabled') ?? '0') === '1'
                && AIChatPageComponentRAGOpenAI::isConfigured();
        }
        return AIChatPageComponentRAG::isAvailable();
    }

    /**
     * Identifies the RAG target. A change means that stored references no longer apply.
     */
    public static function getTargetSignature(): string
    {
        return sha1(json_encode([
            self::getProvider(),
            AIChatPageComponentRAG::getApiUrl(),
            AIChatPageComponentRAG::getClientKey(),
            AIChatPageComponentRAGOpenAI::getBaseUrl(),
            AIChatPageComponentRAGOpenAI::getApiKey(),
            AIChatPageComponentRAGAzure::getEndpoint(),
            AIChatPageComponentRAGAzure::getIndexName(),
            AIChatPageComponentRAGAzure::getApiKey(),
        ]));
    }

    /**
     * @return string[]
     */
    public static function getFileTypes(): array
    {
        return AIChatPageComponentRAG::getFileTypes();
    }

    /**
     * Saves the RAG tab. Changing the third-party URL or key also clears its vector store,
     * because the store belongs to the previous service.
     */
    public static function saveConfiguration(array $form_data): void
    {
        $old_third_party = AIChatPageComponentRAGOpenAI::getBaseUrl() . '|' . AIChatPageComponentRAGOpenAI::getApiKey();

        AIChatPageComponentRAG::saveConfiguration($form_data);

        if (array_key_exists('rag_provider', $form_data)) {
            $provider = (string) $form_data['rag_provider'];
            AIChatPageComponentConfig::set(
                'rag_provider',
                $provider === self::PROVIDER_THIRD_PARTY ? self::PROVIDER_THIRD_PARTY : self::PROVIDER_OSKI
            );
        }

        $new_third_party = AIChatPageComponentRAGOpenAI::getBaseUrl() . '|' . AIChatPageComponentRAGOpenAI::getApiKey();
        if ($old_third_party !== $new_third_party) {
            AIChatPageComponentConfig::set('rag_generic_vector_store_id', '');
        }
    }

    /**
     * @return array<string, \ILIAS\UI\Component\Input\Field\FormInput> Inputs of the RAG tab
     */
    public static function getConfigurationFormInputs(): array
    {
        global $DIC;
        $ui_factory = $DIC->ui()->factory();
        $plugin = \ilAIChatPageComponentPlugin::getInstance();

        $provider = $ui_factory->input()->field()->select(
            $plugin->txt('config_rag_provider'),
            [
                self::PROVIDER_OSKI => $plugin->txt('config_rag_provider_oski'),
                self::PROVIDER_THIRD_PARTY => $plugin->txt('config_rag_provider_third_party'),
                self::PROVIDER_AZURE => 'Azure AI Search',
            ],
            $plugin->txt('config_rag_provider_info')
        )->withValue(self::getProvider());

        $name = $ui_factory->input()->field()->text(
            $plugin->txt('config_rag_generic_name'),
            $plugin->txt('config_rag_generic_name_info')
        )->withValue(AIChatPageComponentRAGOpenAI::getProviderName());

        $base_url = $ui_factory->input()->field()->text(
            $plugin->txt('config_rag_generic_base_url'),
            $plugin->txt('config_rag_generic_base_url_info')
        )->withValue(AIChatPageComponentRAGOpenAI::getBaseUrl());

        $api_key = $ui_factory->input()->field()->password(
            $plugin->txt('config_rag_generic_api_key'),
            $plugin->txt('config_rag_generic_api_key_info')
        )->withValue(AIChatPageComponentRAGOpenAI::getApiKey());

        $store_id = $ui_factory->input()->field()->text(
            $plugin->txt('config_rag_generic_vector_store_id'),
            $plugin->txt('config_rag_generic_vector_store_id_info')
        )->withValue(AIChatPageComponentRAGOpenAI::getVectorStoreId());

        $azure_endpoint = $ui_factory->input()->field()->text(
            'Azure AI Search endpoint',
            'e.g. https://<name>.search.windows.net'
        )->withValue(AIChatPageComponentRAGAzure::getEndpoint());

        $azure_index = $ui_factory->input()->field()->text(
            'Azure AI Search index name',
            'The index that the Azure indexer fills from blob storage'
        )->withValue(AIChatPageComponentRAGAzure::getIndexName());

        $azure_key = $ui_factory->input()->field()->password(
            'Azure AI Search API key',
            'Query or admin key of the search service'
        )->withValue(AIChatPageComponentRAGAzure::getApiKey());

        return array_merge(
            ['rag_provider' => $provider],
            AIChatPageComponentRAG::getConfigurationFormInputs(),
            [
                'rag_generic_name' => $name,
                'rag_generic_base_url' => $base_url,
                'rag_generic_api_key' => $api_key,
                'rag_generic_vector_store_id' => $store_id,
                'rag_azure_endpoint' => $azure_endpoint,
                'rag_azure_index' => $azure_index,
                'rag_azure_api_key' => $azure_key,
            ]
        );
    }

    // ---------------------------------------------------------------- operations

    /**
     * @return array{collection_id: string, remote_file_id: string}
     * @throws \platform\AIChatPageComponentException
     */
    public function uploadFile(string $filepath, string $entity_id, ?string $filename = null): array
    {
        if (self::isAzureActive()) {
            return (new AIChatPageComponentRAGAzure())->uploadFile($filepath, $entity_id, $filename);
        }
        if (self::isThirdPartyActive()) {
            return (new AIChatPageComponentRAGOpenAI())->uploadFile($filepath, $entity_id, $filename);
        }
        return (new AIChatPageComponentRAG())->uploadFile($filepath, $entity_id, $filename);
    }

    public function deleteFile(string $remote_file_id, string $entity_id, int $timeout = 60): bool
    {
        if (str_starts_with($remote_file_id, AIChatPageComponentRAGAzure::PREFIX)) {
            return (new AIChatPageComponentRAGAzure())->deleteFile($remote_file_id, $entity_id, $timeout);
        }
        if (AIChatPageComponentRAGOpenAI::isRemoteId($remote_file_id)) {
            return (new AIChatPageComponentRAGOpenAI())->deleteFile($remote_file_id, $entity_id, $timeout);
        }
        return (new AIChatPageComponentRAG())->deleteFile($remote_file_id, $entity_id, $timeout);
    }

    public function getFileStatus(string $remote_file_id, string $entity_id, int $timeout = 30): ?array
    {
        if (str_starts_with($remote_file_id, AIChatPageComponentRAGAzure::PREFIX)) {
            return (new AIChatPageComponentRAGAzure())->getFileStatus($remote_file_id, $entity_id, $timeout);
        }
        if (AIChatPageComponentRAGOpenAI::isRemoteId($remote_file_id)) {
            return (new AIChatPageComponentRAGOpenAI())->getFileStatus($remote_file_id, $entity_id, $timeout);
        }
        return (new AIChatPageComponentRAG())->getFileStatus($remote_file_id, $entity_id, $timeout);
    }

    public function probeFile(string $remote_file_id, string $collection_id, string $query, int $timeout = 30): ?bool
    {
        if (AIChatPageComponentRAGOpenAI::isRemoteId($remote_file_id)) {
            return (new AIChatPageComponentRAGOpenAI())->probeFile($remote_file_id, $collection_id, $query, $timeout);
        }
        return (new AIChatPageComponentRAG())->probeFile($remote_file_id, $collection_id, $query, $timeout);
    }

    /**
     * Retrieval in the active provider. Collections of the other provider are not searched.
     *
     * @param string[] $collection_ids
     * @return array{messages: array, chunks: array}
     */
    public function augment(array $messages, array $collection_ids): array
    {
        if (self::isAzureActive()) {
            // Azure searches the whole index: the collections of the chat do not apply
            return (new AIChatPageComponentRAGAzure())->augment($messages, $collection_ids);
        }
        if (self::isThirdPartyActive()) {
            $own = array_values(array_filter($collection_ids, [AIChatPageComponentRAGOpenAI::class, 'isRemoteId']));
            return $own === []
                ? ['messages' => $messages, 'chunks' => []]
                : (new AIChatPageComponentRAGOpenAI())->augment($messages, $own);
        }

        $own = array_values(array_filter($collection_ids, fn($id) => !AIChatPageComponentRAGOpenAI::isRemoteId((string) $id)));
        return $own === []
            ? ['messages' => $messages, 'chunks' => []]
            : (new AIChatPageComponentRAG())->augment($messages, $own);
    }
}
