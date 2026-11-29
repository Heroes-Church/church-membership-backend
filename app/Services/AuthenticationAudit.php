<?php

namespace App\Services;

use App\Models\User;
use App\Support\CurrentChurch;
use Illuminate\Support\Facades\DB;

class AuthenticationAudit
{
    public static function record(string $action, ?User $subject, ?int $actorId, string $context): void
    {
        DB::table('audit_logs')->insert([
            'church_id' => $subject?->church_id ?? app(CurrentChurch::class)->id(),
            'actor_user_id' => $actorId,
            'action' => $action,
            'subject_type' => 'users',
            'subject_id' => $subject?->id,
            'changes' => json_encode(['context' => $context], JSON_THROW_ON_ERROR),
        ]);
    }
}
