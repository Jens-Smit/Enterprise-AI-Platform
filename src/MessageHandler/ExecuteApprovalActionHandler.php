<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Approval\ApprovalActionExecutor;
use App\Message\ExecuteApprovalAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ExecuteApprovalActionHandler
{
    public function __construct(
        private readonly ApprovalActionExecutor $executor,
    ) {
    }

    public function __invoke(ExecuteApprovalAction $message): void
    {
        $this->executor->execute($message->approvalId);
    }
}
