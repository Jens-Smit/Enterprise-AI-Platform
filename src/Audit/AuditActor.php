<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\Agent;
use App\Entity\User;

final class AuditActor
{
    private function __construct(
        public readonly string $type,
        public readonly ?string $id,
        public readonly ?string $label,
    ) {
    }

    public static function user(User $user): self
    {
        return new self('user', $user->getId()->toRfc4122(), $user->getEmail());
    }

    public static function agent(Agent $agent, ?User $onBehalfOf = null): self
    {
        return new self('agent', $agent->getId()->toRfc4122(), $agent->getName().(null !== $onBehalfOf ? ' (für '.$onBehalfOf->getEmail().')' : ''));
    }

    public static function system(string $label = 'system'): self
    {
        return new self('system', null, $label);
    }

    public static function anonymous(string $identifier): self
    {
        return new self('anonymous', null, $identifier);
    }
}
