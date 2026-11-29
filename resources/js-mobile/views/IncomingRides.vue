<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import { Geolocation } from '@capacitor/geolocation';
import { fetchIncomingRideRequests, acceptRideRequest, rejectRideRequest } from '../services/rides';
import { getStoredUser } from '../services/auth';
import { formatCurrency } from '../utils/currency';
import MobileShell from '../components/MobileShell.vue';
import MobileMap from '../components/MobileMap.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import MapSheet from '../components/ui/MapSheet.vue';
import { notify, successFeedback, tapFeedback } from '../services/feedback';

// Solicitudes entrantes: la decisión más rápida que toma un conductor.
//
// Lo que necesita para decidir en dos segundos es siempre lo mismo: cuánto
// pagan, qué tan lejos está el pasajero y a dónde va. Antes eso estaba repartido
// entre un mapa arriba y tarjetas con el precio en letra chica junto a una
// etiqueta. Ahora el precio es lo más grande de cada tarjeta, el recorrido se
// lee como una línea de origen a destino, y al tocar una solicitud el mapa de
// arriba dibuja ese recorrido antes de aceptar.
const router = useRouter();

const requests = ref([]);
const loading = ref(true);
const error = ref(null);
const actingId = ref(null);
const selectedRequest = ref(null);
const driverPosition = ref(null);
const sheetExpanded = ref(true);

// Moneda del propio país del conductor logueado (pedido explícito del usuario:
// "arka01 debe funcionar en cualquier país") — antes "$" fijo acá.
const userCountry = ref(null);
const money = (value) => formatCurrency(value, userCountry.value);

let pollTimer = null;

async function load() {
    try {
        const incoming = await fetchIncomingRideRequests();

        // Aviso solo cuando aparece algo nuevo: el sondeo corre cada 5s y sin
        // esto el conductor no se enteraría de una solicitud que entró mientras
        // tenía la pantalla abierta sin mirarla.
        if (!loading.value && incoming.length > requests.value.length) {
            successFeedback();
            notify.success('Entró una solicitud nueva.');
        }

        requests.value = incoming;

        if (!selectedRequest.value || !requests.value.some((item) => item.id === selectedRequest.value.id)) {
            selectedRequest.value = requests.value[0] ?? null;
        }
        // No se limpia error.value en éxito: accept()/reject() llaman a load()
        // de nuevo justo después de fallar, para refrescar la lista — no debe
        // taparles el mensaje de error que acaban de mostrar.
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

function schedulePoll() {
    clearTimeout(pollTimer);
    pollTimer = setTimeout(async () => {
        await load();
        schedulePoll();
    }, 5000);
}

onMounted(async () => {
    userCountry.value = (await getStoredUser())?.country ?? null;

    try {
        const permission = await Geolocation.checkPermissions();
        if (permission.location === 'granted' || permission.coarseLocation === 'granted') {
            const position = await Geolocation.getCurrentPosition({ enableHighAccuracy: true, timeout: 10000 });
            driverPosition.value = { lat: position.coords.latitude, lng: position.coords.longitude };
        }
    } catch {
        // La ruta usa el origen de la solicitud como respaldo.
    }

    await load();
    schedulePoll();
});

onBeforeUnmount(() => clearTimeout(pollTimer));

function select(request) {
    if (selectedRequest.value?.id === request.id) return;
    tapFeedback();
    selectedRequest.value = request;
}

async function accept(request) {
    actingId.value = request.id;
    error.value = null;
    try {
        const ride = await acceptRideRequest(request.id);
        clearTimeout(pollTimer);
        successFeedback();
        router.push({ name: 'active-ride', params: { id: ride.id } });
    } catch (e) {
        error.value = e.message;
        notify.error(e.message);
        await load();
    } finally {
        actingId.value = null;
    }
}

async function reject(request) {
    actingId.value = request.id;
    error.value = null;
    try {
        await rejectRideRequest(request.id);
        notify.info('Rechazaste la solicitud.');
        await load();
    } catch (e) {
        error.value = e.message;
        notify.error(e.message);
    } finally {
        actingId.value = null;
    }
}
</script>

<template>
    <MobileShell
        role="conductor"
        title="Solicitudes"
        :subtitle="requests.length ? `${requests.length} esperando respuesta` : 'Sin solicitudes ahora'"
        flush
    >
        <div class="map-area">
            <MobileMap
                v-if="selectedRequest"
                :center="driverPosition || { lat: selectedRequest.origin_lat, lng: selectedRequest.origin_lng }"
                :destination="{ lat: selectedRequest.destination_lat, lng: selectedRequest.destination_lng }"
                :stops="[{ lat: selectedRequest.origin_lat, lng: selectedRequest.origin_lng }]"
                :pad-bottom="sheetExpanded ? 440 : 260"
            />
            <div v-else class="empty-map">
                <AppIcon name="car" :size="34" />
                <p>Cuando entre una solicitud, su recorrido aparece acá.</p>
            </div>

            <div v-if="selectedRequest" class="map-chip">
                <AppIcon name="pin" :size="15" />
                <span class="ui-clamp-1">{{ selectedRequest.origin_address || 'Ubicación del cliente' }}</span>
            </div>
        </div>

        <MapSheet v-model:expanded="sheetExpanded" peek="18rem" max-height="78dvh">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 7.5rem" />
                <span class="ui-skeleton" style="height: 7.5rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <section v-else-if="!requests.length" class="empty">
                <span class="empty__icon"><AppIcon name="check-circle" :size="26" /></span>
                <h2 class="ui-section-title">Todo al día</h2>
                <p class="ui-dim">No tienes solicitudes esperando respuesta. Mantente conectado para recibirlas.</p>
                <AppButton variant="secondary" icon="power" :to="{ name: 'driver-status' }">Ver mi disponibilidad</AppButton>
            </section>

            <ul v-else class="requests">
                <li
                    v-for="request in requests"
                    :key="request.id"
                    class="request"
                    :class="{ selected: selectedRequest?.id === request.id }"
                    @click="select(request)"
                >
                    <header class="request__head">
                        <span class="ui-pill" :class="request.is_directed ? '' : 'ui-pill--muted'">
                            <AppIcon :name="request.is_directed ? 'user' : 'users'" :size="13" />
                            {{ request.is_directed ? 'Directa para ti' : 'Carrera disponible' }}
                        </span>
                        <!-- El precio es lo primero que se mira: va en el
                             tamaño más grande de la tarjeta. -->
                        <strong class="request__price ui-num">{{ money(request.current_offered_price) }}</strong>
                    </header>

                    <div class="request__client">
                        <AppAvatar :name="request.client.name" :size="34" />
                        <div class="request__client-copy">
                            <strong class="ui-clamp-1">{{ request.client.name }}</strong>
                            <small v-if="request.client.rating" class="request__rating">
                                <AppIcon name="star" :size="11" filled /> {{ request.client.rating }}
                            </small>
                            <small v-else>Cliente sin calificar</small>
                        </div>
                        <span v-if="request.distance_km" class="request__distance ui-num">{{ request.distance_km }} km</span>
                    </div>

                    <div class="request__route">
                        <span class="request__rail" aria-hidden="true">
                            <i class="dot dot--origin" /><i class="rail" /><i class="dot dot--destination" />
                        </span>
                        <div class="request__route-copy">
                            <span class="ui-clamp-1">{{ request.origin_address || 'Ubicación del cliente' }}</span>
                            <span class="ui-clamp-1">{{ request.destination_address || 'Destino sin dirección' }}</span>
                        </div>
                    </div>

                    <div class="request__actions">
                        <AppButton
                            v-if="request.is_directed"
                            variant="ghost"
                            :disabled="actingId === request.id"
                            @click.stop="reject(request)"
                        >
                            Rechazar
                        </AppButton>
                        <AppButton
                            size="lg"
                            block
                            icon="check"
                            :loading="actingId === request.id"
                            @click.stop="accept(request)"
                        >
                            Aceptar carrera
                        </AppButton>
                    </div>
                </li>
            </ul>
        </MapSheet>
    </MobileShell>
</template>

<style scoped>
.map-area { position: relative; flex: 1 1 auto; min-height: 0; }

.empty-map {
    height: 100%;
    display: grid;
    place-content: center;
    justify-items: center;
    gap: var(--sp-2);
    padding: var(--sp-6);
    background: var(--arka-surface);
    color: var(--arka-faint);
    text-align: center;
}
.empty-map p { margin: 0; max-width: 16rem; font-size: var(--fs-sm); }

.map-chip {
    position: absolute;
    z-index: var(--z-map-ui);
    top: .7rem;
    right: .75rem;
    left: .75rem;
    padding: .45rem .7rem;
    display: flex;
    align-items: center;
    gap: .35rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-full);
    background: var(--arka-elevated);
    color: var(--arka-text);
    box-shadow: var(--sh-2);
    font-size: var(--fs-xs);
    font-weight: 650;
}
.map-chip :deep(.app-icon) { color: var(--arka-primary); }

.loading { display: grid; gap: var(--sp-3); padding-top: .2rem; }

.empty { padding: var(--sp-6) var(--sp-2); display: grid; justify-items: center; gap: var(--sp-2); text-align: center; }
.empty__icon {
    width: 3.25rem;
    height: 3.25rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.empty p { max-width: 20rem; margin-bottom: var(--sp-2); }

.requests { margin: 0; padding: .2rem 0 0; display: grid; gap: var(--sp-3); list-style: none; }

.request {
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-3);
    border: 1.5px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    transition: border-color var(--t-fast) linear;
}

/* La solicitud seleccionada es la que está dibujada en el mapa de arriba: el
   borde de marca ata las dos cosas. */
.request.selected { border-color: var(--arka-primary); box-shadow: var(--sh-2); }

.request__head { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-2); }
.request__price { color: var(--arka-primary); font-size: 1.45rem; letter-spacing: -.03em; }

.request__client { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: var(--sp-2); }
.request__client-copy { min-width: 0; display: grid; }
.request__client-copy strong { font-size: var(--fs-sm); }
.request__client-copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.request__rating { display: inline-flex; align-items: center; gap: .15rem; color: var(--arka-warning); font-weight: 700; }
.request__distance { color: var(--arka-muted); font-size: var(--fs-xs); font-weight: 700; }

.request__route { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-3); }
.request__rail { display: grid; justify-items: center; align-content: center; gap: .15rem; }
.dot { width: .55rem; height: .55rem; border-radius: 50%; background: var(--arka-primary); }
.dot--destination { border-radius: .1rem; background: var(--arka-danger); transform: rotate(45deg); }
.rail { width: 2px; height: 1.1rem; background: var(--arka-border-strong); }

.request__route-copy { min-width: 0; display: grid; gap: .35rem; font-size: var(--fs-sm); }
.request__route-copy span:last-child { color: var(--arka-muted); }

.request__actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }
.request__actions > :only-child { grid-column: 1 / -1; }
</style>
