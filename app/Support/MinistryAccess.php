<?php

namespace App\Support;

use App\Models\User;
use App\Models\MemberProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class MinistryAccess
{
    public const CHURCH_WIDE = 'ministries.church-wide';

    public const LABELS = [
        'ministries.view' => 'View ministries',
        'ministries.create' => 'Create ministries',
        'ministries.update' => 'Update ministries',
        'ministries.deactivate' => 'Change ministry status',
        'ministries.members.view' => 'View ministry participants',
        'ministries.members.assign' => 'Assign ministry participants',
        'ministries.members.update' => 'Update ministry participation',
        'ministries.members.remove' => 'End ministry participation',
        'ministries.leaders.view' => 'View ministry authorization assignments',
        'ministries.leaders.assign' => 'Manage ministry authorization assignments',
        'ministries.interests.view' => 'View ministry interests',
        'ministries.interests.create' => 'Record ministry interests',
        'ministries.interests.update' => 'Update ministry interests',
    ];

    public static function schemaReady(): bool
    {
        $schema = Schema::getFacadeRoot();

        return array_diff(
            ['ministries', 'member_ministries', 'member_interests', 'ministry_role_assignments'],
            $schema->getTableListing($schema->getCurrentSchemaListing(), false),
        ) === [];
    }

    public static function eligible(User $user): bool
    {
        return (int) $user->church_id === app(CurrentChurch::class)->id()
            && $user->is_active && $user->email_verified_at !== null && !$user->activation_pending_at
            && !$user->hasRole('Guest', 'web')
            && !$user->memberProfile()->whereNotNull('archived_at')->exists();
    }

    public static function eligibleProfiles(): \Illuminate\Database\Eloquent\Builder
    {
        return MemberProfile::query()->whereNull('archived_at')->where(function ($profiles): void {
            $profiles->whereNull('user_id')->orWhereHas('user', fn ($users) => $users
                ->where('is_active', true)->whereNotNull('email_verified_at')->whereNull('activation_pending_at')
                ->whereDoesntHave('roles', fn ($roles) => $roles
                    ->where('name', 'Guest')->where('guard_name', 'web')));
        });
    }

    public static function churchWide(User $user, string $permission): bool
    {
        return $user->can(self::CHURCH_WIDE) && $user->can($permission);
    }

    public static function scopedMinistries(User $user, string $permission): Builder
    {
        return DB::table('ministry_role_assignments as assignment')
            ->join('roles', 'roles.id', '=', 'assignment.role_id')
            ->join('role_has_permissions as grant', 'grant.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'grant.permission_id')
            ->where('assignment.church_id', $user->church_id)->where('assignment.user_id', $user->id)
            ->where('roles.guard_name', 'web')->where('roles.name', 'like', RouteAccess::prefix($user).'%')
            ->where('permissions.guard_name', 'web')->where('permissions.name', $permission)
            ->select('assignment.ministry_id');
    }

    public static function canDelegate(User $user): bool
    {
        return self::eligible($user) && $user->hasRole('Admin', 'web') && $user->can('roles.manage')
            && self::churchWide($user, 'ministries.leaders.assign');
    }

    public static function validateDependencies(array $permissions, array $previous = []): void
    {
        $dependencies = [
            'ministries.update' => 'ministries.view',
            'ministries.deactivate' => 'ministries.view',
            'ministries.members.update' => 'ministries.members.view',
            'ministries.members.remove' => 'ministries.members.view',
            'ministries.interests.update' => 'ministries.interests.view',
        ];

        foreach ($dependencies as $action => $required) {
            if (in_array($action, $permissions, true) && !in_array($required, $permissions, true)
                && (!in_array($action, $previous, true) || in_array($required, $previous, true))) {
                throw ValidationException::withMessages(['permissions' => "{$action} requires {$required}."]);
            }
        }
    }
}
