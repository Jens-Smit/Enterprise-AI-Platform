<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agent;
use App\Entity\LlmModel;
use App\Entity\Tenant;
use App\Entity\UsageRecord;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

class UsageRecorder
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function record(Tenant $tenant, ?User $user, ?Agent $agent, LlmModel $model, string $purpose, int $promptTokens, int $completionTokens): UsageRecord
    {
        $record = new UsageRecord(
            $tenant,
            $user,
            $agent,
            $user?->getPrimaryOrgUnit(),
            $model->getLabel().' ('.$model->getProvider()->getName().')',
            $purpose,
            $promptTokens,
            $completionTokens,
            $model->estimateCost($promptTokens, $completionTokens),
        );
        $this->em->persist($record);
        $this->em->flush();

        return $record;
    }
}
