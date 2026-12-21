<script setup>
import { onBeforeUnmount, onMounted } from 'vue';
import { router, usePage, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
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
const managing = computed(() => props.assigned.filter((delivery) => delivery.status !== 'searching_courier'));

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
                    <Link v-for="delivery in managing" :key="delivery.id" :href="route('courier.deliveries.show', delivery.id)" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka hover:bg-arka-base/50">
                        <div>
                            <p class="text-arka-text font-medium">{{ delivery.business?.name }}</p>
                            <p class="text-sm text-arka-text-muted">{{ delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}` }}</p>
                        </div>
                        <span class="text-sm text-arka-text-muted">{{ STATUS_LABEL[delivery.status] ?? delivery.status }}</span>
                    </Link>
                    <p v-if="!managing.length" class="text-sm text-arka-text-muted">No tiene entregas en curso.</p>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Nuevas solicitudes</h3>
                    <div v-for="delivery in available" :key="delivery.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <div>
                            <p class="text-arka-text font-medium">{{ delivery.business?.name }}</p>
                            <p class="text-sm text-arka-text-muted">{{ delivery.origin_address || `${delivery.origin_lat}, ${delivery.origin_lng}` }} &rarr; {{ delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}` }}</p>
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
                            <p class="text-sm text-arka-text-muted">{{ delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}` }}</p>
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
