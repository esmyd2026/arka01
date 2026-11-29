<?php

namespace App\Http\Controllers;

use App\Services\Delivery\CourierSearch;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Directorio público de motorizados (vertical Delivery) — pedido explícito
 * del usuario: "buscar en una lista pública de motorizados, los que tienen
 * mayor puntuación, mayor cantidad de envíos". Calco simplificado de
 * DriverDirectoryController::index() (lado pasajeros, variante `browse()`
 * sin mapa): acá no hace falta ubicación en vivo, es una lista ordenable.
 */
class CourierDirectoryController extends Controller
{
    public function __construct(private readonly CourierSearch $courierSearch) {}

    public function index(Request $request): Response
    {
        $validated = $request->validate([
            'sort' => ['nullable', 'string', 'in:trust,deliveries'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $business = $request->user()->business()->first();

        return Inertia::render('Directory/Couriers', [
            'couriers' => $this->courierSearch->browse(
                $request->user(),
                $validated['sort'] ?? 'trust',
                (int) ($validated['page'] ?? 1),
            ),
            'sort' => $validated['sort'] ?? 'trust',
            // Solo un negocio aprobado puede invitar directo desde acá —
            // cualquier otra cuenta ve la lista, sin el botón de invitar.
            'canInvite' => $business?->status === 'approved',
        ]);
    }
}
