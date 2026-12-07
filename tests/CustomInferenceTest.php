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

use ai\AIChatPageComponentCustom;
use ai\AIChatPageComponentLLMRegistry;
use ai\AIChatPageComponentOpenAI;
use PHPUnit\Framework\TestCase;

/**
 * The custom inference provider uses the OpenAI settings under its own prefix
 */
class CustomInferenceTest extends TestCase
{
    public function testCustomHasItsOwnServiceIdAndPrefix(): void
    {
        $this->assertSame('custom', AIChatPageComponentCustom::getServiceId());
        $this->assertArrayHasKey('custom_api_url', AIChatPageComponentCustom::getDefaultConfiguration());
        $this->assertArrayHasKey('custom_service_enabled', AIChatPageComponentCustom::getDefaultConfiguration());
        $this->assertArrayNotHasKey('openai_api_url', AIChatPageComponentCustom::getDefaultConfiguration());
    }

    public function testOpenAiKeepsItsPrefix(): void
    {
        $defaults = AIChatPageComponentOpenAI::getDefaultConfiguration();
        $this->assertArrayHasKey('openai_api_url', $defaults);
        $this->assertArrayNotHasKey('custom_api_url', $defaults);
    }

    public function testCustomIsRegisteredAsService(): void
    {
        $this->assertArrayHasKey('custom', AIChatPageComponentLLMRegistry::getAvailableServices());
    }
}
