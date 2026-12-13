<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Services\Delivery\DeliveryDispatchAdvancer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Asignación manual, desde el panel de la cooperativa, de una entrega de su
 * pool a uno de sus propios motorizados — calco recortado de
 * CooperativeRideAssignmentController (pasajeros): acá no hace falta
 * reconstruir la cola de candidatos ni el cronómetro, eso ya lo resuelve
 * DeliveryDispatchAdvancer::offerToSpecificCourier(), que no se toca.
 */
class DeliveryCooperativeAssignmentController extends Controller
{
    public function assign(Request $request, Delivery $delivery): RedirectResponse
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();
        abort_unless($delivery->delivery_cooperative_id === $cooperative->id, 403);

        $validated = $request->validate([
            'courier_user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $isActiveMember = $cooperative->activeMemberships()
            ->where('courier_user_id', $validated['courier_user_id'])
            ->exists();

        if (! $isActiveMember) {
            throw ValidationException::withMessages([
                'courier_user_id' => 'Seleccione un motorizado activo de su cooperativa.',
            ]);
        }

        DeliveryDispatchAdvancer::offerToSpecificCourier($delivery, (int) $validated['courier_user_id']);

        return back()->with('status', 'Entrega asignada. El motorizado debe aceptarla antes de que venza la oferta.');
    }
}
