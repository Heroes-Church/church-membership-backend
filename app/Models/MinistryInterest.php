<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MinistryInterest extends Model
{
    use BelongsToChurch, HasFactory;

    public const STATUSES = ['pending', 'accepted', 'declined', 'withdrawn'];

    protected $table = 'member_interests';
    protected $attributes = ['status' => 'pending'];

    protected $fillable = ['ministry_id', 'member_id', 'status', 'expressed_at'];

    protected function casts(): array
    {
        return ['expressed_at' => 'date'];
    }

    public function ministry(): BelongsTo
    {
        return $this->belongsTo(Ministry::class);
    }

    public function memberProfile(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class, 'member_id');
    }
}
