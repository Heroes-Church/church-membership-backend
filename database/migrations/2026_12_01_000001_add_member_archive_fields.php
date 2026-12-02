<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('members')) {
            return;
        }

        Schema::table('members', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable()->after('updated_at');
            $table->unsignedBigInteger('archived_by')->nullable()->after('archived_at');
            $table->text('archive_reason')->nullable()->after('archived_by');
            $table->timestamp('restored_at')->nullable()->after('archive_reason');
            $table->unsignedBigInteger('restored_by')->nullable()->after('restored_at');

            $table->index(['church_id', 'archived_at']);
            $table->foreign('archived_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('restored_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('members')) {
            return;
        }

        Schema::table('members', function (Blueprint $table): void {
            $table->dropForeign(['archived_by']);
            $table->dropForeign(['restored_by']);
            $table->dropIndex(['church_id', 'archived_at']);
            $table->dropColumn([
                'archived_at',
                'archived_by',
                'archive_reason',
                'restored_at',
                'restored_by',
            ]);
        });
    }
};
