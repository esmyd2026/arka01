<?php

namespace App\Http\Controllers;

use App\Models\CourierProfile;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Services\Delivery\CourierRatingSummary;
use App\Services\Delivery\CourierSearch;
use App\Services\Delivery\DeliveryFleetInvitationManager;
use App\Services\Trust\CourierTrustIndexCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Flota de confianza de un negocio (vertical Delivery) — calco recortado
 * de FleetController: una sola flota por negocio en V1 (sin multi-flota
 * todavía, simplificación explícita del plan). El buscador por nombre/
 * código (ver CourierSearch) reemplaza el "solo por código exacto"
 * original — pedido explícito del usuario ("necesito que sea flexible").
 */
class BusinessDeliveryFleetController extends Controller
{
    public function __construct(
        private readonly DeliveryFleetInvitationManager $invitationManager,
        private readonly CourierSearch $courierSearch,
        private readonly CourierTrustIndexCalculator $trustIndex,
        private readonly CourierRatingSummary $ratingSummary,
    ) {}

    /**
     * Mismo contrato que FleetController::searchDrivers() (lado
     * pasajeros): q >= 2 caracteres, hasta 10 resultados, JSON para un
     * buscador en vivo.
     */
    public function searchCouriers(Request $request): \Illuminate\Http\JsonResponse
    {
        $business = $request->user()->business()->firstOrFail();
        $validated = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);

        $results = $this->courierSearch->search($business->primaryDeliveryFleet(), $validated['q'], $request->user());

        return response()->json(['couriers' => $results]);
    }

    public function index(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();

        $fleet = $business->primaryDeliveryFleet();

        $fleet->load([
            'activeMembers.courier.courierProfile',
            'invitations' => fn ($query) => $query->where('status', 'pending')->with('courier'),
        ]);

        // Pedido explícito del usuario: "la foto del conductor y los
        // indicadores también como hacemos en Arka de los conductores...
        // quiero igual con los motorizados" — mismo criterio que
        // FleetController::fleetDetails() (memberStats keyed por user_id).
        $courierUserIds = $fleet->activeMembers->pluck('courier_user_id');
        $ratings = $this->ratingSummary->forMany($courierUserIds->all());

        $courierStats = $fleet->activeMembers->mapWithKeys(function (DeliveryFleetMember $member) use ($ratings) {
            $rating = $ratings->get($member->courier_user_id, ['average' => 0.0, 'count' => 0]);

            return [$member->courier_user_id => [
                'trust' => $this->trustIndex->calculate($member->courier),
                'average_rating' => $rating['average'],
                'review_count' => $rating['count'],
            ]];
        });

        return Inertia::render('Business/Fleet/Index', [
            'fleet' => $fleet,
            'courierStats' => $courierStats,
            'payoutEnabled' => $business->hasPlatformPayout(),
            'autoReassignCourier' => $business->auto_reassign_courier,
            // Pedido explícito del usuario: "permite que el negocio pueda
            // colocar el tiempo de vencimiento de cada solicitud" — 0 es
            // el sentinel de "sin límite" (ver Business::offerTimeoutSeconds()),
            // se manda tal cual para que el <select> del frontend lo
            // reconozca como una opción más, no como "todavía sin configurar".
            'offerTimeoutSeconds' => $business->offer_timeout_seconds,
        ]);
    }

    /**
     * Pedido explícito del usuario: "que se pueda... asignar
     * automáticamente si [un motorizado] llega... pero yo lo puedo activar
     * o no" — ver DeliveryDispatchAdvancer::offerExhaustedDeliveriesTo().
     * Apagado por defecto, el negocio lo prende a propósito.
     */
    public function updateDispatchSettings(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();

        $validated = $request->validate(['auto_reassign_courier' => ['required', 'boolean']]);

        $business->update(['auto_reassign_courier' => $validated['auto_reassign_courier']]);

        return back()->with('status', $validated['auto_reassign_courier']
            ? 'Asignación automática activada: si se agota tu flota, se le ofrecerá a quien se conecte y sea elegible.'
            : 'Asignación automática desactivada.');
    }

    /**
     * Pedido explícito del usuario: "permite que el negocio pueda colocar
     * el tiempo de vencimiento de cada solicitud que se le envía a un
     * motorizado... o simplemente no colocarle tiempo" — ver
     * DeliveryDispatchAdvancer::offerTo(), que lee este valor en cada
     * oferta nueva (no afecta a las que ya están en curso). `0` es el
     * sentinel de "sin límite" (ver Business::offerTimeoutSeconds()).
     */
    public function updateOfferTimeout(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();

        $validated = $request->validate([
            'offer_timeout_seconds' => ['required', 'integer', 'min:0', 'max:3600'],
        ]);

        $business->update(['offer_timeout_seconds' => $validated['offer_timeout_seconds']]);

        return back()->with('status', $validated['offer_timeout_seconds'] > 0
            ? "Las ofertas a un motorizado ahora vencen a los {$validated['offer_timeout_seconds']} segundos."
            : 'Las ofertas a un motorizado ya no vencen solas — vas a tener que reasignarlas a mano si no responden.');
    }

    public function invite(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();

        $validated = $request->validate([
            // Uno de los dos: `courier_user_id` cuando se invita desde un
            // resultado del buscador (ya identificado), `invite_code`
            // cuando se escribe a mano el código que el motorizado
            // comparte directamente (caso que no aparece en una búsqueda,
            // ej. perfil recién activado).
            'courier_user_id' => ['required_without:invite_code', 'integer'],
            'invite_code' => ['required_without:courier_user_id', 'string'],
            'message' => ['nullable', 'string', 'max:255'],
        ]);

        $courierProfile = isset($validated['courier_user_id'])
            ? CourierProfile::query()->where('user_id', $validated['courier_user_id'])->first()
            : CourierProfile::query()->where('invite_code', $validated['invite_code'])->first();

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
