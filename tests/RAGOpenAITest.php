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

namespace ILIAS\Plugin\pcaic\Tests;

use ai\AIChatPageComponentRAG;
use ai\AIChatPageComponentRAGOpenAI;
use ai\AIChatPageComponentRAGService;
use PHPUnit\Framework\TestCase;
use platform\AIChatPageComponentConfig;

/**
 * Third-party RAG provider (OpenAI-compatible conventions) and provider selection
 */
class RAGOpenAITest extends TestCase
{
    protected function setUp(): void
    {
        AIChatPageComponentConfig::reset();
    }

    public function testRemoteIdsCarryTheProviderPrefix(): void
    {
        $collection = AIChatPageComponentRAGOpenAI::toCollectionId('chat_1');
        $this->assertSame('openai:chat_1', $collection);
        $this->assertSame('chat_1', AIChatPageComponentRAGOpenAI::entityOfCollection($collection));
        $this->assertTrue(AIChatPageComponentRAGOpenAI::isRemoteId('openai:file_9'));
        $this->assertFalse(AIChatPageComponentRAGOpenAI::isRemoteId('12345'));
        $this->assertNull(AIChatPageComponentRAGOpenAI::entityOfCollection('12345'));
        $this->assertNull(AIChatPageComponentRAGOpenAI::entityOfCollection('openai:'));
    }

    public function testStatusMapping(): void
    {
        $this->assertSame(AIChatPageComponentRAG::STATUS_COMPLETED, AIChatPageComponentRAGOpenAI::mapStatus('completed'));
        $this->assertSame(AIChatPageComponentRAG::STATUS_PROCESSING, AIChatPageComponentRAGOpenAI::mapStatus('in_progress'));
        $this->assertSame(AIChatPageComponentRAG::STATUS_FAILED, AIChatPageComponentRAGOpenAI::mapStatus('failed'));
        $this->assertSame(AIChatPageComponentRAG::STATUS_FAILED, AIChatPageComponentRAGOpenAI::mapStatus('cancelled'));
        $this->assertSame(AIChatPageComponentRAG::STATUS_PENDING, AIChatPageComponentRAGOpenAI::mapStatus('unknown_state'));
    }

    public function testFilterLimitsSearchToChats(): void
    {
        $this->assertSame(
            ['type' => 'eq', 'key' => 'entity_id', 'value' => 'chat_1'],
            AIChatPageComponentRAGOpenAI::buildFilter(['chat_1'])
        );
        $this->assertSame(
            ['type' => 'or', 'filters' => [
                ['type' => 'eq', 'key' => 'entity_id', 'value' => 'chat_1'],
                ['type' => 'eq', 'key' => 'entity_id', 'value' => 'chat_2'],
            ]],
            AIChatPageComponentRAGOpenAI::buildFilter(['chat_1', 'chat_2'])
        );
    }

    public function testSearchResultBecomesChunk(): void
    {
        $chunk = AIChatPageComponentRAGOpenAI::toChunk([
            'file_id' => 'file_7',
            'filename' => 'Script.pdf',
            'score' => 0.8,
            'attributes' => ['entity_id' => 'chat_1'],
            'content' => [
                ['type' => 'text', 'text' => 'First part.'],
                ['type' => 'image', 'text' => 'ignored'],
                ['type' => 'text', 'text' => 'Second part.'],
            ],
        ], 3);

        $this->assertSame(3, $chunk['reference_index']);
        $this->assertSame('Script.pdf', $chunk['filename']);
        $this->assertSame("First part.\nSecond part.", $chunk['text']);
        $this->assertSame('openai:file_7', $chunk['file_id']);
        $this->assertSame('openai:chat_1', $chunk['collection_id']);
        $this->assertSame([], $chunk['metadata']['page_numbers']);
    }

    public function testContextIsInsertedBeforeLastUserMessage(): void
    {
        $messages = [
            ['role' => 'system', 'content' => 'Prompt'],
            ['role' => 'user', 'content' => 'What is in the script?'],
        ];
        $chunks = [
            ['filename' => 'a.pdf', 'text' => 'Alpha'],
            ['filename' => 'b.pdf', 'text' => 'Beta'],
        ];

        $result = AIChatPageComponentRAGOpenAI::insertContext($messages, $chunks);

        $this->assertCount(3, $result);
        $this->assertSame('system', $result[1]['role']);
        $this->assertStringContainsString('[cit-0] (a.pdf)', $result[1]['content']);
        $this->assertStringContainsString('[cit-1] (b.pdf)', $result[1]['content']);
        $this->assertSame('What is in the script?', $result[2]['content']);
    }

    public function testLastUserTextHandlesStringAndPartArrays(): void
    {
        $this->assertSame('plain', AIChatPageComponentRAGOpenAI::lastUserText([
            ['role' => 'user', 'content' => ' plain '],
        ]));
        $this->assertSame('part one', AIChatPageComponentRAGOpenAI::lastUserText([
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'part one']]],
            ['role' => 'assistant', 'content' => 'answer'],
        ]));
        $this->assertSame('', AIChatPageComponentRAGOpenAI::lastUserText([
            ['role' => 'assistant', 'content' => 'answer'],
        ]));
    }

    public function testProviderDefaultsToOskiAndSelectsThirdParty(): void
    {
        $this->assertSame(AIChatPageComponentRAGService::PROVIDER_OSKI, AIChatPageComponentRAGService::getProvider());
        $this->assertFalse(AIChatPageComponentRAGService::isThirdPartyActive());

        AIChatPageComponentConfig::set('rag_provider', 'third_party');
        $this->assertTrue(AIChatPageComponentRAGService::isThirdPartyActive());
        // Not available until enabled and configured
        $this->assertFalse(AIChatPageComponentRAGService::isAvailable());

        AIChatPageComponentConfig::set('rag_service_enabled', '1');
        AIChatPageComponentConfig::set('rag_generic_base_url', 'https://rag.example.org/');
        $this->assertFalse(AIChatPageComponentRAGService::isAvailable());

        AIChatPageComponentConfig::set('rag_generic_api_key', 'key');
        $this->assertTrue(AIChatPageComponentRAGService::isAvailable());
        $this->assertSame('https://rag.example.org', AIChatPageComponentRAGOpenAI::getBaseUrl());
    }

    public function testBaseUrlWithV1SuffixIsAccepted(): void
    {
        AIChatPageComponentConfig::set('rag_generic_base_url', 'https://rag.example.org/v1/');
        $this->assertSame('https://rag.example.org', AIChatPageComponentRAGOpenAI::getBaseUrl());
    }

    public function testTargetSignatureChangesWithProvider(): void
    {
        $oski = AIChatPageComponentRAGService::getTargetSignature();
        AIChatPageComponentConfig::set('rag_provider', 'third_party');
        $this->assertNotSame($oski, AIChatPageComponentRAGService::getTargetSignature());
    }

    public function testMissingProviderNameGetsDefault(): void
    {
        $this->assertSame('Third-party RAG', AIChatPageComponentRAGOpenAI::getProviderName());
        AIChatPageComponentConfig::set('rag_generic_name', 'Azure RAG');
        $this->assertSame('Azure RAG', AIChatPageComponentRAGOpenAI::getProviderName());
    }
}
