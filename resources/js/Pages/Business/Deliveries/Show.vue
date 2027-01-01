<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useForm, Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DangerButton from '@/Components/DangerButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TrustScoreBadge from '@/Components/TrustScoreBadge.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import DeliveryPriceBreakdown from '@/Components/DeliveryPriceBreakdown.vue';
import FleetMap from '@/Components/FleetMap.vue';
import { confirmDialog } from '@/Utils/confirmDialog';
import { formatCurrency } from '@/Utils/currency';
import { deliveryEventLabel } from '@/Utils/deliveryEventLabel';

const props = defineProps({
    delivery: { type: Object, required: true },
    country: { type: Object, required: true },
});

// Pedido explícito del usuario: "el negocio debería enviárselo al cliente
// por mensaje" — reenvío manual del código de entrega por si el cliente no
// lo tiene a la mano (perdió el WhatsApp automático o el link de
// seguimiento). Mismo criterio que el resto de los wa.me directos de la
// app: solo dígitos en el teléfono, sin pasar por el número oficial de
// Arka01 (acá es el propio negocio escribiéndole a su cliente).
function sendDeliveryCodeToRecipient() {
    const phone = props.delivery.recipient_phone.replace(/\D/g, '');
    const message = `Hola! Tu código de entrega es: ${props.delivery.delivery_code}. Dáselo al motorizado cuando te entregue tu pedido.`;
    window.open(`https://wa.me/${phone}?text=${encodeURIComponent(message)}`, '_blank');
}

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

const CANCELLABLE = ['created', 'searching_courier', 'courier_assigned', 'to_pickup', 'arrived_pickup'];

const cancelling = ref(false);
const cancelForm = useForm({ reason: '' });

// Cobro contra entrega (pedido explícito del usuario): el negocio confirma
// que recibió el efectivo del motorizado desde acá mismo — no depende de
// que el motorizado haya avisado primero (cash_settlement_requested_at
// puede estar vacío y aun así el negocio confirma directo).
const settlingCash = ref(false);
const settleCashForm = useForm({});

async function confirmCashSettlement() {
    if (! (await confirmDialog('¿Confirmas que ya recibiste el efectivo de esta entrega?'))) return;
    settlingCash.value = true;
    settleCashForm.post(route('business.deliveries.confirm-cash-settlement', props.delivery.id), {
        onFinish: () => (settlingCash.value = false),
    });
}

async function submitCancel() {
    if (! (await confirmDialog('¿Cancelar esta entrega?', { danger: true }))) return;
    cancelForm.post(route('business.deliveries.cancel', props.delivery.id), {
        onSuccess: () => (cancelling.value = false),
    });
}

// Seguimiento en vivo compartible (vertical Delivery, Fase 9) — enlace de
// solo lectura, sin cuenta, para pasarle al destinatario.
const copyingLink = ref(false);
const linkCopied = ref(false);

async function copyTrackingLink() {
    copyingLink.value = true;
    linkCopied.value = false;
    try {
        const { data } = await axios.get(route('business.deliveries.tracking-link', props.delivery.id));
        await navigator.clipboard.writeText(data.url);
        linkCopied.value = true;
    } finally {
        copyingLink.value = false;
    }
}

// Incidencias (vertical Delivery, Fase 6) — reportar un problema, visible
// para el admin ante una disputa.
const reportingIncident = ref(false);
const incidentForm = useForm({ type: 'otro', description: '' });

function submitIncident() {
    incidentForm.post(route('business.deliveries.incidents.store', props.delivery.id), {
        onSuccess: () => {
            reportingIncident.value = false;
            incidentForm.reset();
        },
    });
}

// Devolución (vertical Delivery, Fase 6) — una entrega nueva con
// origen/destino invertidos, ver DeliveryLifecycle::createReturn().
const returnForm = useForm({ reason: '' });

async function requestReturn() {
    if (! (await confirmDialog('¿Pedir la devolución de esta entrega al negocio?'))) return;
    returnForm.post(route('business.deliveries.request-return', props.delivery.id));
}

// Ampliar búsqueda (pedido explícito del usuario: "que no deje de buscar...
// quiere buscar en público o en cooperativa") — solo aparece cuando la
// flota propia ya se agotó sin encontrar a nadie (pool_exhausted_at), nunca
// automático: lo decide el negocio tocando uno de estos dos botones.
const expandingPool = ref(null);
const expandSearchError = ref('');

function expandSearch(pool) {
    expandingPool.value = pool;
    expandSearchError.value = '';
    useForm({ pool }).post(route('business.deliveries.expand-search', props.delivery.id), {
        preserveScroll: true,
        onError: (errors) => (expandSearchError.value = errors.pool ?? ''),
        onFinish: () => (expandingPool.value = null),
    });
}

// Mapa de la flota propia (pedido explícito del usuario: "necesito que se
// vea el tema del mapa, se vean los motorizados que yo tengo en mi flota y
// que están cercanos a un punto de retiro... y que están disponibles para
// asignar fácilmente") — reemplaza tener que escribir un nombre a ciegas:
// ya viene ordenado por cercanía real al punto de recogida, con su estado
// (disponible/ocupado/desconectado) para decidir de un vistazo.
const fleetCouriers = ref([]);
const FLEET_STATUS_COLOR = { available: '#19B982', busy: '#f59e0b', offline: '#94a3b8' };
const FLEET_STATUS_LABEL = { available: 'Disponible', busy: 'En otra entrega', offline: 'Desconectado' };

async function fetchFleetMap() {
    if (props.delivery.status !== 'searching_courier') return;
    const { data } = await window.axios.get(route('business.deliveries.fleet-map', props.delivery.id));
    fleetCouriers.value = data.couriers;
}

const fleetMapMarkers = computed(() => {
    const markers = [
        { id: 'origin', type: 'origin', lat: Number(props.delivery.origin_lat), lng: Number(props.delivery.origin_lng) },
    ];

    fleetCouriers.value
        .filter((courier) => courier.lat != null)
        .forEach((courier) => markers.push({
            id: `courier-${courier.user_id}`,
            lat: courier.lat,
            lng: courier.lng,
            label: courier.name,
            color: FLEET_STATUS_COLOR[courier.operational_status],
        }));

    return markers;
});

// Asignar a mano un motorizado puntual (pedido explícito del usuario: "no
// debería poner para... enviar a un motorizado en específico el delivery")
// — disponible de inmediato mientras se sigue buscando, sin esperar a que
// se agote la cola automática. Mismo buscador flexible que ya usa Mi
// Flota (nombre, usuario o código), pero acá asigna en vez de invitar.
const assignSearchTerm = ref('');
const assignResults = ref([]);
const assignSearching = ref(false);
const assigningUserId = ref(null);
let assignSearchTimeout = null;

async function fetchAssignResults(term) {
    assignSearching.value = true;
    try {
        const { data } = await window.axios.get(route('business.fleet.search-couriers'), { params: { q: term } });
        assignResults.value = data.couriers;
    } finally {
        assignSearching.value = false;
    }
}

function runAssignSearch() {
    clearTimeout(assignSearchTimeout);
    if (assignSearchTerm.value.trim().length < 2) {
        assignResults.value = [];
        return;
    }
    assignSearchTimeout = setTimeout(() => fetchAssignResults(assignSearchTerm.value), 300);
}

// Pedido explícito del usuario: "un motorizado se puede llevar varios
// pedidos... puede ser que no quede cerca de su ruta, pero solo tengo ese
// motorizado disponible y necesito sacar el pedido" — asignar a alguien ya
// ocupado nunca estuvo bloqueado del lado del backend, solo se confirma acá
// para que quien asigna sepa conscientemente que lo está apilando.
async function assignCourier(courier) {
    if (courier.active_deliveries_count > 0) {
        const plural = courier.active_deliveries_count === 1 ? 'otro pedido' : `otros ${courier.active_deliveries_count} pedidos`;
        if (! (await confirmDialog(`${courier.name} ya lleva ${plural} en curso. ¿Ofrecerle igual esta entrega?`))) return;
    }

    assigningUserId.value = courier.user_id;
    useForm({ courier_user_id: courier.user_id }).post(route('business.deliveries.assign-courier', props.delivery.id), {
        preserveScroll: true,
        onFinish: () => (assigningUserId.value = null),
    });
}

// Tiempo real (vertical Delivery) — canal privado de esta entrega puntual
// (ver routes/channels.php, delivery.{id}): recarga la prop `delivery` sola
// cuando el motorizado avanza de estado o actualiza su posición, en vez de
// depender de que el negocio recargue la página a mano.
// Pedido explícito del usuario: "indicarle al negocio que el motorizado no
// la tomó" — venció el cronómetro de la oferta puntual, o el motorizado la
// rechazó a mano (ver App\Events\DeliveryOfferNotTaken). Solo informativo,
// `delivery.status` no cambia (sigue en "searching_courier" mientras la
// cola avanza) — por eso necesita su propio evento aparte del de estado.
const offerNotTakenMessage = ref('');
let offerNotTakenTimeout = null;

function showOfferNotTakenMessage(event) {
    const who = event.courier_name ?? 'El motorizado';
    const what = event.reason === 'rejected' ? 'rechazó la oferta' : 'no respondió a tiempo';
    offerNotTakenMessage.value = event.pool_exhausted
        ? `${who} ${what} y ya no queda nadie más de tu flota disponible.`
        : `${who} ${what} — pasando a ofrecérsela al siguiente de tu flota.`;

    clearTimeout(offerNotTakenTimeout);
    offerNotTakenTimeout = setTimeout(() => (offerNotTakenMessage.value = ''), 8000);
}

onMounted(() => {
    fetchFleetMap();
    window.Echo.private(`delivery.${props.delivery.id}`)
        .listen('.delivery.status.updated', () => router.reload({ only: ['delivery'] }))
        .listen('.courier.location.updated', () => {
            router.reload({ only: ['delivery'] });
            fetchFleetMap();
        })
        .listen('.delivery.offer.not-taken', showOfferNotTakenMessage);
});

onBeforeUnmount(() => {
    window.Echo.leave(`delivery.${props.delivery.id}`);
    clearTimeout(offerNotTakenTimeout);
});
</script>

<template>
    <Head :title="delivery.external_order_number ? `Pedido #${delivery.external_order_number}` : `Entrega a ${delivery.recipient_name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('business.deliveries.index')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Entregas
                </Link>
                <!-- Pedido explícito del usuario: "colócale el número de
                     orden arriba, que nos manda el negocio como tal" — el
                     primer dato que el negocio reconoce de un vistazo es SU
                     PROPIO número de pedido (el que mandó al crear la
                     entrega, ej. desde Piqueos), no el nombre del
                     destinatario. -->
                <h2 class="font-semibold text-xl text-arka-text leading-tight">
                    <template v-if="delivery.external_order_number">Pedido #{{ delivery.external_order_number }}</template>
                    <template v-else>{{ delivery.recipient_name }}</template>
                </h2>
                <p v-if="delivery.external_order_number" class="text-sm text-arka-text-muted">{{ delivery.recipient_name }}</p>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-4 rounded-arka bg-arka-primary/10">
                    <p class="text-sm font-medium text-arka-primary">Estado: {{ STATUS_LABEL[delivery.status] ?? delivery.status }}</p>
                    <p v-if="delivery.cancellation_reason" class="mt-1 text-xs text-arka-text-muted">Motivo: {{ delivery.cancellation_reason }}</p>
                    <p v-if="delivery.failure_reason" class="mt-1 text-xs text-arka-danger">Motivo del fallo: {{ delivery.failure_reason }}</p>
                </div>

                <!-- Pedido explícito del usuario: "indicarle al negocio que
                     el motorizado no la tomó" — en vivo, mientras sigue
                     mirando esta pantalla (ver DeliveryOfferNotTaken). Se
                     borra sola a los pocos segundos, no hace falta
                     cerrarla a mano. -->
                <div v-if="offerNotTakenMessage" class="p-4 rounded-arka bg-arka-warning/10 border border-arka-warning/30">
                    <p class="text-sm font-medium text-arka-warning">{{ offerNotTakenMessage }}</p>
                </div>

                <!-- Código de recogida (vertical Delivery) — dictárselo de
                     palabra al motorizado cuando llegue al local, nunca
                     mostrárselo a él en pantalla. Deja de servir una vez
                     recogido. -->
                <div v-if="!['picked_up', 'in_transit', 'arrived_destination', 'delivered', 'cancelled', 'delivery_failed'].includes(delivery.status)" class="p-4 bg-arka-card shadow rounded-arka text-center">
                    <p class="text-sm text-arka-text-muted">Código de recogida — dáselo al motorizado cuando llegue al local</p>
                    <p class="mt-1 text-2xl font-bold text-arka-primary tracking-widest">{{ delivery.pickup_code }}</p>
                </div>

                <!-- Código de entrega (pedido explícito del usuario): es el
                     que el cliente ya ve desde el inicio en su seguimiento
                     público y le da al motorizado al recibir el pedido —
                     acá solo por si el cliente lo pierde y llama al negocio
                     preguntando. El motorizado nunca lo ve en su app. -->
                <div v-if="['picked_up', 'in_transit', 'arrived_destination'].includes(delivery.status)" class="p-4 bg-arka-card shadow rounded-arka text-center">
                    <p class="text-sm text-arka-text-muted">Código de entrega del cliente — por si lo pierde y le pregunta</p>
                    <p class="mt-1 text-2xl font-bold text-arka-primary tracking-widest">{{ delivery.delivery_code }}</p>
                    <!-- Pedido explícito del usuario: "el negocio debería
                         enviárselo al cliente por mensaje" — además del
                         WhatsApp automático que ya le llega al cliente, el
                         negocio puede reenviárselo él mismo si no lo tiene a
                         la mano. -->
                    <SecondaryButton v-if="delivery.recipient_phone" class="mt-3" @click="sendDeliveryCodeToRecipient">
                        Enviar código por WhatsApp al cliente
                    </SecondaryButton>
                </div>

                <!-- Mapa de la flota propia + asignación a mano (pedido
                     explícito del usuario) — disponible de inmediato
                     mientras se sigue buscando automáticamente. Es una
                     oferta igual que cualquier otra: el motorizado todavía
                     debe aceptarla. -->
                <div v-if="delivery.status === 'searching_courier'" class="bg-arka-card shadow rounded-arka overflow-hidden">
                    <FleetMap :markers="fleetMapMarkers" :dark="false" height="240px" />
                    <div class="p-4 sm:p-6 space-y-4">
                        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <p class="text-xs font-semibold uppercase tracking-wider text-arka-primary">Asignación rápida</p>
                                <h3 class="mt-1 text-lg font-medium text-arka-text">Elige quién llevará esta entrega</h3>
                                <p class="mt-1 text-sm text-arka-text-muted">Primero mostramos tu flota más cercana. El motorizado debe aceptar la oferta.</p>
                            </div>
                            <span class="shrink-0 rounded-full bg-arka-primary/10 px-3 py-1 text-xs font-semibold text-arka-primary">
                                {{ fleetCouriers.filter((courier) => courier.operational_status === 'available').length }} disponibles
                            </span>
                        </div>
                        <div class="flex items-center gap-3 rounded-arka bg-arka-base/40 px-3 py-2 text-xs text-arka-text-muted">
                            <span class="h-2.5 w-2.5 rounded-full bg-arka-primary"></span>
                            <span>Más cerca del punto de recogida</span>
                            <span class="ml-auto">{{ fleetCouriers.length }} en tu flota</span>
                        </div>
                        <p v-if="!fleetCouriers.length" class="text-sm text-arka-text-muted">Todavía no tienes motorizados en tu flota.</p>
                        <div v-else class="space-y-2">
                            <div v-for="courier in fleetCouriers" :key="courier.user_id" class="flex items-center justify-between gap-4 rounded-arka border border-transparent bg-arka-base/30 p-3 transition hover:border-arka-primary/30 hover:bg-arka-primary/5">
                                <div class="min-w-0">
                                    <p class="text-arka-text font-medium truncate flex items-center gap-2">
                                        {{ courier.name }}
                                        <span
                                            class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium"
                                            :style="{ backgroundColor: `${FLEET_STATUS_COLOR[courier.operational_status]}26`, color: FLEET_STATUS_COLOR[courier.operational_status] }"
                                        >{{ FLEET_STATUS_LABEL[courier.operational_status] }}</span>
                                    </p>
                                    <p class="text-sm text-arka-text-muted">
                                        <span v-if="courier.distance_km != null">{{ courier.distance_km }} km del punto de recogida</span>
                                        <span v-else>Sin ubicación reciente</span>
                                        <!-- Pedido explícito del usuario: "un motorizado se puede
                                             llevar varios pedidos" — ocupado NO es lo mismo que
                                             desconectado, se le puede seguir asignando a propósito. -->
                                        <span v-if="courier.active_deliveries_count > 0"> · lleva {{ courier.active_deliveries_count }} pedido{{ courier.active_deliveries_count === 1 ? '' : 's' }} en curso</span>
                                    </p>
                                </div>
                                <PrimaryButton
                                    size="sm"
                                    :disabled="courier.operational_status === 'offline' || assigningUserId === courier.user_id"
                                    @click="assignCourier(courier)"
                                >
                                    {{ assigningUserId === courier.user_id ? 'Enviando…' : 'Enviar oferta' }}
                                </PrimaryButton>
                            </div>
                        </div>

                        <div class="border-t border-arka-border pt-4">
                            <div class="mb-3 flex items-center justify-between gap-3">
                                <div>
                                    <h4 class="text-sm font-semibold text-arka-text">Buscar otro motorizado</h4>
                                    <p class="mt-1 text-xs text-arka-text-muted">Busca por nombre, usuario o código, incluso fuera de tu flota.</p>
                                </div>
                                <span class="rounded-full bg-arka-base px-2 py-1 text-[11px] text-arka-text-muted">Búsqueda global</span>
                            </div>
                            <div class="space-y-3">
                                <TextInput
                                    class="block w-full"
                                    v-model="assignSearchTerm"
                                    placeholder="Buscar por nombre, usuario o código…"
                                    @input="runAssignSearch"
                                />

                                <p v-if="assignSearching" class="text-sm text-arka-text-muted">Buscando…</p>

                                <div v-else-if="assignResults.length" class="space-y-2">
                                    <div v-for="courier in assignResults" :key="courier.user_id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                                        <div class="min-w-0">
                                            <p class="text-arka-text font-medium truncate flex items-center gap-2">
                                                {{ courier.name }}
                                                <span v-if="courier.status === 'member'" class="shrink-0 rounded-full bg-arka-primary/15 px-2 py-0.5 text-[11px] font-medium text-arka-primary-bright">De tu flota</span>
                                                <span v-else-if="courier.status === 'pending'" class="shrink-0 rounded-full bg-arka-warning/15 px-2 py-0.5 text-[11px] font-medium text-arka-warning">Invitación pendiente</span>
                                                <span v-else class="shrink-0 rounded-full bg-arka-text-muted/15 px-2 py-0.5 text-[11px] font-medium text-arka-text-muted">Fuera de tu flota</span>
                                            </p>
                                            <p class="text-sm text-arka-text-muted">
                                                {{ courier.vehicle_type }}
                                                <span v-if="courier.deliveries_count"> · {{ courier.deliveries_count }} entrega{{ courier.deliveries_count === 1 ? '' : 's' }}</span>
                                                <span v-if="!courier.is_available" class="text-arka-warning"> · desconectado</span>
                                            </p>
                                            <TrustScoreBadge :trust="courier.trust" compact class="mt-1" />
                                        </div>
                                        <PrimaryButton
                                            size="sm"
                                            :disabled="!courier.is_available || assigningUserId === courier.user_id"
                                            @click="assignCourier(courier)"
                                        >
                                            {{ assigningUserId === courier.user_id ? 'Enviando…' : 'Enviar oferta' }}
                                        </PrimaryButton>
                                    </div>
                                </div>

                                <p v-else-if="!assignSearching && assignSearchTerm.trim().length >= 2" class="text-sm text-arka-text-muted">
                                    No encontramos ningún motorizado con ese dato.
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Flota agotada sin encontrar a nadie (pedido explícito del
                     usuario: "que no deje de buscar") — la entrega sigue
                     abierta para que alguien de la flota la reclame a mano
                     mientras tanto; esto ofrece ampliar la búsqueda. -->
                <div v-if="delivery.status === 'searching_courier' && delivery.pool_exhausted_at" class="p-4 rounded-arka bg-arka-warning/10 border border-arka-warning/30">
                    <p class="text-sm font-medium text-arka-warning">No encontramos un motorizado disponible en tu flota.</p>
                    <p class="mt-1 text-xs text-arka-text-muted">
                        Sigue abierta por si alguien de tu flota se conecta y la reclama a mano. También puedes ampliar la búsqueda:
                    </p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <SecondaryButton :disabled="expandingPool !== null" @click="expandSearch('cooperative')">
                            {{ expandingPool === 'cooperative' ? 'Buscando…' : 'Buscar en cooperativa' }}
                        </SecondaryButton>
                        <SecondaryButton :disabled="expandingPool !== null" @click="expandSearch('public')">
                            {{ expandingPool === 'public' ? 'Buscando…' : 'Buscar en motorizados públicos' }}
                        </SecondaryButton>
                    </div>
                    <p v-if="expandSearchError" class="mt-2 text-xs text-arka-warning">
                        {{ expandSearchError }}
                        <Link :href="route('business.delivery-cooperative.edit')" class="underline">Elegir una cooperativa &rarr;</Link>
                    </p>
                </div>

                <!-- Detalle del pedido, estilo ticket (pedido explícito del
                     usuario: "colócale el número de orden arriba... y
                     estructúralo así como se lo estructuramos en app al
                     motorizado") — mismas secciones y el mismo orden que
                     `_ticketCard()` en delivery_detail_screen.dart
                     (Flutter): el número de pedido va primero, después
                     "Datos del cliente" y "Productos y notas", con líneas
                     punteadas separando cada bloque en vez de una lista
                     plana de párrafos. -->
                <div class="bg-arka-card shadow rounded-arka overflow-hidden">
                    <div class="p-4 sm:p-6">
                        <p class="text-xs font-semibold uppercase tracking-wider text-arka-primary">Detalle del pedido</p>
                        <p class="mt-1 text-lg font-bold text-arka-text">
                            Pedido #{{ delivery.external_order_number || delivery.public_id }}
                        </p>
                    </div>

                    <div class="border-t border-dashed border-arka-border"></div>

                    <div class="p-4 sm:p-6 space-y-2 text-sm">
                        <p class="text-xs font-semibold uppercase tracking-wider text-arka-text-muted">Datos del cliente</p>
                        <div class="flex items-start justify-between gap-4">
                            <span class="text-arka-text-muted">Destinatario</span>
                            <span class="text-right text-arka-text">{{ delivery.recipient_name }} · {{ delivery.recipient_phone }}</span>
                        </div>
                        <div v-if="delivery.secondary_contact_phone" class="flex items-start justify-between gap-4">
                            <span class="text-arka-text-muted">Contacto secundario</span>
                            <span class="text-right text-arka-text">{{ delivery.secondary_contact_name || 'Quien hizo el pedido' }} · {{ delivery.secondary_contact_phone }}</span>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <span class="text-arka-text-muted">Origen</span>
                            <span class="text-right text-arka-text">{{ [delivery.origin_sector, delivery.origin_address || `${delivery.origin_lat}, ${delivery.origin_lng}`].filter(Boolean).join(' — ') }}</span>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <span class="text-arka-text-muted">Destino</span>
                            <span class="text-right text-arka-text">{{ [delivery.destination_sector, delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}`].filter(Boolean).join(' — ') }}</span>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <span class="text-arka-text-muted">Distancia</span>
                            <span class="text-right text-arka-text">{{ delivery.distance_km }} km</span>
                        </div>
                    </div>

                    <div class="border-t border-dashed border-arka-border"></div>

                    <div class="p-4 sm:p-6 space-y-2 text-sm">
                        <p class="text-xs font-semibold uppercase tracking-wider text-arka-text-muted">Productos y notas</p>

                        <!-- Mismo criterio que el ticket de la app: `package_description`
                             es solo un resumen libre y se repite con
                             `order_items` cuando el pedido ya viene
                             detallado — acá solo se muestra uno u otro. -->
                        <p v-if="!delivery.order_items?.length && delivery.package_description" class="rounded-arka bg-arka-base/50 p-2 text-arka-text">
                            {{ delivery.package_description }}
                        </p>
                        <ul v-if="delivery.order_items?.length" class="ms-4 list-disc text-arka-text">
                            <li v-for="(item, index) in delivery.order_items" :key="index">
                                {{ item.quantity ? `${item.quantity}x ` : '' }}{{ item.name }}
                                <span v-if="item.notes" class="text-arka-text-muted"> — {{ item.notes }}</span>
                            </li>
                        </ul>

                        <div v-if="delivery.order_total != null" class="flex items-center justify-between gap-4 pt-1">
                            <span class="text-arka-text-muted">Subtotal</span>
                            <span class="text-arka-text">{{ formatCurrency(delivery.order_total, country) }}</span>
                        </div>
                        <div v-if="delivery.price_breakdown" class="flex items-center justify-between gap-4">
                            <span class="text-arka-text-muted">Envío</span>
                            <span class="text-arka-text">{{ formatCurrency(delivery.price_breakdown.total_price, country) }}</span>
                        </div>
                        <div v-if="delivery.order_total != null && delivery.price_breakdown" class="flex items-center justify-between gap-4 border-t border-arka-border pt-2 font-semibold">
                            <span class="text-arka-text">Total</span>
                            <span class="text-arka-text">{{ formatCurrency(delivery.order_total + delivery.price_breakdown.total_price, country) }}</span>
                        </div>

                        <p v-if="delivery.notes" class="rounded-arka bg-arka-warning/10 border border-arka-warning/30 p-2 text-arka-text">
                            <span class="font-semibold text-arka-warning">Nota del pedido:</span> {{ delivery.notes }}
                        </p>
                    </div>

                    <div class="border-t border-dashed border-arka-border"></div>

                    <div class="p-4 sm:p-6 space-y-2 text-sm">
                        <p v-if="delivery.payment_method" class="flex items-center justify-between gap-4">
                            <span class="text-arka-text-muted">Cómo se cobró</span>
                            <span class="text-arka-text">{{ delivery.payment_method === 'efectivo' ? 'Efectivo (al motorizado, directo)' : 'Facturado' }}</span>
                        </p>
                        <p v-if="delivery.order_payment_method === 'transfer'" class="flex items-center justify-between gap-4">
                            <span class="text-arka-text-muted">Pago del pedido</span>
                            <span class="text-arka-primary">Transferencia — ya pagado, el motorizado no cobra nada</span>
                        </p>
                        <template v-if="delivery.order_payment_method === 'cash'">
                            <p class="flex items-center justify-between gap-4">
                                <span class="text-arka-text-muted">Cobrar en efectivo</span>
                                <span class="text-lg font-bold text-arka-warning">{{ formatCurrency(delivery.cash_to_collect, country) }}</span>
                            </p>
                            <p class="flex items-start justify-between gap-4">
                                <span class="text-arka-text-muted">Efectivo entregado por el motorizado</span>
                                <span class="text-right" :class="delivery.cash_settled_at ? 'text-arka-primary' : 'text-arka-warning'">
                                    <template v-if="delivery.cash_settled_at">Confirmado — {{ new Date(delivery.cash_settled_at).toLocaleString('es-EC') }}</template>
                                    <template v-else-if="delivery.cash_settlement_requested_at">El motorizado avisó que ya pagó ({{ new Date(delivery.cash_settlement_requested_at).toLocaleString('es-EC') }}) — falta que lo confirmes</template>
                                    <template v-else>Pendiente</template>
                                </span>
                            </p>
                            <PrimaryButton v-if="!delivery.cash_settled_at" :disabled="settlingCash" @click="confirmCashSettlement">
                                Confirmar que recibí el efectivo
                            </PrimaryButton>
                        </template>
                        <p v-if="delivery.tip_amount" class="flex items-center justify-between gap-4">
                            <span class="text-arka-text-muted">Propina del cliente</span>
                            <span class="text-arka-text">{{ formatCurrency(delivery.tip_amount, country) }} — va directo al motorizado</span>
                        </p>
                        <p v-if="delivery.business_wallet_entry" class="flex items-center justify-between gap-4">
                            <span class="text-arka-text-muted">Le debes a la plataforma por esta entrega</span>
                            <span class="text-arka-text">{{ formatCurrency(delivery.business_wallet_entry.amount, country) }}</span>
                        </p>
                        <div v-if="delivery.courier" class="flex items-center gap-2">
                            <span class="text-arka-text-muted">Motorizado:</span>
                            <UserAvatar :user="delivery.courier" size-class="h-6 w-6 text-xs" />
                            <span class="text-arka-text">{{ delivery.courier.full_name }}</span>
                        </div>
                        <p v-if="delivery.is_return"><span class="text-arka-warning">Esta es una devolución</span> de la entrega original.</p>
                        <p v-if="delivery.return_delivery">
                            <Link :href="route('business.deliveries.show', delivery.return_delivery.id)" class="text-arka-primary">
                                Ver la devolución de esta entrega &rarr;
                            </Link>
                        </p>
                        <div class="pt-2 flex flex-wrap gap-2">
                            <SecondaryButton type="button" :disabled="copyingLink" @click="copyTrackingLink">
                                {{ linkCopied ? 'Enlace copiado' : 'Copiar enlace de seguimiento' }}
                            </SecondaryButton>
                            <PrimaryButton v-if="delivery.can_request_return" type="button" @click="requestReturn">
                                Pedir devolución
                            </PrimaryButton>
                        </div>
                    </div>
                </div>

                <DeliveryPriceBreakdown v-if="delivery.price_breakdown" :breakdown="delivery.price_breakdown" :country="country" />

                <div v-if="delivery.pickup_photo_path" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Foto del pedido al recogerlo</h3>
                    <img :src="route('business.deliveries.pickup-photo', delivery.id)" alt="Pedido en el local" class="max-w-full rounded-arka" />
                </div>

                <div v-if="delivery.proof_photo_path" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Foto de evidencia</h3>
                    <img :src="route('business.deliveries.proof-photo', delivery.id)" alt="Evidencia de la entrega" class="max-w-full rounded-arka" />
                </div>

                <!-- Calificación del destinatario (pedido explícito del usuario: "las
                     entregas no me muestras la calificación y el comentario del
                     cliente") — solo tiene sentido una vez entregada. -->
                <div v-if="delivery.status === 'delivered'" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Calificación del destinatario</h3>
                    <template v-if="delivery.rating">
                        <p class="text-arka-text">
                            <span class="text-arka-warning">{{ '★'.repeat(delivery.rating.rating) }}{{ '☆'.repeat(5 - delivery.rating.rating) }}</span>
                            <span class="ml-2 text-sm text-arka-text-muted">({{ delivery.rating.rating }}/5)</span>
                        </p>
                        <p v-if="delivery.rating.comment" class="mt-2 text-sm text-arka-text-muted">"{{ delivery.rating.comment }}"</p>
                    </template>
                    <p v-else class="text-sm text-arka-text-muted">El destinatario todavía no calificó esta entrega.</p>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Historial</h3>
                    <ul class="space-y-2 text-sm">
                        <li v-for="event in delivery.events" :key="event.id" class="flex justify-between">
                            <span class="text-arka-text">{{ deliveryEventLabel(event, STATUS_LABEL) }}</span>
                            <span class="text-arka-text-muted">{{ new Date(event.created_at).toLocaleString('es-EC') }}</span>
                        </li>
                    </ul>
                </div>

                <div v-if="CANCELLABLE.includes(delivery.status)" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <TextInput v-model="cancelForm.reason" class="block w-full" placeholder="Motivo de cancelación (opcional)" />
                    <DangerButton class="mt-3" @click="submitCancel">Cancelar entrega</DangerButton>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-medium text-arka-text">Problemas reportados</h3>
                        <SecondaryButton v-if="!reportingIncident" type="button" @click="reportingIncident = true">Reportar un problema</SecondaryButton>
                    </div>

                    <form v-if="reportingIncident" @submit.prevent="submitIncident" class="mt-4 space-y-3">
                        <div>
                            <InputLabel value="Tipo de problema" />
                            <select v-model="incidentForm.type" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option v-for="(label, key) in INCIDENT_TYPE_LABEL" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel value="Descripción" />
                            <TextInput class="mt-1 block w-full" v-model="incidentForm.description" required />
                        </div>
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="incidentForm.processing">Reportar</PrimaryButton>
                            <SecondaryButton type="button" @click="reportingIncident = false">Cancelar</SecondaryButton>
                        </div>
                    </form>

                    <ul class="mt-4 space-y-2 text-sm">
                        <li v-for="incident in delivery.incidents" :key="incident.id">
                            <p class="text-arka-text">{{ INCIDENT_TYPE_LABEL[incident.type] ?? incident.type }} — {{ incident.description }}</p>
                            <p class="text-xs text-arka-text-muted">{{ incident.reported_by?.name }} · {{ new Date(incident.created_at).toLocaleString('es-EC') }}</p>
                        </li>
                    </ul>
                    <p v-if="!delivery.incidents?.length" class="mt-2 text-sm text-arka-text-muted">Sin problemas reportados.</p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
