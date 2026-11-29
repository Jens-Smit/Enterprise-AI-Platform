<?php

declare(strict_types=1);

namespace App\Enum;

enum ApprovalType: string
{
    case EmailSend = 'email_send';
    case AgentMessage = 'agent_message';

    public function label(): string
    {
        return match ($this) {
            self::EmailSend => 'E-Mail-Versand',
            self::AgentMessage => 'Agent-zu-Agent-Anfrage',
        };
    }
}
