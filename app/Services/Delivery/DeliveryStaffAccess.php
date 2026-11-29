<?php

namespace App\Services\Delivery;

use Illuminate\Support\Str;

/**
 * Qué parte del panel administrativo le corresponde a la coordinación de
 * Delivery (pedido explícito del usuario: "roles para coordinación de esto de
 * delivery").
 *
 * Un coordinador es personal de Arka01 que opera la vertical completa —todas
 * las entregas, de todos los negocios— pero no el resto del panel: ni planes,
 * ni tarifas de pasajeros, ni cuentas, ni contenido público.
 *
 * Esta clase es la ÚNICA fuente de verdad de esa frontera, y la usan tres
 * lugares que tienen que coincidir siempre:
 *   1. App\Http\Middleware\EnsureUserIsAdmin, para dejarlo entrar.
 *   2. App\Http\Middleware\HandleInertiaRequests, que se la pasa al front.
 *   3. resources/js/Utils/adminNav.js, que recorta el menú lateral — sin eso
 *      vería enlaces que le devuelven 403 al tocarlos.
 *
 * Se eligió una lista por nombre de ruta en vez de mover las rutas de Delivery
 * a su propio grupo: están repartidas a lo largo del archivo de rutas y
 * reordenarlas para esto arriesgaba romper rutas que no tienen que ver.
 */
class DeliveryStaffAccess
{
    /**
     * Prefijos de nombre de ruta que puede usar la coordinación. Todo lo que
     * no esté acá queda solo para administradores.
     *
     * Incluye negocios y motorizados porque coordinar la operación implica
     * aprobar y suspender a quien entrega, y ver la ficha del negocio que pide
     * — no solo mirar la lista de entregas.
     */
    public const ROUTE_PREFIXES = [
        'admin.deliveries.',            // entregas de todos los negocios
        'admin.couriers.',              // alta, aprobación y suspensión de motorizados
        'admin.businesses.',            // negocios: ficha, aprobación y pago periódico
        'admin.delivery-cooperatives.', // cooperativas de motorizados
        'admin.delivery-pricing.',      // tarifas por país y por negocio
        'admin.delivery-zones.',        // zonas de riesgo
        'admin.delivery-wallets.',      // billeteras y liquidación
    ];

    /**
     * Claves de los grupos de `adminNav.js` visibles para la coordinación. El
     * menú del panel se arma por grupos, no por ruta, así que el recorte del
     * front necesita esta lista además de la de arriba.
     */
    public const NAV_GROUPS = ['delivery'];

    public static function allows(?string $routeName): bool
    {
        if ($routeName === null) {
            return false;
        }

        return Str::startsWith($routeName, self::ROUTE_PREFIXES);
    }
}
