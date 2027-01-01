<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import axios from 'axios';
import FleetMap from '@/Components/FleetMap.vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import DeliveryPriceBreakdown from '@/Components/DeliveryPriceBreakdown.vue';

// Página pública (vertical Delivery, Fase 9) — calco de Public/RideTracking.vue.
// No usa AuthenticatedLayout a propósito: quien la abre no tiene sesión.
const props = defineProps({
    delivery: { type: Object, required: true },
    statusUrl: { type: String, required: true },
    rateUrl: { type: String, required: true },
    tipUrl: { type: String, required: true },
});

const current = ref(props.delivery);
let poller = null;

// Pedido explícito del usuario: "que ese card funcione como un modal que
// suba desde abajo y se minimice para ver la información y el mapa que
// cubra toda la pantalla" — antes la lámina siempre ocupaba hasta 65vh,
// tapando el mapa casi entero en un celular. Arranca minimizada (el mapa
// manda) y se expande con un toque en la manija; se auto-expande al
// entregarse porque ahí es cuando de verdad hace falta ver/usar la
// calificación, no el mapa.
const sheetExpanded = ref(props.delivery.status === 'delivered');

const STATUS_LABELS = {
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

const LIVE_STATUSES = ['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination'];
const isLive = (status) => LIVE_STATUSES.includes(status);

// Trazado del recorrido + tiempo estimado (pedido explícito del usuario:
// "siempre un poquito más por arriba, por el tema del tráfico") — se
// calcula del lado del servidor (PublicDeliveryTrackingController), que sí
// puede llamar a Google Routes; esta página pública no tiene sesión para
// pedirlo ella misma.
const routeCoords = computed(() => current.value.route?.coords ?? []);
const etaMinutes = computed(() => current.value.route?.eta_minutes ?? null);

async function refresh() {
    try {
        const response = await fetch(props.statusUrl, { headers: { Accept: 'application/json' } });
        if (!response.ok) return;
        const wasDelivered = current.value.status === 'delivered';
        current.value = await response.json();
        if (!wasDelivered && current.value.status === 'delivered') sheetExpanded.value = true;
    } catch {
        // Si falla un ping puntual (red intermitente), simplemente se reintenta en el próximo tick.
    }
}

onMounted(() => {
    if (isLive(current.value.status)) {
        poller = setInterval(() => {
            refresh();
            if (!isLive(current.value.status) && poller) {
                clearInterval(poller);
            }
        }, 8000);
    }
});

onBeforeUnmount(() => {
    if (poller) clearInterval(poller);
});

// Calificación automática del motorizado (pedido explícito del usuario) —
// sin cuenta, desde el mismo link firmado, solo cuando ya se entregó y
// todavía no se calificó. `current.rating` llega en null hasta que se envía.
const selectedStars = ref(0);
const hoveredStar = ref(0);
const comment = ref('');
const submittingRating = ref(false);
const ratingError = ref('');

async function submitRating() {
    if (selectedStars.value < 1) return;

    submittingRating.value = true;
    ratingError.value = '';
    try {
        const { data } = await axios.post(props.rateUrl, {
            rating: selectedStars.value,
            comment: comment.value || null,
        });
        current.value = { ...current.value, rating: data.rating };
    } catch (error) {
        ratingError.value = error.response?.data?.errors?.rating?.[0] ?? 'No se pudo enviar la calificación.';
    } finally {
        submittingRating.value = false;
    }
}

// Propina al motorizado (pedido explícito del usuario: botones de
// $0.50/$1/$1.50/$2/$3) — va directo a él, en efectivo junto con el
// pedido; tocar el mismo monto otra vez la quita (ver
// PublicDeliveryTrackingController::tip()).
const TIP_AMOUNTS = [0.5, 1, 1.5, 2, 3];
const tipping = ref(false);
const tipError = ref('');

function formatTipAmount(amount) {
    // Bug real reportado por el usuario ("o.toFixed is not a function") —
    // `tip_amount` puede llegar como string desde el backend (cast
    // `decimal:2` de Eloquent al leerlo directo, ver
    // PublicDeliveryTrackingController::tip()); Number() lo deja number sin
    // importar de cuál de los dos caminos haya llegado.
    const value = Number(amount);
    return value % 1 === 0 ? `$${value}` : `$${value.toFixed(2)}`;
}

async function toggleTip(amount) {
    tipping.value = true;
    tipError.value = '';
    try {
        const { data } = await axios.post(props.tipUrl, { amount });
        current.value = { ...current.value, tip_amount: data.tip_amount };
    } catch (error) {
        tipError.value = error.response?.data?.errors?.amount?.[0] ?? 'No se pudo guardar la propina.';
    } finally {
        tipping.value = false;
    }
}

const mapMarkers = computed(() => {
    const markers = [
        { id: 'origin', lat: Number(current.value.origin_lat), lng: Number(current.value.origin_lng), label: 'Recogida' },
        { id: 'destination', lat: Number(current.value.destination_lat), lng: Number(current.value.destination_lng), label: 'Destino' },
    ];

    if (current.value.courier_lat != null) {
        markers.push({
            id: 'courier',
            lat: Number(current.value.courier_lat),
            lng: Number(current.value.courier_lng),
            label: current.value.courier_name,
        });
    }

    return markers;
});

// Trazado de la(s) zona(s) de riesgo que aplicaron al crearse (pedido
// explícito del usuario: "colocar en el seguimiento si está dentro de una
// zona de riesgo en el mapa, poner ese trazado") — ya viene armado del
// servidor con el color según su nivel de riesgo (ver Delivery::riskZonesForMap()).
const riskZones = computed(() => current.value.risk_zones ?? []);
</script>

<template>
    <Head title="Seguimiento de entrega" />

    <!-- Pedido explícito del usuario: "el mapa en dispositivos móviles quede
         completo en la pantalla y las otras ventanitas, los otros cards
         queden como flotando" — mismo criterio ya usado en Ride/Show.vue
         (mapa fijo estilo Uber/DiDi), acá armado desde cero porque esta
         página pública no usa AuthenticatedLayout (sin sesión). El mapa
         llena TODO el viewport por detrás; la barra de arriba y la lámina
         de abajo flotan encima con su propio fondo semitransparente. -->
    <div class="relative h-dvh w-full overflow-hidden arka-app-background">
        <div class="absolute inset-0">
            <!-- Pedido explícito del usuario: "en blanco y sin muchos temas en
                 el mapa, solo que se vea el recorrido" — mismo estilo claro y
                 minimalista que ya existe para Inicio (GoogleFleetMap.vue,
                 MINIMAL_LIGHT_STYLES): sin POIs ni transporte público, solo
                 calles, agua y el trazado/los pines de esta entrega. -->
            <FleetMap
                :markers="mapMarkers"
                :route="routeCoords"
                :zones="riskZones"
                height="100%"
                :rounded="false"
                :dark="false"
                minimal-style
                origin-marker-style="dot"
                destination-marker-style="dot"
            />
        </div>

        <header class="absolute top-0 inset-x-0 z-10 px-4 py-3 bg-arka-card/90 backdrop-blur-sm border-b border-arka-border">
            <a href="/" target="_blank" rel="noopener" class="inline-block mb-1">
                <ApplicationLogo size="h-6" />
            </a>
            <p class="text-arka-text font-semibold">Seguimiento de entrega</p>
            <p v-if="current.courier_name" class="text-sm text-arka-text-muted">
                Motorizado: {{ current.courier_name }}
                <span v-if="current.vehicle_type"> · {{ current.vehicle_type }}</span>
                <span v-if="current.vehicle_plate"> · Placa {{ current.vehicle_plate }}</span>
            </p>
        </header>

        <!-- Lámina flotante: pantalla completa de ancho en móvil (como un
             bottom sheet), tarjeta angosta anclada abajo a la izquierda en
             pantallas grandes — mismo criterio de "bottom sheet, no modal
             lateral" ya establecido para el resto de la app. Pedido
             explícito del usuario: "que funcione como un modal que suba
             desde abajo y se minimice" — arranca minimizada (solo la
             manija + el estado) para que el mapa mande; un toque la expande
             a la altura de siempre. -->
        <div class="absolute inset-x-0 bottom-0 z-10 sm:inset-x-auto sm:left-4 sm:bottom-4 sm:w-full sm:max-w-sm">
            <div
                class="overflow-hidden rounded-t-2xl sm:rounded-2xl bg-arka-card/95 backdrop-blur-sm shadow-2xl border border-arka-border transition-[max-height] duration-300 ease-out"
                :class="sheetExpanded ? 'max-h-[78vh] sm:max-h-[82vh] overflow-y-auto' : 'max-h-[15.5rem]'"
            >
                <button
                    type="button"
                    class="flex w-full flex-col items-center gap-2 px-4 pt-3 pb-2"
                    :aria-expanded="sheetExpanded"
                    @click="sheetExpanded = !sheetExpanded"
                >
                    <span class="h-1.5 w-10 rounded-full bg-arka-border"></span>
                    <span class="flex w-full items-center justify-between text-sm">
                        <span class="text-arka-text-muted">Estado</span>
                        <span class="flex items-center gap-2">
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-arka-primary/10 px-2.5 py-1 text-xs font-bold text-arka-primary">
                                <span class="h-1.5 w-1.5 rounded-full bg-arka-primary"></span>
                                {{ STATUS_LABELS[current.status] ?? current.status }}
                            </span>
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" class="h-5 w-5 text-arka-text-muted transition-transform" :class="sheetExpanded ? 'rotate-180' : ''" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6" />
                            </svg>
                        </span>
                    </span>
                </button>

                <!-- Pedido explícito del usuario (caso real: el cliente ve
                     al motorizado alejarse hacia otro lado y piensa en
                     cancelar): un motorizado puede llevar varias entregas a
                     la vez — acá se avisa con todas las letras que hay otra
                     por delante, sin decir cuál ni hacia dónde (sería
                     filtrar la dirección de otro cliente). -->
                <div v-if="current.deliveries_ahead > 0" class="mx-4 mb-3 flex items-start gap-2 rounded-xl border border-arka-warning/30 bg-arka-warning/10 px-3 py-2.5">
                    <span class="mt-0.5 text-base">🛵</span>
                    <p class="text-xs text-arka-text">
                        Tu motorizado está completando
                        {{ current.deliveries_ahead === 1 ? 'otra entrega' : `${current.deliveries_ahead} entregas más` }}
                        antes de la tuya. En cuanto termine, viene directo hacia acá.
                    </p>
                </div>

                <!-- Resumen visible incluso con la lámina minimizada: el
                     cliente debe conocer el estado, el ETA y el código sin
                     perder la vista completa del recorrido. -->
                <div class="grid grid-cols-2 gap-2 px-4 pb-3">
                    <div class="rounded-xl border border-arka-border bg-arka-base/70 px-3 py-2.5">
                        <p class="text-[10px] font-semibold uppercase tracking-wide text-arka-text-muted">Tiempo estimado</p>
                        <p class="mt-0.5 text-sm font-extrabold text-arka-text">
                            <template v-if="current.deliveries_ahead > 0">Por confirmar</template>
                            <template v-else>{{ etaMinutes !== null ? `~${etaMinutes} min` : 'Calculando' }}</template>
                        </p>
                    </div>
                    <div class="rounded-xl border border-arka-border bg-arka-base/70 px-3 py-2.5">
                        <p class="text-[10px] font-semibold uppercase tracking-wide text-arka-text-muted">Recorrido</p>
                        <p class="mt-0.5 text-sm font-extrabold text-arka-text">En actualización</p>
                    </div>
                </div>

                <div class="mx-4 mb-3 flex items-center justify-between rounded-xl border border-arka-primary/25 bg-arka-primary/10 px-3 py-2.5">
                    <div class="flex min-w-0 items-center gap-2">
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-arka-primary/15 text-arka-primary">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="h-4 w-4" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 7h3a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2h-3m-6-11H6a2 2 0 0 0-2 2v7a2 2 0 0 0 2 2h3m0-11v11m6-11v11M9 10h6m-6 4h6" />
                            </svg>
                        </span>
                        <div class="min-w-0">
                            <p class="text-[10px] font-semibold uppercase tracking-wide text-arka-primary">Código de entrega</p>
                            <p class="truncate text-sm font-bold text-arka-text">
                                {{ current.delivery_code ?? 'Se mostrará cuando esté disponible' }}
                            </p>
                        </div>
                    </div>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="h-5 w-5 shrink-0 text-arka-primary" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6" />
                    </svg>
                </div>

                <div v-show="sheetExpanded" class="space-y-4 px-4 pb-4">
                <!-- Respaldo si el código de entrega no llegó por WhatsApp (ver
                     App\Services\WhatsAppDeliveryCodeSender) — solo visible
                     mientras la entrega está en vivo. -->
                <div v-if="current.delivery_code" class="p-4 bg-arka-primary/10 rounded-arka text-center">
                    <p class="text-sm text-arka-text-muted">Dale este código al motorizado cuando te entregue el pedido</p>
                    <p class="mt-1 text-2xl font-bold text-arka-primary tracking-widest">{{ current.delivery_code }}</p>
                </div>

                <p v-if="etaMinutes !== null" class="text-sm text-arka-text">
                    Tiempo estimado de llegada: <strong>~{{ etaMinutes }} min</strong>
                </p>

                <p v-if="isLive(current.status)" class="text-xs text-arka-text-muted">
                    Este mapa se actualiza solo cada pocos segundos.
                </p>
                <p v-else class="text-xs text-arka-text-muted">
                    Esta es la última posición registrada.
                </p>
                <p v-if="riskZones.length" class="text-xs text-arka-text-muted">
                    El área sombreada es una zona de riesgo declarada por el negocio o la cooperativa — por eso el envío incluye ese recargo.
                </p>

                <DeliveryPriceBreakdown v-if="current.price_breakdown" :breakdown="current.price_breakdown" :country="current.country" />

                <!-- Propina al motorizado (pedido explícito del usuario) —
                     visible mientras la entrega siga activa; una vez
                     entregada ya no hay a quién dársela en efectivo, ahí
                     toma la posta la calificación de abajo. -->
                <div v-if="current.can_tip" class="p-4 bg-arka-base rounded-arka">
                    <p class="text-sm font-medium text-arka-text">¿Quieres dejarle propina a tu motorizado?</p>
                    <p class="mt-1 text-xs text-arka-text-muted">Se la entregas en efectivo junto con tu pedido.</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button
                            v-for="amount in TIP_AMOUNTS"
                            :key="amount"
                            type="button"
                            :disabled="tipping"
                            class="rounded-full border px-4 py-1.5 text-sm font-semibold transition disabled:opacity-60"
                            :class="current.tip_amount === amount
                                ? 'border-arka-primary bg-arka-primary text-white'
                                : 'border-arka-border bg-arka-card text-arka-text hover:border-arka-primary/50'"
                            @click="toggleTip(amount)"
                        >
                            {{ formatTipAmount(amount) }}
                        </button>
                    </div>
                    <p v-if="current.tip_amount" class="mt-2 text-xs text-arka-primary">
                        Vas a darle {{ formatTipAmount(current.tip_amount) }} de propina — tócala de nuevo para quitarla.
                    </p>
                    <p v-if="tipError" class="mt-1 text-xs text-arka-danger">{{ tipError }}</p>
                </div>

                <!-- Calificación automática del motorizado — solo cuando ya se
                     entregó y todavía no se calificó (vertical Delivery). -->
                <div v-if="current.status === 'delivered'" class="p-4 bg-arka-base rounded-arka text-center">
                    <template v-if="current.rating">
                        <p class="text-arka-text font-medium">¡Gracias por calificar!</p>
                        <p class="mt-1 text-2xl">
                            <span v-for="n in 5" :key="n" :class="n <= current.rating ? 'text-arka-primary' : 'text-arka-border'">★</span>
                        </p>
                    </template>
                    <template v-else>
                        <p class="text-arka-text font-medium">¿Cómo fue tu entrega?</p>
                        <p class="mt-1 text-2xl">
                            <button
                                v-for="n in 5"
                                :key="n"
                                type="button"
                                class="px-0.5"
                                :class="(hoveredStar || selectedStars) >= n ? 'text-arka-primary' : 'text-arka-border'"
                                @mouseenter="hoveredStar = n"
                                @mouseleave="hoveredStar = 0"
                                @click="selectedStars = n"
                            >★</button>
                        </p>
                        <textarea
                            v-if="selectedStars > 0"
                            v-model="comment"
                            rows="2"
                            maxlength="1000"
                            placeholder="Comentario (opcional)"
                            class="mt-2 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text text-sm"
                        ></textarea>
                        <p v-if="ratingError" class="mt-1 text-xs text-arka-danger">{{ ratingError }}</p>
                        <button
                            v-if="selectedStars > 0"
                            type="button"
                            :disabled="submittingRating"
                            class="mt-3 w-full py-2 rounded-arka bg-arka-primary text-white font-medium disabled:opacity-60"
                            @click="submitRating"
                        >
                            {{ submittingRating ? 'Enviando…' : 'Enviar calificación' }}
                        </button>
                    </template>
                </div>

                <!-- Pedido explícito del usuario: "tener en el de seguimiento
                     un llamado a la acción para ofrecer los servicios de
                     Arka01... que generen curiosidad de qué es Arka01" —
                     quien ve esta pantalla es el cliente del NEGOCIO, no
                     necesariamente alguien que ya conoce Arka01. El logo de
                     arriba ya es un gesto de marca pasivo; esto es la
                     invitación activa a mirar más. Enlaza a "/" (Welcome.vue),
                     la landing pública — no hace falta sesión para abrirla. -->
                <a
                    href="/"
                    target="_blank"
                    rel="noopener"
                    class="block p-4 rounded-arka bg-gradient-to-br from-arka-primary/15 to-arka-primary/5 border border-arka-primary/30 text-center transition-colors hover:border-arka-primary/60"
                >
                    <p class="text-sm font-medium text-arka-text">¿Sabías que esta entrega viajó con Arka01? 🛵</p>
                    <p class="mt-1 text-xs text-arka-text-muted">La plataforma de reparto que está detrás de este pedido — conocé cómo funciona</p>
                    <p class="mt-2 text-sm font-semibold text-arka-primary">Quiero saber más &rarr;</p>
                </a>
                </div>
            </div>
        </div>
    </div>
</template>
