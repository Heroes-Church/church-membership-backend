<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;

class MemberFollowUpAttempt extends Model
{
    use BelongsToChurch;

    protected $fillable = ['contacted_by', 'contact_method', 'attempted_at', 'outcome', 'notes'];

    protected function casts(): array
    {
        return ['attempted_at' => 'datetime'];
    }
}
