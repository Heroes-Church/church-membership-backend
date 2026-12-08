<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\MemberRegisterRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResendOtpRequest;
use App\Http\Requests\Auth\VerifyOtpRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthService;
use App\Support\CurrentChurch;
use App\Support\FollowUpAccess;
use App\Support\LighthouseAccess;
use App\Support\MembershipEnrollmentAccess;
use App\Support\MinistryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $email = $this->authService->register($request->validated());

        return response()->json([
            'message' => 'Verification code sent. Your account will be created after verification.',
            'email' => $email,
        ], 202);
    }
    public function registerMember(MemberRegisterRequest $request): JsonResponse
    {
        $email = $this->authService->registerMember($request->validated());

        return response()->json([
            'message' => 'Verification code sent. Your account will be created after verification.',
            'email' => $email,
        ], 202);
    }

    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $data = $this->authService->verifyOtp($request->validated());

        return response()->json([
            'user' => new UserResource($data['user']),
            'token' => $data['token'],
            'token_type' => 'Bearer',
            'message' => 'OTP verified successfully. You are now logged in.',
        ]);
    }

    public function resendOtp(ResendOtpRequest $request): JsonResponse
    {
        $this->authService->resendOtp($request->validated()['email']);

        return response()->json([
            'message' => 'If the account exists and is not verified, a new code has been sent.',
        ], 202);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $data = $this->authService->login($request->validated());

        return response()->json([
            'user' => new UserResource($data['user']),
            'token' => $data['token'],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        if ($request->user()) {
            $this->authService->logout($request->user());
        }

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! app()->environment(['local', 'testing']) && $user->hasRole('Developer', 'web'),
            403, 'Developer access is unavailable in this environment.');

        $effectivePermissions = [];
        $routeChecks = [
            'members.view' => 'GET api/v1/members/records',
            'members.update' => 'PATCH api/v1/members/records/{memberProfile}',
            'members.create' => 'POST api/v1/members/records',
            'members.archive' => 'PATCH api/v1/members/records/{memberProfile}/archive',
            'members.restore' => 'PATCH api/v1/members/records/{memberProfile}/restore',
        ];

        foreach ($routeChecks as $permission => $route) {
            $standard = $user->can($permission);
            $routeSpecific = $user->getAllPermissions()->contains(fn ($p) => str_starts_with(
                $p->name,
                \App\Support\RouteAccess::permissionPrefix($user, $route)
            ));

            if ($standard || $routeSpecific) {
                $effectivePermissions[] = $permission;
            }
        }

        if ((int) $user->church_id === app(CurrentChurch::class)->id()) {
            $centralPermissions = [
                ...array_keys(MinistryAccess::LABELS), MinistryAccess::CHURCH_WIDE,
                'attendance.sessions.view', 'attendance.sessions.manage', 'attendance.check-in.record',
                'attendance.visitors.register', 'attendance.records.correct', 'attendance.credentials.issue',
                'attendance.credentials.revoke', 'attendance.reports.view', 'settings.manage', 'roles.manage',
            ];
            foreach ([...$centralPermissions, ...FollowUpAccess::PERMISSIONS, ...array_keys(LighthouseAccess::LABELS), ...array_keys(MembershipEnrollmentAccess::LABELS + MembershipEnrollmentAccess::MANAGEMENT_LABELS + MembershipEnrollmentAccess::IDENTITY_LABELS)] as $permission) {
                if ($user->can($permission)) {
                    $effectivePermissions[] = $permission;
                }
            }
        }

        $ministryReady = MinistryAccess::schemaReady();
        $canViewMinistries = $ministryReady && $user->can('access', [\App\Models\Ministry::class, 'ministries.view']);
        $canCreateMinistries = $ministryReady && $user->can('access', [\App\Models\Ministry::class, 'ministries.create']);
        $canAccessMinistries = $canViewMinistries || $canCreateMinistries;
        $ministryEntryActions = [];
        if ($ministryReady && MinistryAccess::eligible($user)) {
            foreach (['ministries.members.assign', 'ministries.interests.create'] as $action) {
                $ministryEntryActions[$action] = $user->can('access', [\App\Models\Ministry::class, $action]);
            }
        }

        $canViewMemberDirectory = $user->can('members.view')
            || $user->getAllPermissions()->contains(fn ($p) => str_starts_with(
                $p->name, \App\Support\RouteAccess::permissionPrefix($user, 'GET api/v1/members')
            ));
        $canViewMembers = $canViewMemberDirectory
            || $user->getAllPermissions()->contains(fn ($p) => str_starts_with(
                $p->name, \App\Support\RouteAccess::permissionPrefix($user, 'GET api/v1/members/records')
            ));

        $protectedRoles = array_values(array_intersect(['Developer', 'Superadmin', 'Admin'], $user->getRoleNames()->all()));

        return response()->json([
            'user' => new UserResource($user),
            'can_access_ministries' => $canAccessMinistries,
            'can_view_members' => $canViewMembers,
            'effective_permissions' => $effectivePermissions,
            'modules' => [
                'members' => $canViewMembers,
                'ministries' => $canAccessMinistries,
                'lighthouses' => $user->can(LighthouseAccess::VIEW) || $user->can(LighthouseAccess::CREATE),
                'ministry_detail' => $canViewMinistries,
                'ministry_create' => $canCreateMinistries,
                'ministry_operations' => in_array(true, $ministryEntryActions, true),
                'church_id' => \App\Services\AttendanceIdentityService::eligibleForOwnId($user)
                    && $user->memberProfile()->whereNull('archived_at')->exists(),
                'attendance_member_picker' => $canViewMemberDirectory && $user->can('attendance.check-in.record'),
                'attendance_kiosk' => (int) $user->church_id === app(CurrentChurch::class)->id()
                    && $user->can('attendance.sessions.view') && $user->can('attendance.check-in.record'),
                'attendance_kiosk_manual' => $user->can('members.view') && $user->can('attendance.check-in.record'),
                'attendance' => $user->canAny([
                    'attendance.sessions.view', 'attendance.sessions.manage',
                ]),
                'visitors' => $user->can('attendance.visitors.register')
                    || $user->can(\App\Support\MembershipEnrollmentAccess::VIEW),
                'audit' => $user->hasRole('Admin', 'web'),
                'reports' => $user->can('attendance.reports.view')
                    || $user->can('members.view')
                    || $user->can(\App\Support\MembershipEnrollmentAccess::VIEW)
                    || $user->can(FollowUpAccess::VIEW_STATUS)
                    || $user->can(FollowUpAccess::VIEW_DETAILS)
                    || $user->can('ministries.view'),
                'access_management' => $user->can('manage-church-roles'),
                'settings' => $user->can('settings.manage'),
            ],
            'ministry_entry_actions' => (object) $ministryEntryActions,
            'protected_roles' => $protectedRoles,
        ]);
    }
}
