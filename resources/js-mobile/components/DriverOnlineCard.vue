<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Geolocation } from '@capacitor/geolocation';
import { fetchDriverStatus, updateDriverLocation } from '../services/driver';
import { formatCurrency } from '../utils/currency';
import AppIcon from './ui/AppIcon.vue';
import { notify, successFeedback, tapFeedback } from '../services/feedback';

// Conectarse y desconectarse: lo primero que hace un conductor al empezar el
// día y lo último al terminarlo.
//
// Antes esto vivía solo en una pantalla aparte (/conductor), a la que había que
// llegar desde una tarjeta del inicio que decía "Revisar disponibilidad". O
// sea: dos toques y un cambio de pantalla para la acción más frecuente del rol.
// Ahora el control está acá, en un componente que se usa tanto en el inicio del
// conductor como en su pantalla de estado, sin duplicar la lógica de permisos
// ni el envío de ubicación.
const props = defineProps({
    country: { type: Object, default: null },
    // `compact` lo deja sin la nota de privacidad y sin la tarifa, para cuando
    // va dentro de una pantalla que ya muestra esos datos.
    compact: { type: Boolean, default: false },
});

const emit = defineEmits(['change']);

const loading = ref(true);
const available = ref(false);
const canConnect = ref(true);
const blockedReason = ref('');
const ratePerKm = ref(null);
const error = ref('');
const sending = ref(false);

// Mismo patrón que resources/js/Components/DriverAvailabilityToggle.vue
// (roadmap Hito 5): mientras está conectado manda su ubicación cada ~15s vía
// watchPosition; al desconectarse corta el watch ANTES de mandar el último
// ping (mismo orden que la web, evita el bug real que documenta ese
// componente: un ping de encendido colándose después del de apagado).
let watchId = null;
let lastSentAt = 0;
const MIN_SECONDS_BETWEEN_UPDATES = 15;
let lastKnownPosition = null;

const money = (value) => formatCurrency(value, props.country);

async function ensureLocationPermission() {
    const permission = await Geolocation.checkPermissions();
    if (permission.location === 'granted' || permission.coarseLocation === 'granted') return true;

    const requested = await Geolocation.requestPermissions();
    return requested.location === 'granted' || requested.coarseLocation === 'granted';
}

async function loadStatus() {
    loading.value = true;
    try {
        const status = await fetchDriverStatus();
        available.value = status.is_available;
        canConnect.value = status.can_connect;
        blockedReason.value = status.connection_block_reason || '';
        ratePerKm.value = status.rate_per_km;
        error.value = canConnect.value ? '' : blockedReason.value;
        emit('change', { available: available.value, canConnect: canConnect.value });

        if (available.value) {
            const granted = await ensureLocationPermission();
            if (granted) startWatching();
        }
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

async function sendLocation(lat, lng, isAvailable) {
    sending.value = true;
    try {
        await updateDriverLocation(lat, lng, isAvailable);
        error.value = '';
    } catch (e) {
        error.value = e.message;
        // Un corte de red transitorio no debería forzar la desconexión (el
        // mensaje de red es siempre el mismo, ver services/driver.js) — solo un
        // rechazo real del servidor (403, perfil bloqueado) apaga el switch,
        // igual que la web distingue por status 403.
        if (isAvailable && e.message !== 'No se pudo conectar con el servidor.') {
            if (watchId !== null) {
                await Geolocation.clearWatch({ id: watchId });
                watchId = null;
            }
            available.value = false;
            notify.error(e.message);
            emit('change', { available: false, canConnect: canConnect.value });
        }
    } finally {
        sending.value = false;
    }
}

function handlePosition(position, err) {
    if (err || !position) return;
    lastKnownPosition = position;

    const now = Date.now() / 1000;
    if (now - lastSentAt < MIN_SECONDS_BETWEEN_UPDATES) return;

    lastSentAt = now;
    sendLocation(position.coords.latitude, position.coords.longitude, true);
}

async function startWatching() {
    try {
        watchId = await Geolocation.watchPosition({ enableHighAccuracy: true }, handlePosition);
    } catch {
        error.value = 'No pudimos acceder a tu ubicación. Revisa los permisos.';
        available.value = false;
    }
}

async function toggle() {
    error.value = '';
    tapFeedback();

    if (!available.value && !canConnect.value) {
        error.value = blockedReason.value;
        notify.error(blockedReason.value);
        return;
    }

    if (!available.value) {
        const granted = await ensureLocationPermission();
        if (!granted) {
            error.value = 'Sin permiso de ubicación no te puedes conectar. Actívalo en Ajustes.';
            notify.error(error.value);
            return;
        }

        try {
            const position = await Geolocation.getCurrentPosition({ enableHighAccuracy: true });
            available.value = true;
            lastSentAt = Date.now() / 1000;
            await sendLocation(position.coords.latitude, position.coords.longitude, true);
            if (available.value) {
                startWatching();
                successFeedback();
                notify.success('Estás disponible. Ya puedes recibir carreras.');
                emit('change', { available: true, canConnect: canConnect.value });
            }
        } catch {
            error.value = 'No pudimos acceder a tu ubicación. Revisa los permisos.';
            notify.error(error.value);
        }
        return;
    }

    const positionAtStop = lastKnownPosition;
    available.value = false;

    if (watchId !== null) {
        await Geolocation.clearWatch({ id: watchId });
        watchId = null;
    }

    if (positionAtStop) {
        await sendLocation(positionAtStop.coords.latitude, positionAtStop.coords.longitude, false);
    }

    notify.info('Te desconectaste. Dejamos de compartir tu ubicación.');
    emit('change', { available: false, canConnect: canConnect.value });
}

onMounted(loadStatus);

onBeforeUnmount(() => {
    if (watchId !== null) Geolocation.clearWatch({ id: watchId });
});

defineExpose({ reload: loadStatus });
</script>

<template>
    <section class="online" :class="{ on: available, loading }">
        <div v-if="loading" class="online__loading">
            <span class="ui-skeleton" style="height: 1rem; width: 7rem" />
            <span class="ui-skeleton" style="height: 2.6rem; width: 100%" />
        </div>

        <template v-else>
            <div class="online__top">
                <span class="online__dot" :class="{ live: available }" aria-hidden="true" />
                <div class="online__copy">
                    <p class="ui-label">{{ available ? 'En servicio' : 'Fuera de servicio' }}</p>
                    <h2 class="ui-section-title">{{ available ? 'Recibiendo carreras' : 'No estás disponible' }}</h2>
                </div>
                <span v-if="ratePerKm && !compact" class="online__rate">
                    <small>Tu tarifa</small>
                    <strong class="ui-num">{{ money(ratePerKm) }}</strong>
                    <small>por km</small>
                </span>
            </div>

            <!-- Interruptor grande: una sola zona táctil para todo el control,
                 porque se usa con el teléfono en el soporte del parabrisas. -->
            <button
                type="button"
                class="online__switch"
                role="switch"
                :aria-checked="available"
                :disabled="sending"
                @click="toggle"
            >
                <span class="online__switch-copy">
                    <strong>{{ available ? 'Disponible' : 'Conectarme' }}</strong>
                    <small>{{ sending ? 'Actualizando…' : available ? 'Toca para desconectarte' : 'Toca para empezar a recibir' }}</small>
                </span>
                <span class="online__track"><i /></span>
            </button>

            <p v-if="error" class="mobile-alert">{{ error }}</p>

            <p v-else-if="!compact" class="online__note">
                <AppIcon name="shield" :size="15" />
                Arka01 deja de actualizar tu posición cuando te desconectas.
            </p>
        </template>
    </section>
</template>

<style scoped>
.online {
    padding: var(--sp-4);
    display: grid;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-2);
    transition: border-color var(--t-base) linear, background var(--t-base) linear;
}

/* Conectado = tarjeta con el color de marca. El estado se reconoce antes de
   leer una palabra, que es lo que hace falta al subirse al auto. */
.online.on { border-color: var(--arka-primary-ring); background: var(--arka-success-panel); }

.online__loading { display: grid; gap: var(--sp-3); }
.online__top { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: var(--sp-3); }

.online__dot {
    width: .7rem;
    height: .7rem;
    border-radius: 50%;
    background: var(--arka-faint);
}

/* El halo que late solo existe cuando está conectado: un punto fijo no
   distingue "encendido" de "apagado" en una foto de la pantalla. */
.online__dot.live {
    background: var(--arka-primary);
    animation: online-pulse 1.9s var(--ease-in-out) infinite;
}

@keyframes online-pulse {
    0%, 100% { box-shadow: 0 0 0 0 var(--arka-primary-ring); }
    50% { box-shadow: 0 0 0 .4rem var(--arka-primary-ring); }
}

.online__copy { min-width: 0; display: grid; gap: .1rem; }
.online__rate { display: grid; justify-items: end; text-align: right; }
.online__rate small { color: var(--arka-faint); font-size: var(--fs-micro); }
.online__rate strong { color: var(--arka-primary); font-size: var(--fs-body); }

.online__switch {
    width: 100%;
    min-height: 3.5rem;
    padding: .6rem .75rem .6rem 1rem;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-md);
    background: var(--arka-field);
    color: var(--arka-text);
    text-align: left;
}

.online__switch-copy { min-width: 0; display: grid; gap: .1rem; }
.online__switch-copy strong { font-size: var(--fs-body); font-weight: 750; }
.online__switch-copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

.online__track {
    position: relative;
    width: 3.25rem;
    height: 1.85rem;
    flex: 0 0 auto;
    border-radius: var(--r-full);
    background: var(--arka-track);
    transition: background var(--t-base) var(--ease-out);
}

.online__track i {
    position: absolute;
    top: .22rem;
    left: .22rem;
    width: 1.4rem;
    height: 1.4rem;
    border-radius: 50%;
    background: var(--arka-card);
    box-shadow: var(--sh-1);
    transition: transform var(--t-base) var(--ease-spring);
}

.online.on .online__track { background: var(--arka-primary); }
.online.on .online__track i { transform: translateX(1.4rem); }
.online.on .online__switch { border-color: var(--arka-primary-ring); }

.online__note { margin: 0; display: flex; align-items: flex-start; gap: .4rem; color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.45; }
.online__note :deep(.app-icon) { margin-top: .1rem; color: var(--arka-primary); }
</style>
