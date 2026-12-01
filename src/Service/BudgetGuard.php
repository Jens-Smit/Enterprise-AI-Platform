<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agent;
use App\Entity\User;
use App\Repository\OrgUnitRepository;
use App\Repository\UsageRecordRepository;

/**
 * Monthly token budgets on tenant, organisational unit (incl. sub-units) and agent level.
 */
class BudgetGuard
{
    public function __construct(
        private readonly UsageRecordRepository $usage,
        private readonly OrgUnitRepository $units,
    ) {
    }

    /**
     * @throws BudgetExceededException
     */
    public function assertWithinBudget(User $user, ?Agent $agent): void
    {
        $tenant = $user->requireTenant();
        $since = $this->monthStart($tenant->getTimezone());

        if (null !== $tenant->getMonthlyTokenBudget() && $this->usage->sumTenant($tenant, $since) >= $tenant->getMonthlyTokenBudget()) {
            throw new BudgetExceededException('Das monatliche Token-Budget des Unternehmens ist ausgeschöpft.');
        }
        $primary = $user->getPrimaryOrgUnit();
        if (null !== $primary) {
            foreach ($primary->getAncestorsOrSelf() as $unit) {
                $budget = $unit->getMonthlyTokenBudget();
                if (null !== $budget && $this->usage->sumUnits($tenant, $this->units->findSubtreeIds($unit), $since) >= $budget) {
                    throw new BudgetExceededException(\sprintf('Das monatliche Token-Budget der Einheit "%s" ist ausgeschöpft.', $unit->getName()));
                }
            }
        }
        if (null !== $agent && null !== $agent->getMonthlyTokenLimit() && $this->usage->sumAgent($agent, $since) >= $agent->getMonthlyTokenLimit()) {
            throw new BudgetExceededException(\sprintf('Das monatliche Token-Limit des Agenten "%s" ist ausgeschöpft.', $agent->getName()));
        }
    }

    public function monthStart(string $timezone): \DateTimeImmutable
    {
        $tz = new \DateTimeZone($timezone);

        return (new \DateTimeImmutable('first day of this month 00:00:00', $tz))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
