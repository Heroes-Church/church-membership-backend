<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MembershipProcessEnrollment extends Model
{
    use BelongsToChurch;

    protected $fillable = [
        'visitor_profile_id', 'revision_id', 'current_stage_id', 'status', 'enrolled_by', 'assigned_to',
        'enrolled_at', 'willingness_event_id', 'closed_at', 'referred_at',
    ];

    protected $hidden = ['open_visitor_id'];

    protected function casts(): array
    {
        return ['enrolled_at' => 'datetime', 'closed_at' => 'datetime', 'referred_at' => 'datetime'];
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(VisitorProfile::class, 'visitor_profile_id');
    }
}
