<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AttendanceIdentity extends Model
{
    use BelongsToChurch;

    protected $guarded = ['id', 'church_id'];

    public function member(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class, 'member_id');
    }

    public function visitorProfile(): BelongsTo
    {
        return $this->belongsTo(VisitorProfile::class, 'visitor_profile_id');
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(AttendanceCredential::class);
    }

    public function activeCredential(): HasOne
    {
        return $this->hasOne(AttendanceCredential::class)->whereNull('revoked_at');
    }

    public function latestCredential(): HasOne
    {
        return $this->hasOne(AttendanceCredential::class)->latestOfMany();
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }
}
