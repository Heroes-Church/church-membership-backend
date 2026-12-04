<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_identities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('church_id');
            $table->unsignedBigInteger('member_id')->nullable();
            $table->unsignedBigInteger('visitor_profile_id')->nullable();
            $table->string('public_reference', 24);
            $table->timestamps();

            $table->foreign('church_id')->references('id')->on('churches')->restrictOnDelete();
            $table->foreign(['church_id', 'member_id'])->references(['church_id', 'id'])->on('members')->cascadeOnDelete();
            $table->foreign(['church_id', 'visitor_profile_id'])->references(['church_id', 'id'])->on('visitor_profiles')->cascadeOnDelete();
            $table->unique(['church_id', 'public_reference'], 'attendance_identity_public_reference_unique');
            $table->unique(['church_id', 'member_id'], 'attendance_identity_member_unique');
            $table->unique(['church_id', 'visitor_profile_id'], 'attendance_identity_visitor_unique');
        });

        Schema::create('attendance_credentials', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('church_id');
            $table->unsignedBigInteger('attendance_identity_id');
            $table->char('token_hash', 64);
            $table->text('encrypted_token');
            $table->timestamp('issued_at');
            $table->unsignedBigInteger('issued_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->string('revocation_reason', 255)->nullable();
            $table->unsignedBigInteger('replaced_by_id')->nullable();
            $table->unsignedTinyInteger('active_key')->nullable()->storedAs('CASE WHEN revoked_at IS NULL THEN 1 ELSE NULL END');
            $table->timestamps();

            $table->foreign('church_id')->references('id')->on('churches')->restrictOnDelete();
            $table->foreign('attendance_identity_id')->references('id')->on('attendance_identities')->cascadeOnDelete();
            $table->index(['church_id', 'attendance_identity_id'], 'attendance_credential_tenant_identity_idx');
            $table->foreign('issued_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('revoked_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['church_id', 'issued_by'], 'attendance_credential_tenant_issued_idx');
            $table->index(['church_id', 'revoked_by'], 'attendance_credential_tenant_revoked_idx');
            $table->unique(['church_id', 'token_hash'], 'attendance_credential_hash_unique');
            $table->unique(['church_id', 'attendance_identity_id', 'active_key'], 'attendance_identity_active_credential_unique');
            $table->unique(['church_id', 'replaced_by_id'], 'attendance_credential_replacement_unique');
        });

        Schema::table('attendance_credentials', function (Blueprint $table): void {
            $table->foreign('replaced_by_id', 'attendance_credential_replaced_by_fk')
                ->references('id')->on('attendance_credentials');
        });

        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('attendance_identity_id')->nullable()->after('attendance_session_id');
            $table->foreign('attendance_identity_id', 'attendance_record_identity_fk')
                ->references('id')->on('attendance_identities')->restrictOnDelete();
            $table->index(['church_id', 'attendance_session_id', 'attendance_identity_id'], 'attendance_record_identity_lookup');
        });

        $now = now();
        foreach (DB::table('churches')->orderBy('id')->cursor() as $church) {
            foreach (DB::table('members')->where('church_id', $church->id)->orderBy('id')->cursor() as $member) {
                $visitorId = DB::table('visitor_profiles')->where('church_id', $church->id)
                    ->where('user_id', $member->user_id)->value('id');
                $identityId = DB::table('attendance_identities')->insertGetId([
                    'church_id' => $church->id,
                    'member_id' => $member->id,
                    'visitor_profile_id' => $visitorId,
                    'public_reference' => $this->newPublicReference($church->id),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                DB::table('attendance_records')->where('church_id', $church->id)
                    ->where('member_id', $member->id)->update(['attendance_identity_id' => $identityId]);
            }

            foreach (DB::table('visitor_profiles')->where('church_id', $church->id)
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))->from('attendance_identities')
                        ->whereColumn('attendance_identities.visitor_profile_id', 'visitor_profiles.id');
                })->orderBy('id')->cursor() as $visitor) {
                DB::table('attendance_identities')->insert([
                    'church_id' => $church->id,
                    'visitor_profile_id' => $visitor->id,
                    'public_reference' => $this->newPublicReference($church->id),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        foreach ([
            'attendance.sessions.view', 'attendance.sessions.manage', 'attendance.check-in.record',
            'attendance.visitors.register', 'attendance.records.correct', 'attendance.credentials.issue',
            'attendance.credentials.revoke', 'attendance.reports.view',
        ] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    public function down(): void
    {
        // Safe partial rollback: identity-backed records remain auditably reportable.
        throw new RuntimeException('Attendance identity migration rollback requires a reviewed compatibility plan.');
    }

    private function newPublicReference(int $churchId): string
    {
        do {
            $reference = 'HC-' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 12));
        } while (DB::table('attendance_identities')->where('church_id', $churchId)->where('public_reference', $reference)->exists());
        return $reference;
    }
};
