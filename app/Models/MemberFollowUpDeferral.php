<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;

class MemberFollowUpDeferral extends Model
{
    use BelongsToChurch;

    protected $fillable = ['member_id', 'recorded_by', 'kind', 'reason', 'review_on'];
}
