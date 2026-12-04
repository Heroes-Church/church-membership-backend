<?php

namespace App\Support;

use App\Models\User;

final class RoleAdministration
{
    public static function allowed(User $user): bool
    {
        if (!MinistryAccess::eligible($user) || !$user->can('roles.manage')
            || ($user->hasRole('Developer', 'web') && !app()->environment(['local', 'testing']))) {
            return false;
        }

        // Keep the existing Admin authority. Other accounts need an explicit
        // direct or church-local grant, independent of seeded platform roles.
        return $user->hasRole('Admin', 'web') || $user->hasDirectPermission('roles.manage')
            || $user->roles()->where('roles.guard_name', 'web')
                ->where('roles.name', 'like', RouteAccess::prefix($user).'%')
                ->whereHas('permissions', fn ($query) => $query
                    ->where('permissions.name', 'roles.manage')->where('permissions.guard_name', 'web'))
                ->exists();
    }

    public static function reservedLabel(string $label): bool
    {
        return in_array(strtolower(preg_replace('/[ _-]+/', '', $label)),
            ['admin', 'administrator', 'superadmin', 'superadministrator', 'developer', 'leader', 'member', 'guest', 'staff'], true);
    }
}
