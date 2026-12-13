<?php

declare(strict_types=1);

namespace App\Tool;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\ToolExecution;
use App\Enum\AuditOutcome;
use App\Enum\ToolExecutionStatus;
use App\Metrics\MetricsRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Executes model-requested tool calls with server-side authorization:
 * 1. the tool must be enabled for the running agent configuration,
 * 2. arguments must validate against the declared schema,
 * 3. the tool itself checks resource permissions of the calling user.
 * Every call (including denials) is recorded.
 */
class ToolExecutor
{
    private const MAX_RESULT_CHARS = 12000;

    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly ArgumentValidator $validator,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
        private readonly MetricsRegistry $metrics,
    ) {
    }

    public function execute(ToolContext $context, ToolCall $call): ToolResult
    {
        $start = hrtime(true);
        $name = $call->getName();
        $arguments = $call->getArguments();
        $tool = $this->registry->get($name);

        if (null === $tool || !$context->agent->allowsTool($name)) {
            $result = ToolResult::denied(\sprintf('Das Werkzeug "%s" ist für diesen Agenten nicht freigegeben.', mb_substr($name, 0, 80)));
        } elseif ([] !== ($errors = $this->validator->validate($tool->getParameters() ?? ['type' => 'object', 'properties' => [], 'additionalProperties' => false], $arguments))) {
            $result = new ToolResult('Ungültige Parameter: '.implode(' ', $errors), ToolExecutionStatus::Failed, 'Ungültige Parameter');
        } else {
            try {
                $result = $tool->execute($context, $arguments);
            } catch (\DomainException $e) {
                $result = ToolResult::denied($e->getMessage());
            } catch (\Throwable $e) {
                $this->logger->error('Tool execution failed.', ['tool' => $name, 'exception' => $e]);
                $result = ToolResult::failed('Interner Fehler bei der Ausführung des Werkzeugs.');
            }
        }

        $durationMs = (int) ((hrtime(true) - $start) / 1_000_000);
        $this->em->persist(new ToolExecution(
            $context->agent->agent->getTenant(),
            $context->conversation,
            $context->agent->agent,
            $context->user,
            $name,
            AuditLogger::sanitize($arguments),
            $result->status,
            $result->summary ?? mb_substr($result->content, 0, 300),
            $durationMs,
        ));
        $this->em->flush();
        $this->metrics->increment('tool_calls_total', ['tool' => $name, 'status' => $result->status->value]);

        if (ToolExecutionStatus::Denied === $result->status) {
            $this->audit->log('tool.denied', AuditOutcome::Denied, 'tool', $name, ['reason' => $result->summary], $context->agent->agent->getTenant(), AuditActor::agent($context->agent->agent, $context->user));
        }

        if (mb_strlen($result->content) > self::MAX_RESULT_CHARS) {
            return new ToolResult(mb_substr($result->content, 0, self::MAX_RESULT_CHARS).' […gekürzt]', $result->status, $result->summary, $result->sources);
        }

        return $result;
    }
}
