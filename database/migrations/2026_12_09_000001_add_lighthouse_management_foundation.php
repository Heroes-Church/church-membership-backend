<?php

use App\Support\LighthouseAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('community_groups', function (Blueprint $table): void {
            if (! Schema::hasColumn('community_groups', 'schedule')) {
                $table->string('schedule', 120)->nullable()->after('description');
            }
            if (! Schema::hasColumn('community_groups', 'area')) {
                $table->string('area', 120)->nullable()->after('schedule');
            }
        });

        foreach (array_keys(LighthouseAccess::LABELS) as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('community_groups', function (Blueprint $table): void {
            $columns = array_filter(['schedule', 'area'], fn ($c) => Schema::hasColumn('community_groups', $c));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', array_keys(LighthouseAccess::LABELS))
            ->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
