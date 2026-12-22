<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Services\Delivery\DeliveryCooperativeMembershipManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lado del motorizado sobre sus cooperativas, para la app Flutter — calco
 * de App\Http\Controllers\CourierCooperativeController (web), JSON en vez
 * de Inertia.
 */
class CourierCooperativeController extends Controller
{
    public function __construct(private readonly DeliveryCooperativeMembershipManager $membershipManager) {}

    public function index(Request $request): JsonResponse
    {
        $courierId = $request->user()->id;

        $activeMemberships = DeliveryCooperativeMembership::query()
            ->where('courier_user_id', $courierId)
            ->where('status', 'accepted')
            ->whereNull('ended_at')
            ->with('deliveryCooperative')
            ->get();

        // Cuántas entregas completó para CADA cooperativa — pedido
        // explícito del usuario: "que vea también asimismo los reportes".
        // `delivery_cooperative_id` sí se guarda desde que el negocio
        // amplía la búsqueda a una cooperativa (ver
        // DeliveryDispatchAdvancer::expandSearch()) — el comentario viejo
        // de esta clase decía que no existía ese dato, ya no es así.
        $deliveryCounts = Delivery::query()
            ->where('courier_user_id', $courierId)
            ->where('status', 'delivered')
            ->whereIn('delivery_cooperative_id', $activeMemberships->pluck('delivery_cooperative_id'))
            ->selectRaw('delivery_cooperative_id, count(*) as total')
            ->groupBy('delivery_cooperative_id')
            ->pluck('total', 'delivery_cooperative_id');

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
            'active_memberships' => $activeMemberships->map(fn (DeliveryCooperativeMembership $membership) => [
                'id' => $membership->id,
                'cooperative_name' => $membership->deliveryCooperative->name,
                // Pedido explícito del usuario: "un motorizado puede
                // pertenecer a varias cooperativas... si pone las de
                // una, le va a llegar solo las de una".
                'requests_disabled' => $membership->requests_disabled,
                'deliveries_count' => $deliveryCounts->get($membership->delivery_cooperative_id, 0),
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

    public function toggleRequests(Request $request, DeliveryCooperativeMembership $membership): JsonResponse
    {
        $this->membershipManager->toggleRequests($membership, $request->user());

        return response()->json(['message' => 'Actualizado.']);
    }
}
