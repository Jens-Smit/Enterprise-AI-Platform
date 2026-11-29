<?php

declare(strict_types=1);

namespace App\Enum;

enum MessageRole: string
{
    case User = 'user';
    case Assistant = 'assistant';
    case Notice = 'notice';
}
