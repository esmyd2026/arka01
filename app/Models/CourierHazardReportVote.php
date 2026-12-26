<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un voto (confirm/dismiss) de un motorizado sobre un
 * App\Models\CourierHazardReport — ver esa migración y
 * App\Services\Delivery\CourierHazardReportRegistrar.
 */
class CourierHazardReportVote extends Model
{
    protected $fillable = [
        'courier_hazard_report_id',
        'courier_user_id',
        'vote',
    ];

    public function report(): BelongsTo
    {
        return $this->belongsTo(CourierHazardReport::class, 'courier_hazard_report_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_user_id');
    }
}
