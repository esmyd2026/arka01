<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reporte de un problema en una entrega — calco de App\Models\ExpressIncident,
 * ver create_delivery_incidents_table.
 */
class DeliveryIncident extends Model
{
    public const TYPES = ['paquete_danado', 'direccion_incorrecta', 'destinatario_no_responde', 'otro'];

    protected $fillable = [
        'delivery_id',
        'reported_by_user_id',
        'type',
        'description',
    ];

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }
}
