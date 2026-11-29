<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sucursal de un negocio (punto de recogida propio) — ver migración
 * create_business_branches_table para el porqué completo.
 */
class BusinessBranch extends Model
{
    protected $fillable = [
        'business_id',
        'name',
        'address',
        'lat',
        'lng',
        'city_id',
        'sector_id',
        'contact_name',
        'contact_phone',
        'is_active',
    ];

    protected $casts = [
        'lat' => 'decimal:7',
        'lng' => 'decimal:7',
        'is_active' => 'boolean',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }
}
