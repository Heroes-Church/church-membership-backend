<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class AuditTrail
{
    public static function record(
        string $event,
        Model $subject,
        array $before,
        array $after,
        string $source = 'staff'
    ): void {
        DB::table('audit_logs')->insert([
            'church_id' => $subject->church_id ?? app(CurrentChurch::class)->id(),
            'actor_user_id' => in_array($source, ['demo_seeder', 'cli_rbac_reconcile', 'public_check_in'], true) ? null : auth()->id(),
            'action' => $event,
            'subject_type' => $subject->getTable(),
            'subject_id' => $subject->getKey(),
            'changes' => json_encode([
                'source' => $source,
                'before' => (object) self::redact($before),
                'after' => (object) self::redact($after),
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    private static function redact(array $fields): array
    {
        foreach ($fields as $key => $value) {
            if (preg_match('/pass(word|phrase|wd)|token|secret|credential|authorization|cookie|api.?key|private.?key|app.?key|recovery.?codes|otp/i', (string) $key)) {
                $fields[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $fields[$key] = self::redact($value);
            } elseif (is_object($value)) {
                $fields[$key] = '[REDACTED]';
            }
        }

        return $fields;
    }
}
