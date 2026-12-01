<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Services\Delivery\DeliveryCooperativeMembershipManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lado del motorizado sobre sus cooperativas, para la app Flutter — calco
 * de App\Http\Controllers\CourierCooperativeController (web), JSON en vez
 * de Inertia. Sin `deliveries_count` (a diferencia de CourierFleetController):
 * una entrega no guarda a qué cooperativa pertenece, solo a qué flota — ser
 * parte de una cooperativa da ELEGIBILIDAD sobre varios negocios a la vez,
 * no una relación 1 a 1 que se pueda contar.
 */
class CourierCooperativeController extends Controller
{
    public function __construct(private readonly DeliveryCooperativeMembershipManager $membershipManager) {}

    public function index(Request $request): JsonResponse
    {
        $courierId = $request->user()->id;

        return response()->json([
            'pending_invitations' => DeliveryCooperativeMembership::query()
                ->where('courier_user_id', $courierId)
                ->where('status', 'pending')
                ->with('deliveryCooperative')
                ->get()
                ->map(fn (DeliveryCooperativeMembership $membership) => [
                    'id' => $membership->id,
                    'cooperative_name' => $membership->deliveryCooperative->name,
                ]),
            'active_memberships' => DeliveryCooperativeMembership::query()
                ->where('courier_user_id', $courierId)
                ->where('status', 'accepted')
                ->whereNull('ended_at')
                ->with('deliveryCooperative')
                ->get()
                ->map(fn (DeliveryCooperativeMembership $membership) => [
                    'id' => $membership->id,
                    'cooperative_name' => $membership->deliveryCooperative->name,
                ]),
            'approved_cooperatives' => DeliveryCooperative::query()
                ->where('status', 'approved')
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function requestToJoin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'delivery_cooperative_id' => ['required', 'integer', 'exists:delivery_cooperatives,id'],
        ]);

        $this->membershipManager->requestToJoin($request->user(), (int) $validated['delivery_cooperative_id']);

        return response()->json(['message' => 'Solicitud enviada.']);
    }

    public function accept(Request $request, DeliveryCooperativeMembership $membership): JsonResponse
    {
        $this->authorize('respond', $membership);
        $this->membershipManager->accept($membership);

        return response()->json(['message' => 'Se unió a la cooperativa.']);
    }

    public function reject(Request $request, DeliveryCooperativeMembership $membership): JsonResponse
    {
        $this->authorize('respond', $membership);
        $this->membershipManager->reject($membership);

        return response()->json(['message' => 'Invitación rechazada.']);
    }

    public function leave(Request $request, DeliveryCooperativeMembership $membership): JsonResponse
    {
        $this->membershipManager->leave($membership, $request->user());

        return response()->json(['message' => 'Salió de la cooperativa.']);
    }
}
