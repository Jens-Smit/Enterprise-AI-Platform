<?php

declare(strict_types=1);

namespace App\Enum;

enum ModelKind: string
{
    case Chat = 'chat';
    case Embedding = 'embedding';

    public function label(): string
    {
        return match ($this) {
            self::Chat => 'Chat / Textgenerierung',
            self::Embedding => 'Embeddings (Wissenssuche)',
        };
    }
}
