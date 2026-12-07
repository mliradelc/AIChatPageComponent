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

/**
 * Custom inference provider for any service with the OpenAI chat API (base URL, key, model)
 *
 * Same settings as OpenAI GPT, stored under the prefix "custom_" so both can be used side by side.
 */
class AIChatPageComponentCustom extends AIChatPageComponentOpenAI
{
    protected const PREFIX = 'custom_';

    /** No default URL: the administrator enters the base URL of the service */
    protected const DEFAULT_API_URL = '';

    /** No OpenAI model list: the model name is entered until models are loaded */
    protected const BUILTIN_MODELS = false;

    public static function getServiceId(): string
    {
        return 'custom';
    }

    public static function getServiceName(): string
    {
        return 'Custom OpenAI-compatible provider';
    }

    public static function getServiceDescription(): string
    {
        return 'Any service with the OpenAI chat API: base URL, API key and model';
    }
}
