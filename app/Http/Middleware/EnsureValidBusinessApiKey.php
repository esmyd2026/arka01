<?php

namespace App\Http\Middleware;

use App\Models\BusinessApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autenticación de la API externa de Delivery (negocios B2B, no usuarios de
 * la app) — header `X-Api-Key`, nunca Sanctum: un negocio externo no tiene
 * sesión ni cuenta de app móvil, solo una key propia (ver
 * App\Models\BusinessApiKey). Deja el `Business` resuelto en los atributos
 * del request para que los controladores de Api\External lo usen en vez de
 * `$request->user()->business()`.
 */
class EnsureValidBusinessApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainTextKey = (string) $request->header('X-Api-Key', '');

        if ($plainTextKey === '') {
            abort(401, 'Falta el header X-Api-Key.');
        }

        $apiKey = BusinessApiKey::findValidByPlainTextKey($plainTextKey);

        if (! $apiKey) {
            abort(401, 'API key inválida o revocada.');
        }

        $business = $apiKey->business;

        if (! $business->isApproved()) {
            abort(403, 'El negocio todavía no está aprobado para operar.');
        }

        $apiKey->forceFill(['last_used_at' => now()])->save();

        $request->attributes->set('business', $business);
        $request->attributes->set('businessApiKey', $apiKey);

        return $next($request);
    }
}
