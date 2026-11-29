<?php

namespace App\Models;

use App\Services\Haversine;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Perfil de motorizado (vertical Delivery) — ver migración
 * create_courier_profiles_table para el porqué completo de ser una tabla
 * propia, sin tocar driver_profiles.
 */
class CourierProfile extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'vehicle_type',
        'vehicle_plate',
        'cargo_capacity_kg',
        'rate_per_km',
        'minimum_fare',
        'accepts_cash',
        'accepts_transfer',
        'max_request_distance_km',
        'identity_document_path',
        'license_photo_path',
        'vehicle_registration_path',
        // Mismo criterio que DriverProfile (no el de Cooperative/Business):
        // estos son operativos, se tocan desde CourierLocationController y
        // Admin\CourierController con update() normal, no forceFill().
        'is_available',
        'is_public',
        'current_lat',
        'current_lng',
        'location_updated_at',
        'verification_status',
        'verification_rejection_reason',
        'verified_at',
        'verified_by',
    ];

    protected $casts = [
        'cargo_capacity_kg' => 'decimal:2',
        'rate_per_km' => 'decimal:2',
        'minimum_fare' => 'decimal:2',
        'accepts_cash' => 'boolean',
        'accepts_transfer' => 'boolean',
        'is_available' => 'boolean',
        'is_public' => 'boolean',
        'current_lat' => 'decimal:7',
        'current_lng' => 'decimal:7',
        'location_updated_at' => 'datetime',
        'max_request_distance_km' => 'integer',
        'verified_at' => 'datetime',
        'suspended_at' => 'datetime',
        'deactivated_at' => 'datetime',
    ];

    public static function vehicleTypes(): array
    {
        return [
            'moto' => 'Moto',
            'bici' => 'Bicicleta',
            'auto' => 'Auto',
            'a_pie' => 'A pie',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CourierProfile $profile) {
            $profile->invite_code ??= Str::upper(Str::random(8));
        });

        // A propósito NO toca users.role: ser courier es una capacidad
        // compatible con cliente o conductor, decisión ya confirmada por
        // el usuario — comparar con Business::booted()/Cooperative::booted().
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function maskedPlate(): ?string
    {
        if (blank($this->vehicle_plate)) {
            return null;
        }

        return mb_substr($this->vehicle_plate, 0, 1).'xxx'.mb_substr($this->vehicle_plate, -2);
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    public function isStale(): bool
    {
        return $this->location_updated_at === null
            || $this->location_updated_at->lt(now()->subMinutes((int) SiteSetting::current()->driver_stale_after_minutes));
    }

    /**
     * Sin ventana de WhatsApp todavía para delivery (no entra en este
     * plan) — a diferencia de DriverProfile::isReachable(), no hay excepción.
     */
    public function isReachable(): bool
    {
        return ! $this->isStale();
    }

    /**
     * Pedido explícito del usuario: "que las personas no puedan ver
     * conductores a mas de 50 km... y menos de otros paises" — mismo
     * criterio exacto que DriverProfile::isWithinRangeOf(), pero contra el
     * tope PROPIO de delivery (site_settings.max_delivery_request_distance_km),
     * no el de pasajeros.
     */
    public function isWithinRangeOf(float $originLat, float $originLng): bool
    {
        if ($this->current_lat === null || $this->current_lng === null) {
            return true;
        }

        $distanceKm = Haversine::distanceKm($originLat, $originLng, (float) $this->current_lat, (float) $this->current_lng);

        $platformMaxKm = (int) SiteSetting::current()->max_delivery_request_distance_km;
        $effectiveMaxKm = $this->max_request_distance_km !== null
            ? min($this->max_request_distance_km, $platformMaxKm)
            : $platformMaxKm;

        return $distanceKm <= $effectiveMaxKm;
    }
}
