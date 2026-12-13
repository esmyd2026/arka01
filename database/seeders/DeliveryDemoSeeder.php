<?php

namespace Database\Seeders;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Models\DeliveryFleet;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Services\Delivery\DeliveryLifecycle;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Cuentas y datos mínimos para probar la vertical Delivery de punta a punta
 * (pedido explícito del usuario: "roles para coordinación... para hacer
 * pruebas en producción... crees un seeder y poder probar").
 *
 * Pensado para poder correrse EN PRODUCCIÓN sin romper nada:
 *  - Es idempotente: todo se busca por un identificador estable antes de
 *    crearse. Correrlo diez veces deja el mismo resultado que correrlo una.
 *  - No borra ni modifica nada que ya exista: si una cuenta demo ya está, se
 *    reutiliza tal cual (ni siquiera se le pisa la contraseña, por si alguien
 *    la cambió).
 *  - No toca cuentas reales: solo opera sobre los correos y teléfonos
 *    reservados que están declarados acá abajo.
 *  - Todo queda marcado como demo (correo @demo.arka01.test y el prefijo
 *    [DEMO] en las entregas), así se puede identificar y limpiar después.
 *
 * Qué deja listo:
 *  1. Una cuenta de COORDINACIÓN de Delivery (el rol nuevo).
 *  2. Un MOTORIZADO aprobado y disponible, para entrar a la app Flutter.
 *  3. Un NEGOCIO aprobado con su flota, con ese motorizado adentro.
 *  4. Tres ENTREGAS en los estados que cubren el flujo completo.
 *
 * Las entregas son opcionales: `DELIVERY_DEMO_WITH_DELIVERIES=false` en el
 * `.env` siembra solo las cuentas. En una producción en marcha conviene
 * dejarlas fuera para no mezclar pedidos de prueba con los reales — las
 * cuentas por sí solas ya permiten probar el acceso de cada rol.
 *
 * Correrlo:  php artisan db:seed --class=DeliveryDemoSeeder
 */
class DeliveryDemoSeeder extends Seeder
{
    /** Contraseña de las cuentas demo (solo se usa al crearlas por primera vez). */
    private const DEMO_PASSWORD = 'arka01demo';

    /**
     * Identificadores reservados. El correo es la llave de búsqueda: es lo
     * único que no cambia aunque alguien edite el nombre o el teléfono desde
     * el panel.
     */
    private const ACCOUNTS = [
        'coordinator' => [
            'email' => 'coordinacion.delivery@demo.arka01.test',
            'name' => 'Coordinación Delivery',
            'last_name' => 'Demo',
            'phone' => '+593990000090',
        ],
        'courier' => [
            'email' => 'motorizado@demo.arka01.test',
            'name' => 'Motorizado',
            'last_name' => 'Demo',
            'phone' => '+593990000091',
        ],
        'business' => [
            'email' => 'negocio@demo.arka01.test',
            'name' => 'Negocio',
            'last_name' => 'Demo',
            'phone' => '+593990000092',
        ],
        'cooperative' => [
            'email' => 'cooperativa.delivery@demo.arka01.test',
            'name' => 'Cooperativa',
            'last_name' => 'Demo',
            'phone' => '+593990000093',
        ],
        'cooperative_courier' => [
            'email' => 'motorizado.cooperativa@demo.arka01.test',
            'name' => 'Motorizado Cooperativa',
            'last_name' => 'Demo',
            'phone' => '+593990000094',
        ],
    ];

    public function run(): void
    {
        $coordinator = $this->coordinator();
        $courier = $this->courier();
        [$business, $fleet] = $this->businessWithFleet($courier);
        [$cooperative, $cooperativeCourier] = $this->cooperativeWithCourier($business);

        $this->command?->info("Coordinación: {$coordinator->email} (rol: {$coordinator->role})");
        $this->command?->info("Motorizado:   {$courier->email} / {$courier->phone}");
        $this->command?->info("Negocio:      {$business->name} (flota #{$fleet->id})");
        $this->command?->info("Cooperativa:  {$cooperative->name} (motorizado {$cooperativeCourier->email})");
        $this->command?->info('Contraseña de todas: '.self::DEMO_PASSWORD);

        if (! $this->shouldSeedDeliveries()) {
            $this->command?->warn('Entregas de prueba omitidas (DELIVERY_DEMO_WITH_DELIVERIES=false).');

            return;
        }

        $this->deliveries($business, $fleet, $courier);
    }

    /** Cuenta de coordinación: el rol nuevo, sin perfil de pasajero ni conductor. */
    private function coordinator(): User
    {
        $user = $this->accountFor('coordinator');

        // Idempotente también en el rol: si la cuenta existía como algo más
        // (o si el booleano se agregó después), se corrige sin tocar el resto.
        if (! $user->is_delivery_coordinator) {
            $user->forceFill(['is_delivery_coordinator' => true])->save();
        }

        return $user->refresh();
    }

    /** Motorizado listo para operar: perfil aprobado, activo y disponible. */
    private function courier(): User
    {
        $user = $this->accountFor('courier');

        CourierProfile::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'vehicle_type' => 'moto',
                'vehicle_plate' => 'DEMO-01',
                'cargo_capacity_kg' => 15,
                'rate_per_km' => 0.30,
                'accepts_cash' => true,
                'accepts_transfer' => false,
                // Aprobado de entrada: el objetivo es poder probar el flujo, y
                // la cola de verificación ya se prueba con cuentas reales.
                'verification_status' => 'approved',
                'is_available' => true,
                'is_public' => true,
            ]
        );

        return $user->refresh();
    }

    /**
     * Negocio aprobado con su flota de motorizados, con el motorizado demo
     * adentro — sin esa membresía, la app no le muestra ninguna entrega (ver
     * Api\V1\CourierDeliveryController::index()).
     *
     * @return array{0: Business, 1: DeliveryFleet}
     */
    private function businessWithFleet(User $courier): array
    {
        $owner = $this->accountFor('business');

        $business = Business::query()->firstOrCreate(
            ['user_id' => $owner->id],
            [
                'name' => 'Panadería Demo Arka01',
                'legal_name' => 'Panadería Demo S.A.',
                'phone' => $owner->phone,
                'email' => $owner->email,
            ]
        );

        // `status` y las fechas de revisión no son fillable (se tocan desde
        // Admin\BusinessController con forceFill), así que acá va igual.
        if (! $business->isApproved()) {
            $business->forceFill([
                'status' => 'approved',
                'submitted_at' => $business->submitted_at ?? now(),
                'reviewed_at' => now(),
                'suspended_at' => null,
            ])->save();
        }

        $fleet = DeliveryFleet::query()->firstOrCreate(
            ['business_id' => $business->id],
            ['name' => 'Flota demo', 'courier_pay_rate_per_km' => 0.30]
        );

        $membership = DeliveryFleetMember::query()->firstOrCreate(
            ['delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->id],
            ['added_by' => $owner->id, 'joined_at' => now(), 'requests_disabled' => false]
        );

        // Si quedó dado de baja en una corrida anterior, vuelve a activarse:
        // de lo contrario el seeder "correría bien" pero la app seguiría vacía.
        if ($membership->left_at !== null) {
            $membership->forceFill(['left_at' => null, 'left_reason' => null, 'removed_by' => null])->save();
        }

        return [$business->refresh(), $fleet];
    }

    /**
     * Cooperativa de motorizados aprobada, elegida por el negocio demo como
     * proveedor de respaldo (ver App\Services\Delivery\DeliveryCooperativeDirectoryFinder),
     * con un motorizado propio activo en su roster — distinto del que está
     * en la flota del negocio, para que el panel de la cooperativa tenga
     * algo real que mostrar.
     *
     * @return array{0: DeliveryCooperative, 1: User}
     */
    private function cooperativeWithCourier(Business $business): array
    {
        $owner = $this->accountFor('cooperative');

        $cooperative = DeliveryCooperative::query()->firstOrCreate(
            ['user_id' => $owner->id],
            [
                'name' => 'Cooperativa Demo Arka01',
                'legal_name' => 'Cooperativa Demo S.A.',
                'phone' => $owner->phone,
                'email' => $owner->email,
                'rate_per_km' => 0.50,
                'courier_pay_rate_per_km' => 0.30,
            ]
        );

        if (! $cooperative->isApproved()) {
            $cooperative->forceFill([
                'status' => 'approved',
                'submitted_at' => $cooperative->submitted_at ?? now(),
                'reviewed_at' => now(),
                'suspended_at' => null,
            ])->save();
        }

        $courierOwner = $this->accountFor('cooperative_courier');

        CourierProfile::query()->firstOrCreate(
            ['user_id' => $courierOwner->id],
            [
                'vehicle_type' => 'moto',
                'vehicle_plate' => 'DEMO-02',
                'cargo_capacity_kg' => 15,
                'rate_per_km' => 0.30,
                'accepts_cash' => true,
                'accepts_transfer' => false,
                'verification_status' => 'approved',
                'is_available' => true,
                'is_public' => true,
                'current_lat' => -2.1750,
                'current_lng' => -79.8850,
                'location_updated_at' => now(),
            ]
        );

        DeliveryCooperativeMembership::query()->firstOrCreate(
            ['delivery_cooperative_id' => $cooperative->id, 'courier_user_id' => $courierOwner->id],
            ['invited_by_user_id' => $owner->id, 'status' => 'accepted', 'responded_at' => now()]
        );

        // El negocio demo la elige como respaldo — sin esto, expandir la
        // búsqueda a "cooperativa" desde su panel no encontraría ninguna.
        if ($business->delivery_cooperative_id !== $cooperative->id) {
            $business->update(['delivery_cooperative_id' => $cooperative->id]);
        }

        return [$cooperative->refresh(), $courierOwner->refresh()];
    }

    /**
     * Tres entregas que cubren el flujo del motorizado: una para reclamar, una
     * en curso y una lista para cerrar.
     *
     * Se crean con el servicio real (DeliveryLifecycle) y no insertando filas:
     * así las transiciones se validan igual que en producción y queda el
     * registro en `delivery_events`, que es lo que muestra el historial.
     */
    private function deliveries(Business $business, DeliveryFleet $fleet, User $courier): void
    {
        $owner = $business->user;
        $lifecycle = app(DeliveryLifecycle::class);

        $base = [
            'business_id' => $business->id,
            'delivery_fleet_id' => $fleet->id,
            'origin_lat' => -2.1710,
            'origin_lng' => -79.8296,
            'origin_address' => 'Panadería Demo Arka01, Durán',
            'rate_per_km_snapshot' => 0.50,
        ];

        $planned = [
            [
                'recipient_name' => '[DEMO] María Vélez',
                'recipient_phone' => '+593991112233',
                'destination_lat' => -2.1894,
                'destination_lng' => -79.8891,
                'destination_address' => 'Av. 9 de Octubre y Boyacá, Guayaquil',
                'package_description' => '[DEMO] Dos cajas de pan',
                'package_weight_kg' => 2.3,
                'distance_km' => 6.92,
                'price' => 3.80,
                'advance_to' => [],
            ],
            [
                'recipient_name' => '[DEMO] Jorge Pazmiño',
                'recipient_phone' => '+593994445566',
                'destination_lat' => -2.1450,
                'destination_lng' => -79.9000,
                'destination_address' => 'Urdesa Central, Víctor Emilio Estrada 512',
                'package_description' => '[DEMO] Torta de chocolate (frágil)',
                'package_weight_kg' => 1.2,
                'distance_km' => 4.10,
                'price' => 3.20,
                'advance_to' => ['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit'],
            ],
            [
                'recipient_name' => '[DEMO] Sofía Mendoza',
                'recipient_phone' => '+593987778899',
                'destination_lat' => -2.1600,
                'destination_lng' => -79.8750,
                'destination_address' => 'Alborada 5ta etapa, mz 512 villa 8',
                'package_description' => '[DEMO] Pedido completo: 6 panes, 2 colas',
                'package_weight_kg' => 3.0,
                'distance_km' => 5.40,
                'price' => 3.50,
                'advance_to' => ['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination'],
            ],
        ];

        foreach ($planned as $plan) {
            $steps = $plan['advance_to'];
            unset($plan['advance_to']);

            // La llave de idempotencia es el destinatario demo dentro de este
            // negocio: si ya existe una entrega suya sin cerrar, no se duplica.
            $exists = Delivery::query()
                ->where('business_id', $business->id)
                ->where('recipient_name', $plan['recipient_name'])
                ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
                ->exists();

            if ($exists) {
                $this->command?->line("Entrega demo ya existente: {$plan['recipient_name']}");

                continue;
            }

            $delivery = $lifecycle->create($base + $plan, $owner);
            $delivery->refresh();

            if ($steps === []) {
                continue;
            }

            if ($delivery->status === 'searching_courier') {
                $lifecycle->claim($delivery, $courier);
            }

            foreach ($steps as $step) {
                $fresh = $delivery->fresh();
                $code = match ($step) {
                    'picked_up' => $fresh->pickup_code,
                    'delivered' => $fresh->delivery_code,
                    default => null,
                };
                $lifecycle->advance($fresh, $step, $courier, null, null, $code);
            }
        }

        $this->command?->info('Entregas demo listas: una para reclamar, una en curso y una lista para entregar.');
    }

    /**
     * Busca o crea una de las cuentas reservadas. Nunca pisa los datos de una
     * cuenta existente: si alguien le cambió el nombre o la contraseña desde
     * el panel, se respeta.
     */
    private function accountFor(string $key): User
    {
        $data = self::ACCOUNTS[$key];

        return User::query()->firstOrCreate(
            ['email' => $data['email']],
            [
                'name' => $data['name'],
                'last_name' => $data['last_name'],
                'phone' => $data['phone'],
                'password' => Hash::make(self::DEMO_PASSWORD),
                // Ya verificados: el objetivo es entrar a probar, no ejercitar
                // el circuito de verificación por correo/WhatsApp.
                'email_verified_at' => now(),
                'phone_verified_at' => now(),
                'profile_name_completed_at' => now(),
            ]
        );
    }

    private function shouldSeedDeliveries(): bool
    {
        return filter_var(env('DELIVERY_DEMO_WITH_DELIVERIES', true), FILTER_VALIDATE_BOOLEAN);
    }
}
