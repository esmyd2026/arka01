<script setup>
import { computed, ref, onMounted, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import { fetchRideRequest, cancelRideRequest } from '../services/rides';
import { getStoredUser } from '../services/auth';
import { formatCurrency } from '../utils/currency';
import MobileShell from '../components/MobileShell.vue';
import MobileMap from '../components/MobileMap.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import MapSheet from '../components/ui/MapSheet.vue';
import { notify, successFeedback } from '../services/feedback';

// Esperando respuesta. La pantalla que más ansiedad genera de todo el flujo:
// ya pediste y no sabes si alguien va a aceptar.
//
// Antes mostraba un mapa chico y tres tarjetas apiladas con el estado repetido
// dos veces. Ahora el mapa va completo con un pulso sobre tu punto de recogida
// —se ve que algo está pasando—, el estado se dice una sola vez y en grande, y
// el tiempo que llevas esperando está a la vista para que la espera sea
// medible en lugar de indefinida.
const props = defineProps({ id: { type: [String, Number], required: true } });
const router = useRouter();

const rideRequest = ref(null);
const loading = ref(true);
const error = ref(null);
const cancelling = ref(false);
const cancelOpen = ref(false);
const waitedSeconds = ref(0);

// Moneda del propio país del usuario logueado (pedido explícito del usuario:
// "arka01 debe funcionar en cualquier país") — antes "$" fijo acá.
const userCountry = ref(null);
const money = (value) => formatCurrency(value, userCountry.value);

// Sin WebSocket todavía del lado móvil (pendiente en el roadmap) — el estado en
// vivo se resuelve con sondeo cada 3 segundos, igual que
// RideController::syncRequests() sirve de respaldo del lado web cuando Reverb
// se desconecta.
let pollTimer = null;
let clockTimer = null;

const ACTIVE_STATUSES = ['pending', 'negotiating', 'waiting'];

const STATUS_COPY = {
    pending: { title: 'Buscando conductor', copy: 'Avisamos a los conductores disponibles. Te confirmamos en cuanto alguien acepte.', tone: 'live' },
    negotiating: { title: 'Te propusieron otro precio', copy: 'Un conductor contraofertó. Revisa el valor antes de seguir.', tone: 'warn' },
    waiting: { title: 'En lista de espera', copy: 'Tus conductores están ocupados ahora. Seguimos intentando.', tone: 'warn' },
    accepted: { title: '¡Carrera aceptada!', copy: 'Tu conductor va en camino.', tone: 'live' },
    cancelled: { title: 'Solicitud cancelada', copy: 'No se envió a ningún conductor más.', tone: 'off' },
    expired: { title: 'Nadie respondió a tiempo', copy: 'Puedes volver a pedirla; a veces hay más conductores unos minutos después.', tone: 'off' },
};

const status = computed(() => STATUS_COPY[rideRequest.value?.status] ?? {
    title: rideRequest.value?.status ?? '', copy: '', tone: 'off',
});
const isSearching = computed(() => ACTIVE_STATUSES.includes(rideRequest.value?.status));

const waitedLabel = computed(() => {
    const minutes = Math.floor(waitedSeconds.value / 60);
    const seconds = waitedSeconds.value % 60;
    return `${minutes}:${String(seconds).padStart(2, '0')}`;
});

async function load() {
    try {
        rideRequest.value = await fetchRideRequest(props.id);
        // No se limpia error.value en éxito: el sondeo de fondo no debe taparle
        // al usuario el mensaje de una acción recién fallada.

        // Aceptada de verdad: ya existe una Ride real, así que pasa a la
        // pantalla de seguimiento en vez de quedarse acá mostrando "en camino"
        // sin nada más que hacer.
        if (rideRequest.value.status === 'accepted' && rideRequest.value.ride_id) {
            successFeedback();
            router.replace({ name: 'active-ride', params: { id: rideRequest.value.ride_id } });
        }
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

function schedulePoll() {
    clearTimeout(pollTimer);
    if (isSearching.value) {
        pollTimer = setTimeout(async () => {
            await load();
            schedulePoll();
        }, 3000);
    }
}

onMounted(async () => {
    userCountry.value = (await getStoredUser())?.country ?? null;
    await load();
    schedulePoll();

    clockTimer = window.setInterval(() => {
        if (isSearching.value) waitedSeconds.value += 1;
    }, 1000);
});

onBeforeUnmount(() => {
    clearTimeout(pollTimer);
    clearInterval(clockTimer);
});

async function cancel() {
    cancelling.value = true;
    try {
        await cancelRideRequest(props.id);
        cancelOpen.value = false;
        notify.info('Cancelamos tu solicitud.');
        await load();
    } catch (e) {
        error.value = e.message;
        notify.error(e.message);
    } finally {
        cancelling.value = false;
    }
}
</script>

<template>
    <MobileShell role="cliente" :title="status.title || 'Tu solicitud'" :back="{ name: 'home' }" flush hide-nav>
        <div class="map-area">
            <MobileMap
                v-if="rideRequest"
                :center="{ lat: rideRequest.origin_lat, lng: rideRequest.origin_lng }"
                :destination="{ lat: rideRequest.destination_lat, lng: rideRequest.destination_lng }"
                :zoom="14"
                :pad-bottom="300"
            />
            <div v-else class="ui-skeleton map-skeleton" />

            <!-- Pulso sobre el punto de recogida: el equivalente visual a
                 "estamos buscando", sin un spinner que no dice dónde. -->
            <div v-if="isSearching" class="radar" aria-hidden="true">
                <span /><span /><span />
            </div>
        </div>

        <MapSheet peek="16rem" :collapsible="false">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 1.5rem; width: 11rem" />
                <span class="ui-skeleton" style="height: 2.75rem; width: 100%" />
                <span class="ui-skeleton" style="height: 3.25rem; width: 100%" />
            </div>

            <template v-else-if="rideRequest">
                <header class="status" :class="status.tone">
                    <span class="status__dot" />
                    <div class="status__text">
                        <h1 class="ui-title">{{ status.title }}</h1>
                        <p class="ui-dim">{{ status.copy }}</p>
                    </div>
                    <span v-if="isSearching" class="status__clock ui-num" :aria-label="`Esperando ${waitedLabel}`">
                        {{ waitedLabel }}
                    </span>
                </header>

                <!-- Conductor que contraofertó: si hay alguien del otro lado,
                     verlo cambia por completo la sensación de la espera. -->
                <div v-if="rideRequest.driver" class="counterpart">
                    <AppAvatar :name="rideRequest.driver.name" :size="40" />
                    <div class="counterpart__copy">
                        <small>Conductor</small>
                        <strong class="ui-clamp-1">{{ rideRequest.driver.name }}</strong>
                    </div>
                </div>

                <dl class="facts">
                    <div>
                        <dt>Destino</dt>
                        <dd class="ui-clamp-2">{{ rideRequest.destination_address || '—' }}</dd>
                    </div>
                    <div>
                        <dt>{{ rideRequest.status === 'negotiating' ? 'Precio propuesto' : 'Oferta' }}</dt>
                        <dd class="facts__price ui-num">{{ money(rideRequest.current_offered_price) }}</dd>
                    </div>
                    <div v-if="rideRequest.distance_km">
                        <dt>Distancia estimada</dt>
                        <dd class="ui-num">{{ rideRequest.distance_km }} km</dd>
                    </div>
                </dl>

                <p v-if="error" class="mobile-alert">{{ error }}</p>
            </template>

            <template #action>
                <AppButton
                    v-if="isSearching"
                    variant="danger"
                    size="lg"
                    block
                    icon="close"
                    @click="cancelOpen = true"
                >
                    Cancelar solicitud
                </AppButton>
                <AppButton
                    v-else-if="rideRequest"
                    size="lg"
                    block
                    icon="car"
                    :to="{ name: 'request-ride' }"
                >
                    Pedir otra carrera
                </AppButton>
            </template>
        </MapSheet>

        <!-- Cancelar pide confirmación: es irreversible y el botón vive justo
             donde está el pulgar mientras se espera. -->
        <AppSheet :open="cancelOpen" title="¿Cancelar la solicitud?" @close="cancelOpen = false">
            <p class="ui-dim">
                Dejamos de avisar a los conductores. Puedes volver a pedir la carrera cuando quieras.
            </p>
            <template #footer>
                <div class="confirm-actions">
                    <AppButton variant="ghost" @click="cancelOpen = false">No, seguir esperando</AppButton>
                    <AppButton variant="danger" size="lg" block :loading="cancelling" @click="cancel">
                        Sí, cancelar
                    </AppButton>
                </div>
            </template>
        </AppSheet>
    </MobileShell>
</template>

<style scoped>
.map-area { position: relative; flex: 1 1 auto; min-height: 0; }
.map-skeleton { position: absolute; inset: 0; border-radius: 0; }

/* Tres anillos que salen del centro, desfasados en el tiempo. */
.radar {
    position: absolute;
    z-index: var(--z-map-ui);
    top: 50%;
    left: 50%;
    width: 0;
    height: 0;
    pointer-events: none;
}

.radar span {
    position: absolute;
    top: 0;
    left: 0;
    width: 11rem;
    height: 11rem;
    margin: -5.5rem 0 0 -5.5rem;
    border: 2px solid var(--arka-primary);
    border-radius: 50%;
    opacity: 0;
    animation: radar 2.6s var(--ease-out) infinite;
}

.radar span:nth-child(2) { animation-delay: .85s; }
.radar span:nth-child(3) { animation-delay: 1.7s; }

@keyframes radar {
    0% { transform: scale(.18); opacity: .55; }
    70% { opacity: .12; }
    100% { transform: scale(1); opacity: 0; }
}

.loading { display: grid; gap: var(--sp-3); padding-top: .2rem; }

.status {
    padding: .2rem 0 var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: start;
    gap: var(--sp-3);
}

.status__dot {
    width: .7rem;
    height: .7rem;
    margin-top: .5rem;
    border-radius: 50%;
    background: var(--arka-faint);
}

.status.live .status__dot { background: var(--arka-primary); animation: dot-pulse 1.8s var(--ease-in-out) infinite; }
.status.warn .status__dot { background: var(--arka-warning); }
.status.off .status__dot { background: var(--arka-faint); }

@keyframes dot-pulse {
    0%, 100% { box-shadow: 0 0 0 0 var(--arka-primary-ring); }
    50% { box-shadow: 0 0 0 .4rem var(--arka-primary-ring); }
}

.status__text { min-width: 0; display: grid; gap: .2rem; }

/* El cronómetro vuelve medible una espera que antes era indefinida. */
.status__clock {
    padding: .25rem .5rem;
    border-radius: var(--r-sm);
    background: var(--arka-surface);
    color: var(--arka-muted);
    font-size: var(--fs-sm);
    font-weight: 750;
}

.counterpart {
    padding: var(--sp-2);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-md);
    background: var(--arka-card-strong);
}
.counterpart__copy { min-width: 0; display: grid; }
.counterpart__copy small { color: var(--arka-faint); font-size: var(--fs-micro); font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
.counterpart__copy strong { font-size: var(--fs-sm); }

.facts { margin: var(--sp-3) 0 0; display: grid; gap: .1rem; }
.facts > div {
    min-height: 2.9rem;
    padding: .55rem 0;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-4);
    border-bottom: 1px solid var(--arka-border);
}
.facts > div:last-child { border-bottom: 0; }
.facts dt { color: var(--arka-muted); font-size: var(--fs-sm); }
.facts dd { margin: 0; font-size: var(--fs-sm); font-weight: 700; text-align: right; }
.facts__price { color: var(--arka-primary); font-size: 1.1rem; }

.confirm-actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }
</style>
