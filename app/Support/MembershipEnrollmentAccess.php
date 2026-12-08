<?php

namespace App\Support;

use App\Models\User;

final class MembershipEnrollmentAccess
{
    public const VISITORS = 'visitors.view';
    public const CONTACT = 'visitors.view-contact';
    public const CLASSIFY = 'visitors.classify';
    public const CREATE = 'membership-enrollments.create';
    public const VIEW = 'membership-enrollments.view';
    public const VERIFY = 'membership-enrollments.verify';
    public const PROGRESS = 'membership-enrollments.manage-progress';
    public const REFER = 'membership-enrollments.refer';
    public const REVIEW = 'membership-enrollments.review';
    public const DECIDE = 'membership-enrollments.decide';
    public const VISITOR_CREATE = 'visitors.create';
    public const VISITOR_UPDATE = 'visitors.update';
    public const VISITOR_ARCHIVE = 'visitors.archive';
    public const VISITOR_RESTORE = 'visitors.restore';
    public const ASSIGN = 'membership-enrollments.assign';
    public const CONFIGURE = 'membership-workflow.configure';
    public const ACTIVATE = 'membership-workflow.activate';
    public const PROVISION_ACCOUNT = 'visitors.provision-account';
    public const LINK_ACCOUNT = 'visitors.link-account';
    public const LINK_HISTORY = 'visitors.view-link-history';

    public const IDENTITY_LABELS = [
        self::PROVISION_ACCOUNT => 'Provision visitor accounts',
        self::LINK_ACCOUNT => 'Request and approve visitor account links',
        self::LINK_HISTORY => 'View visitor identity operation history',
    ];

    public const MANAGEMENT_LABELS = [
        self::VISITOR_CREATE => 'Register visitors',
        self::VISITOR_UPDATE => 'Edit visitor details',
        self::VISITOR_ARCHIVE => 'Archive visitors',
        self::VISITOR_RESTORE => 'Restore visitors',
        self::ASSIGN => 'Reassign membership enrollments',
        self::CONFIGURE => 'Configure membership workflow drafts',
        self::ACTIVATE => 'Activate approved membership workflows',
        self::DECIDE => 'Approve or decline referred membership applications',
    ];

    public const LABELS = [
        self::VISITORS => 'View visitors',
        self::CONTACT => 'View visitor contact details',
        self::CLASSIFY => 'Update visitor classification',
        self::CREATE => 'Record willingness and enroll visitors',
        self::VIEW => 'View membership enrollment progress',
        self::VERIFY => 'Verify membership stage requirements',
        self::PROGRESS => 'Manage membership stage progression',
        self::REFER => 'Refer applications for membership review',
        self::REVIEW => 'View the membership review queue',
    ];

    public static function authorize(User $actor, string ...$permissions): void
    {
        abort_unless((int) $actor->church_id === app(CurrentChurch::class)->id(), 404);
        foreach ($permissions as $permission) {
            abort_unless($actor->can($permission), 403);
        }
    }
}
