<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::getFacadeRoot();
        $attendanceIndex = $this->index($schema, 'attendance_records', 'attendance_member_recent_idx');
        if ($attendanceIndex !== null) {
            $this->assertIndex('attendance_records', $attendanceIndex, ['church_id', 'member_id', 'checked_in_at'], false);
        }

        $missing = [];
        foreach ($this->tables() as $name => $definition) {
            if ($schema->hasTable($name)) {
                $this->assertTable($schema, new Blueprint($schema->getConnection(), $name, $definition));
            } else {
                $missing[$name] = $definition;
            }
        }

        if ($attendanceIndex === null) {
            $schema->table('attendance_records', function (Blueprint $table): void {
                $table->index(['church_id', 'member_id', 'checked_in_at'], 'attendance_member_recent_idx');
            });
        }
        foreach ($missing as $name => $definition) {
            $schema->create($name, $definition);
        }

        foreach (App\Support\FollowUpAccess::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function tables(): array
    {
        return [
            'attendance_monitoring_periods' => static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('church_id')->constrained('churches');
                $table->unsignedBigInteger('certified_by');
                $table->date('starts_on');
                $table->date('ends_before');
                $table->string('reason', 500);
                $table->timestamps();
                $table->foreign(['church_id', 'certified_by'])->references(['church_id', 'id'])->on('users');
                $table->unique(['church_id', 'starts_on', 'ends_before'], 'attendance_coverage_period_unique');
            },

            'member_follow_up_deferrals' => static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('church_id')->constrained('churches');
                $table->unsignedBigInteger('member_id');
                $table->unsignedBigInteger('recorded_by');
                $table->enum('kind', ['exemption', 'deferral']);
                $table->string('reason', 500);
                $table->date('review_on');
                $table->timestamps();
                $table->foreign(['church_id', 'member_id'])->references(['church_id', 'id'])->on('members');
                $table->foreign(['church_id', 'recorded_by'])->references(['church_id', 'id'])->on('users');
                $table->index(['church_id', 'member_id', 'review_on'], 'follow_up_deferral_review_idx');
            },

            'member_follow_ups' => static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('church_id')->constrained('churches');
                $table->unsignedBigInteger('member_id');
                $table->unsignedBigInteger('assigned_to')->nullable();
                $table->unsignedBigInteger('created_by');
                $table->unsignedBigInteger('referred_by')->nullable();
                $table->unsignedBigInteger('resolved_by')->nullable();
                $table->dateTime('triggered_at');
                $table->dateTime('last_attended_at');
                $table->date('window_starts_on');
                $table->date('window_ends_before');
                $table->dateTime('due_at')->nullable();
                $table->enum('status', ['pending', 'in_progress', 'contacted', 'unable_to_contact', 'resolved']);
                $table->enum('outcome', ['membership_retained', 'needs_further_follow_up', 'referred_for_membership_review', 'unable_to_contact'])->nullable();
                $table->dateTime('referred_at')->nullable();
                $table->string('referral_reason', 500)->nullable();
                $table->dateTime('resolved_at')->nullable();
                $table->unsignedBigInteger('open_member_id')->nullable()->virtualAs('CASE WHEN resolved_at IS NULL THEN member_id ELSE NULL END');
                $table->timestamps();
                $table->unique(['church_id', 'id']);
                $table->unique(['church_id', 'open_member_id'], 'follow_up_one_open_case');
                $table->unique(['church_id', 'member_id', 'last_attended_at'], 'follow_up_episode_unique');
                $table->index(['church_id', 'assigned_to', 'status']);
                $table->index(['church_id', 'status', 'due_at']);
                $table->foreign(['church_id', 'member_id'])->references(['church_id', 'id'])->on('members');
                foreach (['assigned_to', 'created_by', 'referred_by', 'resolved_by'] as $column) {
                    $table->foreign(['church_id', $column])->references(['church_id', 'id'])->on('users');
                }
            },

            'member_follow_up_attempts' => static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('church_id')->constrained('churches');
                $table->unsignedBigInteger('member_follow_up_id');
                $table->unsignedBigInteger('contacted_by');
                $table->enum('contact_method', ['phone', 'text', 'email', 'in_person', 'other']);
                $table->dateTime('attempted_at');
                $table->enum('outcome', ['contacted', 'no_response', 'requested_callback', 'invalid_contact']);
                $table->string('notes', 500)->nullable();
                $table->timestamps();
                $table->index(['church_id', 'member_follow_up_id', 'attempted_at'], 'follow_up_attempt_history_idx');
                $table->foreign(['church_id', 'member_follow_up_id'], 'follow_up_attempt_case_fk')
                    ->references(['church_id', 'id'])->on('member_follow_ups');
                $table->foreign(['church_id', 'contacted_by'])->references(['church_id', 'id'])->on('users');
            },
        ];
    }

    private function assertTable(Builder $schema, Blueprint $blueprint): void
    {
        $table = $blueprint->getTable();
        $sqlite = $schema->getConnection()->getDriverName() === 'sqlite';
        $columns = array_column($schema->getColumns($table), null, 'name');
        if (array_keys($columns) !== array_column(array_map(fn ($column) => $column->getAttributes(), $blueprint->getColumns()), 'name')) {
            throw new RuntimeException("Unexpected columns in $table.");
        }

        foreach ($blueprint->getColumns() as $expected) {
            $actual = $columns[$expected->name];
            $type = match ($expected->type) {
                'bigInteger' => $sqlite ? 'integer' : 'bigint unsigned',
                'string' => $sqlite ? 'varchar' : "varchar($expected->length)",
                'enum' => $sqlite ? 'varchar' : "enum('".implode("','", $expected->allowed)."')",
                'timestamp' => $sqlite ? 'datetime' : 'timestamp',
                'dateTime' => 'datetime',
                default => $expected->type,
            };
            $actualType = preg_replace('/^bigint\(\d+\)/', 'bigint', $actual['type']);
            $generation = $actual['generation'];
            $validGeneration = $expected->virtualAs
                ? ($generation['type'] ?? null) === 'virtual' &&
                    $this->normalizeExpression($generation['expression'] ?? '') === $this->normalizeExpression($expected->virtualAs)
                : $generation === null;
            if ($actualType !== $type || $actual['nullable'] !== (bool) $expected->nullable ||
                $actual['auto_increment'] !== (bool) $expected->autoIncrement ||
                !in_array($actual['default'], [null, 'NULL', 'null'], true) || !$validGeneration) {
                throw new RuntimeException("Unexpected definition for $table.$expected->name.");
            }
            if ($sqlite && $expected->type === 'enum') {
                $sql = $schema->getConnection()->table('sqlite_master')->where('type', 'table')->where('name', $table)->value('sql');
                $check = sprintf('check ("%s" in (%s))', $expected->name,
                    implode(', ', array_map(fn ($value) => "'$value'", $expected->allowed)));
                if (!str_contains(strtolower($sql), strtolower($check))) {
                    throw new RuntimeException("Missing allowed-value constraint for $table.$expected->name.");
                }
            }
        }

        $foreignKeys = $schema->getForeignKeys($table);
        $indexes = $schema->getIndexes($table);
        $foreignCount = 0;
        $uniqueCount = 1;
        $primary = array_values(array_filter($indexes, fn ($index) => $index['primary']));
        if (count($primary) !== 1 || $primary[0]['columns'] !== ['id']) {
            throw new RuntimeException("Unexpected primary key on $table.");
        }
        foreach ($blueprint->getCommands() as $command) {
            if ($command->name === 'foreign') {
                $foreignCount++;
                $matches = array_filter($foreignKeys, fn ($key) =>
                    $key['columns'] === $command->columns && $key['foreign_table'] === $command->on &&
                    $key['foreign_columns'] === (array) $command->references &&
                    in_array($key['on_update'], ['restrict', 'no action'], true) &&
                    in_array($key['on_delete'], ['restrict', 'no action'], true) &&
                    ($sqlite || $key['foreign_schema'] === $schema->getConnection()->getDatabaseName())
                );
                if (count($matches) !== 1) {
                    throw new RuntimeException("Unexpected foreign key $command->index on $table.");
                }
            }
            if (in_array($command->name, ['index', 'unique'], true)) {
                $unique = $command->name === 'unique';
                $uniqueCount += (int) $unique;
                $index = $this->index($schema, $table, $command->index);
                if ($index === null) {
                    throw new RuntimeException("Missing index $command->index on $table.");
                }
                $this->assertIndex($table, $index, $command->columns, $unique);
            }
        }
        if (count($foreignKeys) !== $foreignCount || count(array_filter($indexes, fn ($index) => $index['unique'])) !== $uniqueCount) {
            throw new RuntimeException("Unexpected foreign or unique constraints on $table.");
        }
    }

    private function normalizeExpression(string $expression): string
    {
        return preg_replace('/[\s`"()]+/', '', strtolower($expression));
    }

    private function index(Builder $schema, string $table, string $name): ?array
    {
        return array_column($schema->getIndexes($table), null, 'name')[strtolower($name)] ?? null;
    }

    private function assertIndex(string $table, array $index, array $columns, bool $unique): void
    {
        if ($index['columns'] !== $columns || $index['unique'] !== $unique || $index['primary'] ||
            !in_array($index['type'], [null, 'btree'], true)) {
            throw new RuntimeException("Unexpected index {$index['name']} on $table.");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('member_follow_up_attempts');
        Schema::dropIfExists('member_follow_ups');
        Schema::dropIfExists('member_follow_up_deferrals');
        Schema::dropIfExists('attendance_monitoring_periods');
        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->dropIndex('attendance_member_recent_idx');
        });
    }
};
