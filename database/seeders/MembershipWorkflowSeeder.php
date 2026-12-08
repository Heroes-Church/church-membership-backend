<?php

namespace Database\Seeders;

use App\Models\MembershipWorkflowRevision;
use App\Models\User;
use App\Services\MembershipWorkflowRevisionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;

class MembershipWorkflowSeeder extends Seeder
{
    public const APPROVAL_REFERENCE = 'Default Prototype Membership Workflow';

    public function run(): void
    {
        if (MembershipWorkflowRevision::query()->where('active', true)->where('approval_reference', self::APPROVAL_REFERENCE)->exists()) {
            return;
        }

        $actor = User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['Admin', 'Superadmin', 'Developer']))
            ->orderBy('id')
            ->first()
            ?? User::query()->orderBy('id')->first();

        if (! $actor) {
            return;
        }

        $wasEnabled = config('membership-enrollment.enabled');
        config(['membership-enrollment.enabled' => true]);

        $previousUser = Auth::user();
        Auth::setUser($actor);

        try {
            $service = app(MembershipWorkflowRevisionService::class);
            $revision = $service->save([
                'label' => 'Default Membership Process',
                'rules' => [
                    'allows_pause' => true,
                    'allows_withdrawal' => true,
                ],
                'stages' => [
                    [
                        'code' => 'first-time',
                        'label' => 'First Time',
                        'position' => 10,
                        'allows_referral' => false,
                        'requirements' => [],
                    ],
                    [
                        'code' => 'attending-regularly',
                        'label' => 'Attending Regularly',
                        'position' => 20,
                        'allows_referral' => false,
                        'requirements' => [
                            [
                                'code' => 'regular-attendance',
                                'label' => 'Confirmed regular Sunday attendance',
                                'required' => true,
                                'allows_exception' => true,
                            ],
                        ],
                    ],
                    [
                        'code' => 'membership-class',
                        'label' => 'Membership Class',
                        'position' => 30,
                        'allows_referral' => false,
                        'requirements' => [
                            [
                                'code' => 'complete-membership-class',
                                'label' => 'Completed Membership Class',
                                'required' => true,
                                'allows_exception' => true,
                            ],
                        ],
                    ],
                    [
                        'code' => 'membership-dialogue',
                        'label' => 'Membership Dialogue',
                        'position' => 40,
                        'allows_referral' => false,
                        'requirements' => [
                            [
                                'code' => 'complete-dialogue',
                                'label' => 'Completed Membership Dialogue',
                                'required' => true,
                                'allows_exception' => true,
                            ],
                        ],
                    ],
                    [
                        'code' => 'commitment-card',
                        'label' => 'Commitment Card',
                        'position' => 50,
                        'allows_referral' => false,
                        'requirements' => [
                            [
                                'code' => 'submit-commitment-card',
                                'label' => 'Submitted Commitment Card',
                                'required' => true,
                                'allows_exception' => true,
                            ],
                        ],
                    ],
                    [
                        'code' => 'settled',
                        'label' => 'Settled',
                        'position' => 60,
                        'allows_referral' => true,
                        'requirements' => [],
                    ],
                ],
                'transitions' => [
                    ['from' => 'first-time', 'to' => 'attending-regularly'],
                    ['from' => 'attending-regularly', 'to' => 'membership-class'],
                    ['from' => 'membership-class', 'to' => 'membership-dialogue'],
                    ['from' => 'membership-dialogue', 'to' => 'commitment-card'],
                    ['from' => 'commitment-card', 'to' => 'settled'],
                ],
            ]);

            $service->activate($revision->id, [
                'version' => $revision->version,
                'approval_reference' => self::APPROVAL_REFERENCE,
            ]);
        } finally {
            if ($previousUser) {
                Auth::setUser($previousUser);
            } else {
                Auth::logout();
            }
            config(['membership-enrollment.enabled' => $wasEnabled]);
        }
    }
}
