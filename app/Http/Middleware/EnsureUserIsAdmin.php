<?php

namespace App\Http\Middleware;

use App\Services\Delivery\DeliveryStaffAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puerta de entrada al panel admin (activación de suscripciones y métricas,
 * sección 9.5-C): solo usuarios con is_admin, cualquier otro recibe 403 en
 * vez de una redirección confusa a otro lado.
 *
 * Única excepción: la coordinación de Delivery (pedido explícito del usuario,
 * `users.is_delivery_coordinator`). Entra por este mismo panel pero SOLO a las
 * rutas de la vertical — la frontera exacta está en
 * App\Services\Delivery\DeliveryStaffAccess, no acá, porque el menú del front
 * tiene que recortarse con esa misma lista.
 */
class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isAdmin()) {
            return $next($request);
        }

        if ($user?->isDeliveryCoordinator() && DeliveryStaffAccess::allows($request->route()?->getName())) {
            return $next($request);
        }

        abort(403);
    }
}
