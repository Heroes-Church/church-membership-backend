<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;

class AttendanceHeadcount extends Model
{
    use BelongsToChurch;

    protected $fillable = [
        'service_date',
        'service_key',
        'men',
        'women',
        'children',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'service_date' => 'date:Y-m-d',
            'men' => 'integer',
            'women' => 'integer',
            'children' => 'integer',
        ];
    }
}
