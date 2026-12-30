<?php

namespace App\Services\Delivery;

use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleet;
use App\Models\User;
use App\Services\Trust\CourierTrustIndexCalculator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Búsqueda de motorizados para invitar a la flota de un negocio — calco de
 * App\Services\Fleet\FleetDriverSearch (lado pasajeros): por código de
 * socio, código de invitación, nombre, apellido o usuario; nunca por
 * teléfono (mismo criterio de privacidad). Reemplaza el "solo por código
 * exacto" original de BusinessDeliveryFleetController (pedido explícito
 * del usuario: "necesito que sea flexible... autocomplete").
 */
class CourierSearch
{
    public function __construct(
        private readonly CourierTrustIndexCalculator $trustIndex,
        private readonly CourierRatingSummary $ratingSummary,
    ) {}

    /**
     * `$fleet` es null cuando quien busca no tiene una flota propia de
     * referencia (ej. el admin reasignando una entrega puntual desde
     * cualquier motorizado aprobado) — en ese caso se omite el cálculo de
     * `status` (member/pending/not_invited), que no tiene sentido sin una
     * flota contra la cual comparar.
     *
     * @return Collection<int, array>
     */
    public function search(?DeliveryFleet $fleet, string $term, User $viewer): Collection
    {
        $term = ltrim($term, '@');
        $memberCode = ctype_digit($term) ? (int) $term : null;

        $couriers = CourierProfile::query()
            ->with('user')
            ->where('user_id', '!=', $viewer->id)
            ->where('verification_status', 'approved')
            ->whereNull('deactivated_at')
            ->where(function ($query) use ($term, $memberCode) {
                $query->when($memberCode, fn ($query) => $query->whereHas('user', fn ($query) => $query->where('member_code', $memberCode)))
                    ->orWhere('invite_code', strtoupper($term))
                    ->orWhereHas('user', function ($query) use ($term) {
                        $query->where('name', 'like', '%'.$term.'%')
                            ->orWhere('last_name', 'like', '%'.$term.'%')
                            ->orWhere('username', 'like', '%'.$term.'%');
                    });
            })
            ->limit(10)
            ->get();

        $activeCourierIds = $fleet?->activeMembers()->pluck('courier_user_id') ?? collect();
        $pendingCourierIds = $fleet?->invitations()->where('status', 'pending')->pluck('courier_user_id') ?? collect();

        $courierIds = $couriers->pluck('user_id');

        $deliveryCounts = Delivery::query()
            ->whereIn('courier_user_id', $courierIds)
            ->where('status', 'delivered')
            ->selectRaw('courier_user_id, count(*) as deliveries_count')
            ->groupBy('courier_user_id')
            ->pluck('deliveries_count', 'courier_user_id');

        $ratings = $this->ratingSummary->forMany($courierIds->all());

        return $couriers->map(function (CourierProfile $courier) use ($activeCourierIds, $pendingCourierIds, $deliveryCounts, $ratings) {
            $rating = $ratings->get($courier->user_id, ['average' => 0.0, 'count' => 0]);

            return [
                'user_id' => $courier->user_id,
                // Pedido explícito del usuario (panel admin de un negocio
                // puntual): agregar directo a la flota usa el id de
                // CourierProfile (route model binding de
                // Admin\CourierController::addToFleet()), no el user_id.
                'courier_profile_id' => $courier->id,
                'name' => $courier->user->full_name,
                // Mismo UserAvatar.vue que ya usa FleetRoster.vue para
                // conductores (pedido explícito del usuario: "la foto del
                // conductor... quiero igual con los motorizados") — necesita
                // name/avatar_url/role tal cual vienen acá.
                'avatar_url' => $courier->user->avatar_url,
                'role' => $courier->user->role,
                'username' => $courier->user->username,
                'member_code' => $courier->user->member_code,
                'invite_code' => $courier->invite_code,
                'vehicle_type' => $courier->vehicle_type,
                'rate_per_km' => $courier->rate_per_km,
                'deliveries_count' => $deliveryCounts->get($courier->user_id, 0),
                'average_rating' => $rating['average'],
                'review_count' => $rating['count'],
                'is_available' => $courier->is_available,
                'trust' => $this->trustIndex->calculate($courier->user),
                'status' => match (true) {
                    $activeCourierIds->contains($courier->user_id) => 'member',
                    $pendingCourierIds->contains($courier->user_id) => 'pending',
                    default => 'not_invited',
                },
            ];
        })->values();
    }

    private const PER_PAGE = 20;

    /**
     * Directorio público de motorizados (pedido explícito del usuario:
     * "lista pública de motorizados, los que tienen mayor puntuación,
     * mayor cantidad de envíos") — sin flota de por medio, cualquier
     * negocio puede verlo, ordenado por confianza y después por cantidad de
     * entregas. Mismo filtro de país que el resto de la plataforma.
     */
    public function browse(User $viewer, string $sort = 'trust', int $page = 1): LengthAwarePaginator
    {
        $page = max(1, $page);

        $couriers = CourierProfile::query()
            ->with('user')
            ->where('user_id', '!=', $viewer->id)
            ->where('verification_status', 'approved')
            ->whereNull('deactivated_at')
            ->get()
            ->filter(fn (CourierProfile $courier) => $viewer->isInSameCountryAs($courier->user));

        $courierIds = $couriers->pluck('user_id');

        $deliveryCounts = Delivery::query()
            ->whereIn('courier_user_id', $courierIds)
            ->where('status', 'delivered')
            ->selectRaw('courier_user_id, count(*) as deliveries_count')
            ->groupBy('courier_user_id')
            ->pluck('deliveries_count', 'courier_user_id');

        $entries = $couriers->map(function (CourierProfile $courier) use ($deliveryCounts) {
            $trust = $this->trustIndex->calculate($courier->user);

            return [
                'user_id' => $courier->user_id,
                'name' => $courier->user->full_name,
                'avatar_url' => $courier->user->avatar_url,
                'vehicle_type' => $courier->vehicle_type,
                'rate_per_km' => $courier->rate_per_km,
                'deliveries_count' => $deliveryCounts->get($courier->user_id, 0),
                'trust' => $trust,
                'invite_code' => $courier->invite_code,
            ];
        });

        $entries = $sort === 'deliveries'
            ? $entries->sortByDesc('deliveries_count')->values()
            : $entries->sortByDesc(fn ($entry) => $entry['trust']['score'])->values();

        return new LengthAwarePaginator(
            $entries->forPage($page, self::PER_PAGE)->values(),
            $entries->count(),
            self::PER_PAGE,
            $page,
        );
    }
}
