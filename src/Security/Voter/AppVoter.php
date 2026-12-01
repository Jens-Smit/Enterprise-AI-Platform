<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Agent;
use App\Entity\ApprovalRequest;
use App\Entity\Conversation;
use App\Entity\Document;
use App\Entity\KnowledgeBase;
use App\Entity\KnowledgeProposal;
use App\Entity\OrgUnit;
use App\Entity\TenantOwnedInterface;
use App\Entity\User;
use App\Enum\Permission;
use App\Security\AgentAccessPolicy;
use App\Security\ApprovalPolicy;
use App\Security\KnowledgeAccessPolicy;
use App\Security\PermissionChecker;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Single entry point for object-level authorization used by controllers
 * ($this->denyAccessUnlessGranted(AppVoter::AGENT_USE, $agent)).
 * Every decision first checks that the subject belongs to the user's tenant.
 *
 * @extends Voter<string, mixed>
 */
final class AppVoter extends Voter
{
    public const AGENT_USE = 'AGENT_USE';
    public const AGENT_TEST = 'AGENT_TEST';
    public const AGENT_EDIT = 'AGENT_EDIT';
    public const AGENT_MANAGE = 'AGENT_MANAGE';
    public const AGENT_APPROVE = 'AGENT_APPROVE';
    public const KB_READ = 'KB_READ';
    public const KB_MANAGE = 'KB_MANAGE';
    public const KB_REVIEW = 'KB_REVIEW';
    public const DOCUMENT_READ = 'DOCUMENT_READ';
    public const PROPOSAL_REVIEW = 'PROPOSAL_REVIEW';
    public const CONVERSATION_OWNER = 'CONVERSATION_OWNER';
    public const CONVERSATION_INSPECT = 'CONVERSATION_INSPECT';
    public const APPROVAL_DECIDE = 'APPROVAL_DECIDE';
    /** Prefix for plain permission checks: "PERM_provider.manage" with optional TenantOwned subject. */
    public const PERMISSION_PREFIX = 'PERM_';

    private const OBJECT_ATTRIBUTES = [
        self::AGENT_USE => Agent::class,
        self::AGENT_TEST => Agent::class,
        self::AGENT_EDIT => Agent::class,
        self::AGENT_MANAGE => Agent::class,
        self::AGENT_APPROVE => Agent::class,
        self::KB_READ => KnowledgeBase::class,
        self::KB_MANAGE => KnowledgeBase::class,
        self::KB_REVIEW => KnowledgeBase::class,
        self::DOCUMENT_READ => Document::class,
        self::PROPOSAL_REVIEW => KnowledgeProposal::class,
        self::CONVERSATION_OWNER => Conversation::class,
        self::CONVERSATION_INSPECT => Conversation::class,
        self::APPROVAL_DECIDE => ApprovalRequest::class,
    ];

    public function __construct(
        private readonly PermissionChecker $permissions,
        private readonly AgentAccessPolicy $agentPolicy,
        private readonly KnowledgeAccessPolicy $knowledgePolicy,
        private readonly ApprovalPolicy $approvalPolicy,
    ) {
    }

    public static function perm(Permission $permission): string
    {
        return self::PERMISSION_PREFIX.$permission->value;
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        if (str_starts_with($attribute, self::PERMISSION_PREFIX)) {
            return null !== Permission::tryFrom(substr($attribute, \strlen(self::PERMISSION_PREFIX)))
                && (null === $subject || $subject instanceof TenantOwnedInterface);
        }
        $class = self::OBJECT_ATTRIBUTES[$attribute] ?? null;

        return null !== $class && $subject instanceof $class;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || null === $user->getTenant() || !$user->isActive()) {
            return false;
        }
        if ($subject instanceof TenantOwnedInterface && !$user->belongsTo($subject->getTenant())) {
            $vote?->addReason('Subject belongs to another tenant.');

            return false;
        }

        if (str_starts_with($attribute, self::PERMISSION_PREFIX)) {
            $permission = Permission::from(substr($attribute, \strlen(self::PERMISSION_PREFIX)));
            $unit = match (true) {
                $subject instanceof OrgUnit => $subject,
                $subject instanceof Agent => $subject->getOrgUnit(),
                $subject instanceof KnowledgeBase => $subject->getScopeUnit(),
                default => null,
            };

            return $this->permissions->has($user, $permission, $unit);
        }

        return match ($attribute) {
            self::AGENT_USE => $subject instanceof Agent && $this->agentPolicy->canUse($user, $subject),
            self::AGENT_TEST => $subject instanceof Agent && $this->agentPolicy->canTest($user, $subject),
            self::AGENT_EDIT => $subject instanceof Agent && $this->agentPolicy->canEdit($user, $subject),
            self::AGENT_MANAGE => $subject instanceof Agent && $this->agentPolicy->canManage($user, $subject),
            self::AGENT_APPROVE => $subject instanceof Agent && $this->agentPolicy->canApprove($user, $subject),
            self::KB_READ => $subject instanceof KnowledgeBase && $this->knowledgePolicy->canRead($user, $subject),
            self::KB_MANAGE => $subject instanceof KnowledgeBase && $this->knowledgePolicy->canManage($user, $subject),
            self::KB_REVIEW => $subject instanceof KnowledgeBase && $this->knowledgePolicy->canReview($user, $subject),
            self::DOCUMENT_READ => $subject instanceof Document && ($this->knowledgePolicy->canReadDocument($user, $subject) || $this->knowledgePolicy->canManage($user, $subject->getKnowledgeBase())),
            self::PROPOSAL_REVIEW => $subject instanceof KnowledgeProposal && $this->knowledgePolicy->canReview($user, $subject->getKnowledgeBase()),
            self::CONVERSATION_OWNER => $subject instanceof Conversation && $subject->isOwnedBy($user),
            self::CONVERSATION_INSPECT => $subject instanceof Conversation && !$subject->isOwnedBy($user) && $this->permissions->hasTenantWide($user, Permission::ConversationInspect),
            self::APPROVAL_DECIDE => $subject instanceof ApprovalRequest && $this->approvalPolicy->canDecide($user, $subject),
            default => false,
        };
    }
}
