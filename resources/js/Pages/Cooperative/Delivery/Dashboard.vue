<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FleetMap from '@/Components/FleetMap.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { formatCurrency } from '@/Utils/currency';

// Panel operativo de la cooperativa de motorizados (vertical Delivery) —
// calco recortado de Cooperative/Dashboard.vue (pasajeros): roster en vivo
// + entregas de su pool sin motorizado, para asignarlas a mano.
const props = defineProps({
    cooperative: { type: Object, required: true },
    stats: { type: Object, required: true },
    couriers: { type: Array, required: true },
    needsAssignment: { type: Array, required: true },
    pendingAcceptance: { type: Array, required: true },
    // Reporte dividido (pedido explícito del usuario: "las entregas debería
    // existir un reporte dividido por lo entregado, lo que está en gestión
    // y las nuevas solicitudes... en todas [las pantallas]") — "nuevas
    // solicitudes" ya vivía acá repartida en needsAssignment/pendingAcceptance,
    // solo faltaban estas dos.
    managing: { type: Array, required: true },
    delivered: { type: Object, required: true },
    country: { type: Object, required: true },
});

const STATUS_COLOR = { available: '#19B982', busy: '#f59e0b', offline: '#94a3b8' };
const STATUS_LABEL = { available: 'Disponible', busy: 'En una entrega', offline: 'Desconectado' };
const DELIVERY_STATUS_LABEL = {
    courier_assigned: 'Motorizado asignado',
    to_pickup: 'En camino a recoger',
    arrived_pickup: 'Llegó a recoger',
    picked_up: 'Paquete recogido',
    in_transit: 'En camino al destino',
    arrived_destination: 'Llegó al destino',
};

const selectedCourier = reactive({});
const assigning = reactive({});

const availableCouriers = computed(() => props.couriers.filter((courier) => courier.operational_status === 'available'));

const mapMarkers = computed(() => props.couriers
    .filter((courier) => courier.lat != null && courier.lng != null)
    .map((courier) => ({
        id: `courier-${courier.user_id}`,
        lat: Number(courier.lat),
        lng: Number(courier.lng),
        label: courier.name,
        color: STATUS_COLOR[courier.operational_status],
    })));

function assign(delivery) {
    const courierUserId = selectedCourier[delivery.id];
    if (!courierUserId) return;

    assigning[delivery.id] = true;
    router.post(route('delivery-cooperative.deliveries.assign', delivery.id), { courier_user_id: courierUserId }, {
        preserveScroll: true,
        onFinish: () => { assigning[delivery.id] = false; },
    });
}

// Tiempo real (vertical Delivery) — patrón híbrido: sondeo de respaldo cada
// 15s + Reverb para el refresco instantáneo, mismo criterio que
// Cooperative/Dashboard.vue (pasajeros).
let poller = null;
let channel = null;

function refresh() {
    router.reload({ only: ['stats', 'couriers', 'needsAssignment', 'pendingAcceptance', 'managing', 'delivered'] });
}

onMounted(() => {
    poller = window.setInterval(refresh, 15000);

    const userId = usePage().props.auth.user.id;
    channel = window.Echo.private(`App.Models.User.${userId}`);
    channel.listen('.delivery-cooperative.updated', refresh);
    channel.listen('.courier.location.updated', refresh);
});

onBeforeUnmount(() => {
    if (poller) window.clearInterval(poller);
    if (channel) window.Echo.leave(`App.Models.User.${usePage().props.auth.user.id}`);
});
</script>

<template>
    <Head title="Panel de entregas" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-arka-text leading-tight">{{ cooperative.name }} — Panel de entregas</h2>
        </template>

        <div class="py-8">
            <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <div class="p-4 bg-arka-card shadow rounded-arka text-center">
                        <p class="text-2xl font-bold text-arka-primary">{{ stats.available }}</p>
                        <p class="text-xs text-arka-text-muted">Disponibles</p>
                    </div>
                    <div class="p-4 bg-arka-card shadow rounded-arka text-center">
                        <p class="text-2xl font-bold text-arka-danger">{{ stats.needsAssignment }}</p>
                        <p class="text-xs text-arka-text-muted">Sin asignar</p>
                    </div>
                    <div class="p-4 bg-arka-card shadow rounded-arka text-center">
                        <p class="text-2xl font-bold text-arka-warning">{{ stats.pendingAcceptance }}</p>
                        <p class="text-xs text-arka-text-muted">Por aceptar</p>
                    </div>
                    <div class="p-4 bg-arka-card shadow rounded-arka text-center">
                        <p class="text-2xl font-bold text-arka-text">{{ stats.managing }}</p>
                        <p class="text-xs text-arka-text-muted">En gestión</p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-arka-border bg-arka-base/50 px-4 py-3 text-sm">
                    <span class="text-arka-text-muted">{{ stats.couriers }} motorizados en tu flota</span>
                    <span class="font-semibold text-arka-primary">{{ stats.delivered }} entregadas hoy</span>
                </div>

                <div class="overflow-hidden rounded-2xl bg-arka-card shadow">
                    <div class="flex items-center justify-between border-b border-arka-border px-4 py-3 sm:px-5">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-[0.12em] text-arka-primary">Operación en vivo</p>
                            <h3 class="mt-1 font-semibold text-arka-text">Ubicación de tu flota</h3>
                        </div>
                        <span class="rounded-full bg-arka-primary/10 px-2.5 py-1 text-xs font-semibold text-arka-primary">Actualización automática</span>
                    </div>
                    <FleetMap :markers="mapMarkers" height="360px" :vehicle-status-ring="true" />
                </div>

                <!-- Entregas sin motorizado — asignación manual. -->
                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-2xl">
                    <div class="mb-3 flex items-center justify-between gap-3">
                        <div><p class="text-xs font-bold uppercase tracking-[0.12em] text-arka-danger">Acción prioritaria</p><h3 class="mt-1 text-lg font-semibold text-arka-text">Entregas sin asignar</h3></div>
                        <span class="rounded-full bg-arka-danger/10 px-2.5 py-1 text-xs font-bold text-arka-danger">{{ needsAssignment.length }}</span>
                    </div>
                    <p v-if="!needsAssignment.length" class="text-sm text-arka-text-muted">No hay entregas de tu pool esperando asignación.</p>
                    <div v-else class="space-y-3">
                        <div v-for="delivery in needsAssignment" :key="delivery.id" class="p-3 rounded-arka border border-arka-border">
                            <p class="text-sm text-arka-text flex items-center justify-between gap-2">
                                <span><span class="font-medium">{{ delivery.business?.name }}</span> — {{ delivery.recipient_name }}</span>
                                <span v-if="delivery.price != null" class="text-arka-text-muted shrink-0">{{ formatCurrency(delivery.price, country) }}</span>
                            </p>
                            <p class="text-xs text-arka-text-muted">{{ delivery.origin_address }} → {{ delivery.destination_address }}</p>
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <select v-model="selectedCourier[delivery.id]" class="rounded-arka border-arka-border bg-arka-base text-arka-text text-sm">
                                    <option :value="undefined" disabled>Elegir motorizado disponible</option>
                                    <option v-for="courier in availableCouriers" :key="courier.user_id" :value="courier.user_id">{{ courier.name }}</option>
                                </select>
                                <PrimaryButton size="sm" :disabled="!selectedCourier[delivery.id] || assigning[delivery.id]" @click="assign(delivery)">
                                    {{ assigning[delivery.id] ? 'Asignando…' : 'Asignar' }}
                                </PrimaryButton>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Entregas ofertadas, esperando que el motorizado responda. -->
                <div v-if="pendingAcceptance.length" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Pendientes de aceptación</h3>
                    <ul class="space-y-2 text-sm">
                        <li v-for="delivery in pendingAcceptance" :key="delivery.id" class="flex justify-between gap-3">
                            <span class="text-arka-text">{{ delivery.business?.name }} — {{ delivery.recipient_name }}</span>
                            <span class="text-arka-text-muted text-right shrink-0">
                                Ofrecida a {{ delivery.courier?.name }}
                                <template v-if="delivery.price != null"> · {{ formatCurrency(delivery.price, country) }}</template>
                            </span>
                        </li>
                    </ul>
                </div>

                <!-- En gestión: entregas de este pool que ya tienen un
                     motorizado trabajando en ellas (pedido explícito del
                     usuario). -->
                <div v-if="managing.length" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">En gestión</h3>
                    <ul class="space-y-2 text-sm">
                        <li v-for="delivery in managing" :key="delivery.id" class="flex justify-between gap-3">
                            <span class="text-arka-text">{{ delivery.business?.name }} — {{ delivery.recipient_name }}</span>
                            <span class="text-arka-text-muted text-right shrink-0">
                                {{ delivery.courier?.name ?? '—' }} · {{ DELIVERY_STATUS_LABEL[delivery.status] ?? delivery.status }}
                                <template v-if="delivery.price != null"> · {{ formatCurrency(delivery.price, country) }}</template>
                            </span>
                        </li>
                    </ul>
                </div>

                <!-- Entregadas (pedido explícito del usuario: "un reporte
                     dividido por lo entregado, lo que está en gestión y las
                     nuevas solicitudes"). -->
                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Entregadas</h3>
                    <p v-if="!delivered.data.length" class="text-sm text-arka-text-muted">Todavía no hay entregas completadas por tu pool.</p>
                    <ul v-else class="space-y-2 text-sm">
                        <li v-for="delivery in delivered.data" :key="delivery.id" class="flex justify-between gap-3">
                            <span class="text-arka-text">{{ delivery.business?.name }} — {{ delivery.recipient_name }}</span>
                            <span class="text-arka-text-muted shrink-0">
                                {{ delivery.courier?.name ?? '—' }}
                                <template v-if="delivery.price != null"> · {{ formatCurrency(delivery.price, country) }}</template>
                            </span>
                        </li>
                    </ul>
                    <div class="mt-3 flex justify-between text-sm">
                        <button v-if="delivered.prev_page_url" type="button" class="text-arka-primary" @click="router.get(delivered.prev_page_url, {}, { preserveState: true })">← Anterior</button>
                        <span v-else />
                        <button v-if="delivered.next_page_url" type="button" class="text-arka-primary" @click="router.get(delivered.next_page_url, {}, { preserveState: true })">Siguiente →</button>
                    </div>
                </div>

                <!-- Roster de la flota. -->
                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Mi flota</h3>
                    <ul class="space-y-2 text-sm">
                        <li v-for="courier in couriers" :key="courier.user_id" class="flex items-center justify-between">
                            <span class="text-arka-text">{{ courier.name }}</span>
                            <span class="flex items-center gap-2 text-arka-text-muted">
                                <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: STATUS_COLOR[courier.operational_status] }"></span>
                                {{ STATUS_LABEL[courier.operational_status] }}
                                <template v-if="courier.active_deliveries_count === 1"> · {{ courier.active_deliveries[0].business_name }}</template>
                                <template v-else-if="courier.active_deliveries_count > 1"> · lleva {{ courier.active_deliveries_count }} pedidos a la vez</template>
                            </span>
                        </li>
                    </ul>
                    <p v-if="!couriers.length" class="text-sm text-arka-text-muted">Todavía no tiene motorizados en su flota.</p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
