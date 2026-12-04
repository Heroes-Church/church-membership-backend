<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class VisitorProfile extends Model
{
    use BelongsToChurch;

    public const CLASSIFICATIONS = ['undetermined', 'visiting_guest', 'newcomer'];

    protected $fillable = [
        'user_id', 'registered_at', 'classification', 'classified_by', 'classified_at', 'willingness_event_id',
        'name', 'contact_email', 'contact_number', 'registered_by', 'archived_at', 'archived_by',
        'archive_reason', 'creation_key_hash', 'creation_payload_hash',
        'contact_email_overridden', 'contact_number_overridden',
    ];

    protected $hidden = ['creation_key_hash', 'creation_payload_hash', 'archive_reason'];

    protected function casts(): array
    {
        return ['registered_at' => 'datetime', 'classified_at' => 'datetime', 'archived_at' => 'datetime'];
    }

    public function displayName(): ?string
    {
        return $this->name ?? $this->user?->name;
    }

    public function contactEmail(): ?string
    {
        return $this->contact_email_overridden ? $this->contact_email : ($this->contact_email ?? $this->user?->email);
    }

    public function contactNumber(): ?string
    {
        return $this->contact_number_overridden ? $this->contact_number :
            ($this->contact_number ?? $this->user?->memberProfile?->phone_number);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function openEnrollment(): HasOne
    {
        return $this->hasOne(MembershipProcessEnrollment::class)->whereNull('closed_at');
    }

    public function attendanceIdentity(): HasOne
    {
        return $this->hasOne(AttendanceIdentity::class, 'visitor_profile_id');
    }

    public static function recordRegistration(User $user, mixed $registeredAt): self
    {
        return static::query()->firstOrCreate(
            ['user_id' => $user->id],
            ['registered_at' => $registeredAt, 'classification' => 'undetermined'],
        );
    }
}
