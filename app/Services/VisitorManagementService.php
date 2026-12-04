<?php

namespace App\Services;

use App\Models\VisitorProfile;
use App\Support\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class VisitorManagementService
{
    public function create(string $key, array $data): array
    {
        $keyHash = hash('sha256', $key);
        $payload = [
            'name' => $data['name'], 'contact_email' => $data['contact_email'] ?? null,
            'contact_number' => $data['contact_number'] ?? null,
        ];
        $digest = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $lookup = VisitorProfile::query()->where('creation_key_hash', $keyHash);
        try {
            return DB::transaction(function () use ($lookup, $payload, $keyHash, $digest) {
                if ($existing = (clone $lookup)->first()) {
                    return $this->replay($existing, $digest);
                }

                $visitor = VisitorProfile::query()->create($payload + [
                    'classification' => 'undetermined', 'registered_by' => auth()->id(), 'registered_at' => now(),
                    'creation_key_hash' => $keyHash, 'creation_payload_hash' => $digest,
                ]);
                AuditTrail::record('visitor.created', $visitor, [], ['classification' => 'undetermined']);

                return [$visitor, true];
            });
        } catch (UniqueConstraintViolationException $error) {
            $visitor = $lookup->first();
            if (!$visitor) {
                throw $error;
            }
            return $this->replay($visitor, $digest);
        }
    }

    private function replay(VisitorProfile $visitor, string $digest): array
    {
        abort_unless($visitor->registered_by == auth()->id() &&
            hash_equals((string) $visitor->creation_payload_hash, $digest), 409,
            'The registration key was already used for another request.');

        return [$visitor, false];
    }

    public function update(int $id, array $data): void
    {
        DB::transaction(function () use ($id, $data): void {
            $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($id);
            abort_if($visitor->archived_at !== null, 409, 'Restore the visitor before editing.');
            $fields = array_keys($data);
            foreach (['contact_email', 'contact_number'] as $field) {
                if (array_key_exists($field, $data)) {
                    $data[$field.'_overridden'] = true;
                }
            }
            $visitor->fill($data);
            if ($visitor->isDirty()) {
                $visitor->save();
                AuditTrail::record('visitor.details_updated', $visitor, [], ['fields' => $fields]);
            }
        });
    }

    public function setArchived(int $id, bool $archive, string $reason): void
    {
        DB::transaction(function () use ($id, $archive, $reason): void {
            $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($id);
            abort_if($archive === ($visitor->archived_at !== null), 409, 'The visitor is already in the requested state.');
            abort_if($archive && $visitor->openEnrollment()->exists(), 409, 'Withdraw or close the open enrollment before archiving.');
            $visitor->update([
                'archived_at' => $archive ? now() : null, 'archived_by' => $archive ? auth()->id() : null,
                'archive_reason' => $archive ? $reason : null,
            ]);
            DB::table('membership_process_history')->insert([
                'church_id' => $visitor->church_id, 'visitor_profile_id' => $visitor->id, 'actor_id' => auth()->id(),
                'event' => $archive ? 'visitor_archived' : 'visitor_restored', 'occurred_at' => now(), 'note' => $reason,
                'changes' => json_encode(['before' => ['archived' => !$archive], 'after' => ['archived' => $archive]], JSON_THROW_ON_ERROR),
            ]);
            AuditTrail::record($archive ? 'visitor.archived' : 'visitor.restored', $visitor,
                ['archived' => !$archive], ['archived' => $archive]);
        });
    }
}
