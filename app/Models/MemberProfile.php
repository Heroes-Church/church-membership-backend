<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Concerns\BelongsToChurch;

class MemberProfile extends Model
{

    use BelongsToChurch, HasFactory;
    
    protected $table = 'members';

    protected static function booted(): void
    {
        static::creating(function (self $member): void {
            $member->member_status_id ??= MemberStatus::query()->firstOrCreate(
                ['church_id' => $member->church_id, 'code' => 'unclassified'],
                ['name' => 'Unclassified']
            )->id;
        });
    }

    // Preserve the phone_number field used by registration and profile requests.
    public function getPhoneNumberAttribute(): ?string
    {
        return $this->contact_number;
    }

    public function setPhoneNumberAttribute(?string $value): void
    {
        $this->attributes['contact_number'] = $value;
    }

    protected $fillable = [
        'user_id',
        'first_name',
        'middle_name',
        'last_name',
        'date_of_birth',
        'phone_number',
        'gender',
        'province',
        'city_municipality',
        'barangay',
        'street_address',
        'email',
        'zip_code',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'archived_at' => 'datetime',
            'restored_at' => 'datetime',
        ];
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function restoredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restored_by');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function familyGroup(): BelongsTo
    {
        return $this->belongsTo(FamilyGroup::class);
    }

    public function membershipStatus(): BelongsTo
    {
        return $this->belongsTo(MemberStatus::class, 'member_status_id');
    }

    public function attendanceIdentity(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(AttendanceIdentity::class, 'member_id');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'member_id');
    }

    public function ministryParticipations(): HasMany
    {
        return $this->hasMany(MinistryMember::class, 'member_id');
    }

    public function ministryInterests(): HasMany
    {
        return $this->hasMany(MinistryInterest::class, 'member_id');
    }
}
