<?php

namespace App\Http\Resources;

use App\Models\MinistryMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MinistryRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ministry_id' => $this->ministry_id,
            'member' => $this->memberProfile?->only(['id', 'first_name', 'middle_name', 'last_name']),
            ...($this->resource instanceof MinistryMember ? [
                'role' => $this->role, 'joined_at' => $this->joined_at?->toDateString(),
                'left_at' => $this->left_at?->toDateString(),
            ] : [
                'status' => $this->status, 'expressed_at' => $this->expressed_at->toDateString(),
            ]),
        ];
    }
}
