<?php

namespace Database\Seeders;

use App\Models\MembershipProcessEnrollment;
use App\Models\User;
use App\Models\VisitorIdentityOperation;
use App\Models\VisitorProfile;
use App\Services\MembershipEnrollmentService;
use App\Services\VisitorIdentityService;
use App\Support\CurrentChurch;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class VisitorWorkflowDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new \RuntimeException('Demo data can only be seeded locally.');
        }

        $admin = User::query()
            ->where('email', 'admin@heroescims.test')
            ->firstOrFail();

        auth()->setUser($admin);

        DB::transaction(function () use ($admin): void {
            $churchId = app(CurrentChurch::class)->id();
            $service = app(MembershipEnrollmentService::class);
            $identity = app(VisitorIdentityService::class);

            $revision = $service->activeRevision();
            if (! $revision) {
                throw new \RuntimeException('No active membership workflow revision found. Run the workflow seeder first.');
            }

            $stages = $service->stages((int) $revision->id)->get()->values();
            if ($stages->isEmpty()) {
                throw new \RuntimeException('Active membership workflow revision has no stages.');
            }

            // 1. Not yet enrolled visitors
            $this->upsertVisitor($churchId, $admin->id, [
                'name' => 'Carlo Mendoza',
                'contact_email' => 'carlo.mendoza@heroescims.test',
                'contact_number' => '09172000001',
                'classification' => 'undetermined',
                'registered_at' => now()->subDays(2),
            ]);

            $beaUser = $this->upsertGuestAccount($churchId, 'Bea Bautista', 'bea.bautista@heroescims.test');
            $bea = $this->upsertVisitor($churchId, $admin->id, [
                'user_id' => $beaUser->id,
                'name' => 'Bea Bautista',
                'contact_email' => 'bea.bautista@heroescims.test',
                'contact_number' => '09172000002',
                'classification' => 'newcomer',
                'registered_at' => now()->subDays(5),
            ]);
            if (! $bea->willingness_event_id) {
                $service->recordWillingness($bea->id, [
                    'willing' => true,
                    'confirmed_at' => now()->subDays(1)->toIso8601String(),
                    'reason' => 'Expressed interest after Sunday service (demo).',
                ]);
            }

            $this->upsertVisitor($churchId, $admin->id, [
                'name' => 'Mark Villanueva',
                'contact_email' => 'mark.villanueva@heroescims.test',
                'contact_number' => '09172000003',
                'classification' => 'visiting_guest',
                'registered_at' => now()->subDays(4),
            ]);

            // 2. Enrolled visitors across every stage (including advanced + referred for review)
            $stagedPersonas = [
                [
                    'name' => 'Sofia Garcia',
                    'email' => 'sofia.garcia@heroescims.test',
                    'phone' => '09172000004',
                    'target_index' => 0, // Stage 1: First Time
                    'refer' => false,
                ],
                [
                    'name' => 'Miguel Torres',
                    'email' => 'miguel.torres@heroescims.test',
                    'phone' => '09172000005',
                    'target_index' => 1, // Stage 2: Attending Regularly
                    'refer' => false,
                ],
                [
                    'name' => 'Patricia Ramos',
                    'email' => 'patricia.ramos@heroescims.test',
                    'phone' => '09172000006',
                    'target_index' => 2, // Stage 3: Membership Class
                    'refer' => false,
                ],
                [
                    'name' => 'Gabriel Aquino',
                    'email' => 'gabriel.aquino@heroescims.test',
                    'phone' => '09172000007',
                    'target_index' => 3, // Stage 4: Membership Dialogue (advanced)
                    'refer' => false,
                ],
                [
                    'name' => 'Camille Navarro',
                    'email' => 'camille.navarro@heroescims.test',
                    'phone' => '09172000008',
                    'target_index' => 4, // Stage 5: Commitment Card (advanced)
                    'refer' => false,
                ],
                [
                    'name' => 'Rafael Castro',
                    'email' => 'rafael.castro@heroescims.test',
                    'phone' => '09172000009',
                    'target_index' => 5, // Stage 6: Settled (advanced, ready to refer)
                    'refer' => false,
                ],
                [
                    'name' => 'Isabel Pascual',
                    'email' => 'isabel.pascual@heroescims.test',
                    'phone' => '09172000010',
                    'target_index' => 5, // Stage 6: Referred for Final Review
                    'refer' => true,
                ],
            ];

            foreach ($stagedPersonas as $idx => $persona) {
                $targetIndex = min($persona['target_index'], $stages->count() - 1);
                $user = $this->upsertGuestAccount($churchId, $persona['name'], $persona['email']);
                $visitor = $this->upsertVisitor($churchId, $admin->id, [
                    'user_id' => $user->id,
                    'name' => $persona['name'],
                    'contact_email' => $persona['email'],
                    'contact_number' => $persona['phone'],
                    'classification' => 'newcomer',
                    'registered_at' => now()->subDays(21 - ($idx * 2)),
                ]);

                if (! $visitor->willingness_event_id) {
                    $willingness = $service->recordWillingness($visitor->id, [
                        'willing' => true,
                        'confirmed_at' => now()->subDays(18 - $idx)->toIso8601String(),
                        'reason' => 'Confirmed willingness to join membership process.',
                    ]);
                    $visitor->refresh();
                } else {
                    $willingness = DB::table('visitor_willingness_events')->find($visitor->willingness_event_id);
                }

                $enrollment = MembershipProcessEnrollment::query()
                    ->where('visitor_profile_id', $visitor->id)
                    ->whereNull('closed_at')
                    ->first();

                if (! $enrollment && $willingness) {
                    $enrollment = $service->enroll($visitor->id, [
                        'willingness_event_id' => $willingness->id,
                        'assigned_to' => $admin->id,
                    ]);
                }

                if ($enrollment && $enrollment->status === 'in_progress') {
                    $this->advanceEnrollmentToStage($service, $enrollment, $stages, $targetIndex, $persona['refer']);
                }
            }

            // 3. Visitors + verified Guest accounts for linking demos
            // 3a. Ready for staff to search Candidates & send a Link Request
            $this->upsertVisitor($churchId, $admin->id, [
                'name' => 'Daniela Morales',
                'contact_email' => 'daniela.morales@heroescims.test',
                'contact_number' => '09172000011',
                'classification' => 'newcomer',
                'registered_at' => now()->subDays(7),
            ]);
            $this->upsertGuestAccount($churchId, 'Daniela Morales', 'daniela.morales@heroescims.test');

            // 3b. Confirmed by account holder -> awaiting staff "Finish Link" approval
            $lucasVisitor = $this->upsertVisitor($churchId, $admin->id, [
                'name' => 'Lucas Soriano',
                'contact_email' => 'lucas.soriano@heroescims.test',
                'contact_number' => '09172000012',
                'classification' => 'newcomer',
                'registered_at' => now()->subDays(6),
            ]);
            $lucasUser = $this->upsertGuestAccount($churchId, 'Lucas Soriano', 'lucas.soriano@heroescims.test');
            if (! $lucasVisitor->user_id && ! VisitorIdentityOperation::query()->where('visitor_profile_id', $lucasVisitor->id)->whereIn('status', ['requested', 'confirmed'])->exists()) {
                $op = $identity->requestLink($lucasVisitor->id, $lucasUser->id, $admin, 'in_person');
                $identity->respond($op->id, $lucasUser, true);
            }

            // 3c. Link requested by staff -> awaiting account holder confirmation
            $nathanielVisitor = $this->upsertVisitor($churchId, $admin->id, [
                'name' => 'Nathaniel Lim',
                'contact_email' => 'nathaniel.lim@heroescims.test',
                'contact_number' => '09172000013',
                'classification' => 'newcomer',
                'registered_at' => now()->subDays(3),
            ]);
            $nathanielUser = $this->upsertGuestAccount($churchId, 'Nathaniel Lim', 'nathaniel.lim@heroescims.test');
            if (! $nathanielVisitor->user_id && ! VisitorIdentityOperation::query()->where('visitor_profile_id', $nathanielVisitor->id)->whereIn('status', ['requested', 'confirmed'])->exists()) {
                $identity->requestLink($nathanielVisitor->id, $nathanielUser->id, $admin, 'in_person');
            }
        });
    }

    private function upsertVisitor(int $churchId, int $adminId, array $attributes): VisitorProfile
    {
        $visitor = VisitorProfile::query()
            ->where('church_id', $churchId)
            ->where('contact_email', $attributes['contact_email'])
            ->first();

        if ($visitor) {
            return $visitor;
        }

        return VisitorProfile::query()->create([
            'church_id' => $churchId,
            'user_id' => $attributes['user_id'] ?? null,
            'name' => $attributes['name'],
            'contact_email' => $attributes['contact_email'],
            'contact_number' => $attributes['contact_number'],
            'classification' => $attributes['classification'],
            'classified_by' => $attributes['classification'] === 'undetermined' ? null : $adminId,
            'classified_at' => $attributes['classification'] === 'undetermined' ? null : now(),
            'registered_by' => $adminId,
            'registered_at' => $attributes['registered_at'],
        ]);
    }

    private function upsertGuestAccount(int $churchId, string $name, string $email): User
    {
        $user = User::query()->firstOrCreate(
            ['church_id' => $churchId, 'email' => $email],
            [
                'name' => $name,
                'password' => 'password',
                'email_verified_at' => now(),
                'is_active' => true,
            ]
        );

        if (! $user->hasRole('Guest')) {
            $user->assignRole('Guest');
        }

        return $user;
    }

    private function advanceEnrollmentToStage(
        MembershipEnrollmentService $service,
        MembershipProcessEnrollment $enrollment,
        $stages,
        int $targetIndex,
        bool $refer,
    ): void {
        $currentIndex = $stages->search(fn ($s) => (int) $s->id === (int) $enrollment->current_stage_id);
        if ($currentIndex === false) {
            return;
        }

        while ($currentIndex < $targetIndex) {
            foreach ($service->requirements($enrollment) as $req) {
                if (! $req->verification || $req->verification->result !== 'verified') {
                    $service->verify($enrollment->id, [
                        'requirement_id' => $req->id,
                        'result' => 'verified',
                        'note' => 'Verified during demo seeding.',
                    ]);
                }
            }

            $nextStage = $stages->get($currentIndex + 1);
            $enrollment = $service->transition($enrollment->id, [
                'expected_stage_id' => $enrollment->current_stage_id,
                'action' => 'advance',
                'next_stage_id' => $nextStage->id,
                'note' => 'Advanced to next stage (demo).',
            ]);
            $currentIndex++;
        }

        if ($refer && $enrollment->status === 'in_progress') {
            foreach ($service->requirements($enrollment) as $req) {
                if (! $req->verification || $req->verification->result !== 'verified') {
                    $service->verify($enrollment->id, [
                        'requirement_id' => $req->id,
                        'result' => 'verified',
                        'note' => 'Verified for final review (demo).',
                    ]);
                }
            }

            $service->transition($enrollment->id, [
                'expected_stage_id' => $enrollment->current_stage_id,
                'action' => 'refer',
                'note' => 'Referred for final pastoral review (demo).',
            ]);
        }
    }
}
