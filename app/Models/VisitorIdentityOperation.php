<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;

class VisitorIdentityOperation extends Model
{
    use BelongsToChurch;

    protected $guarded = ['id', 'church_id'];
    protected $hidden = ['challenge_digest', 'challenge_expires_at', 'attempts'];

    protected function casts(): array
    {
        return [
            'consented_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
            'expires_at' => 'datetime',
            'challenge_expires_at' => 'datetime',
        ];
    }
}
