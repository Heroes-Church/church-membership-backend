<?php

namespace Database\Seeders;

use App\Support\FollowUpAccess;
use App\Support\LighthouseAccess;
use App\Support\MembershipEnrollmentAccess;
use App\Support\MinistryAccess;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissionNames = [
            'users.view',
            'users.create',
            'users.update',
            'users.delete',
            'roles.manage',
            'members.view',
            'members.update',
            'members.create',
            'members.archive',
            'members.restore',
            'family-groups.view',
            'family-groups.manage',
            'settings.manage',
            'attendance.manage',
            'attendance.sessions.view',
            'attendance.sessions.manage',
            'attendance.check-in.record',
            'attendance.visitors.register',
            'attendance.records.correct',
            'attendance.credentials.issue',
            'attendance.credentials.revoke',
            'attendance.reports.view',

            // New permissions
            'profile.view-own',
            'profile.update-own',
            'platform.manage',
            MinistryAccess::CHURCH_WIDE,
            ...array_keys(MinistryAccess::LABELS),
        ];

        $developerExtraPermissions = [
            ...FollowUpAccess::PERMISSIONS,
            ...array_keys(LighthouseAccess::LABELS),
            ...array_keys(MembershipEnrollmentAccess::LABELS),
            ...array_keys(MembershipEnrollmentAccess::MANAGEMENT_LABELS),
            ...array_keys(MembershipEnrollmentAccess::IDENTITY_LABELS),
        ];
        $membershipAdminPermissions = [
            ...array_keys(MembershipEnrollmentAccess::LABELS),
            ...array_keys(MembershipEnrollmentAccess::MANAGEMENT_LABELS),
        ];

        foreach ([...$permissionNames, ...$developerExtraPermissions] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $superadmin = Role::findOrCreate('Superadmin', 'web');
        $admin = Role::findOrCreate('Admin', 'web');
        $leader = Role::findOrCreate('Leader', 'web');
        $member = Role::findOrCreate('Member', 'web');
        $guest = Role::findOrCreate('Guest', 'web');

        $developer = null;
        if (app()->environment(['local', 'testing'])) {
            $developer = Role::findOrCreate('Developer', 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        
        // Superadmin: platform and church administration.
        // Destructive deletion remains disabled.
        $this->provisionNewRole($superadmin,
            array_values(array_diff(
                $permissionNames,
                ['users.delete']
            ))
        );

        // Admin: church administration, not platform control.
        $this->provisionNewRole($admin, [
            'users.view',
            'users.create',
            'users.update',
            'roles.manage',
            'members.view',
            'members.update',
            'members.create',
            'members.archive',
            'members.restore',
            'family-groups.view',
            'family-groups.manage',
            'settings.manage',
            'attendance.manage',
            'attendance.sessions.view',
            'attendance.sessions.manage',
            'attendance.check-in.record',
            'attendance.visitors.register',
            'attendance.records.correct',
            'attendance.credentials.issue',
            'attendance.credentials.revoke',
            'attendance.reports.view',
            'ministries.church-wide',
            'ministries.view',
            'ministries.create',
            'ministries.update',
            'ministries.deactivate',
            'ministries.members.view',
            'ministries.members.assign',
            'ministries.members.update',
            'ministries.members.remove',
            'ministries.leaders.view',
            'ministries.leaders.assign',
            'ministries.interests.view',
            'ministries.interests.create',
            'ministries.interests.update',
            ...array_keys(LighthouseAccess::LABELS),
            'profile.view-own',
            'profile.update-own',
        ]);
        $admin->givePermissionTo($membershipAdminPermissions);

        if ($developer) {
            $developer->syncPermissions(array_values(array_diff(
                [...$permissionNames, ...$developerExtraPermissions],
                ['users.delete', 'platform.manage']
            )));
        }

        // Leader: temporarily limited until assigned-group
        // authorization is implemented and tested.
        $this->provisionNewRole($leader, [
            'profile.view-own',
            'profile.update-own',
        ]);

        $this->provisionNewRole($member, [
            'profile.view-own',
            'profile.update-own',
        ]);

        $this->provisionNewRole($guest, [
            'profile.view-own',
            'profile.update-own',
        ]);

        // Migrate legacy Staff role assignments.
        $oldStaffRole = Role::query()
            ->where('name', 'Staff')
            ->where('guard_name', 'web')
            ->first();

        if ($oldStaffRole) {
            foreach ($oldStaffRole->users()->get() as $user) {
                $user->assignRole($leader);
            }

            $oldStaffRole->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function provisionNewRole(Role $role, array $permissions): void
    {
        if ($role->wasRecentlyCreated) {
            $role->givePermissionTo($permissions);
        }
    }
}
