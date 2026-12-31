<?php

namespace App\Jobs;

use App\Models\Delivery;
use App\Services\SystemEventLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Pedido explícito del usuario: que la dirección de una entrega sea más
 * descriptiva para el motorizado — "si va a Mapasingue, que diga
 * Mapasingue" — en vez de solo la dirección cruda (que muchas veces viene
 * vacía o poco clara, sobre todo cuando la entrega la crea un integrador
 * externo sin Google Places de por medio, ver Api\External\DeliveryController).
 * Se dispara SOLO cuando el origen/destino quedó sin sector al crear la
 * entrega (AddressAutocomplete.vue ya intenta sacarlo de Google Places
 * primero, gratis, en la misma respuesta — ver su comentario); esto es el
 * respaldo vía OpenStreetMap Nominatim, mismo criterio gratis que
 * App\Jobs\ResolveRegistrationNeighborhood. Va en cola y no bloquea la
 * creación: es un dato que ayuda al motorizado a ubicarse, nunca algo de lo
 * que dependa el flujo de despacho.
 *
 * Necesita un worker de verdad corriendo (`php artisan queue:work`), mismo
 * criterio que App\Jobs\ExpireRideOffer.
 */
class ResolveDeliverySector implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $deliveryId,
        public readonly string $column,
        public readonly float $lat,
        public readonly float $lng,
    ) {}

    public function handle(): void
    {
        try {
            // User-Agent identificable: la política de uso de Nominatim lo
            // exige (https://operations.osmfoundation.org/policies/nominatim/),
            // sin esto puede bloquear las peticiones.
            $response = Http::withHeaders(['User-Agent' => 'Arka01/1.0 (contacto@arka01.com)'])
                ->timeout(5)
                ->get('https://nominatim.openstreetmap.org/reverse', [
                    'format' => 'jsonv2',
                    'lat' => $this->lat,
                    'lon' => $this->lng,
                    'zoom' => 16,
                    'addressdetails' => 1,
                ]);

            if (! $response->successful()) {
                SystemEventLogger::log(
                    eventType: 'reverse_geocode_failed',
                    module: 'delivery',
                    message: 'No se pudo resolver el sector de la entrega (Nominatim respondió con error).',
                    context: ['status' => $response->status(), 'delivery_id' => $this->deliveryId, 'column' => $this->column],
                );

                return;
            }

            $address = $response->json('address', []);
            $sector = $address['suburb']
                ?? $address['neighbourhood']
                ?? $address['quarter']
                ?? $address['city_district']
                ?? null;

            // Solo si sigue sin resolver: entre que se encoló el job y que
            // corrió, nadie más pudo haberlo llenado, pero igual es la
            // misma garantía barata que ya usa ResolveRegistrationNeighborhood
            // — nunca pisa un dato que ya esté puesto.
            if ($sector) {
                Delivery::whereKey($this->deliveryId)->whereNull($this->column)->update([$this->column => $sector]);
            }
        } catch (\Throwable $e) {
            SystemEventLogger::log(
                eventType: 'reverse_geocode_failed',
                module: 'delivery',
                message: 'No se pudo resolver el sector de la entrega.',
                context: ['error' => $e->getMessage(), 'delivery_id' => $this->deliveryId, 'column' => $this->column],
            );
        }
    }
}
