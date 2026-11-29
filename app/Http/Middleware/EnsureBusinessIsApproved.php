<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mismo criterio que EnsureCooperativeIsApproved: un negocio recién
 * registrado (status='pending') no puede operar (crear flota, cotizar,
 * despachar entregas) hasta que un admin lo apruebe — solo puede completar
 * su propio perfil. Se aplica a todo el grupo `business` MENOS las rutas de
 * perfil (ver routes/web.php).
 */
class EnsureBusinessIsApproved
{
    public function handle(Request $request, Closure $next): Response
    {
        $business = $request->user()?->business;

        if ($business && ! $business->isApproved()) {
            return redirect()->route('business.profile.edit')
                ->with('status', 'Complete su perfil — un administrador debe aprobarlo antes de que pueda operar.');
        }

        return $next($request);
    }
}
