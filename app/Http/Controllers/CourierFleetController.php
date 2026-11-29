<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Services\Delivery\DeliveryFleetInvitationManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lado del motorizado en la flota de un negocio — calco recortado de
 * DriverInvitationController. Sin buscador de negocios por nombre todavía
 * (simplificación explícita del plan): el motorizado elige de la lista de
 * negocios aprobados para pedir unirse.
 */
class CourierFleetController extends Controller
{
    public function __construct(private readonly DeliveryFleetInvitationManager $invitationManager) {}

    public function index(Request $request): Response
    {
        $courierId = $request->user()->id;

        return Inertia::render('Courier/Fleets', [
            'pendingInvitations' => DeliveryFleetInvitation::query()
                ->where('courier_user_id', $courierId)
                ->where('status', 'pending')
                ->with('deliveryFleet.business')
                ->get(),
            'activeMemberships' => DeliveryFleetMember::query()
                ->where('courier_user_id', $courierId)
                ->whereNull('left_at')
                ->with('deliveryFleet.business')
                ->get(),
            'approvedBusinesses' => Business::query()
                ->where('status', 'approved')
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function requestToJoin(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'message' => ['nullable', 'string', 'max:255'],
        ]);

        $this->invitationManager->requestToJoin($request->user(), (int) $validated['business_id'], $validated['message'] ?? null);

        return back()->with('status', 'Solicitud enviada — le llega apenas el negocio entre.');
    }

    public function accept(DeliveryFleetInvitation $invitation): RedirectResponse
    {
        $this->authorize('respond', $invitation);
        $this->invitationManager->accept($invitation);

        return back()->with('status', 'Se unió a la flota.');
    }

    public function reject(DeliveryFleetInvitation $invitation): RedirectResponse
    {
        $this->authorize('respond', $invitation);
        $this->invitationManager->reject($invitation);

        return back()->with('status', 'Invitación rechazada.');
    }

    public function leave(Request $request, DeliveryFleetMember $member): RedirectResponse
    {
        $this->invitationManager->leave($member, $request->user());

        return back()->with('status', 'Salió de la flota.');
    }

    public function toggleRequests(Request $request, DeliveryFleetMember $member): RedirectResponse
    {
        $this->invitationManager->toggleRequests($member, $request->user());

        return back();
    }
}
