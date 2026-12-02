<?php

namespace App\Models;

use App\Models\Concerns\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;

class AttendanceMonitoringPeriod extends Model
{
    use BelongsToChurch;

    protected $fillable = ['certified_by', 'starts_on', 'ends_before', 'reason'];
}
