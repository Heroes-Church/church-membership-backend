<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceSession extends Model
{
    use BelongsToChurch;

    protected $hidden = ['public_checkin_token_hash', 'encrypted_public_checkin_token'];

    protected static function booted(): void
    {
        static::creating(function (self $session): void {
            if ($session->service_id === null) {
                $session->service_id = Service::query()->where('church_id', $session->church_id)
                    ->where('name', 'General service')->orderBy('id')->firstOrFail()->id;
            }
        });
    }

    protected $fillable = [
        'service_id',
        'title',
        'session_type',
        'congregation',
        'venue',
        'status',
        'started_at',
        'ended_at',
        'started_by',
        'ended_by',
        'recurring_schedule_id',
        'service_date',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'service_date' => 'date:Y-m-d',
        ];
    }

    public function records(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    public function recurringSchedule(): BelongsTo
    {
        return $this->belongsTo(RecurringAttendanceSchedule::class, 'recurring_schedule_id');
    }
}