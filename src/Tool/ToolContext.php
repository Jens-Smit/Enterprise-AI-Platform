<?php

declare(strict_types=1);

namespace App\Tool;

use App\Agent\RuntimeAgent;
use App\Entity\Conversation;
use App\Entity\User;

final class ToolContext
{
    public function __construct(
        public readonly User $user,
        public readonly RuntimeAgent $agent,
        public readonly ?Conversation $conversation,
        public readonly int $depth = 0,
    ) {
    }
}
