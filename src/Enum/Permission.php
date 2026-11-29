<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Fine grained permissions that can be bundled into tenant roles.
 * Permissions are always evaluated server side (see App\Security\PermissionChecker).
 */
enum Permission: string
{
    case TenantSettings = 'tenant.settings';
    case OrgManage = 'org.manage';
    case UserManage = 'user.manage';
    case RoleManage = 'role.manage';
    case ProviderManage = 'provider.manage';
    case AgentManage = 'agent.manage';
    case AgentApprove = 'agent.approve';
    case KnowledgeManage = 'knowledge.manage';
    case KnowledgeReview = 'knowledge.review';
    case ApprovalDecide = 'approval.decide';
    case CommunicationManage = 'communication.manage';
    case AuditRead = 'audit.read';
    case UsageRead = 'usage.read';
    case ConversationInspect = 'conversation.inspect';

    public function label(): string
    {
        return match ($this) {
            self::TenantSettings => 'Unternehmenseinstellungen verwalten',
            self::OrgManage => 'Organisationsstruktur verwalten',
            self::UserManage => 'Benutzer verwalten',
            self::RoleManage => 'Rollen und Berechtigungen verwalten',
            self::ProviderManage => 'LLM-Provider, Modelle und API-Schlüssel verwalten',
            self::AgentManage => 'Agenten erstellen und bearbeiten',
            self::AgentApprove => 'Agenten prüfen und freigeben',
            self::KnowledgeManage => 'Wissensdatenbanken und Dokumente verwalten',
            self::KnowledgeReview => 'Wissensvorschläge prüfen und freigeben',
            self::ApprovalDecide => 'Freigabeanfragen (E-Mail, Agentenkommunikation) entscheiden',
            self::CommunicationManage => 'Regeln für Agent-zu-Agent-Kommunikation verwalten',
            self::AuditRead => 'Audit-Protokoll lesen',
            self::UsageRead => 'Aggregierte Nutzungsstatistiken lesen',
            self::ConversationInspect => 'Fremde Gespräche mit Begründung einsehen (protokolliert)',
        };
    }

    /**
     * Permissions that grant administrative power. Holders must use MFA.
     *
     * @return list<self>
     */
    public static function privileged(): array
    {
        return [self::TenantSettings, self::UserManage, self::RoleManage, self::ProviderManage, self::ConversationInspect, self::AuditRead];
    }

    /**
     * Permissions that may be restricted to the role holder's own organisational units.
     */
    public function isUnitScopable(): bool
    {
        return \in_array($this, [self::AgentManage, self::AgentApprove, self::KnowledgeManage, self::KnowledgeReview, self::ApprovalDecide, self::UsageRead], true);
    }
}
