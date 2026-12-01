<?php

declare(strict_types=1);

namespace App\Enum;

enum ProviderType: string
{
    case OpenAi = 'openai';
    case Anthropic = 'anthropic';
    case Gemini = 'gemini';
    case Mistral = 'mistral';
    case Ollama = 'ollama';
    case OpenAiCompatible = 'openai_compatible';

    public function label(): string
    {
        return match ($this) {
            self::OpenAi => 'OpenAI',
            self::Anthropic => 'Anthropic Claude',
            self::Gemini => 'Google Gemini',
            self::Mistral => 'Mistral AI',
            self::Ollama => 'Ollama (lokal)',
            self::OpenAiCompatible => 'OpenAI-kompatibler Endpunkt',
        };
    }

    public function requiresApiKey(): bool
    {
        return match ($this) {
            self::Ollama, self::OpenAiCompatible => false,
            default => true,
        };
    }

    public function requiresBaseUrl(): bool
    {
        return \in_array($this, [self::Ollama, self::OpenAiCompatible], true);
    }

    public function supportsEmbeddings(): bool
    {
        return self::Anthropic !== $this;
    }
}
