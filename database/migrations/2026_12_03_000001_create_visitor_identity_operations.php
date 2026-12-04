<?php

use App\Support\MembershipEnrollmentAccess as Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('activation_pending_at')->nullable();
        });
        Schema::create('visitor_identity_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('church_id')->constrained();
            $table->foreignId('visitor_profile_id')->constrained();
            $table->foreignId('account_id')->constrained('users');
            $table->foreignId('initiated_by')->constrained('users');
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->foreignId('completed_by')->nullable()->constrained('users');
            $table->string('purpose', 20);
            $table->string('status', 24);
            $table->string('consent_source', 32);
            $table->timestamp('consented_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('challenge_digest')->nullable();
            $table->timestamp('challenge_expires_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamps();
            $table->index(['church_id', 'visitor_profile_id', 'id'], 'visitor_identity_history');
            $table->index(['church_id', 'account_id', 'status'], 'visitor_identity_inbox');
        });
        foreach (Access::IDENTITY_LABELS as $permission => $label) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    public function down(): void
    {
        foreach (array_keys(Access::IDENTITY_LABELS) as $permission) {
            Permission::findByName($permission, 'web')->delete();
        }
        Schema::dropIfExists('visitor_identity_operations');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('activation_pending_at'));
    }
};
