<?php

namespace App\Policies;

use App\Domain\Access\Permissions;
use App\Domain\Access\Scope;
use App\Models\PlanEvent;
use App\Models\User;

/** Plate i vlasnički tokovi su osjetljivi: vidljivi samo uz posebno pravo, i preko direktnog linka, pretrage, izvoza ili AI-ja. */
class PlanEventPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permissions::PLAN_VIEW);
    }

    public function view(User $user, PlanEvent $event): bool
    {
        return Scope::forUser($user)->canSeePlanKind($event->kind);
    }

    public function create(User $user): bool
    {
        return $user->can(Permissions::PLAN_EDIT);
    }

    public function update(User $user, PlanEvent $event): bool
    {
        return $user->can(Permissions::PLAN_EDIT) && $this->view($user, $event);
    }

    public function export(User $user, PlanEvent $event): bool
    {
        if (! $this->view($user, $event)) {
            return false;
        }
        $sensitive = in_array($event->kind, [...Scope::SENSITIVE_PLAN_KINDS_PAYROLL, ...Scope::SENSITIVE_PLAN_KINDS_OWNER], true);

        return ! $sensitive || $user->can(Permissions::EXPORT_SENSITIVE);
    }
}
