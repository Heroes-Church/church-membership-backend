<?php

namespace App\Support;

use App\Models\User;

final class LighthouseAccess
{
    public const VIEW = 'lighthouses.view';
    public const CREATE = 'lighthouses.create';
    public const UPDATE = 'lighthouses.update';
    public const DEACTIVATE = 'lighthouses.deactivate';
    public const MEMBERS_VIEW = 'lighthouses.members.view';
    public const MEMBERS_MANAGE = 'lighthouses.members.manage';
    public const ANNOUNCEMENTS_MANAGE = 'lighthouses.announcements.manage';

    public const LABELS = [
        self::VIEW => 'View Lighthouse small groups',
        self::CREATE => 'Create Lighthouse small groups',
        self::UPDATE => 'Edit Lighthouse details and leaders',
        self::DEACTIVATE => 'Activate or deactivate Lighthouse groups',
        self::MEMBERS_VIEW => 'View Lighthouse member rosters',
        self::MEMBERS_MANAGE => 'Manage Lighthouse group members and roles',
        self::ANNOUNCEMENTS_MANAGE => 'Post Lighthouse announcements and gatherings',
    ];

    public static function authorize(User $actor, string ...$permissions): void
    {
        abort_unless((int) $actor->church_id === app(CurrentChurch::class)->id(), 404);
        foreach ($permissions as $permission) {
            abort_unless($actor->can($permission), 403);
        }
    }
}
