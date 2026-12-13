<?php

namespace App\Http\Controllers;

use App\Models\CourierProfile;
use App\Models\DeliveryCooperativeMembership;
use App\Services\Auth\SessionRevoker;
use App\Services\Delivery\DeliveryCooperativeMembershipManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lado de la cooperativa sobre sus couriers (vertical Delivery, Fase 4) —
 * calco recortado de BusinessDeliveryFleetController, mismo criterio de
 * invitar por código en vez de buscador de nombre.
 */
class DeliveryCooperativeCourierController extends Controller
{
    public function __construct(private readonly DeliveryCooperativeMembershipManager $membershipManager) {}

    public function index(Request $request): Response
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();

        $memberships = $cooperative->memberships()
            ->whereIn('status', ['pending', 'accepted', 'suspended'])
            ->with('courier.courierProfile')
            ->latest()
            ->get();

        return Inertia::render('DeliveryCooperative/Couriers', [
            'cooperative' => $cooperative,
            'memberships' => $memberships,
        ]);
    }

    public function invite(Request $request): RedirectResponse
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();
        abort_unless($cooperative->isApproved(), 403, 'La cooperativa debe estar aprobada para vincular couriers.');

        $validated = $request->validate(['invite_code' => ['required', 'string']]);

        $courierProfile = CourierProfile::query()->where('invite_code', $validated['invite_code'])->first();

        if (! $courierProfile) {
            throw ValidationException::withMessages(['invite_code' => 'No encontramos ningún motorizado con ese código.']);
        }

        $this->membershipManager->invite($cooperative, $courierProfile->user_id, $request->user()->id);

        return back()->with('status', 'Invitación enviada.');
    }

    public function acceptJoinRequest(DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->authorize('respond', $membership);
        $this->membershipManager->accept($membership);

        return back()->with('status', 'Motorizado agregado a la cooperativa.');
    }

    public function rejectJoinRequest(DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->authorize('respond', $membership);
        $this->membershipManager->reject($membership);

        return back()->with('status', 'Solicitud rechazada.');
    }

    public function cancelInvitation(DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->authorize('cancel', $membership);
        $this->membershipManager->cancel($membership);

        return back()->with('status', 'Invitación cancelada.');
    }

    public function suspend(DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->authorize('manage', $membership);
        $this->membershipManager->suspend($membership);

        return back()->with('status', 'Motorizado suspendido dentro de la cooperativa.');
    }

    public function reactivate(DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->authorize('manage', $membership);
        $this->membershipManager->reactivate($membership);

        return back()->with('status', 'Motorizado reactivado.');
    }

    public function remove(DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->authorize('manage', $membership);
        $this->membershipManager->remove($membership);

        return back()->with('status', 'Motorizado retirado de la cooperativa.');
    }

    /**
     * Pedido explícito del usuario: resolver "ya tiene una sesión activa en
     * otro dispositivo" para sus propios motorizados, sin tener que pedirle
     * esto al admin — mismo criterio de autorización que suspend()/remove()
     * (solo sobre un miembro de ESTA cooperativa). Ver App\Services\Auth\SessionRevoker.
     */
    public function revokeSessions(DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $this->authorize('manage', $membership);
        SessionRevoker::revokeAllFor($membership->courier);

        return back()->with('status', 'Se cerraron las sesiones activas de ese motorizado. Ya puede volver a iniciar sesión.');
    }
}
