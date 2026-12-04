<?php

namespace App\Console\Commands;

use App\Http\Middleware\AuthorizeMinistry;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\MinistryAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class ReconcileRolePermissions extends Command
{
    private const EVENT = 'rbac.role_permissions_reconciled';
    private const BASELINE = ['ministries.view', MinistryAccess::CHURCH_WIDE];

    protected $signature = 'rbac:reconcile
        {--role= : Exact role name}
        {--module= : Module permission baseline}
        {--guard=web : Exact permission guard}
        {--dry-run : Show proposed changes without writing}
        {--apply : Apply the previewed changes}
        {--expected-database= : Confirm the effective database name for application}
        {--ack-global : Acknowledge the impact on all holders of this global role}
        {--revert= : Operation UUID from a successful reconciliation to reverse}';

    protected $description = 'Preview or reconcile the approved ministry directory grants for Admin';

    public function handle(): int
    {
        if ($this->option('role') !== 'Admin' || $this->option('module') !== 'ministries' || $this->option('guard') !== 'web') {
            $this->error('Supported baseline: Admin (web), ministries. Other roles and guards are unsupported.');

            return self::FAILURE;
        }

        $apply = $this->option('apply');
        $database = DB::connection()->getDatabaseName();
        if ($apply && ($this->option('dry-run') || !$this->option('ack-global')
            || $this->option('expected-database') !== $database)) {
            $this->error('Apply requires --ack-global and an exact --expected-database, without --dry-run.');

            return self::FAILURE;
        }

        $revert = $this->option('revert');
        if ($revert !== null && !Str::isUuid($revert)) {
            $this->error('Provide the operation UUID emitted by a successful reconciliation.');

            return self::FAILURE;
        }

        $implemented = collect(Route::getRoutes()->getRoutes())
            ->flatMap(fn ($route) => $route->gatherMiddleware())
            ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, AuthorizeMinistry::class.':'))
            ->map(fn (string $middleware) => Str::after($middleware, ':'))
            ->unique();

        if ($implemented->diff(array_keys(MinistryAccess::LABELS))->isNotEmpty()
            || collect(array_keys(MinistryAccess::LABELS))->diff($implemented)->isNotEmpty()) {
            $this->error('The ministry action registry and implemented route permissions disagree.');

            return self::FAILURE;
        }

        $query = Role::query()->where(['name' => 'Admin', 'guard_name' => 'web']);
        $reconcile = function () use ($query, $apply, $database, $revert): ?string {
            $role = ($apply ? $query->lockForUpdate() : $query)->first();
            if (!$role || $role->name !== 'Admin' || $role->guard_name !== 'web') {
                $this->error('The existing Admin role for the web guard was not found.');

                return null;
            }

            $registered = Permission::query()->where('guard_name', 'web')->whereIn('name', self::BASELINE)->pluck('id', 'name');
            $existing = $role->permissions->pluck('name')->sort()->values()->all();
            $missing = array_values(array_diff(self::BASELINE, $existing));
            $unregistered = array_values(array_diff(self::BASELINE, $registered->keys()->all()));
            $holders = User::withoutGlobalScopes()->role($role)
                ->selectRaw('church_id, count(*) as accounts')->groupBy('church_id')->orderBy('church_id')->get();

            $this->info("Database: {$database}. Global role: Admin (web), ID {$role->id}.");
            $this->line('Current account holders by church: '.$holders->toJson());
            $this->line('Directory action: ministries.view. Scope: '.MinistryAccess::CHURCH_WIDE.'.');
            $this->line('Existing grants: '.(implode(', ', $existing) ?: '(none)'));
            $this->line('Missing baseline grants: '.(implode(', ', $missing) ?: '(none)'));
            $this->line('Unregistered baseline names (web): '.(implode(', ', $unregistered) ?: '(none)'));
            $this->line('Excluded: all other actions, including ministries.leaders.assign and roles.manage. Custom roles are outside this baseline.');

            if ($revert !== null) {
                $changes = $this->reversal($role, $revert);
                if ($changes === null) {
                    return null;
                }
                $changes = array_values(array_intersect($changes, $existing));
                $this->line('Grants to remove: '.(implode(', ', $changes) ?: '(none)'));
            } else {
                $changes = $missing;
            }

            if (!$apply) {
                $this->info('Preview only. Global grants affect all current and future holders, subject to ministry policy.');

                return '';
            }

            if ($unregistered !== [] || !MinistryAccess::schemaReady()) {
                $this->error('Apply the approved ministry schema and register its permissions before reconciliation.');

                return null;
            }

            if ($changes === []) {
                $this->info('No grants changed.');

                return '';
            }

            $operation = (string) Str::uuid();
            $ids = $registered->only($changes)->values()->all();
            // Cache invalidation happens after the transaction commits.
            if ($revert === null) {
                $role->permissions()->attach($ids);
            } else {
                $role->permissions()->detach($ids);
            }

            AuditTrail::record(self::EVENT, $role, ['permissions' => $existing], [
                'operation' => $operation,
                'role' => $role->name,
                'guard' => $role->guard_name,
                'module' => 'ministries',
                'global' => true,
                'grants_added' => $revert === null ? $changes : [],
                'grants_removed' => $revert === null ? [] : $changes,
                'reverses' => $revert,
                'affected_church_ids' => $holders->pluck('church_id')->all(),
                'affected_account_count' => $holders->sum('accounts'),
            ], 'cli_rbac_reconcile');

            return $operation;
        };

        $operation = $apply ? DB::transaction($reconcile, 3) : $reconcile();
        if ($operation === null) {
            return self::FAILURE;
        }
        if ($apply && $operation !== '') {
            $this->info("Committed and audited operation: {$operation}");
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return self::SUCCESS;
    }

    private function reversal(Role $role, string $operation): ?array
    {
        $events = DB::table('audit_logs')->where('action', self::EVENT)
            ->where('subject_type', $role->getTable())->where('subject_id', $role->id)
            ->where('changes->source', 'cli_rbac_reconcile');
        $record = (clone $events)->where('changes->after->operation', $operation)->value('changes');
        $added = $record === null ? [] : (json_decode($record, true)['after']['grants_added'] ?? []);

        if ($added === [] || array_diff($added, self::BASELINE)
            || (clone $events)->where('changes->after->reverses', $operation)->exists()
            || (clone $events)->where('changes->after->operation', $operation)->value('id') !== $events->max('id')) {
            $this->error('Only the latest unreversed reconciliation that added grants can be reversed.');

            return null;
        }

        return $added;
    }
}
