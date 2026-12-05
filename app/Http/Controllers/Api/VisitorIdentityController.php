<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VisitorIdentityOperation as Operation;
use App\Models\VisitorProfile;
use App\Services\VisitorIdentityService;
use App\Support\MembershipEnrollmentAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class VisitorIdentityController extends Controller
{
    public function __construct(private VisitorIdentityService $identity) {}

    public function provision(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::PROVISION_ACCOUNT);
        $source = $this->consent($request);
        return response()->json(['data' => $this->identity->provision($visitor, $request->user(), $source)], 201);
    }

    public function candidates(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::LINK_ACCOUNT);
        $profile = VisitorProfile::query()->findOrFail($visitor);
        abort_if($profile->archived_at || $profile->user_id, 409, 'Select an active visitor without an account.');
        $data = $request->validate(['q' => ['required', 'string', 'min:3', 'max:255']]);
        $query = strtolower($data['q']);
        $accounts = User::query()->where('is_active', true)->whereNotNull('email_verified_at')->whereNull('activation_pending_at')
            ->where(function ($builder) use ($query): void {
                $builder->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query).'%'])
                    ->orWhereRaw('LOWER(email) = ?', [$query]);
            })->orderBy('name')->limit(15)->get(['id', 'name', 'email']);
        $linked = VisitorProfile::query()->whereIn('user_id', $accounts->modelKeys())->pluck('user_id')->all();
        return response()->json(['data' => $accounts->map(fn (User $user) => [
            'id' => $user->id, 'name' => $user->name,
            'email_hint' => mb_substr($user->email, 0, 1).'***',
            'already_linked' => in_array($user->id, $linked, true),
        ])]);
    }

    public function resendForVisitor(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::PROVISION_ACCOUNT);
        return response()->json(['data' => ['delivery' => $this->identity->resendForVisitor($visitor)]]);
    }

    public function requestLink(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::LINK_ACCOUNT);
        $data = $request->validate(['account_id' => ['required', 'integer', 'min:1']]);
        $source = $this->consent($request);
        return response()->json(['data' => $this->identity->requestLink($visitor, $data['account_id'], $request->user(), $source)], 201);
    }

    public function approve(Request $request, int $visitor, int $operation): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::LINK_ACCOUNT);
        return response()->json(['data' => $this->identity->finishLink($visitor, $operation, $request->user())]);
    }

    public function cancel(Request $request, int $visitor, int $operation): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS);
        return response()->json(['data' => $this->identity->cancel($visitor, $operation, $request->user())]);
    }

    public function history(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::LINK_HISTORY);
        VisitorProfile::query()->findOrFail($visitor);
        return response()->json(Operation::query()->where('visitor_profile_id', $visitor)->latest('id')->paginate(20));
    }

    public function inbox(Request $request): JsonResponse
    {
        $user = $this->verifiedAccount($request);
        $pending = Operation::query()->where('account_id', $user->id)->where('purpose', 'link')
            ->whereIn('status', ['requested', 'confirmed'])->where('expires_at', '>', now())
            ->latest('id')->paginate(20);
        $visitors = VisitorProfile::query()->whereIn('id', $pending->pluck('visitor_profile_id'))
            ->whereNull('archived_at')->whereNull('user_id')->get()->keyBy('id');
        $pending->setCollection($pending->getCollection()->filter(fn ($operation) => $visitors->has($operation->visitor_profile_id))
            ->map(fn ($operation) => [
                'id' => $operation->id, 'status' => $operation->status, 'expires_at' => $operation->expires_at,
                'visitor_name' => $visitors[$operation->visitor_profile_id]->displayName(),
                'registered_at' => $visitors[$operation->visitor_profile_id]->registered_at,
            ])->values());
        return response()->json($pending);
    }

    public function respond(Request $request, int $operation): JsonResponse
    {
        $user = $this->verifiedAccount($request);
        $data = $request->validate(['confirm' => ['required', 'boolean']]);
        $record = $this->identity->respond($operation, $user, $data['confirm']);
        return response()->json(['data' => $record->only(['id', 'status'])]);
    }

    public function resume(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $this->identity->resume($data['email']);
        return response()->json(['message' => 'If an account is awaiting activation, a new code may be sent.']);
    }

    public function activationStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
        ]);
        $this->identity->confirmPendingActivation($data['email'], $data['otp']);
        return response()->json(['status' => 'pending_activation'])->header('Cache-Control', 'private, no-store');
    }

    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
            'password' => ['required', 'confirmed', Password::defaults(), 'max:72'],
        ]);
        $this->identity->activate($data['email'], $data['otp'], $data['password']);
        return response()->json(['message' => 'Account activated. Sign in with your new password.']);
    }

    private function consent(Request $request): string
    {
        return $request->validate([
            'consent' => ['required', 'accepted'],
            'consent_source' => ['required', Rule::in(['in_person', 'phone', 'written'])],
        ])['consent_source'];
    }

    private function verifiedAccount(Request $request): User
    {
        $user = $request->user();
        Access::authorize($user);
        abort_unless($user->is_active && $user->email_verified_at && ! $user->activation_pending_at
            && ! $user->memberProfile()->whereNotNull('archived_at')->exists(), 403);
        return $user;
    }
}
