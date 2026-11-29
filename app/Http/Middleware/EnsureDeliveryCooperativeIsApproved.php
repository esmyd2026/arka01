<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mismo criterio que EnsureBusinessIsApproved/EnsureCooperativeIsApproved:
 * una cooperativa de motorizados recién registrada (status='pending') no
 * puede operar (vincular couriers) hasta que un admin la apruebe — solo
 * puede completar su propio perfil.
 */
class EnsureDeliveryCooperativeIsApproved
{
    public function handle(Request $request, Closure $next): Response
    {
        $cooperative = $request->user()?->deliveryCooperative;

        if ($cooperative && ! $cooperative->isApproved()) {
            return redirect()->route('delivery-cooperative.profile.edit')
                ->with('status', 'Complete su perfil — un administrador debe aprobarlo antes de que pueda operar.');
        }

        return $next($request);
    }
}
