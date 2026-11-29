<?php

namespace App\Http\Controllers;

use App\Models\CourierProfile;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Services\Delivery\DeliveryFleetInvitationManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Flota de confianza de un negocio (vertical Delivery) — calco recortado
 * de FleetController: una sola flota por negocio en V1 (sin multi-flota
 * todavía, simplificación explícita del plan), sin buscador de nombre —
 * se invita por el código de invitación del motorizado (mismo dato que ya
 * usa Referral/Show.vue del lado de pasajeros).
 */
class BusinessDeliveryFleetController extends Controller
{
    public function __construct(private readonly DeliveryFleetInvitationManager $invitationManager) {}

    public function index(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();

        $fleet = $business->primaryDeliveryFleet();

        $fleet->load([
            'activeMembers.courier.courierProfile',
            'invitations' => fn ($query) => $query->where('status', 'pending')->with('courier'),
        ]);

        return Inertia::render('Business/Fleet/Index', [
            'fleet' => $fleet,
            'payoutEnabled' => $business->hasPlatformPayout(),
        ]);
    }

    public function invite(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();

        $validated = $request->validate([
            'invite_code' => ['required', 'string'],
            'message' => ['nullable', 'string', 'max:255'],
        ]);

        $courierProfile = CourierProfile::query()->where('invite_code', $validated['invite_code'])->first();

        if (! $courierProfile) {
            throw ValidationException::withMessages(['invite_code' => 'No encontramos ningún motorizado con ese código.']);
        }

        $fleet = $business->primaryDeliveryFleet();

        $this->invitationManager->invite($fleet, $courierProfile->user_id, $request->user()->id, 'business', $validated['message'] ?? null);

        return back()->with('status', 'Invitación enviada.');
    }

    /**
     * Billetera de pagos Delivery — cuánto le paga este negocio a los
     * motorizados de su flota por km (nunca CourierProfile.rate_per_km,
     * que es solo lo que el motorizado declara). Solo tiene efecto real
     * si el admin activó el pago periódico para este negocio — ver
     * App\Services\Delivery\DeliveryLifecycle::recordWalletEntries().
     */
    public function updatePayRate(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();

        $validated = $request->validate([
            'courier_pay_rate_per_km' => ['nullable', 'numeric', 'min:0'],
        ]);

        $business->primaryDeliveryFleet()->update(['courier_pay_rate_per_km' => $validated['courier_pay_rate_per_km']]);

        return back()->with('status', 'Tarifa de pago actualizada.');
    }

    public function removeMember(Request $request, DeliveryFleetMember $member): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($member->deliveryFleet->business_id === $business->id, 403);

        $member->update(['left_at' => now(), 'left_reason' => 'removed_by_business', 'removed_by' => $request->user()->id]);

        return back()->with('status', 'Motorizado removido de la flota.');
    }

    public function cancelInvitation(DeliveryFleetInvitation $invitation): RedirectResponse
    {
        $this->authorize('cancel', $invitation);
        $this->invitationManager->cancel($invitation);

        return back()->with('status', 'Invitación cancelada.');
    }

    /**
     * El negocio responde a una solicitud que INICIÓ el motorizado
     * (`initiated_by = 'courier'`) — misma ability 'respond' que usa
     * CourierFleetController del otro lado, DeliveryFleetInvitation::
     * respondingPartyId() ya resuelve que acá el que responde es el dueño
     * del negocio.
     */
    public function acceptJoinRequest(DeliveryFleetInvitation $invitation): RedirectResponse
    {
        $this->authorize('respond', $invitation);
        $this->invitationManager->accept($invitation);

        return back()->with('status', 'Motorizado agregado a la flota.');
    }

    public function rejectJoinRequest(DeliveryFleetInvitation $invitation): RedirectResponse
    {
        $this->authorize('respond', $invitation);
        $this->invitationManager->reject($invitation);

        return back()->with('status', 'Solicitud rechazada.');
    }
}
