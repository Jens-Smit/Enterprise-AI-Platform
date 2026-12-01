<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\AbstractAppController;
use App\Enum\Permission;
use App\Repository\OrgUnitRepository;
use App\Repository\UsageRecordRepository;
use App\Security\PermissionChecker;
use App\Service\BudgetGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Aggregated usage only – no conversation content is ever shown here.
 */
final class UsageController extends AbstractAppController
{
    #[Route('/admin/usage', name: 'admin_usage', methods: ['GET'])]
    public function index(Request $request, UsageRecordRepository $usage, BudgetGuard $budget, PermissionChecker $permissions, OrgUnitRepository $units): Response
    {
        $user = $this->member();
        $tenant = $this->tenant();
        // Tenant-wide holders see everything; unit-scoped holders only usage booked on their units (incl. sub-units).
        $unitIds = null;
        if (!$permissions->hasTenantWide($user, Permission::UsageRead)) {
            $unitIds = [];
            foreach ($units->findAllForTenant($tenant) as $unit) {
                if ($permissions->has($user, Permission::UsageRead, $unit)) {
                    $unitIds[] = $unit->getId()->toRfc4122();
                }
            }
            if ([] === $unitIds) {
                throw $this->createAccessDeniedException();
            }
        }
        $months = max(0, min(11, $request->query->getInt('months', 0)));
        $since = $budget->monthStart($tenant->getTimezone())->modify(\sprintf('-%d months', $months));

        return $this->render('admin/usage.html.twig', [
            'since' => $since,
            'months' => $months,
            'scoped' => null !== $unitIds,
            'total' => null === $unitIds ? $usage->sumTenant($tenant, $since) : $usage->sumUnits($tenant, $unitIds, $since),
            'budget' => null === $unitIds ? $tenant->getMonthlyTokenBudget() : null,
            'currentMonth' => null === $unitIds ? $usage->sumTenant($tenant, $budget->monthStart($tenant->getTimezone())) : $usage->sumUnits($tenant, $unitIds, $budget->monthStart($tenant->getTimezone())),
            'byAgent' => $usage->aggregate($tenant, $since, 'agent', $unitIds),
            'byUnit' => $usage->aggregate($tenant, $since, 'unit', $unitIds),
            'byModel' => $usage->aggregate($tenant, $since, 'model', $unitIds),
            'byPurpose' => $usage->aggregate($tenant, $since, 'purpose', $unitIds),
        ]);
    }
}
