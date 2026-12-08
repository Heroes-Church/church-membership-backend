<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_attendance_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('church_id')->constrained('churches')->cascadeOnDelete();
            $table->string('title', 150);
            $table->string('service_language', 20);
            $table->unsignedTinyInteger('day_of_week')->default(0);
            $table->char('link_token_hash', 64);
            $table->text('encrypted_link_token');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['church_id', 'id']);
            $table->unique(['church_id', 'link_token_hash']);
            $table->index(['church_id', 'is_active']);
        });

        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('recurring_schedule_id')->nullable();
            $table->date('service_date')->nullable();
            $table->char('public_checkin_token_hash', 64)->nullable();
            $table->text('encrypted_public_checkin_token')->nullable();

            $table->foreign(
                ['church_id', 'recurring_schedule_id'],
                'attendance_sessions_recurring_schedule_fk'
            )->references(['church_id', 'id'])->on('recurring_attendance_schedules');
            $table->unique(
                ['church_id', 'public_checkin_token_hash'],
                'attendance_sessions_public_token_unique'
            );
            $table->unique(
                ['church_id', 'recurring_schedule_id', 'service_date'],
                'attendance_sessions_recurring_date_unique'
            );
        });

        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('member_id')->nullable()->change();
            $table->string('guest_first_name', 80)->nullable();
            $table->string('guest_last_name', 80)->nullable();
            $table->string('attendance_mode', 20)->default('in_person');
            $table->char('public_submission_key', 64)->nullable();
            $table->unique(
                ['church_id', 'attendance_session_id', 'public_submission_key'],
                'attendance_records_public_submission_unique'
            );
        });

        Schema::create('attendance_headcounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('church_id')->constrained('churches')->cascadeOnDelete();
            $table->date('service_date');
            $table->string('service_key', 40);
            $table->unsignedInteger('men')->default(0);
            $table->unsignedInteger('women')->default(0);
            $table->unsignedInteger('children')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['church_id', 'service_date', 'service_key'],
                'attendance_headcounts_date_service_unique'
            );
            $table->index(['church_id', 'service_date']);
        });
    }

    public function down(): void
    {
        if (DB::table('attendance_records')->whereNull('member_id')->exists()) {
            throw new RuntimeException('Guest attendance records must be removed before rolling back public attendance support.');
        }

        Schema::dropIfExists('attendance_headcounts');

        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->dropUnique('attendance_records_public_submission_unique');
            $table->dropColumn([
                'guest_first_name',
                'guest_last_name',
                'attendance_mode',
                'public_submission_key',
            ]);
            $table->unsignedBigInteger('member_id')->nullable(false)->change();
        });

        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->dropForeign('attendance_sessions_recurring_schedule_fk');
            $table->dropUnique('attendance_sessions_public_token_unique');
            $table->dropUnique('attendance_sessions_recurring_date_unique');
            $table->dropColumn([
                'recurring_schedule_id',
                'service_date',
                'public_checkin_token_hash',
                'encrypted_public_checkin_token',
            ]);
        });

        Schema::dropIfExists('recurring_attendance_schedules');
    }
};
