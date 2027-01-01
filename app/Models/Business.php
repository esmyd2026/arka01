<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Negocio de la vertical Delivery (documento de producto, Fase 3 "Core
 * Delivery") — cuenta organizacional exclusiva, calco de App\Models\Cooperative
 * (misma estructura de aprobación admin, mismo criterio de forzar
 * users.role al crear/borrar). El negocio conserva su marca, su venta y su
 * cliente; Arka01 solo resuelve la logística de entrega.
 */
class Business extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'delivery_cooperative_id',
        'auto_reassign_courier',
        'offer_timeout_seconds',
        'name',
        'legal_name',
        'tax_id',
        'phone',
        'email',
        'logo_path',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'suspended_at' => 'datetime',
        'delivery_payout_enabled_at' => 'datetime',
        'auto_reassign_courier' => 'boolean',
        'offer_timeout_seconds' => 'integer',
    ];

    protected $appends = ['logo_url'];

    protected static function booted(): void
    {
        static::creating(function (Business $business) {
            $business->public_id ??= (string) Str::uuid();
        });

        static::created(fn (Business $business) => User::whereKey($business->user_id)->update(['role' => 'negocio']));

        // Mismo criterio que Cooperative::booted(): al borrar el negocio, el
        // usuario vuelve al rol que le corresponda según sus otras
        // capacidades — nunca se queda con 'negocio' colgado.
        static::deleted(function (Business $business) {
            $user = User::find($business->user_id);
            if ($user) {
                $user->forceFill(['role' => $user->is_admin ? 'admin' : ($user->isDriver() ? 'conductor' : 'cliente')])->save();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function branches(): HasMany
    {
        return $this->hasMany(BusinessBranch::class);
    }

    public function activeBranches(): HasMany
    {
        return $this->branches()->where('is_active', true);
    }

    public function deliveryFleets(): HasMany
    {
        return $this->hasMany(DeliveryFleet::class);
    }

    /**
     * Cooperativa elegida como proveedor externo de motorizados, alternativa
     * a tener flota propia (ver App\Services\Delivery\DeliveryCooperativeDirectoryFinder).
     * Nullable: por defecto no hay ninguna elegida.
     */
    public function deliveryCooperative(): BelongsTo
    {
        return $this->belongsTo(DeliveryCooperative::class);
    }

    /**
     * Mismo chequeo que ya hacía DeliveryDispatchAdvancer::expandSearch()
     * al pedir 'pool' => 'cooperative' — se extrae acá para que la API
     * externa pueda validarlo ANTES de crear la entrega o cotizar (pedido
     * explícito del usuario: "dispatch_pool: cooperative"), sin duplicar el
     * mensaje en cada controlador que lo necesite.
     */
    public function requireDeliveryCooperative(string $errorKey = 'dispatch_pool'): DeliveryCooperative
    {
        $this->loadMissing('deliveryCooperative');

        if (! $this->deliveryCooperative) {
            throw ValidationException::withMessages([
                $errorKey => 'Todavía no configuró una cooperativa de respaldo (ver /negocio/cooperativa-delivery).',
            ]);
        }

        return $this->deliveryCooperative;
    }

    /**
     * V1 sin multi-flota todavía (simplificación explícita del plan): un
     * solo negocio tiene una sola flota, creada la primera vez que hace
     * falta (al entrar a su panel o al recibir la primera invitación/
     * solicitud) — evita que dos puntos distintos del código (BusinessDeliveryFleetController::index/invite)
     * repitan el mismo "firstOrCreate".
     */
    public function primaryDeliveryFleet(): DeliveryFleet
    {
        return $this->deliveryFleets()->orderBy('id')->first()
            ?? $this->deliveryFleets()->create(['name' => 'Mi flota']);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /**
     * Pedido explícito del usuario: que el negocio pueda armar sus propias
     * zonas de riesgo — ver App\Services\Delivery\DeliveryZoneResolver,
     * tienen prioridad sobre las globales del admin al cotizar.
     */
    public function deliveryZones(): HasMany
    {
        return $this->hasMany(DeliveryZone::class);
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(BusinessApiKey::class);
    }

    public function webhookEndpoints(): HasMany
    {
        return $this->hasMany(BusinessWebhookEndpoint::class);
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved' && $this->suspended_at === null;
    }

    /**
     * Billetera de pagos Delivery — si está activo, la plataforma le paga
     * al motorizado en cada entrega y este negocio le queda debiendo a
     * ELLA (liquidación semanal/mensual), en vez de pagarle directo. Es un
     * fiado real, por eso solo el admin lo activa a mano (ver
     * Admin\BusinessController::enablePayout()).
     */
    public function hasPlatformPayout(): bool
    {
        return $this->delivery_payout_enabled_at !== null;
    }

    /**
     * Segundos que tiene un motorizado para responder una oferta puntual
     * antes de que pase al siguiente candidato (ver
     * DeliveryDispatchAdvancer::offerTo()) — pedido explícito del usuario:
     * "el negocio pueda colocar el tiempo de vencimiento... o simplemente
     * no colocarle tiempo". `0` en la columna es el sentinel de "sin
     * límite" (nunca NULL, para no confundirlo con "todavía no se
     * configuró") — acá se traduce a `null` para que el resto del código
     * razone en términos de Dart/PHP normales ("sin vencimiento" = null),
     * en vez de acordarse del 0 mágico en cada lugar que lo usa.
     */
    public function offerTimeoutSeconds(): ?int
    {
        return $this->offer_timeout_seconds > 0 ? $this->offer_timeout_seconds : null;
    }

    public function walletEntries(): HasMany
    {
        return $this->hasMany(BusinessWalletEntry::class);
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }
}
