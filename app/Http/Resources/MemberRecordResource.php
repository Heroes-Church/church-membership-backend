<?php

namespace App\Http\Resources;

use App\Models\MemberProfile;
use App\Services\MemberAttendanceMonitoring;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin MemberProfile */
class MemberRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $monitoring = $request->attributes->get(MemberAttendanceMonitoring::class);

        return [
            'id' => $this->id,
            'church_id' => $this->church_id,
            'user_id' => $this->user_id,
            'name' => $this->user?->name,
            'email' => $this->email ?? $this->user?->email,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'last_name' => $this->last_name,
            'date_of_birth' => $this->date_of_birth?->toDateString(),
            'phone_number' => $this->phone_number,
            'gender' => $this->gender,
            'province' => $this->province,
            'city_municipality' => $this->city_municipality,
            'barangay' => $this->barangay,
            'street_address' => $this->street_address,
            'zip_code' => $this->zip_code,
            'family_group_id' => $this->family_group_id,
            'family_group' => $this->whenLoaded('familyGroup', fn () => $this->familyGroup ? [
                'id' => $this->familyGroup->id,
                'name' => $this->familyGroup->name,
            ] : null),
            'archived_at' => $this->archived_at?->toISOString(),
            'archive_reason' => $this->archive_reason,
            'restored_at' => $this->restored_at?->toISOString(),
            'archived_by' => $this->whenLoaded('archivedBy', fn () => $this->archivedBy?->only(['id', 'name'])),
            'restored_by' => $this->whenLoaded('restoredBy', fn () => $this->restoredBy?->only(['id', 'name'])),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'membership_status' => $this->membershipStatus?->only(['code', 'name']),
            'date_joined' => $this->date_joined,
            'account_status' => $this->user_id === null ? 'no_linked_account' :
                ($this->archived_at === null ? 'active' : 'deactivated'),
            'attendance_identity_id' => $this->attendanceIdentity?->id,
            'digital_id_credential_id' => $this->attendanceIdentity?->activeCredential?->id,
            'digital_id_status' => $this->attendanceIdentity?->activeCredential
                ? 'active'
                : ($this->attendanceIdentity?->latestCredential ? 'revoked' : 'not_issued'),
            $this->mergeWhen($monitoring instanceof MemberAttendanceMonitoring, fn () => [
                'attendance_summary' => $monitoring->summary($this->resource),
                'follow_up_summary' => ['status' => $this->monitoring_case_status],
            ]),
        ];
    }
}
