<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MemberFollowUp extends Model
{
    use BelongsToChurch;

    public const OPEN_STATUSES = ['pending', 'in_progress', 'contacted', 'unable_to_contact'];

    protected $fillable = [
        'member_id', 'assigned_to', 'created_by', 'triggered_at', 'last_attended_at',
        'window_starts_on', 'window_ends_before', 'due_at', 'status', 'outcome',
        'referred_at', 'referred_by', 'referral_reason', 'resolved_at', 'resolved_by',
    ];

    protected $hidden = ['open_member_id'];

    protected function casts(): array
    {
        return [
            'triggered_at' => 'datetime', 'last_attended_at' => 'datetime', 'due_at' => 'datetime',
            'referred_at' => 'datetime', 'resolved_at' => 'datetime', 'assigned_to' => 'integer',
        ];
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(MemberFollowUpAttempt::class);
    }

    public function member(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(MemberProfile::class, 'member_id');
    }
}
