<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CommunityGroup extends Model
{
    use BelongsToChurch;

    protected $table = 'community_groups';

    protected $fillable = [
        'name',
        'description',
        'schedule',
        'area',
        'leader_member_id',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function leader(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class, 'leader_member_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(CommunityGroupMember::class, 'community_group_id');
    }

    public function activeMemberships(): HasMany
    {
        return $this->hasMany(CommunityGroupMember::class, 'community_group_id')->whereNull('left_at');
    }

    public function joinRequests(): HasMany
    {
        return $this->hasMany(CommunityGroupJoinRequest::class, 'community_group_id');
    }

    public function pendingJoinRequests(): HasMany
    {
        return $this->hasMany(CommunityGroupJoinRequest::class, 'community_group_id')->where('status', 'pending');
    }
}
