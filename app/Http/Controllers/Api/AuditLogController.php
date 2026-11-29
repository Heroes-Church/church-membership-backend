<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\CurrentChurch;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AuditLogController extends Controller
{
    public function index(CurrentChurch $church): JsonResponse
    {
        $logs = DB::table('audit_logs')
            ->leftJoin('users as actor', function ($join) {
                $join->on('actor.id', '=', 'audit_logs.actor_user_id')
                    ->on('actor.church_id', '=', 'audit_logs.church_id');
            })
            ->leftJoin('users as account', function ($join) {
                $join->on('account.id', '=', 'audit_logs.subject_id')
                    ->on('account.church_id', '=', 'audit_logs.church_id')
                    ->where('audit_logs.subject_type', 'users');
            })
            ->select('audit_logs.*', 'actor.name as actor_name', 'account.name as account_name')
            ->where('audit_logs.church_id', $church->id())
            ->orderByDesc('audit_logs.id')
            ->paginate(25);

        foreach ($logs as $log) {
            $log->changes = $log->changes === null
                ? null
                : json_decode($log->changes, false, 512, JSON_THROW_ON_ERROR);
        }

        return response()->json($logs);
    }
}
