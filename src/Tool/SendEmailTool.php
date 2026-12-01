<?php

declare(strict_types=1);

namespace App\Tool;

use App\Approval\ApprovalService;
use App\Enum\ApprovalType;
use App\Enum\ToolExecutionStatus;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;

/**
 * Creates an email that is only sent after explicit human approval.
 *
 * @phpstan-import-type JsonSchema from Factory
 */
final class SendEmailTool implements ToolInterface
{
    public function __construct(private readonly ApprovalService $approvals)
    {
    }

    public function getName(): string
    {
        return 'send_email';
    }

    public function getLabel(): string
    {
        return 'E-Mail versenden (nur nach Freigabe)';
    }

    public function getDescription(): string
    {
        return 'Bereitet eine E-Mail vor. Die E-Mail wird NICHT sofort versendet, sondern als Freigabeanfrage an einen berechtigten Menschen übergeben. Teile dem Benutzer mit, dass eine Freigabe aussteht.';
    }

    /**
     * @return JsonSchema
     */
    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'to' => ['type' => 'string', 'description' => 'E-Mail-Adresse des Empfängers', 'format' => 'email', 'maxLength' => 254],
                'subject' => ['type' => 'string', 'description' => 'Betreff', 'minLength' => 1, 'maxLength' => 200],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20000, 'description' => 'Reiner Text der E-Mail'],
            ],
            'required' => ['to', 'subject', 'body'],
            'additionalProperties' => false,
        ];
    }

    public function hasExternalEffect(): bool
    {
        return true;
    }

    public function execute(ToolContext $context, array $arguments): ToolResult
    {
        $to = mb_strtolower(trim((string) $arguments['to']));
        $tenant = $context->user->requireTenant();
        $allowed = $tenant->getAllowedEmailDomains();
        $domain = substr((string) strrchr($to, '@'), 1);
        if ([] !== $allowed && !\in_array($domain, $allowed, true)) {
            return ToolResult::denied(\sprintf('Empfängerdomain "%s" ist nicht freigegeben.', $domain));
        }
        $subject = str_replace(["\r", "\n"], ' ', (string) $arguments['subject']);
        $request = $this->approvals->create(
            $tenant,
            ApprovalType::EmailSend,
            'E-Mail an '.$to.': '.$subject,
            ['to' => $to, 'subject' => $subject, 'body' => (string) $arguments['body']],
            $context->user,
            $context->agent->agent,
            $context->conversation,
            $context->agent->agent->getOrgUnit(),
        );

        return new ToolResult(
            \sprintf('Die E-Mail an %s wurde zur Freigabe eingereicht (Freigabe-ID %s). Sie wird erst nach Genehmigung versendet.', $to, $request->getId()->toRfc4122()),
            ToolExecutionStatus::PendingApproval,
            'Freigabe angefordert: E-Mail an '.$to,
        );
    }
}
