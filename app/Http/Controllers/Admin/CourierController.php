<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Models\DeliveryFleetMember;
use App\Notifications\CourierVerificationResultPushNotification;
use App\Services\AdminAuditLogger;
use App\Services\Delivery\CourierRatingSummary;
use App\Services\Delivery\DeliveryCooperativeMembershipManager;
use App\Services\Trust\CourierTrustIndexCalculator;
use App\Services\UserFileCleanup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Verificación de motorizados (vertical Delivery) — calco recortado de
 * Admin\DriverVerificationController: sin categorías públicas todavía
 * (simplificación explícita del plan). La notificación push sí se agregó
 * (ver CourierVerificationResultPushNotification) — pedido explícito del
 * usuario.
 *
 * Pedido explícito del usuario (fase 3, calcado de la lógica de la
 * cooperativa de taxi: "quiero ver dónde están sus motorizados... y poder
 * quitar un motorizado y agregarlo a una cooperativa o a un negocio"): acá
 * también vive el mapa en vivo y la reasignación directa entre flotas/
 * cooperativas, sin pasar por el flujo normal de invitación/aceptación.
 */
class CourierController extends Controller
{
    public function index(CourierTrustIndexCalculator $trustIndex): Response
    {
        $approved = CourierProfile::query()
            ->where('verification_status', 'approved')
            ->with('user')
            ->latest('verified_at')
            ->limit(50)
            ->get();

        // Índice de confianza (vertical Delivery, Fase 6) — solo tiene
        // sentido para motorizados ya aprobados, que ya pueden tener
        // entregas en su historial.
        $approved->each(function (CourierProfile $profile) use ($trustIndex) {
            $profile->trust_index = $trustIndex->calculate($profile->user);
        });

        // Mapa en vivo (calco de CooperativeDashboardController::index()):
        // "en_entrega" tiene prioridad visual sobre el switch de
        // disponibilidad — un motorizado en curso no se ve como libre aunque
        // todavía conserve is_available=true.
        $busyCourierIds = Delivery::query()
            ->whereIn('courier_user_id', $approved->pluck('user_id'))
            ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
            ->pluck('courier_user_id')
            ->unique();

        $mapMarkers = $approved
            ->filter(fn (CourierProfile $profile) => $profile->current_lat !== null && $profile->current_lng !== null)
            ->map(function (CourierProfile $profile) use ($busyCourierIds) {
                $operationalStatus = $busyCourierIds->contains($profile->user_id)
                    ? 'in_delivery'
                    : (($profile->is_available && ! $profile->isStale()) ? 'active' : 'inactive');

                return [
                    'id' => $profile->user_id,
                    'type' => 'car',
                    'lat' => (float) $profile->current_lat,
                    'lng' => (float) $profile->current_lng,
                    'label' => $profile->user->name,
                    'color' => match ($operationalStatus) {
                        'in_delivery' => '#38bdf8',
                        'active' => '#34d399',
                        default => '#94a3b8',
                    },
                    'operational_status' => $operationalStatus,
                ];
            })
            ->values();

        return Inertia::render('Admin/Couriers/Index', [
            'pending' => CourierProfile::query()
                ->where('verification_status', 'pending')
                ->with('user')
                ->latest('updated_at')
                ->limit(250)
                ->get(),
            'approved' => $approved,
            'rejected' => CourierProfile::query()
                ->where('verification_status', 'rejected')
                ->with('user')
                ->latest('updated_at')
                ->limit(50)
                ->get(),
            'mapMarkers' => $mapMarkers,
        ]);
    }

    public function approve(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $courierProfile->update([
            'verification_status' => 'approved',
            'verification_rejection_reason' => null,
            'verified_at' => now(),
            'verified_by' => $request->user()->id,
        ]);

        $courierProfile->user->notify(new CourierVerificationResultPushNotification($courierProfile, approved: true));

        return back()->with('status', 'Motorizado aprobado.');
    }

    public function reject(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $courierProfile->update([
            'verification_status' => 'rejected',
            'verification_rejection_reason' => $validated['reason'],
            'verified_at' => null,
            'verified_by' => $request->user()->id,
            'is_available' => false,
        ]);

        $courierProfile->user->notify(new CourierVerificationResultPushNotification($courierProfile, approved: false));

        return back()->with('status', 'Verificación de motorizado rechazada.');
    }

    public function suspend(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $courierProfile->forceFill(['suspended_at' => now(), 'is_available' => false])->save();

        return back()->with('status', 'Motorizado suspendido.');
    }

    public function reactivate(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $courierProfile->forceFill(['suspended_at' => null])->save();

        return back()->with('status', 'Motorizado reactivado.');
    }

    /**
     * Pedido explícito del usuario ("ver el historial de los motorizados
     * también desde allí cuando se hace clic en cualquiera"): índice de
     * confianza + últimas entregas (de cualquier negocio, no solo del que
     * esté mirando el admin en este momento) — mismo cálculo que ya usa
     * index() para los motorizados aprobados.
     */
    public function history(CourierProfile $courierProfile, CourierTrustIndexCalculator $trustIndex, CourierRatingSummary $ratingSummary): JsonResponse
    {
        $courierProfile->load('user');

        $recentDeliveries = Delivery::query()
            ->where('courier_user_id', $courierProfile->user_id)
            ->with(['business:id,name', 'rating:id,delivery_id,rating,comment'])
            ->latest('created_at')
            ->limit(15)
            ->get()
            ->map(fn (Delivery $delivery) => [
                'id' => $delivery->id,
                'external_order_number' => $delivery->external_order_number,
                'business_name' => $delivery->business?->name,
                'status' => $delivery->status,
                'price' => $delivery->price,
                'created_at' => $delivery->created_at,
                'delivered_at' => $delivery->delivered_at,
                'rating' => $delivery->rating?->rating,
                'rating_comment' => $delivery->rating?->comment,
            ]);

        $rating = $ratingSummary->forOne($courierProfile->user_id);

        return response()->json([
            'profile' => [
                'name' => $courierProfile->user->name,
                'phone' => $courierProfile->user->phone,
                'avatar_url' => $courierProfile->user->avatar_url,
                'role' => $courierProfile->user->role,
                'vehicle_type' => $courierProfile->vehicle_type,
                'vehicle_plate' => $courierProfile->vehicle_plate,
                'verification_status' => $courierProfile->verification_status,
                'suspended_at' => $courierProfile->suspended_at,
            ],
            'trust_index' => $trustIndex->calculate($courierProfile->user),
            'average_rating' => $rating['average'],
            'review_count' => $rating['count'],
            'recent_deliveries' => $recentDeliveries,
        ]);
    }

    /**
     * Flotas/cooperativas actuales de un motorizado puntual + catálogos
     * para agregarlo a una nueva — se pide bajo demanda (no en index(), que
     * ya carga hasta 50 motorizados aprobados de una) cuando el admin abre
     * la hoja de "gestionar" de ESTE motorizado.
     */
    public function memberships(CourierProfile $courierProfile): JsonResponse
    {
        $courierId = $courierProfile->user_id;

        return response()->json([
            'fleet_memberships' => DeliveryFleetMember::query()
                ->where('courier_user_id', $courierId)
                ->whereNull('left_at')
                ->with('deliveryFleet.business')
                ->get()
                ->map(fn (DeliveryFleetMember $member) => [
                    'id' => $member->id,
                    'business_name' => $member->deliveryFleet->business->name,
                ]),
            'cooperative_memberships' => DeliveryCooperativeMembership::query()
                ->where('courier_user_id', $courierId)
                ->where('status', 'accepted')
                ->whereNull('ended_at')
                ->with('deliveryCooperative')
                ->get()
                ->map(fn (DeliveryCooperativeMembership $membership) => [
                    'id' => $membership->id,
                    'cooperative_name' => $membership->deliveryCooperative->name,
                ]),
            'approved_businesses' => Business::query()->where('status', 'approved')->orderBy('name')->get(['id', 'name']),
            'approved_cooperatives' => DeliveryCooperative::query()->where('status', 'approved')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Agrega directo, sin invitación — el admin ya decidió, no hace falta
     * que el negocio ni el motorizado confirmen nada (distinto del flujo
     * normal, ver DeliveryFleetInvitationManager::invite()).
     */
    public function addToFleet(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $validated = $request->validate(['business_id' => ['required', 'integer', 'exists:businesses,id']]);
        $business = Business::findOrFail($validated['business_id']);
        $fleet = $business->primaryDeliveryFleet();

        $alreadyMember = DeliveryFleetMember::query()
            ->where('delivery_fleet_id', $fleet->id)
            ->where('courier_user_id', $courierProfile->user_id)
            ->whereNull('left_at')
            ->exists();

        if ($alreadyMember) {
            throw ValidationException::withMessages(['business_id' => 'Ya es parte de esa flota.']);
        }

        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id,
            'courier_user_id' => $courierProfile->user_id,
            'added_by' => $request->user()->id,
            'joined_at' => now(),
        ]);

        return back()->with('status', 'Motorizado agregado a la flota.');
    }

    public function removeFromFleet(Request $request, DeliveryFleetMember $member): RedirectResponse
    {
        $member->update(['left_at' => now(), 'left_reason' => 'admin_removed']);

        return back()->with('status', 'Motorizado quitado de la flota.');
    }

    public function addToCooperative(Request $request, CourierProfile $courierProfile, DeliveryCooperativeMembershipManager $membershipManager): RedirectResponse
    {
        $validated = $request->validate(['delivery_cooperative_id' => ['required', 'integer', 'exists:delivery_cooperatives,id']]);

        // La tabla tiene unique(delivery_cooperative_id, courier_user_id) —
        // a diferencia de delivery_fleet_members, acá el historial vive en
        // una sola fila por par que se revive (ver
        // DeliveryCooperativeMembershipManager::invite()). Un create() crudo
        // choca con esa constraint apenas el motorizado ya tuvo membresía
        // antes (aunque esté terminada).
        $cooperative = DeliveryCooperative::findOrFail($validated['delivery_cooperative_id']);
        $membership = $membershipManager->invite($cooperative, $courierProfile->user_id, $request->user()->id);
        $membershipManager->accept($membership);

        return back()->with('status', 'Motorizado agregado a la cooperativa.');
    }

    public function removeFromCooperative(Request $request, DeliveryCooperativeMembership $membership): RedirectResponse
    {
        $membership->update(['ended_at' => now()]);

        return back()->with('status', 'Motorizado quitado de la cooperativa.');
    }

    /**
     * Borra una cuenta de motorizado completa (pedido explícito del admin:
     * "hay muchos de prueba que se crearon") — mismo mecanismo irreversible
     * que Admin\UserProfileController::destroy() (purga de archivos propios
     * del rol + cascade de FKs para el resto: entregas, membresías de
     * flota/cooperativa, calificaciones, sesiones de WhatsApp). Esta
     * pantalla no muestra el correo del motorizado (son cuentas por
     * teléfono), así que la confirmación pide el teléfono exacto en vez del
     * correo que usa la pantalla de clientes/conductores.
     */
    public function destroy(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $user = $courierProfile->user;

        if ($user->is_admin) {
            abort(403, 'No se pueden eliminar cuentas de administrador desde acá.');
        }

        $request->validate(['confirm_phone' => ['required', 'string']]);

        $normalize = fn (?string $value): string => preg_replace('/\D/', '', (string) $value);

        if ($normalize($request->string('confirm_phone')) !== $normalize($user->phone)) {
            throw ValidationException::withMessages([
                'confirm_phone' => 'El teléfono escrito no coincide con el de esta cuenta.',
            ]);
        }

        $summary = ['name' => $user->name, 'phone' => $user->phone];

        DB::transaction(function () use ($user) {
            UserFileCleanup::purge($user);
            $user->delete();
        });

        AdminAuditLogger::log(
            adminUserId: $request->user()->id,
            action: 'courier.delete',
            module: 'motorizados',
            oldValue: $summary,
        );

        Log::warning('Cuenta de motorizado eliminada por un admin.', ['admin_id' => $request->user()->id] + $summary);

        return back()->with('status', "Se eliminó la cuenta de {$summary['name']} y todo su historial.");
    }
}
