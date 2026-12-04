<?php

use App\Support\MinistryAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ministry_role_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('church_id')->constrained();
            $table->unsignedBigInteger('ministry_id');
            $table->unsignedBigInteger('user_id');
            $table->foreignId('role_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->foreign(['church_id', 'ministry_id'])->references(['church_id', 'id'])->on('ministries');
            $table->foreign(['church_id', 'user_id'])->references(['church_id', 'id'])->on('users');
            $table->unique(['church_id', 'ministry_id', 'user_id', 'role_id'], 'ministry_scope_unique');
            $table->index(['church_id', 'user_id', 'ministry_id'], 'ministry_scope_user_index');
        });

        foreach ([...array_keys(MinistryAccess::LABELS), MinistryAccess::CHURCH_WIDE] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('ministry_role_assignments')->exists()) {
            throw new RuntimeException('Revoke ministry scope assignments before rollback.');
        }
        Schema::dropIfExists('ministry_role_assignments');
        // Keep permission records and any grants assigned after rollout.
    }
};
