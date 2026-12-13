<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Calificación del motorizado por el destinatario (vertical Delivery) —
 * calco recortado de App\Models\Review (pasajeros), sin user_id: quien
 * califica no tiene cuenta, llega por el link público firmado de
 * seguimiento (ver PublicDeliveryTrackingController::rate()).
 */
class DeliveryRating extends Model
{
    use HasFactory;

    protected $fillable = [
        'delivery_id',
        'rating',
        'comment',
    ];

    protected $casts = [
        'rating' => 'integer',
    ];

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }
}
