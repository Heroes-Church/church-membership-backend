<?php

use App\Http\Controllers\Api\AccessController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ChurchSettingsController;
use App\Http\Controllers\Api\FamilyGroupController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\MemberFollowUpController;
use App\Http\Controllers\Api\MemberRecordController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AttendanceSessionController;

Route::prefix('v1')->group(function (): void {
    Route::get('church-settings', [ChurchSettingsController::class, 'show']);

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
    });

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::prefix('admin/access')->middleware(['role:Admin', 'permission:roles.manage'])->group(function (): void {
            Route::get('/', [AccessController::class, 'index']);
            Route::post('permissions', [AccessController::class, 'permission']);
            Route::post('roles', [AccessController::class, 'createRole']);
            Route::put('roles/{role}', [AccessController::class, 'editRole']);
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

        Route::middleware('permission:attendance.manage')
            ->prefix('attendance/sessions')
            ->group(function (): void {

                Route::get(
                    '/',
                    [AttendanceSessionController::class, 'index']
                );

                Route::post(
                    '/',
                    [AttendanceSessionController::class, 'store']
                );

                Route::get(
                    '{attendanceSession}',
                    [AttendanceSessionController::class, 'show']
                );

                Route::get(
                    '{attendanceSession}/records',
                    [AttendanceSessionController::class, 'records']
                );

                Route::post(
                    '{attendanceSession}/check-ins',
                    [AttendanceSessionController::class, 'checkIn']
                );

                Route::patch(
                    '{attendanceSession}/close',
                    [AttendanceSessionController::class, 'close']
                );
            });
    });
});
