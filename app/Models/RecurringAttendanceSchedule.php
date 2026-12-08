<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecurringAttendanceSchedule extends Model
{
    use BelongsToChurch;

    protected $fillable = [
        'title',
        'congregation',
        'service_time',
        'day_of_week',
        'link_token_hash',
        'encrypted_link_token',
        'is_active',
        'created_by',
    ];

    protected $hidden = ['link_token_hash', 'encrypted_link_token'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected function serviceTime(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => $value === null ? null : substr($value, 0, 5));
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class, 'recurring_schedule_id');
    }
}
