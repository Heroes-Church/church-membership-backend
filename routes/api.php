<?php

use App\Http\Controllers\Api\AccessController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ChurchSettingsController;
use App\Http\Controllers\Api\FamilyGroupController;
use App\Http\Controllers\Api\LighthouseController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\MemberFollowUpController;
use App\Http\Controllers\Api\MembershipEnrollmentController;
use App\Http\Controllers\Api\MembershipWorkflowRevisionController;
use App\Http\Controllers\Api\MemberRecordController;
use App\Http\Controllers\Api\MinistryController;
use App\Http\Middleware\AuthorizeMinistry;
use App\Http\Controllers\Api\MinistryRoleAssignmentController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VisitorIdentityController;
use App\Http\Middleware\RequireActivatedAccount;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AttendanceSessionController;
use App\Http\Controllers\Api\AttendanceIdentityController;
use App\Http\Controllers\Api\AttendanceQrController;
use App\Http\Controllers\Api\PublicAttendanceCheckInController;
use App\Http\Controllers\Api\RecurringAttendanceScheduleController;
use App\Http\Controllers\Api\ReportsController;

Route::prefix('v1')->group(function (): void {
    Route::get('church-settings', [ChurchSettingsController::class, 'show']);
    Route::middleware('throttle:300,1')->prefix('public/attendance')->group(function (): void {
        Route::get('{token}', [PublicAttendanceCheckInController::class, 'show'])
            ->where('token', '[a-f0-9]{64}');
        Route::post('{token}', [PublicAttendanceCheckInController::class, 'checkIn'])
            ->where('token', '[a-f0-9]{64}');
    });

    Route::prefix('auth')->group(function (): void {
        Route::post('register', [AuthController::class, 'register'])
            ->middleware('throttle:auth-register');

        Route::post('register/member', [AuthController::class, 'registerMember'])
            ->middleware('throttle:auth-register');

        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:auth-login');

        Route::post('verify-otp', [AuthController::class, 'verifyOtp'])
            ->middleware('throttle:auth-verify-otp');

        Route::post('resend-otp', [AuthController::class, 'resendOtp'])
            ->middleware('throttle:auth-resend-otp');
        Route::post('visitor-activation/resend', [VisitorIdentityController::class, 'resume'])
            ->middleware('throttle:auth-resend-otp');
        Route::post('visitor-activation/complete', [VisitorIdentityController::class, 'activate'])
            ->middleware('throttle:auth-verify-otp');
        Route::post('visitor-activation/status', [VisitorIdentityController::class, 'activationStatus'])
            ->middleware('throttle:auth-verify-otp');
    });

    Route::middleware(['auth:sanctum', RequireActivatedAccount::class])->group(function (): void {
        Route::get('dashboard', [\App\Http\Controllers\Api\DashboardController::class, 'show']);
        Route::get('dashboard/attendance', [\App\Http\Controllers\Api\DashboardController::class, 'attendanceTrend']);
        Route::get('dashboard/attendance-history', [\App\Http\Controllers\Api\DashboardController::class, 'history']);
        Route::prefix('reports')->group(function (): void {
            Route::get('attendance', [ReportsController::class, 'attendance']);
            Route::get('membership', [ReportsController::class, 'membership']);
            Route::get('follow-up', [ReportsController::class, 'followUp']);
            Route::get('ministries', [ReportsController::class, 'ministries']);
        });

        Route::get('my/lighthouse', [LighthouseController::class, 'myLighthouse']);
        Route::post('my/lighthouse/rsvp', [LighthouseController::class, 'submitRsvp'])->middleware('throttle:30,1');
        Route::post('my/lighthouse/join-requests', [LighthouseController::class, 'storeJoinRequest'])->middleware('throttle:20,1');
        Route::patch('my/lighthouse/join-requests/{joinRequest}/withdraw', [LighthouseController::class, 'withdrawJoinRequest'])->whereNumber('joinRequest');
        Route::prefix('lighthouses')->group(function (): void {
            Route::get('/', [LighthouseController::class, 'index']);
            Route::post('/', [LighthouseController::class, 'store']);
            Route::prefix('{lighthouse}')->whereNumber('lighthouse')->group(function (): void {
                Route::get('/', [LighthouseController::class, 'show']);
                Route::patch('/', [LighthouseController::class, 'update']);
                Route::patch('status', [LighthouseController::class, 'updateStatus']);
                Route::get('eligible-members', [LighthouseController::class, 'eligibleMembers']);
                Route::post('members', [LighthouseController::class, 'addMember']);
                Route::patch('members/{membership}', [LighthouseController::class, 'updateMember'])->whereNumber('membership');
                Route::delete('members/{membership}', [LighthouseController::class, 'removeMember'])->whereNumber('membership');
                Route::patch('join-requests/{joinRequest}', [LighthouseController::class, 'reviewJoinRequest'])->whereNumber('joinRequest');
                Route::post('announcements', [LighthouseController::class, 'storeAnnouncement']);
            });
        });

        Route::prefix('ministries')
            ->controller(MinistryController::class)->group(function (): void {
                Route::get('/', 'index')->middleware(AuthorizeMinistry::class.':ministries.view');
                Route::post('/', 'store')->middleware(AuthorizeMinistry::class.':ministries.create');
                Route::prefix('{ministry}')->whereNumber('ministry')->group(function (): void {
                    Route::get('/', 'show')->middleware(AuthorizeMinistry::class.':ministries.view');
                    Route::patch('/', 'update')->middleware(AuthorizeMinistry::class.':ministries.update');
                    Route::patch('status', 'update')->name('ministries.status')->middleware(AuthorizeMinistry::class.':ministries.deactivate');
                    Route::get('members', 'members')->middleware(AuthorizeMinistry::class.':ministries.members.view');
                    Route::get('eligible-members', 'eligibleMembers');
                    Route::post('members', 'assign')->middleware(AuthorizeMinistry::class.':ministries.members.assign');
                    Route::patch('members/{assignment}', 'updateAssignment')->whereNumber('assignment')->middleware(AuthorizeMinistry::class.':ministries.members.update');
                    Route::delete('members/{assignment}', 'endAssignment')->whereNumber('assignment')->middleware(AuthorizeMinistry::class.':ministries.members.remove');
                    Route::get('interests', 'interests')->middleware(AuthorizeMinistry::class.':ministries.interests.view');
                    Route::post('interests', 'createInterest')->middleware(AuthorizeMinistry::class.':ministries.interests.create');
                    Route::patch('interests/{interest}', 'updateInterest')->whereNumber('interest')->middleware(AuthorizeMinistry::class.':ministries.interests.update');
                });
            });
        Route::prefix('ministries/{ministry}/role-assignments')->whereNumber('ministry')
            ->controller(MinistryRoleAssignmentController::class)->group(function (): void {
                Route::get('/', 'index')->middleware(AuthorizeMinistry::class.':ministries.leaders.view');
                Route::get('options', 'options')->middleware(AuthorizeMinistry::class.':ministries.leaders.assign');
                Route::post('/', 'store')->middleware(AuthorizeMinistry::class.':ministries.leaders.assign');
                Route::delete('{scope}', 'destroy')->whereNumber('scope')->middleware(AuthorizeMinistry::class.':ministries.leaders.assign');
            });

        Route::get('auth/visitor-link-requests', [VisitorIdentityController::class, 'inbox']);
        Route::post('auth/visitor-link-requests/{operation}/respond', [VisitorIdentityController::class, 'respond'])->whereNumber('operation');
        Route::post('my-membership/willingness', [MembershipEnrollmentController::class, 'myWillingness'])->middleware('throttle:20,1');
        Route::get('visitors', [MembershipEnrollmentController::class, 'visitors']);
        Route::post('visitors', [MembershipEnrollmentController::class, 'storeVisitor']);
        Route::get('visitors/duplicate-candidates', [MembershipEnrollmentController::class, 'duplicateCandidates']);
        Route::prefix('visitors/{visitor}')->whereNumber('visitor')->group(function (): void {
            Route::get('/', [MembershipEnrollmentController::class, 'visitor']);
            Route::patch('/', [MembershipEnrollmentController::class, 'updateVisitor']);
            Route::patch('archive', [MembershipEnrollmentController::class, 'archiveVisitor']);
            Route::patch('restore', [MembershipEnrollmentController::class, 'restoreVisitor']);
            Route::patch('classification', [MembershipEnrollmentController::class, 'classify']);
            Route::post('willingness', [MembershipEnrollmentController::class, 'willingness']);
            Route::post('enrollments', [MembershipEnrollmentController::class, 'enroll']);
            Route::post('account/provision', [VisitorIdentityController::class, 'provision']);
            Route::post('account/resend', [VisitorIdentityController::class, 'resendForVisitor']);
            Route::get('account/candidates', [VisitorIdentityController::class, 'candidates'])->middleware('throttle:30,1');
            Route::post('account/links', [VisitorIdentityController::class, 'requestLink'])->middleware('throttle:20,1');
            Route::get('account/history', [VisitorIdentityController::class, 'history']);
            Route::post('account/operations/{operation}/approve', [VisitorIdentityController::class, 'approve'])->whereNumber('operation');
            Route::post('account/operations/{operation}/cancel', [VisitorIdentityController::class, 'cancel'])->whereNumber('operation');
        });
        Route::get('membership-process/board', [MembershipEnrollmentController::class, 'board']);
        Route::prefix('membership-process/revisions')->group(function (): void {
            Route::get('/', [MembershipWorkflowRevisionController::class, 'index']);
            Route::post('/', [MembershipWorkflowRevisionController::class, 'store']);
            Route::prefix('{revision}')->whereNumber('revision')->group(function (): void {
                Route::get('/', [MembershipWorkflowRevisionController::class, 'show']);
                Route::patch('/', [MembershipWorkflowRevisionController::class, 'update']);
                Route::get('history', [MembershipWorkflowRevisionController::class, 'history']);
                Route::post('validate', [MembershipWorkflowRevisionController::class, 'validateDefinition']);
                Route::post('activate', [MembershipWorkflowRevisionController::class, 'activate']);
            });
        });
        Route::get('membership-enrollments/review-queue', [MembershipEnrollmentController::class, 'reviewQueue']);
        Route::prefix('membership-enrollments/{enrollment}')->whereNumber('enrollment')->group(function (): void {
            Route::get('/', [MembershipEnrollmentController::class, 'show']);
            Route::get('history', [MembershipEnrollmentController::class, 'history']);
            Route::patch('assignment', [MembershipEnrollmentController::class, 'assign']);
            Route::post('verifications', [MembershipEnrollmentController::class, 'verify']);
            Route::post('transitions', [MembershipEnrollmentController::class, 'transition']);
            Route::post('referral', [MembershipEnrollmentController::class, 'refer']);
            Route::post('decision', [MembershipEnrollmentController::class, 'decide']);
        });
        Route::prefix('admin/access')->middleware('can:manage-church-roles')->group(function (): void {
            Route::get('/', [AccessController::class, 'index']);
            Route::post('permissions', [AccessController::class, 'permission']);
            Route::post('roles', [AccessController::class, 'createRole']);
            Route::put('roles/{role}', [AccessController::class, 'editRole']);
            Route::delete('roles/{role}', [AccessController::class, 'deleteRole']);
            Route::patch('users/{user}', [AccessController::class, 'updateMember']);
            Route::put('users/{user}/roles/{role}', [AccessController::class, 'assign']);
            Route::delete('users/{user}/roles/{role}', [AccessController::class, 'unassign']);
        });

        Route::get('audit-logs', [AuditLogController::class, 'index'])
            ->middleware('role:Admin');

        Route::patch('church-settings', [ChurchSettingsController::class, 'update'])
            ->middleware('permission:settings.manage');

        Route::prefix('auth')->group(function (): void {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
        });

        Route::middleware('permission:members.view')->prefix('members/records')->group(function (): void {
            Route::get('/', [MemberRecordController::class, 'index']);
            Route::get('{memberProfile}', [MemberRecordController::class, 'show']);
        });

        Route::prefix('members/records/{member}')->whereNumber('member')->group(function (): void {
            Route::get('attendance-summary', [MemberFollowUpController::class, 'summary']);
            Route::post('follow-ups', [MemberFollowUpController::class, 'store']);
            Route::get('follow-up-deferrals', [MemberFollowUpController::class, 'deferrals']);
            Route::post('follow-up-deferrals', [MemberFollowUpController::class, 'defer']);
        });

        Route::prefix('member-follow-ups')->group(function (): void {
            Route::get('/', [MemberFollowUpController::class, 'index']);
            Route::get('{case}', [MemberFollowUpController::class, 'show'])->whereNumber('case');
            Route::get('{case}/attempts', [MemberFollowUpController::class, 'attempts'])->whereNumber('case');
            Route::post('{case}/attempts', [MemberFollowUpController::class, 'recordAttempt'])->whereNumber('case');
            Route::patch('{case}/assignment', [MemberFollowUpController::class, 'assign'])->whereNumber('case');
            Route::patch('{case}/status', [MemberFollowUpController::class, 'status'])->whereNumber('case');
            Route::post('{case}/refer', [MemberFollowUpController::class, 'refer'])->whereNumber('case');
            Route::post('{case}/resolve', [MemberFollowUpController::class, 'resolve'])->whereNumber('case');
        });

        Route::get('attendance/monitoring-periods', [MemberFollowUpController::class, 'coverageIndex']);
        Route::post('attendance/monitoring-periods', [MemberFollowUpController::class, 'certifyCoverage']);

        Route::middleware('permission:members.view')->group(function (): void {
            Route::get('members', [MemberController::class, 'index']);
            Route::get('members/{user}', [MemberController::class, 'show']);
        });

        Route::post('members/records', [MemberRecordController::class, 'store'])
            ->middleware('permission:members.create');

        Route::patch('members/records/{memberProfile}', [MemberRecordController::class, 'update'])
            ->middleware('permission:members.update');

        Route::patch('members/records/{memberProfile}/archive', [MemberRecordController::class, 'archive'])
            ->middleware('permission:members.archive');

        Route::patch('members/records/{memberProfile}/restore', [MemberRecordController::class, 'restore'])
            ->middleware('permission:members.restore');

        Route::patch('members/{user}', [MemberController::class, 'update'])
            ->middleware('permission:members.update');

        Route::middleware('permission:family-groups.view')->group(function (): void {
            Route::get('family-groups', [FamilyGroupController::class, 'index']);
            Route::get('family-groups/{familyGroup}', [FamilyGroupController::class, 'show']);
        });

        Route::middleware('permission:family-groups.manage')->group(function (): void {
            Route::post('family-groups', [FamilyGroupController::class, 'store']);
            Route::match(['put', 'patch'], 'family-groups/{familyGroup}', [FamilyGroupController::class, 'update']);
            Route::delete('family-groups/{familyGroup}', [FamilyGroupController::class, 'destroy']);

            Route::post(
                'family-groups/{familyGroup}/members',
                [FamilyGroupController::class, 'attachMember']
            );

            Route::delete(
                'family-groups/{familyGroup}/members/{memberProfile}',
                [FamilyGroupController::class, 'detachMember']
            );
        });

        Route::middleware('permission:users.view')->group(function (): void {
            Route::get('users/all', [UserController::class, 'all']);
            Route::get('users', [UserController::class, 'index']);
            Route::get('users/{user}', [UserController::class, 'show']);
        });

        Route::post('users', [UserController::class, 'store'])
            ->middleware('permission:users.create');

        Route::match(['put', 'patch'], 'users/{user}', [UserController::class, 'update'])
            ->middleware('permission:users.update');

        Route::delete('users/{user}', [UserController::class, 'destroy'])
            ->middleware('permission:users.delete');

        Route::patch('users/{user}/role', [UserController::class, 'updateRole'])
            ->middleware('permission:roles.manage');

        Route::get('users/{user}/member-profile', [UserController::class, 'memberProfile'])
            ->middleware('permission:members.view');

        Route::get('attendance/my-id', [AttendanceIdentityController::class, 'own']);
        Route::post('attendance/self-check-in/{token}', [PublicAttendanceCheckInController::class, 'selfCheckIn'])
            ->where('token', '[a-f0-9]{64}')
            ->middleware('throttle:60,1');
        Route::middleware('permission:attendance.credentials.issue')->group(function (): void {
            Route::get('attendance/identities/{identity}/credential', [AttendanceIdentityController::class, 'retrieve'])->whereNumber('identity');
            Route::post('attendance/identities/{identity}/credential', [AttendanceIdentityController::class, 'issue'])->whereNumber('identity');
            Route::post('attendance/identities/{identity}/credential/replace', [AttendanceIdentityController::class, 'replace'])->whereNumber('identity');
        });
        Route::middleware('permission:attendance.credentials.revoke')->post(
            'attendance/credentials/{credential}/revoke',
            [AttendanceIdentityController::class, 'revoke']
        )->whereNumber('credential');
        Route::post('attendance/credentials/batch', [AttendanceIdentityController::class, 'batch']);

        Route::prefix('attendance/sessions')->group(function (): void {
            Route::get('/', [AttendanceSessionController::class, 'index'])
                ->middleware('permission:attendance.sessions.view');
            Route::post('/', [AttendanceSessionController::class, 'store'])
                ->middleware('permission:attendance.sessions.manage');
            Route::patch('{attendanceSession}/type', [AttendanceSessionController::class, 'updateType'])
                ->middleware('permission:attendance.sessions.manage');
            Route::get('{attendanceSession}', [AttendanceSessionController::class, 'show'])
                ->middleware('permission:attendance.sessions.view');
            Route::get('{attendanceSession}/records', [AttendanceSessionController::class, 'records'])
                ->middleware('permission:attendance.reports.view');
            Route::delete('{attendanceSession}/records/{record}', [AttendanceSessionController::class, 'destroyRecord'])
                ->middleware('permission:attendance.sessions.manage');
            Route::post('{attendanceSession}/records/{record}/link-visitor', [AttendanceSessionController::class, 'linkRecordToVisitor'])
                ->middleware('permission:attendance.records.correct');
            Route::post('{attendanceSession}/check-ins', [AttendanceSessionController::class, 'checkIn'])
                ->middleware('permission:attendance.check-in.record');
            Route::post('{attendanceSession}/visitor-check-ins', [AttendanceSessionController::class, 'checkInVisitor'])
                ->middleware('permission:attendance.check-in.record');
            Route::get('{attendanceSession}/eligible-members', [AttendanceSessionController::class, 'eligibleMembers'])
                ->middleware(['permission:attendance.sessions.view', 'permission:attendance.check-in.record']);
            Route::patch('{attendanceSession}/close', [AttendanceSessionController::class, 'close'])
                ->middleware('permission:attendance.sessions.manage');
            Route::post('{attendanceSession}/public-link', [AttendanceSessionController::class, 'publicLink'])
                ->middleware('permission:attendance.sessions.manage');
            Route::delete('{attendanceSession}', [AttendanceSessionController::class, 'destroy'])
                ->middleware('permission:attendance.sessions.manage');
            Route::post('{attendanceSession}/qr/resolve', [AttendanceQrController::class, 'resolve'])
                ->middleware('permission:attendance.check-in.record');
            Route::post('{attendanceSession}/qr/confirm', [AttendanceQrController::class, 'confirm'])
                ->middleware('permission:attendance.check-in.record');
        });

        Route::prefix('attendance/recurring-schedules')->group(function (): void {
            Route::get('/', [RecurringAttendanceScheduleController::class, 'index'])
                ->middleware('permission:attendance.sessions.view');
            Route::post('/', [RecurringAttendanceScheduleController::class, 'store'])
                ->middleware('permission:attendance.sessions.manage');
            Route::patch('{schedule}', [RecurringAttendanceScheduleController::class, 'update'])
                ->middleware('permission:attendance.sessions.manage');
        });

    });
});
