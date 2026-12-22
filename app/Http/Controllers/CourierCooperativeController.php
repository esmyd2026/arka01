<?php

namespace App\Http\Controllers;

use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Services\Delivery\DeliveryCooperativeMembershipManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lado del motorizado sobre las cooperativas (vertical Delivery, Fase 4) —
 * calco recortado de CourierFleetController.
 */
class CourierCooperativeController extends Controller
{
    public function __construct(private readonly DeliveryCooperativeMembershipManager $membershipManager) {}

    public function index(Request $request): Response
    {
        $courierId = $request->user()->id;

        return Inertia::render('Courier/Cooperatives', [
            'pendingInvitations' => DeliveryCooperativeMembership::query()
                ->where('courier_user_id', $courierId)
                ->where('status', 'pending')
                ->with('deliveryCooperative')
                ->get(),
            'activeMemberships' => DeliveryCooperativeMembership::query()
                ->where('courier_user_id', $courierId)
                ->where('status', 'accepted')
                ->whereNull('ended_at')
                ->with('deliveryCooperative')
                ->get(),
            'approvedCooperatives' => DeliveryCooperative::query()
                ->where('status', 'approved')
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function requestToJoin(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'delivery_cooperative_id' => ['required', 'integer', 'exists:delivery_cooperatives,id'],
        ]);

        $this->membershipManager->requestToJoin($request->user(), (int) $validated['delivery_cooperative_id']);

        return back()->with('status', 'Solicitud enviada — le llega apenas la cooperativa entre.');
    }

    public function accept(DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->authorize('respond', $membership);
        $this->membershipManager->accept($membership);

        return back()->with('status', 'Se unió a la cooperativa.');
    }

    public function reject(DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->authorize('respond', $membership);
        $this->membershipManager->reject($membership);

        return back()->with('status', 'Invitación rechazada.');
    }

    public function leave(Request $request, DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->membershipManager->leave($membership, $request->user());

        return back()->with('status', 'Salió de la cooperativa.');
    }

    public function toggleRequests(Request $request, DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->membershipManager->toggleRequests($membership, $request->user());

        return back();
    }
}
