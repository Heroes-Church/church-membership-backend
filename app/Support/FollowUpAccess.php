<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class FollowUpAccess
{
    public const VIEW_STATUS = 'member-follow-ups.view-status';
    public const VIEW_DETAILS = 'member-follow-ups.view-details';
    public const MANAGE_ASSIGNED = 'member-follow-ups.manage-assigned';
    public const MANAGE_ALL = 'member-follow-ups.manage-all';
    public const MANAGE_COVERAGE = 'member-follow-ups.manage-coverage';
    public const REVIEW = 'membership-status.review';

    public const PERMISSIONS = [
        self::VIEW_STATUS, self::VIEW_DETAILS, self::MANAGE_ASSIGNED, self::MANAGE_ALL,
        self::MANAGE_COVERAGE, self::REVIEW,
    ];

    public static function assertChurch(User $actor): void
    {
        abort_unless((int) $actor->church_id === app(CurrentChurch::class)->id(), 404);
    }

    public static function canViewMembers(User $actor): bool
    {
        $prefix = RouteAccess::permissionPrefix($actor, 'GET api/v1/members/records');

        return $actor->can('members.view') || $actor->getAllPermissions()->contains(
            fn ($permission) => $permission->guard_name === 'web' && str_starts_with($permission->name, $prefix)
        );
    }

    public static function cases(Builder $query, User $actor): Builder
    {
        self::assertChurch($actor);
        abort_unless($actor->can(self::VIEW_DETAILS) || $actor->can(self::REVIEW), 403);
        if ($actor->can(self::VIEW_DETAILS) && $actor->can(self::MANAGE_ALL)) {
            return $query;
        }

        return $query->where(function (Builder $scope) use ($actor): void {
            $scope->whereRaw('1 = 0');
            if ($actor->can(self::VIEW_DETAILS) && $actor->can(self::MANAGE_ASSIGNED)) {
                $scope->orWhere('assigned_to', $actor->id);
            }
            if ($actor->can(self::REVIEW)) {
                $scope->orWhereNotNull('referred_at');
            }
        });
    }

    public static function canWork(User $actor, ?int $assignee): bool
    {
        return $actor->can(self::VIEW_DETAILS) &&
            ($actor->can(self::MANAGE_ALL) ||
                ($assignee === (int) $actor->id && $actor->can(self::MANAGE_ASSIGNED)));
    }
}
