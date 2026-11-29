<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ApprovalExecutionJob;
use App\Message\ExecuteApprovalAction;
use App\Repository\ApprovalExecutionJobRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Operational safety net for the approval outbox (P0.4): re-dispatches committed jobs
 * whose message was lost (worker crash before dispatch, broken transport). Idempotency
 * is guaranteed by the executor's claim transition, so re-dispatching is always safe.
 */
#[AsCommand(name: 'app:approval:retry', description: 'Re-dispatches outbox jobs of approved actions that are still pending')]
final class ApprovalRetryCommand extends Command
{
    public function __construct(
        private readonly ApprovalExecutionJobRepository $jobs,
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var ApprovalExecutionJob $job */
        foreach ($this->jobs->findExecutable() as $job) {
            $approval = $job->getApprovalRequest();
            if (!$approval->isApproved()) {
                $job->markFailed('Freigabe wurde zurückgezogen; Ausführung verhindert.');
                continue;
            }
            $this->bus->dispatch(new ExecuteApprovalAction($approval->getId()->toRfc4122()));
            $output->writeln(\sprintf('Re-dispatched approval %s.', $approval->getId()->toRfc4122()));
        }

        $this->em->flush();

        return Command::SUCCESS;
    }
}
