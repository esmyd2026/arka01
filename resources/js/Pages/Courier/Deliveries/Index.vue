<script setup>
import { onBeforeUnmount, onMounted } from 'vue';
import { router, usePage, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import FleetMap from '@/Components/FleetMap.vue';
import { confirmDialog } from '@/Utils/confirmDialog';
import { computed } from 'vue';

const props = defineProps({
    available: { type: Array, required: true },
    assigned: { type: Array, required: true },
    // Reporte dividido (pedido explícito del usuario: "las entregas debería
    // existir un reporte dividido por lo entregado, lo que está en gestión
    // y las nuevas solicitudes... hasta en la del motorizado en la app").
    delivered: { type: Object, required: true },
});

const myId = usePage().props.auth.user.id;

// `assigned` también traía la oferta pendiente (status 'searching_courier')
// que ya tiene su lugar propio en "Nuevas solicitudes" (junto a `available`)
// — sin este filtro, una misma oferta aparecía en las dos secciones a la vez.
// Pedido explícito del usuario: "un motorizado se puede llevar varios
// pedidos... que tenga presente cuál le queda más cerca" — ordenado por
// `route_rank` (ya viene calculado del servidor, ver CourierActiveRunResolver),
// no por fecha de creación.
const managing = computed(() => props.assigned
    .filter((delivery) => delivery.status !== 'searching_courier')
    .sort((a, b) => (a.route_rank ?? 999) - (b.route_rank ?? 999)));

const STOP_LABEL = { pickup: 'Recoger en', dropoff: 'Entregar en' };

const managingMapMarkers = computed(() => managing.value
    .filter((delivery) => delivery.route_rank != null)
    .map((delivery) => {
        const isPickup = delivery.next_stop === 'pickup';

        return {
            id: `stop-${delivery.id}`,
            lat: Number(isPickup ? delivery.origin_lat : delivery.destination_lat),
            lng: Number(isPickup ? delivery.origin_lng : delivery.destination_lng),
            label: `${delivery.route_rank}. ${delivery.business?.name ?? ''}`,
        };
    }));

const STATUS_LABEL = {
    courier_assigned: 'Asignada',
    to_pickup: 'En camino a recoger',
    arrived_pickup: 'Llegó a recoger',
    picked_up: 'Paquete recogido',
    in_transit: 'En camino al destino',
    arrived_destination: 'Llegó al destino',
};

function claim(delivery) {
    router.post(route('courier.deliveries.claim', delivery.id));
}

async function rejectOffer(delivery) {
    if (! (await confirmDialog('¿Rechazar esta oferta?', { danger: true }))) return;
    router.post(route('courier.deliveries.reject-offer', delivery.id));
}

// Tiempo real (vertical Delivery) — mi propio canal personal: ahí llega
// cada oferta nueva (ver app/Events/DeliveryOfferCreated.php) y cada cambio
// de estado de mis propias entregas, en vez de depender solo del sondeo.
let personalChannel = null;

onMounted(() => {
    personalChannel = window.Echo.private(`App.Models.User.${myId}`);
    personalChannel.listen('.delivery-offer.created', () => router.reload({ only: ['available', 'assigned'] }));
    personalChannel.listen('.delivery.status.updated', () => router.reload({ only: ['available', 'assigned', 'delivered'] }));
});

onBeforeUnmount(() => {
    if (personalChannel) window.Echo.leave(`App.Models.User.${myId}`);
});
</script>

<template>
    <Head title="Entregas" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-arka-text leading-tight">Entregas</h2>
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">En gestión</h3>
                    <!-- Pedido explícito del usuario: "se le pueda construir la
                         ruta" — todas las paradas pendientes juntas en un
                         mismo mapa, solo cuando lleva más de un pedido a la
                         vez (con uno solo no aporta nada nuevo). -->
                    <div v-if="managingMapMarkers.length > 1" class="-mx-4 sm:-mx-6 -mt-1 overflow-hidden">
                        <FleetMap :markers="managingMapMarkers" :dark="false" height="220px" />
                    </div>
                    <Link v-for="delivery in managing" :key="delivery.id" :href="route('courier.deliveries.show', delivery.id)" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka hover:bg-arka-base/50">
                        <div>
                            <p class="text-arka-text font-medium flex items-center gap-2">
                                {{ delivery.business?.name }}
                                <span v-if="managing.length > 1 && delivery.assignment_order" class="shrink-0 rounded-full bg-arka-text-muted/15 px-2 py-0.5 text-[11px] font-medium text-arka-text-muted">Pedido #{{ delivery.assignment_order }} asignado</span>
                                <span v-if="managing.length > 1 && delivery.route_rank === 1" class="shrink-0 rounded-full bg-arka-primary/15 px-2 py-0.5 text-[11px] font-medium text-arka-primary-bright">Más cerca ahora</span>
                            </p>
                            <p class="text-sm text-arka-text-muted">
                                {{ STOP_LABEL[delivery.next_stop] ?? '' }}
                                {{ delivery.next_stop === 'pickup' ? [delivery.origin_sector, delivery.origin_address || `${delivery.origin_lat}, ${delivery.origin_lng}`].filter(Boolean).join(' — ') : [delivery.destination_sector, delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}`].filter(Boolean).join(' — ') }}
                                <span v-if="delivery.next_stop_distance_km != null"> · {{ delivery.next_stop_distance_km }} km</span>
                            </p>
                        </div>
                        <span class="text-sm text-arka-text-muted shrink-0">{{ STATUS_LABEL[delivery.status] ?? delivery.status }}</span>
                    </Link>
                    <p v-if="!managing.length" class="text-sm text-arka-text-muted">No tiene entregas en curso.</p>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Nuevas solicitudes</h3>
                    <div v-for="delivery in available" :key="delivery.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <div>
                            <p class="text-arka-text font-medium">{{ delivery.business?.name }}</p>
                            <p class="text-sm text-arka-text-muted">{{ [delivery.origin_sector, delivery.origin_address || `${delivery.origin_lat}, ${delivery.origin_lng}`].filter(Boolean).join(' — ') }} &rarr; {{ [delivery.destination_sector, delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}`].filter(Boolean).join(' — ') }}</p>
                            <p class="text-sm text-arka-text-muted">{{ delivery.distance_km }} km</p>
                            <p v-if="delivery.courier_user_id === myId" class="text-xs text-arka-warning">Le llegó a usted primero — respóndala pronto, si no pasa al siguiente.</p>
                        </div>
                        <div class="flex gap-2 shrink-0">
                            <PrimaryButton @click="claim(delivery)">Reclamar</PrimaryButton>
                            <DangerButton v-if="delivery.courier_user_id === myId" @click="rejectOffer(delivery)">Rechazar</DangerButton>
                        </div>
                    </div>
                    <p v-if="!available.length" class="text-sm text-arka-text-muted">No hay entregas disponibles en sus flotas.</p>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Entregadas</h3>
                    <Link v-for="delivery in delivered.data" :key="delivery.id" :href="route('courier.deliveries.show', delivery.id)" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka hover:bg-arka-base/50">
                        <div>
                            <p class="text-arka-text font-medium">{{ delivery.business?.name }}</p>
                            <p class="text-sm text-arka-text-muted">{{ [delivery.destination_sector, delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}`].filter(Boolean).join(' — ') }}</p>
                        </div>
                    </Link>
                    <p v-if="!delivered.data.length" class="text-sm text-arka-text-muted">Todavía no tiene entregas completadas.</p>
                    <div class="flex justify-between text-sm">
                        <Link v-if="delivered.prev_page_url" :href="delivered.prev_page_url" class="text-arka-primary">&larr; Anterior</Link>
                        <span v-else />
                        <Link v-if="delivered.next_page_url" :href="delivered.next_page_url" class="text-arka-primary">Siguiente &rarr;</Link>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
