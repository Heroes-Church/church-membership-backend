<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;

class MembershipWorkflowRevision extends Model
{
    use BelongsToChurch;

    protected $fillable = [
        'label', 'version', 'allows_pause', 'allows_withdrawal',
        'active', 'approved_at', 'approved_by', 'approval_reference',
    ];

    protected $hidden = ['active_church_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'approved_at' => 'datetime', 'version' => 'integer'];
    }
}
