<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\LlmModel;
use App\Entity\LlmProvider;
use App\Entity\OrgUnit;
use App\Enum\DataCategory;

/**
 * Data-flow rules of a provider, enforced at runtime (not only in the UI):
 * - only approved and enabled providers may process tenant data,
 * - a provider restricted to org units may only serve resources owned by those units
 *   (or their sub-units); tenant-wide resources require an unrestricted provider,
 * - personal or confidential data categories require a provider flagged for personal data.
 */
final class ProviderPolicy
{
    public function isAvailableFor(LlmProvider $provider, ?OrgUnit $unit): bool
    {
        return $provider->isEnabled() && $provider->isApproved() && $this->coversUnit($provider, $unit);
    }

    public function coversUnit(LlmProvider $provider, ?OrgUnit $unit): bool
    {
        if ($provider->getAllowedUnits()->isEmpty()) {
            return true;
        }
        if (null === $unit) {
            return false;
        }
        foreach ($unit->getAncestorsOrSelf() as $ancestor) {
            if ($provider->getAllowedUnits()->contains($ancestor)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws LlmException when the model must not be used for a resource of the given unit
     */
    public function assertUsableFor(LlmModel $model, ?OrgUnit $unit): void
    {
        $provider = $model->getProvider();
        if (!$model->isUsable()) {
            throw new LlmException(\sprintf('Das Modell "%s" oder sein Provider ist deaktiviert.', $model->getLabel()));
        }
        if (!$provider->isApproved()) {
            throw new LlmException(\sprintf('Der Provider "%s" ist derzeit nicht freigegeben.', $provider->getName()));
        }
        if (!$this->coversUnit($provider, $unit)) {
            throw new LlmException(\sprintf('Der Provider "%s" ist für diese Organisationseinheit nicht freigegeben.', $provider->getName()));
        }
    }

    public function allowsCategory(LlmProvider $provider, DataCategory $category): bool
    {
        return $provider->mayProcess($category);
    }
}
