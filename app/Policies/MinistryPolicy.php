<?php

namespace App\Policies;

use App\Models\User;
use App\Support\MinistryAccess as Access;

class MinistryPolicy
{
    public function access(User $user, string $permission, ?int $ministry = null): bool
    {
        if (! Access::eligible($user)) {
            return false;
        }
        if ($permission === 'ministries.leaders.assign') {
            return Access::canDelegate($user);
        }
        if (Access::churchWide($user, $permission)) {
            return true;
        }
        if ($permission === 'ministries.create') {
            return false;
        }

        $scoped = Access::scopedMinistries($user, $permission);
        return ($ministry === null ? $scoped : $scoped->where('assignment.ministry_id', $ministry))->exists();
    }
}
