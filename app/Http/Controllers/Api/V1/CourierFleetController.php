<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Services\Delivery\DeliveryFleetInvitationManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lado del motorizado sobre sus flotas, para la app Flutter — calco de
 * App\Http\Controllers\CourierFleetController (web), devolviendo JSON en
 * vez de Inertia. Pedido explícito del usuario: "la app no tiene un módulo
 * que diga de quién es parte, de qué flota, cuántas solicitudes ha tenido
 * de ese negocio" — eso último (`deliveries_count`) no existe ni en la
 * versión web, es nuevo acá.
 */
class CourierFleetController extends Controller
{
    public function __construct(private readonly DeliveryFleetInvitationManager $invitationManager) {}

    public function index(Request $request): JsonResponse
    {
        $courierId = $request->user()->id;

        $activeMemberships = DeliveryFleetMember::query()
            ->where('courier_user_id', $courierId)
            ->whereNull('left_at')
            ->with('deliveryFleet.business')
            ->get();

        // Cuántas entregas completó para CADA negocio — pedido explícito
        // del usuario. Se puede calcular limpio para flota (delivery_fleet_id
        // va directo en la entrega); para cooperativa no hay un id
        // equivalente guardado (ver CourierCooperativeController), por eso
        // ese dato solo aparece acá.
        $deliveryCounts = Delivery::query()
            ->where('courier_user_id', $courierId)
            ->where('status', 'delivered')
            ->whereIn('delivery_fleet_id', $activeMemberships->pluck('delivery_fleet_id'))
            ->selectRaw('delivery_fleet_id, count(*) as total')
            ->groupBy('delivery_fleet_id')
            ->pluck('total', 'delivery_fleet_id');

        return response()->json([
            'pending_invitations' => DeliveryFleetInvitation::query()
                ->where('courier_user_id', $courierId)
                ->where('status', 'pending')
                ->with('deliveryFleet.business')
                ->get()
                ->map(fn (DeliveryFleetInvitation $invitation) => [
                    'id' => $invitation->id,
                    'business_name' => $invitation->deliveryFleet->business->name,
                    'message' => $invitation->message,
                ]),
            'active_memberships' => $activeMemberships->map(fn (DeliveryFleetMember $member) => [
                'id' => $member->id,
                'business_name' => $member->deliveryFleet->business->name,
                'requests_disabled' => $member->requests_disabled,
                'deliveries_count' => $deliveryCounts->get($member->delivery_fleet_id, 0),
            ]),
            'approved_businesses' => Business::query()
                ->where('status', 'approved')
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function requestToJoin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'message' => ['nullable', 'string', 'max:255'],
        ]);

        $this->invitationManager->requestToJoin($request->user(), (int) $validated['business_id'], $validated['message'] ?? null);

        return response()->json(['message' => 'Solicitud enviada.']);
    }

    public function accept(Request $request, DeliveryFleetInvitation $invitation): JsonResponse
    {
        $this->authorize('respond', $invitation);
        $this->invitationManager->accept($invitation);

        return response()->json(['message' => 'Se unió a la flota.']);
    }

    public function reject(Request $request, DeliveryFleetInvitation $invitation): JsonResponse
    {
        $this->authorize('respond', $invitation);
        $this->invitationManager->reject($invitation);

        return response()->json(['message' => 'Invitación rechazada.']);
    }

    public function leave(Request $request, DeliveryFleetMember $member): JsonResponse
    {
        $this->invitationManager->leave($member, $request->user());

        return response()->json(['message' => 'Salió de la flota.']);
    }

    public function toggleRequests(Request $request, DeliveryFleetMember $member): JsonResponse
    {
        $this->invitationManager->toggleRequests($member, $request->user());

        return response()->json(['message' => 'Actualizado.']);
    }
}
