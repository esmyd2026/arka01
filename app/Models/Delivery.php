<?php

namespace App\Models;

use App\Services\Haversine;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Entrega (vertical Delivery, Fase 5) — entidad central, calco conceptual
 * de Ride/RideRequest combinados en una sola tabla. Ver
 * create_deliveries_table para el porqué de cada columna.
 *
 * A diferencia de Ride/RideRequest (que no tienen una máquina de estados
 * formal — ver el comentario en DeliveryLifecycle), acá SÍ se define
 * explícitamente qué transición es válida desde cada estado, porque una
 * entrega tiene más pasos encadenados y conviene que quede declarado en un
 * solo lugar en vez de repetido a mano en cada método de servicio.
 */
class Delivery extends Model
{
    use HasFactory;

    public const TRANSITIONS = [
        'created' => ['searching_courier', 'cancelled'],
        'searching_courier' => ['courier_assigned', 'cancelled'],
        // 'searching_courier' de vuelta (pedido explícito del usuario: "que
        // si fue asignado un pedido para él también pueda rechazar ese
        // pedido") — el motorizado puede soltar una entrega que ya aceptó
        // mientras todavía no recogió el paquete; después de eso ya es un
        // problema de entrega, no de asignación (ver DeliveryLifecycle::fail()).
        'courier_assigned' => ['to_pickup', 'cancelled', 'searching_courier'],
        'to_pickup' => ['arrived_pickup', 'cancelled', 'searching_courier'],
        'arrived_pickup' => ['picked_up', 'cancelled', 'searching_courier'],
        'picked_up' => ['in_transit', 'delivery_failed'],
        'in_transit' => ['arrived_destination', 'delivery_failed'],
        'arrived_destination' => ['delivered', 'delivery_failed'],
        'delivered' => [],
        'cancelled' => [],
        'delivery_failed' => [],
    ];

    /** Estados en los que todavía no se recogió el paquete — se puede cancelar. */
    public const CANCELLABLE_STATUSES = ['created', 'searching_courier', 'courier_assigned', 'to_pickup', 'arrived_pickup'];

    // Ocultos por defecto al serializar (Inertia pasa el modelo crudo en
    // varias pantallas) — pickup_code es solo de la cajera del negocio,
    // delivery_code es solo del destinatario; el motorizado nunca debe
    // verlos de antemano, los pide de palabra. Cada controller que SÍ
    // necesita mostrar uno lo revela a mano con makeVisible().
    protected $hidden = ['pickup_code', 'delivery_code'];

    protected $fillable = [
        'business_id',
        'business_branch_id',
        'created_by_user_id',
        'delivery_fleet_id',
        'delivery_cooperative_id',
        'dispatch_pool',
        'pool_exhausted_at',
        'courier_user_id',
        'offer_candidate_ids',
        'current_offer_expires_at',
        'origin_lat',
        'origin_lng',
        'origin_address',
        'origin_sector',
        'destination_lat',
        'destination_lng',
        'destination_address',
        'destination_sector',
        'recipient_name',
        'recipient_phone',
        'secondary_contact_name',
        'secondary_contact_phone',
        'package_description',
        'package_weight_kg',
        'distance_km',
        'rate_per_km_snapshot',
        'price',
        'base_price',
        'night_surcharge',
        'night_surcharge_percent',
        'is_night',
        'risk_surcharge',
        'risk_surcharge_percent',
        'risk_zone_name',
        'risk_zones_snapshot',
        'external_order_number',
        'order_total',
        'order_items',
        'order_payment_method',
        'cash_to_collect',
        'tip_amount',
        'cash_settled_at',
        'cash_settlement_requested_at',
        'notes',
        'status',
        'assigned_at',
        'to_pickup_at',
        'arrived_pickup_at',
        'picked_up_at',
        'in_transit_at',
        'arrived_destination_at',
        'delivered_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'failed_at',
        'failure_reason',
        'proof_photo_path',
        'proof_photo_mime',
        'proof_photo_original_size',
        'proof_photo_stored_size',
        'proof_photo_uploaded_at',
        'pickup_photo_path',
        'pickup_photo_mime',
        'pickup_photo_original_size',
        'pickup_photo_stored_size',
        'pickup_photo_uploaded_at',
        'is_return',
        'original_delivery_id',
        'payment_method',
    ];

    protected $casts = [
        'origin_lat' => 'decimal:7',
        'origin_lng' => 'decimal:7',
        'destination_lat' => 'decimal:7',
        'destination_lng' => 'decimal:7',
        'package_weight_kg' => 'decimal:2',
        'distance_km' => 'decimal:2',
        'rate_per_km_snapshot' => 'decimal:2',
        'price' => 'decimal:2',
        'base_price' => 'decimal:2',
        'night_surcharge' => 'decimal:2',
        'night_surcharge_percent' => 'integer',
        'is_night' => 'boolean',
        'risk_surcharge' => 'decimal:2',
        'risk_surcharge_percent' => 'integer',
        'risk_zones_snapshot' => 'array',
        'order_total' => 'decimal:2',
        'order_items' => 'array',
        'cash_to_collect' => 'decimal:2',
        'tip_amount' => 'decimal:2',
        'cash_settled_at' => 'datetime',
        'cash_settlement_requested_at' => 'datetime',
        'offer_candidate_ids' => 'array',
        'current_offer_expires_at' => 'datetime',
        'pool_exhausted_at' => 'datetime',
        'assigned_at' => 'datetime',
        'to_pickup_at' => 'datetime',
        'arrived_pickup_at' => 'datetime',
        'picked_up_at' => 'datetime',
        'in_transit_at' => 'datetime',
        'arrived_destination_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'failed_at' => 'datetime',
        'proof_photo_uploaded_at' => 'datetime',
        'proof_photo_original_size' => 'integer',
        'proof_photo_stored_size' => 'integer',
        'pickup_photo_uploaded_at' => 'datetime',
        'pickup_photo_original_size' => 'integer',
        'pickup_photo_stored_size' => 'integer',
        'is_return' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (Delivery $delivery) {
            $delivery->public_id ??= (string) Str::uuid();
            // Códigos de confirmación: pickup_code lo dicta el negocio al
            // llegar al local, delivery_code lo da el destinatario al
            // recibir el pedido. 4 dígitos (pedido explícito del usuario:
            // "limitando un poco ese código... puedes hacerlo solo de 4
            // dígitos"), verificado contra cualquier entrega todavía
            // abierta para que nunca haya dos códigos vigentes iguales al
            // mismo tiempo (ver generateUniqueConfirmationCode()) — y nunca
            // el mismo número entre pickup_code y delivery_code de esta
            // misma entrega.
            $delivery->pickup_code ??= self::generateUniqueConfirmationCode();
            $delivery->delivery_code ??= self::generateUniqueConfirmationCode($delivery->pickup_code);

            if ($delivery->distance_km === null) {
                $delivery->distance_km = Haversine::distanceKm(
                    (float) $delivery->origin_lat,
                    (float) $delivery->origin_lng,
                    (float) $delivery->destination_lat,
                    (float) $delivery->destination_lng,
                );
            }
        });

        // Mismo criterio que Ride::booted() con payment_proof_path: el
        // archivo en disco no se borra solo con la fila, las cascadas de
        // FK solo eliminan filas.
        static::deleted(function (Delivery $delivery) {
            if ($delivery->proof_photo_path) {
                Storage::disk('local')->delete($delivery->proof_photo_path);
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(BusinessBranch::class, 'business_branch_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function deliveryFleet(): BelongsTo
    {
        return $this->belongsTo(DeliveryFleet::class);
    }

    public function deliveryCooperative(): BelongsTo
    {
        return $this->belongsTo(DeliveryCooperative::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_user_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeliveryEvent::class)->orderBy('created_at');
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(DeliveryIncident::class);
    }

    /** Billetera de pagos Delivery — movimiento que esta entrega generó entre el motorizado y la plataforma, si lo hubo. */
    public function courierWalletEntry(): HasOne
    {
        return $this->hasOne(CourierWalletEntry::class);
    }

    /** Billetera de pagos Delivery — movimiento que esta entrega generó entre el negocio y la plataforma, si lo hubo. */
    public function businessWalletEntry(): HasOne
    {
        return $this->hasOne(BusinessWalletEntry::class);
    }

    /** Si esta entrega es una devolución, la original de la que viene. */
    public function originalDelivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class, 'original_delivery_id');
    }

    /** Si a esta entrega ya se le pidió una devolución, cuál es. */
    public function returnDelivery(): HasOne
    {
        return $this->hasOne(Delivery::class, 'original_delivery_id');
    }

    /** Calificación que el destinatario le dejó al motorizado, si ya la dejó. */
    public function rating(): HasOne
    {
        return $this->hasOne(DeliveryRating::class);
    }

    /** Solo se puede pedir una devolución una vez que la entrega terminó (bien o mal). */
    public function canRequestReturn(): bool
    {
        return ! $this->is_return
            && in_array($this->status, ['delivered', 'delivery_failed'], true)
            && $this->returnDelivery === null;
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /**
     * Desglose del precio en filas listas para mostrar/iterar (pedido
     * explícito del usuario: "una variable de recargo y abajo el concepto
     * de ese recargo... cuánto saldría el envío normal y abajo el recargo y
     * el total... tanto el cliente, la cooperativa, el motorizado y las
     * empresas" deben poder verlo) — un solo lugar para que
     * DeliveryResource, la API externa, el webhook y el link de seguimiento
     * armen exactamente la misma fila en vez de repetir la lógica cada uno.
     * Null en `base_price` (entregas creadas antes de este desglose, Fase
     * 9) hace que todo el resto salga vacío/null — no hay con qué desglosar
     * un precio que nunca se guardó por partes.
     *
     * @return array{base_price: ?float, night_surcharge: float, night_surcharge_percent: int, is_night: bool, risk_surcharge: float, risk_surcharge_percent: int, risk_zone_name: ?string, total_price: ?float, surcharges: array<int, array{concept: string, percent: int, amount: float}>}
     */
    public function priceBreakdown(): array
    {
        $surcharges = [];

        if ($this->is_night && (float) $this->night_surcharge > 0) {
            $surcharges[] = [
                'concept' => 'Recargo nocturno',
                'percent' => (int) $this->night_surcharge_percent,
                'amount' => (float) $this->night_surcharge,
            ];
        }

        if ((float) $this->risk_surcharge > 0) {
            $surcharges[] = [
                'concept' => $this->risk_zone_name ?? 'Zona de riesgo',
                'percent' => (int) $this->risk_surcharge_percent,
                'amount' => (float) $this->risk_surcharge,
            ];
        }

        return [
            'base_price' => $this->base_price !== null ? (float) $this->base_price : null,
            'night_surcharge' => (float) ($this->night_surcharge ?? 0),
            'night_surcharge_percent' => (int) ($this->night_surcharge_percent ?? 0),
            'is_night' => (bool) $this->is_night,
            'risk_surcharge' => (float) ($this->risk_surcharge ?? 0),
            'risk_surcharge_percent' => (int) ($this->risk_surcharge_percent ?? 0),
            'risk_zone_name' => (float) ($this->risk_surcharge ?? 0) > 0 ? $this->risk_zone_name : null,
            'total_price' => $this->price !== null ? (float) $this->price : null,
            'surcharges' => $surcharges,
        ];
    }

    /**
     * Zonas que matchearon al crearse esta entrega, listas para dibujar en
     * FleetMap (pedido explícito del usuario: "colocar en el seguimiento si
     * está dentro de una zona de riesgo en el mapa, poner ese trazado") —
     * mismo esquema de color que ya usa DeliveryController::create() para
     * el mapa de "Nueva entrega" (rojo/naranja/ámbar según `risk_level`).
     *
     * @return array<int, array{id: string, polygon: array, color: string}>
     */
    public function riskZonesForMap(): array
    {
        return collect($this->risk_zones_snapshot ?? [])->map(fn (array $zone) => [
            'id' => "zone-{$zone['id']}",
            'polygon' => $zone['polygon'],
            'color' => match ($zone['risk_level'] ?? null) {
                'high' => '#ef4444',
                'medium' => '#f97316',
                default => '#fbbf24',
            },
        ])->values()->all();
    }

    /**
     * 4 dígitos (1000-9999, nunca con un cero inicial que confunda al
     * dictarlo de palabra), reintentando mientras ese número ya esté en uso
     * por el pickup_code o el delivery_code de otra entrega todavía
     * abierta — una vez que una entrega se cierra, su código deja de
     * contar y puede reutilizarse sin problema. `$excluding` evita que
     * delivery_code salga igual al pickup_code recién generado para la
     * misma entrega.
     */
    private static function generateUniqueConfirmationCode(?string $excluding = null): string
    {
        do {
            $code = (string) random_int(1000, 9999);
        } while ($code === $excluding || self::confirmationCodeIsTaken($code));

        return $code;
    }

    /** Separado del generador para poder probarlo sin depender del azar. */
    private static function confirmationCodeIsTaken(string $code): bool
    {
        return self::query()
            ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
            ->where(fn ($query) => $query->where('pickup_code', $code)->orWhere('delivery_code', $code))
            ->exists();
    }

    /**
     * Corrige entregas abiertas que se quedaron con un código del largo
     * viejo (6 dígitos, de antes de reducirlo a 4) — pedido explícito del
     * usuario ("los códigos ahora son de 4 y no coinciden con la demo de
     * los motorizados"): `booted()::creating()` solo genera el código al
     * CREAR la entrega, así que ninguna fila ya existente se corrige sola
     * con el cambio de validación. Pensado para correrse una sola vez por
     * SSH (`php artisan tinker --execute="App\Models\Delivery::resyncStaleConfirmationCodes();"`)
     * tanto en datos semilla como en cualquier entrega real afectada — es
     * seguro repetirlo, una entrega ya con código de 4 dígitos no se toca.
     * Nunca toca entregas cerradas (su código ya no sirve para nada).
     */
    public static function resyncStaleConfirmationCodes(): int
    {
        $fixed = 0;

        self::query()
            ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
            ->get()
            ->each(function (self $delivery) use (&$fixed) {
                $changed = false;

                if (strlen((string) $delivery->pickup_code) !== 4) {
                    $delivery->pickup_code = self::generateUniqueConfirmationCode();
                    $changed = true;
                }
                if (strlen((string) $delivery->delivery_code) !== 4) {
                    $delivery->delivery_code = self::generateUniqueConfirmationCode($delivery->pickup_code);
                    $changed = true;
                }

                if ($changed) {
                    $delivery->save();
                    $fixed++;
                }
            });

        return $fixed;
    }

    public function isCancellable(): bool
    {
        return in_array($this->status, self::CANCELLABLE_STATUSES, true);
    }
}
