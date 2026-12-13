<?php

namespace App\Models;

use App\Services\Haversine;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Cooperativa de motorizados (vertical Delivery, Fase 4) — cuenta
 * organizacional exclusiva, calco recortado de App\Models\Cooperative. Ver
 * la migración create_delivery_cooperatives_table para el porqué de cada
 * simplificación frente a la cooperativa de pasajeros.
 */
class DeliveryCooperative extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'legal_name',
        'tax_id',
        'main_address',
        'city_id',
        'phone',
        'email',
        'logo_path',
        'stand_lat',
        'stand_lng',
        'max_request_distance_km',
        'rate_per_km',
        'courier_pay_rate_per_km',
    ];

    protected $casts = [
        'stand_lat' => 'decimal:7',
        'stand_lng' => 'decimal:7',
        'max_request_distance_km' => 'integer',
        'rate_per_km' => 'decimal:2',
        'courier_pay_rate_per_km' => 'decimal:2',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'suspended_at' => 'datetime',
    ];

    protected $appends = ['logo_url'];

    protected static function booted(): void
    {
        static::creating(function (DeliveryCooperative $cooperative) {
            $cooperative->public_id ??= (string) Str::uuid();
        });

        static::created(fn (DeliveryCooperative $cooperative) => User::whereKey($cooperative->user_id)->update(['role' => 'cooperativa_delivery']));

        static::deleted(function (DeliveryCooperative $cooperative) {
            $user = User::find($cooperative->user_id);
            if ($user) {
                $user->forceFill(['role' => $user->is_admin ? 'admin' : ($user->isDriver() ? 'conductor' : 'cliente')])->save();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(DeliveryCooperativeMembership::class);
    }

    public function activeMemberships(): HasMany
    {
        return $this->memberships()->where('status', 'accepted')->whereNull('ended_at');
    }

    /** Negocios que la eligieron como proveedor externo de motorizados. */
    public function businesses(): HasMany
    {
        return $this->hasMany(Business::class);
    }

    /** Entregas cuyo pool de despacho es esta cooperativa (ver DeliveryDispatchAdvancer::expandSearch()). */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /**
     * Mismo criterio que Cooperative::isWithinRangeOf(), medido desde el
     * "stand" de la cooperativa de motorizados.
     */
    public function isWithinRangeOf(float $originLat, float $originLng): bool
    {
        if ($this->max_request_distance_km === null || $this->stand_lat === null || $this->stand_lng === null) {
            return true;
        }

        $distanceKm = Haversine::distanceKm($originLat, $originLng, (float) $this->stand_lat, (float) $this->stand_lng);

        return $distanceKm <= $this->max_request_distance_km;
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved' && $this->suspended_at === null;
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }
}
