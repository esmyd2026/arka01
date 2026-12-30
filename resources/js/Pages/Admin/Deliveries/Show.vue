<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import FleetMap from '@/Components/FleetMap.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import TrustScoreBadge from '@/Components/TrustScoreBadge.vue';
import DeliveryPriceBreakdown from '@/Components/DeliveryPriceBreakdown.vue';
import { Head, router } from '@inertiajs/vue3';
import { formatCurrency } from '@/Utils/currency';
import { deliveryEventLabel } from '@/Utils/deliveryEventLabel';

const props = defineProps({
    delivery: { type: Object, required: true },
    mapMarkers: { type: Array, required: true },
});

const INCIDENT_TYPE_LABEL = {
    paquete_danado: 'Paquete dañado',
    direccion_incorrecta: 'Dirección incorrecta',
    destinatario_no_responde: 'Destinatario no responde',
    otro: 'Otro',
};

const STATUS_LABEL = {
    created: 'Creada',
    searching_courier: 'Buscando motorizado',
    courier_assigned: 'Motorizado asignado',
    to_pickup: 'En camino a recoger',
    arrived_pickup: 'Llegó a recoger',
    picked_up: 'Paquete recogido',
    in_transit: 'En camino al destino',
    arrived_destination: 'Llegó al destino',
    delivered: 'Entregada',
    cancelled: 'Cancelada',
    delivery_failed: 'Entrega fallida',
};

// Tiempo real (vertical Delivery) — mismo canal y mismos eventos que ya
// escucha Business/Deliveries/Show.vue, para que el mapa y el estado se
// actualicen solos sin que el admin tenga que recargar a mano.
onMounted(() => {
    window.Echo.private(`delivery.${props.delivery.id}`)
        .listen('.delivery.status.updated', () => router.reload({ only: ['delivery', 'mapMarkers'] }))
        .listen('.courier.location.updated', () => router.reload({ only: ['delivery', 'mapMarkers'] }));
});

onBeforeUnmount(() => {
    window.Echo.leave(`delivery.${props.delivery.id}`);
});

// Reasignar a mano (pedido explícito del usuario: "el panel admin se siente
// corto") — mismo buscador flexible que ya usa el negocio en su propia
// pantalla de entrega, pero sin restringir a una flota: busca entre TODOS
// los motorizados aprobados (ver Admin\DeliveryController::searchCouriers()).
const reassignSearchTerm = ref('');
const reassignResults = ref([]);
const reassignSearching = ref(false);
const reassigningUserId = ref(null);
let reassignSearchTimeout = null;

async function fetchReassignResults(term) {
    reassignSearching.value = true;
    try {
        const { data } = await window.axios.get(route('admin.deliveries.search-couriers'), { params: { q: term } });
        reassignResults.value = data.couriers;
    } finally {
        reassignSearching.value = false;
    }
}

function runReassignSearch() {
    clearTimeout(reassignSearchTimeout);
    if (reassignSearchTerm.value.trim().length < 2) {
        reassignResults.value = [];
        return;
    }
    reassignSearchTimeout = setTimeout(() => fetchReassignResults(reassignSearchTerm.value), 300);
}

function reassignCourier(courier) {
    reassigningUserId.value = courier.user_id;
    router.post(route('admin.deliveries.reassign', props.delivery.id), { courier_user_id: courier.user_id }, {
        preserveScroll: true,
        onFinish: () => (reassigningUserId.value = null),
    });
}
</script>

<template>
    <Head :title="`Admin · Entrega a ${delivery.recipient_name}`" />
    <AdminLayout title="Detalle de entrega">
        <div class="py-10"><div class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6">
            <section class="overflow-hidden rounded-arka bg-arka-card shadow-xl">
                <FleetMap :markers="mapMarkers" :zones="delivery.risk_zones" :dark="false" height="280px" />
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <p class="text-xs uppercase text-arka-primary">{{ STATUS_LABEL[delivery.status] ?? delivery.status }}</p>
                <h1 class="mt-1 text-2xl font-bold text-arka-text">{{ delivery.recipient_name }}</h1>
                <div class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                    <p><span class="text-arka-text-muted">Negocio:</span> <span class="text-arka-text">{{ delivery.business?.name }}</span></p>
                    <p><span class="text-arka-text-muted">Sucursal:</span> <span class="text-arka-text">{{ delivery.branch?.name ?? '—' }}</span></p>
                    <p><span class="text-arka-text-muted">Motorizado:</span> <span class="text-arka-text">{{ delivery.courier?.name ?? '—' }} {{ delivery.courier?.phone ? `(${delivery.courier.phone})` : '' }}</span></p>
                    <p><span class="text-arka-text-muted">Distancia:</span> <span class="text-arka-text">{{ delivery.distance_km }} km</span></p>
                    <p><span class="text-arka-text-muted">Destinatario:</span> <span class="text-arka-text">{{ delivery.recipient_name }} · {{ delivery.recipient_phone }}</span></p>
                    <p v-if="delivery.secondary_contact_phone">
                        <span class="text-arka-text-muted">Contacto secundario:</span>
                        <span class="text-arka-text">{{ delivery.secondary_contact_name || 'Quien hizo el pedido' }} · {{ delivery.secondary_contact_phone }}</span>
                    </p>
                    <p v-if="delivery.payment_method"><span class="text-arka-text-muted">Cómo se cobró:</span> <span class="text-arka-text">{{ delivery.payment_method === 'efectivo' ? 'Efectivo (al motorizado, directo)' : 'Facturado al negocio' }}</span></p>
                    <p v-if="delivery.external_order_number"><span class="text-arka-text-muted">N° de pedido:</span> <span class="text-arka-text">{{ delivery.external_order_number }}</span></p>
                    <p v-if="delivery.order_total != null"><span class="text-arka-text-muted">Valor del pedido:</span> <span class="text-arka-text">{{ formatCurrency(delivery.order_total, delivery.country) }}</span></p>
                    <p v-if="delivery.order_payment_method === 'transfer'"><span class="text-arka-text-muted">Pago del pedido:</span> <span class="text-arka-text">Transferencia (ya pagado)</span></p>
                    <p v-if="delivery.order_payment_method === 'cash'"><span class="text-arka-text-muted">Cobrar en efectivo:</span> <span class="text-arka-text">{{ formatCurrency(delivery.cash_to_collect, delivery.country) }} · {{ delivery.cash_settled_at ? 'confirmado por el negocio' : (delivery.cash_settlement_requested_at ? 'el motorizado avisó, falta que el negocio confirme' : 'pendiente') }}</span></p>
                </div>
                <div class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                    <p><span class="text-arka-text-muted">Origen:</span> <span class="text-arka-text">{{ delivery.origin_address || `${delivery.origin_lat}, ${delivery.origin_lng}` }}</span></p>
                    <p><span class="text-arka-text-muted">Destino:</span> <span class="text-arka-text">{{ delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}` }}</span></p>
                </div>
                <DeliveryPriceBreakdown v-if="delivery.price_breakdown" class="mt-4" :breakdown="delivery.price_breakdown" :country="delivery.country" />
                <p v-if="delivery.cancellation_reason" class="mt-3 rounded-arka bg-arka-danger/10 p-3 text-sm text-arka-danger">Cancelada: {{ delivery.cancellation_reason }}</p>
                <p v-if="delivery.failure_reason" class="mt-3 rounded-arka bg-arka-danger/10 p-3 text-sm text-arka-danger">Fallida: {{ delivery.failure_reason }}</p>
                <p v-if="delivery.is_return" class="mt-3 text-sm text-arka-warning">
                    Es una devolución{{ delivery.original_delivery ? ` de ${delivery.original_delivery.public_id}` : '' }}.
                </p>
                <p v-if="delivery.return_delivery" class="mt-3 text-sm text-arka-text-muted">
                    Tiene una devolución asociada: {{ delivery.return_delivery.public_id }}.
                </p>
            </section>

            <!-- Códigos de confirmación (pedido explícito del usuario: el admin
                 necesita verlos para resolver disputas — ver App\Models\Delivery::$hidden,
                 acá ya vienen visibles desde el backend). -->
            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Códigos de confirmación</h2>
                <div class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                    <p><span class="text-arka-text-muted">Recogida (lo dicta el negocio):</span> <span class="font-semibold tracking-widest text-arka-text">{{ delivery.pickup_code }}</span></p>
                    <p><span class="text-arka-text-muted">Entrega (lo dicta el destinatario):</span> <span class="font-semibold tracking-widest text-arka-text">{{ delivery.delivery_code }}</span></p>
                </div>
            </section>

            <!-- Reasignar a mano — solo mientras sigue buscando motorizado. -->
            <section v-if="delivery.status === 'searching_courier'" class="rounded-arka bg-arka-card p-6 shadow-xl space-y-3">
                <h2 class="text-lg font-semibold text-arka-text">Reasignar a un motorizado puntual</h2>
                <p class="text-xs text-arka-text-muted">Busca entre todos los motorizados aprobados, sin importar su flota o cooperativa.</p>
                <TextInput
                    class="block w-full"
                    v-model="reassignSearchTerm"
                    placeholder="Ej. Juan Pérez, jperez o FMRQWYPF"
                    @input="runReassignSearch"
                />
                <p v-if="reassignSearching" class="text-sm text-arka-text-muted">Buscando…</p>
                <div v-else-if="reassignResults.length" class="space-y-2">
                    <div v-for="courier in reassignResults" :key="courier.user_id" class="flex items-center justify-between gap-4 rounded-arka bg-arka-base/30 p-3">
                        <div class="min-w-0">
                            <p class="truncate font-medium text-arka-text">{{ courier.name }}</p>
                            <p class="text-sm text-arka-text-muted">
                                {{ courier.vehicle_type }}
                                <span v-if="courier.deliveries_count"> · {{ courier.deliveries_count }} entrega{{ courier.deliveries_count === 1 ? '' : 's' }}</span>
                                <span v-if="!courier.is_available" class="text-arka-warning"> · desconectado</span>
                            </p>
                            <TrustScoreBadge :trust="courier.trust" compact class="mt-1" />
                        </div>
                        <PrimaryButton
                            size="sm"
                            :disabled="!courier.is_available || reassigningUserId === courier.user_id"
                            @click="reassignCourier(courier)"
                        >
                            {{ reassigningUserId === courier.user_id ? 'Enviando…' : 'Enviar oferta' }}
                        </PrimaryButton>
                    </div>
                </div>
                <p v-else-if="!reassignSearching && reassignSearchTerm.trim().length >= 2" class="text-sm text-arka-text-muted">
                    No encontramos ningún motorizado con ese dato.
                </p>
            </section>

            <!-- Calificación que dejó el destinatario desde el link público — pedido
                 explícito del usuario: "las entregas no me muestras la calificación y
                 el comentario del cliente". Siempre visible (no solo si hay
                 calificación) para que quede claro que la sección existe y no se ve
                 "rota" en una entrega que el destinatario todavía no calificó — mismo
                 criterio que "Problemas reportados" de abajo. -->
            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Calificación del destinatario</h2>
                <template v-if="delivery.rating">
                    <p class="mt-2 text-arka-text">
                        <span class="text-arka-warning">{{ '★'.repeat(delivery.rating.rating) }}{{ '☆'.repeat(5 - delivery.rating.rating) }}</span>
                        <span class="ml-2 text-sm text-arka-text-muted">({{ delivery.rating.rating }}/5)</span>
                    </p>
                    <p v-if="delivery.rating.comment" class="mt-2 text-sm text-arka-text-muted">"{{ delivery.rating.comment }}"</p>
                </template>
                <p v-else class="mt-2 text-sm text-arka-text-muted">
                    {{ delivery.status === 'delivered' ? 'El destinatario todavía no calificó esta entrega.' : 'Se podrá calificar una vez entregada.' }}
                </p>
            </section>

            <section v-if="delivery.pickup_photo_path" class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Foto del pedido al recogerlo</h2>
                <img :src="route('admin.deliveries.pickup-photo', delivery.id)" alt="Pedido en el local" class="mt-3 max-w-full rounded-arka" />
            </section>

            <section v-if="delivery.proof_photo_path" class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Foto de evidencia de entrega</h2>
                <img :src="route('admin.deliveries.proof-photo', delivery.id)" alt="Evidencia de la entrega" class="mt-3 max-w-full rounded-arka" />
            </section>

            <section v-if="delivery.courier_wallet_entry || delivery.business_wallet_entry || delivery.payment_method === 'efectivo'" class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Billetera de pagos</h2>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-if="delivery.courier_wallet_entry" class="flex justify-between">
                        <span class="text-arka-text">
                            {{ delivery.courier_wallet_entry.direction === 'platform_owes_courier' ? 'La plataforma le debe al motorizado' : 'El motorizado le debe a la plataforma' }}
                        </span>
                        <span class="font-semibold text-arka-text">{{ formatCurrency(delivery.courier_wallet_entry.amount, delivery.country) }}</span>
                    </li>
                    <li v-if="delivery.business_wallet_entry" class="flex justify-between">
                        <span class="text-arka-text">El negocio le debe a la plataforma</span>
                        <span class="font-semibold text-arka-text">{{ formatCurrency(delivery.business_wallet_entry.amount, delivery.country) }}</span>
                    </li>
                    <li v-if="!delivery.courier_wallet_entry && delivery.payment_method === 'efectivo'" class="text-arka-text-muted">
                        El motorizado cobró exactamente lo que le correspondía — sin saldo pendiente por esta entrega.
                    </li>
                </ul>
            </section>

            <section v-if="delivery.incidents?.length" class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Problemas reportados</h2>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-for="incident in delivery.incidents" :key="incident.id">
                        <p class="text-arka-text">{{ INCIDENT_TYPE_LABEL[incident.type] ?? incident.type }} — {{ incident.description }}</p>
                        <p class="text-xs text-arka-text-muted">{{ incident.reported_by?.name }} · {{ new Date(incident.created_at).toLocaleString('es-EC') }}</p>
                    </li>
                </ul>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Historial</h2>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-for="event in delivery.events" :key="event.id" class="flex justify-between">
                        <span class="text-arka-text">{{ deliveryEventLabel(event, STATUS_LABEL) }} <span v-if="event.caused_by" class="text-arka-text-muted">— {{ event.caused_by.name }}</span></span>
                        <span class="text-arka-text-muted">{{ new Date(event.created_at).toLocaleString('es-EC') }}</span>
                    </li>
                </ul>
            </section>
        </div></div>
    </AdminLayout>
</template>
