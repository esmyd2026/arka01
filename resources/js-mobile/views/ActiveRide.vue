<script setup>
import { ref, onMounted, onBeforeUnmount, computed, watch, nextTick } from 'vue';
import { useRouter } from 'vue-router';
import { Geolocation } from '@capacitor/geolocation';
import { Browser } from '@capacitor/browser';
import { API_BASE_URL } from '../apiBase';
import {
    fetchRide,
    startRide,
    markHeadingToPassenger,
    markArrived,
    markPickedUp,
    completeRide,
    cancelRide,
    updateRideLocation,
    reviewRide,
    fetchRideMessages,
    sendRideMessage,
} from '../services/activeRide';
import { triggerSos } from '../services/sos';
import { uploadPaymentProof, confirmCashPayment } from '../services/payments';
import { getStoredUser } from '../services/auth';
import { formatCurrency } from '../utils/currency';
import MobileShell from '../components/MobileShell.vue';
import MobileMap from '../components/MobileMap.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import MapSheet from '../components/ui/MapSheet.vue';
import StepTracker from '../components/ui/StepTracker.vue';
import SwipeConfirm from '../components/ui/SwipeConfirm.vue';
import { notify, successFeedback } from '../services/feedback';

// El viaje, de principio a fin: la pantalla donde cliente y conductor pasan
// todo el recorrido.
//
// Antes era una sola columna con diez secciones apiladas (mapa, progreso,
// estado, datos, pago, acciones, SOS, chat, cancelar, calificación). El
// conductor tenía que buscar scrolleando el botón del paso en el que estaba, y
// el mapa desaparecía al hacerlo. Ahora:
//   - El mapa ocupa la pantalla y el panel inferior muestra solo el paso actual.
//   - Hay una única acción principal a la vez, siempre en el mismo lugar.
//   - Completar la carrera se confirma deslizando, no con un toque que se da
//     sin querer al agarrar el teléfono.
//   - Chat, pago, cancelación, emergencia y calificación viven en hojas que se
//     abren cuando hacen falta, en vez de ocupar espacio todo el viaje.
const props = defineProps({ id: { type: [String, Number], required: true } });
const router = useRouter();

// Moneda del propio país del usuario logueado (pedido explícito del usuario:
// "arka01 debe funcionar en cualquier país") — antes "$" fijo acá.
const userCountry = ref(null);
const money = (value) => formatCurrency(value, userCountry.value);

// Mismas listas que App\Services\Ride\RideLifecycle (CLIENT_CANCEL_REASONS /
// DRIVER_CANCEL_REASONS) — solo texto de UI, la validación real sigue siendo
// del servidor.
const CLIENT_CANCEL_REASONS = [
    'Cambié de planes',
    'Encontré otro medio de transporte',
    'Pedí la carrera por error',
    'El conductor demoró demasiado',
    'Otro motivo',
];
const DRIVER_CANCEL_REASONS = [
    'Imprevisto personal',
    'Problema con el vehículo',
    'No voy a poder llegar a tiempo',
    'El cliente no responde o no aparece',
    'Motivo de seguridad',
    'Otro motivo',
];

// Misma lista que App\Services\Ride\RideLifecycle::EARLY_COMPLETION_REASONS —
// hace falta cuando el conductor completa lejos del destino (más de 20 m).
const EARLY_COMPLETION_REASONS = [
    'El cliente pidió terminar el viaje antes de llegar',
    'El cliente no colocó la ubicación de destino correcta',
    'No se puede llegar hasta el punto exacto (acceso cerrado, obra, tráfico, etc.)',
    'Problema con el GPS del celular',
    'Otro motivo',
];

const ride = ref(null);
const loading = ref(true);
const error = ref(null);
const acting = ref(false);
const sheetExpanded = ref(false);

const cancelOpen = ref(false);
const cancelReason = ref('');
const completionOpen = ref(false);
const completionReason = ref('');
const paymentOpen = ref(false);
const chatOpen = ref(false);
const sosOpen = ref(false);
const reviewOpen = ref(false);

const currentDevicePosition = ref(null);

let pollTimer = null;
let watchId = null;
let lastSentAt = 0;
const MIN_SECONDS_BETWEEN_UPDATES = 15;

const cancelReasons = computed(() => (ride.value?.is_driver ? DRIVER_CANCEL_REASONS : CLIENT_CANCEL_REASONS));

// --- Mapa ------------------------------------------------------------------

const mapCenter = computed(() => {
    if (!ride.value) return null;
    return { lat: ride.value.origin_lat, lng: ride.value.origin_lng };
});

// Posición del vehículo: la propia si soy el conductor (se actualiza con el
// GPS del teléfono), la informada por el servidor si soy el pasajero.
const driverPosition = computed(() => {
    if (!ride.value) return null;
    if (ride.value.is_driver) return currentDevicePosition.value;
    if (ride.value.driver?.current_lat != null) {
        return { lat: ride.value.driver.current_lat, lng: ride.value.driver.current_lng };
    }
    return null;
});

// Hacia dónde apunta la ruta: primero el punto de recogida, y recién después de
// que el pasajero sube, el destino.
const mapTarget = computed(() => {
    if (!ride.value) return null;
    return ride.value.picked_up_at
        ? { lat: ride.value.destination_lat, lng: ride.value.destination_lng }
        : { lat: ride.value.origin_lat, lng: ride.value.origin_lng };
});

const sheetPad = computed(() => (sheetExpanded.value ? 430 : 260));

// --- Pasos del viaje -------------------------------------------------------

const steps = computed(() => {
    const value = ride.value;
    return [
        { key: 'heading', label: 'En camino', done: Boolean(value?.heading_to_passenger_at) },
        { key: 'arrived', label: 'En el punto', done: Boolean(value?.arrived_at) },
        { key: 'onboard', label: 'A bordo', done: Boolean(value?.picked_up_at) },
        { key: 'done', label: 'Finalizado', done: value?.status === 'completed' },
    ];
});

const currentStep = computed(() => {
    const index = steps.value.findIndex((step) => !step.done);
    return index; // -1 cuando todos están completos
});

const headline = computed(() => {
    const value = ride.value;
    if (!value) return 'Tu carrera';
    if (value.status === 'completed') return 'Carrera completada';
    if (value.status === 'cancelled') return 'Carrera cancelada';
    if (!value.heading_to_passenger_at) return value.is_driver ? 'Listo para salir' : 'Tu conductor prepara el viaje';
    if (!value.arrived_at) return value.is_driver ? 'Vas al punto de recogida' : 'Tu conductor va en camino';
    if (!value.picked_up_at) return value.is_driver ? 'Esperando al pasajero' : 'Tu conductor llegó';
    return 'En camino al destino';
});

const targetLabel = computed(() => {
    if (!ride.value) return '';
    return ride.value.picked_up_at
        ? (ride.value.destination_address || 'Destino del viaje')
        : (ride.value.origin_address || 'Punto de recogida');
});

const isOver = computed(() => ['completed', 'cancelled'].includes(ride.value?.status));

// Vehículo del conductor (ARKA01_Rediseno_UX_Flujo_Carreras.md §14 y §15: el
// pasajero necesita reconocer el auto que llega). El payload de la carrera ya
// traía marca, modelo, color y placa, y la app no los mostraba en ninguna
// parte: había que adivinar cuál de los autos de la esquina era el tuyo.
const vehicleLabel = computed(() => {
    const profile = ride.value?.driver;
    if (!profile) return '';
    return [profile.vehicle_make, profile.vehicle_model, profile.vehicle_color]
        .filter(Boolean)
        .join(' ');
});

const vehiclePlate = computed(() => ride.value?.driver?.vehicle_plate || '');

// Compartir el viaje (§15): la web ya publica una página de seguimiento por
// `public_id` (ruta public.rides.track), así que acá solo se arma el enlace y se
// usa el compartir del sistema — sin backend nuevo.
const trackingUrl = computed(() => (ride.value?.public_id ? `${API_BASE_URL}/seguimiento/${ride.value.public_id}` : null));

async function shareTrip() {
    if (!trackingUrl.value) return;

    try {
        if (navigator.share) {
            await navigator.share({
                title: 'Mi viaje en Arka01',
                text: 'Sigue mi viaje en tiempo real:',
                url: trackingUrl.value,
            });
            return;
        }
        await navigator.clipboard?.writeText(trackingUrl.value);
        notify.success('Enlace de seguimiento copiado.');
    } catch {
        // Cancelar el diálogo de compartir no es un error que haya que avisar.
    }
}

// --- Carga y sondeo --------------------------------------------------------

async function load() {
    try {
        ride.value = await fetchRide(props.id);
        // No se toca error.value en éxito: el sondeo de fondo corre cada 5s y no
        // debe taparle al usuario el mensaje de una acción que acaba de fallar
        // (ej. "completar" rechazado por estar lejos del destino) antes de que
        // le dé tiempo a leerlo.
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

function schedulePoll() {
    clearTimeout(pollTimer);
    if (ride.value && ['scheduled', 'in_progress'].includes(ride.value.status)) {
        pollTimer = setTimeout(async () => {
            await load();
            await loadMessages();
            manageLocationWatch();
            schedulePoll();
        }, 5000);
    }
}

async function manageLocationWatch() {
    const shouldWatch = ride.value?.is_driver && ride.value?.status === 'in_progress';

    if (shouldWatch && watchId === null) {
        try {
            watchId = await Geolocation.watchPosition({ enableHighAccuracy: true }, handlePosition);
        } catch {
            // Sin ubicación no se puede compartir el recorrido en vivo, pero no
            // bloquea el resto de las acciones de la carrera.
        }
    } else if (!shouldWatch && watchId !== null) {
        await Geolocation.clearWatch({ id: watchId });
        watchId = null;
    }
}

function handlePosition(position, err) {
    if (err || !position) return;

    currentDevicePosition.value = { lat: position.coords.latitude, lng: position.coords.longitude };

    const now = Date.now() / 1000;
    if (now - lastSentAt < MIN_SECONDS_BETWEEN_UPDATES) return;
    lastSentAt = now;

    updateRideLocation(props.id, position.coords.latitude, position.coords.longitude).catch(() => {});
}

onMounted(async () => {
    userCountry.value = (await getStoredUser())?.country ?? null;
    await load();
    await loadMessages();
    if (ride.value?.is_driver) currentDevicePosition.value = await currentPositionOrNull();
    await manageLocationWatch();
    schedulePoll();
});

onBeforeUnmount(async () => {
    clearTimeout(pollTimer);
    if (watchId !== null) await Geolocation.clearWatch({ id: watchId });
});

async function currentPositionOrNull() {
    try {
        const position = await Geolocation.getCurrentPosition({ enableHighAccuracy: true });
        return { lat: position.coords.latitude, lng: position.coords.longitude };
    } catch {
        return null;
    }
}

// --- Acciones del viaje ----------------------------------------------------

async function withAction(fn, successMessage) {
    acting.value = true;
    error.value = null;
    try {
        ride.value = await fn();
        await manageLocationWatch();
        schedulePoll();
        if (successMessage) notify.success(successMessage);
    } catch (e) {
        if (e.stateMayHaveChanged) {
            await load();
            error.value = null;
            await manageLocationWatch();
            schedulePoll();
        } else {
            error.value = e.message;
            notify.error(e.message);
        }
    } finally {
        acting.value = false;
    }
}

const start = () => withAction(() => startRide(props.id), 'Carrera iniciada.');
const headingToPassenger = () => withAction(() => markHeadingToPassenger(props.id), 'Avisamos que vas en camino.');

async function arrived() {
    const position = await currentPositionOrNull();
    await withAction(() => markArrived(props.id, position?.lat, position?.lng), 'Avisamos que ya llegaste.');
}

async function pickedUp() {
    const position = await currentPositionOrNull();
    await withAction(() => markPickedUp(props.id, position?.lat, position?.lng), 'Viaje al destino iniciado.');
}

let lastCompletionPosition = null;

async function complete() {
    const position = await currentPositionOrNull();
    lastCompletionPosition = position;

    acting.value = true;
    error.value = null;
    try {
        ride.value = await completeRide(props.id, position?.lat, position?.lng, null, null);
        successFeedback();
        notify.success('Carrera completada.');
        await manageLocationWatch();
        schedulePoll();
    } catch (e) {
        if (e.stateMayHaveChanged) {
            await load();
            error.value = null;
            await manageLocationWatch();
            schedulePoll();
            return;
        }
        // Lejos del destino (más de 20 m): el servidor pide un motivo antes de
        // dejar completar igual — se le ofrece el mismo selector que usa la web
        // en vez de solo mostrar el error y trabarlo acá.
        if (/destino|motivo para completar/i.test(e.message)) {
            completionOpen.value = true;
        }
        error.value = e.message;
        notify.error(e.message);
    } finally {
        acting.value = false;
    }
}

async function confirmCompleteWithReason() {
    if (!completionReason.value) {
        return notify.error('Elige un motivo.');
    }

    await withAction(
        () => completeRide(props.id, lastCompletionPosition?.lat, lastCompletionPosition?.lng, completionReason.value, null),
        'Carrera completada.',
    );
    completionOpen.value = false;
}

async function confirmCancel() {
    if (!cancelReason.value) {
        return notify.error('Elige un motivo.');
    }
    await withAction(() => cancelRide(props.id, cancelReason.value, null), 'Carrera cancelada.');
    cancelOpen.value = false;
}

// --- Botón de emergencia ---------------------------------------------------
// Separado de `error`/`acting` para no interferir con el resto de las acciones
// del viaje si algo sale mal acá.
const sosSending = ref(false);
const sosResult = ref(null);

async function confirmSos() {
    sosSending.value = true;
    sosResult.value = null;
    try {
        const notified = await triggerSos(props.id);
        sosResult.value = notified > 0
            ? `Alerta enviada a ${notified} contacto(s) de confianza.`
            : 'Alerta registrada, pero no tienes contactos de confianza con correo cargado.';
    } catch (e) {
        sosResult.value = e.message || 'No se pudo activar la alerta.';
    } finally {
        sosSending.value = false;
    }
}

// --- Chat ------------------------------------------------------------------
// Hilo temporal cliente↔conductor (sección 10 del roadmap de mejoras): existe
// solo mientras la carrera está programada o en curso — mismo criterio que
// Ride::chatIsOpen() (web). Se recarga junto con el sondeo de 5s de arriba, no
// tiene su propio timer.
const chatIsOpen = computed(() => ['scheduled', 'in_progress'].includes(ride.value?.status));
const chatMessages = ref([]);
const chatBody = ref('');
const chatSending = ref(false);
const chatError = ref('');
const chatList = ref(null);
// Mensajes que llegaron mientras la hoja del chat estaba cerrada: sin esto, un
// mensaje nuevo pasaba inadvertido hasta que alguien abría el chat por su
// cuenta.
const lastSeenCount = ref(0);
const unreadChat = computed(() => Math.max(0, chatMessages.value.length - lastSeenCount.value));

// Respuestas rápidas (mismo criterio que Ride/Show.vue, web): distintas según
// el rol y si la carrera ya arrancó o sigue programada.
const QUICK_REPLIES_DRIVER = ['Voy en camino.', 'Estoy cerca.', 'Estoy en el punto de recogida.', 'No logro ubicarte.', 'Hay tráfico, llegaré en unos minutos.'];
const QUICK_REPLIES_CLIENT = ['¿Vienes en camino?', '¿Ya llegaste?', 'Estoy saliendo.', 'Estoy en el punto indicado.', 'No logro ubicarte.'];
const QUICK_REPLIES_DRIVER_SCHEDULED = ['Confirmo que voy a estar a la hora programada.', '¿Seguimos con la fecha y hora acordada?', 'Voy a llegar unos minutos tarde el día de la carrera.'];
const QUICK_REPLIES_CLIENT_SCHEDULED = ['¿Confirmamos que sigue siendo a la hora programada?', 'Necesito cambiar el horario, ¿puede?', 'Todo listo para la hora acordada.'];

const quickReplies = computed(() => {
    if (ride.value?.status === 'scheduled') {
        return ride.value.is_driver ? QUICK_REPLIES_DRIVER_SCHEDULED : QUICK_REPLIES_CLIENT_SCHEDULED;
    }
    return ride.value?.is_driver ? QUICK_REPLIES_DRIVER : QUICK_REPLIES_CLIENT;
});

async function loadMessages() {
    if (!chatIsOpen.value) return;
    try {
        chatMessages.value = await fetchRideMessages(props.id);
        if (chatOpen.value) lastSeenCount.value = chatMessages.value.length;
    } catch {
        // No bloquea el resto de la pantalla si el chat falla en cargar.
    }
}

async function sendChatMessage(text) {
    const body = (text ?? chatBody.value).trim();
    if (!body || chatSending.value) return;

    chatSending.value = true;
    chatError.value = '';
    try {
        const message = await sendRideMessage(props.id, body);
        chatMessages.value.push(message);
        lastSeenCount.value = chatMessages.value.length;
        chatBody.value = '';
        scrollChatToEnd();
    } catch (e) {
        chatError.value = e.message || 'No se pudo mandar el mensaje.';
    } finally {
        chatSending.value = false;
    }
}

function scrollChatToEnd() {
    nextTick(() => {
        if (chatList.value) chatList.value.scrollTop = chatList.value.scrollHeight;
    });
}

watch(chatOpen, (open) => {
    if (!open) return;
    lastSeenCount.value = chatMessages.value.length;
    scrollChatToEnd();
});

// --- Pago ------------------------------------------------------------------
// Pedido explícito del usuario: "el tipo de pago si es transferencia que
// aparezca las cuentas del conductor, si es efectivo, si el conductor pertenece
// a una cooperativa". Ver cuenta: disponible en cualquier carrera por
// transferencia ya recogida, sea de cooperativa o de un conductor
// independiente. El ciclo de comprobante/confirmación solo existe cuando
// `ride.cooperative` no es null — mismo criterio que
// App\Services\Ride\RidePaymentManager (un conductor independiente cobra
// directo, sin intermediario que verifique).
const proofFile = ref(null);
const proofUploading = ref(false);
const proofError = ref('');
const cashConfirming = ref(false);
const cashError = ref('');

const showTransferAccounts = computed(() => Boolean(
    ride.value?.payment_method === 'transferencia'
    && ride.value?.picked_up_at
    && ride.value?.transfer_accounts?.length,
));

const showPaymentFlow = computed(() => Boolean(ride.value?.cooperative && ride.value?.status === 'completed'));
const paymentRelevant = computed(() => showTransferAccounts.value || showPaymentFlow.value);

const paymentStatusMeta = computed(() => ({
    pending: { label: ride.value?.payment_method === 'efectivo' ? 'Pendiente de confirmar' : 'Falta comprobante', class: 'ui-pill--warn' },
    proof_submitted: { label: 'Comprobante en revisión', class: 'ui-pill--info' },
    confirmed: { label: 'Pagada', class: '' },
    rejected: { label: 'Comprobante rechazado', class: 'ui-pill--danger' },
}[ride.value?.payment_status ?? 'pending'] ?? { label: 'Pago pendiente', class: 'ui-pill--warn' }));

function selectProofFile(event) {
    proofFile.value = event.target.files?.[0] ?? null;
    proofError.value = '';
}

async function submitProof() {
    if (!proofFile.value) {
        proofError.value = 'Selecciona una imagen del comprobante.';
        return;
    }
    proofUploading.value = true;
    proofError.value = '';
    try {
        ride.value = await uploadPaymentProof(props.id, proofFile.value);
        proofFile.value = null;
        notify.success('Comprobante enviado.');
    } catch (e) {
        proofError.value = e.message || 'No se pudo enviar el comprobante.';
    } finally {
        proofUploading.value = false;
    }
}

function openProof() {
    if (ride.value?.payment_proof_url) Browser.open({ url: ride.value.payment_proof_url });
}

async function confirmCash() {
    cashConfirming.value = true;
    cashError.value = '';
    try {
        ride.value = await confirmCashPayment(props.id);
        notify.success('Pago en efectivo confirmado.');
    } catch (e) {
        cashError.value = e.message || 'No se pudo confirmar el efectivo.';
    } finally {
        cashConfirming.value = false;
    }
}

// --- Calificación ----------------------------------------------------------

const reviewRating = ref(5);
const reviewReasonId = ref(null);
const reviewComment = ref('');
const reviewSending = ref(false);

// La hoja se abre sola al terminar: calificar en el momento es la única forma de
// que realmente se califique. Antes la tarjeta quedaba al fondo de un scroll
// largo y casi nadie llegaba.
watch(() => ride.value?.status, (status) => {
    if (status === 'completed' && !ride.value?.has_reviewed) reviewOpen.value = true;
});

async function submitReview() {
    if (reviewRating.value < 5 && !reviewReasonId.value) {
        return notify.error('Selecciona el motivo de la calificación.');
    }
    reviewSending.value = true;
    try {
        await reviewRide(props.id, reviewRating.value, reviewReasonId.value, reviewComment.value);
        ride.value.has_reviewed = true;
        reviewOpen.value = false;
        successFeedback();
        notify.success('¡Gracias por calificar!');
    } catch (e) {
        notify.error(e.message);
    } finally {
        reviewSending.value = false;
    }
}
</script>

<template>
    <MobileShell
        :role="ride?.is_driver ? 'conductor' : 'cliente'"
        :title="headline"
        :subtitle="ride ? targetLabel : ''"
        :back="{ name: 'home' }"
        flush
        hide-nav
    >
        <div class="map-area">
            <MobileMap
                v-if="ride"
                :center="mapCenter"
                :destination="mapTarget"
                :driver="driverPosition"
                :zoom="15"
                :pad-bottom="sheetPad"
            />
            <div v-else class="ui-skeleton map-skeleton" />

            <!-- Acciones flotantes sobre el mapa: cerca del pulgar y sin
                 robarle espacio al panel. -->
            <div v-if="ride && !isOver" class="map-tools">
                <button type="button" class="tool" aria-label="Abrir mensajes" @click="chatOpen = true">
                    <AppIcon name="chat" :size="20" />
                    <span v-if="unreadChat" class="tool__badge">{{ unreadChat }}</span>
                </button>
                <button
                    v-if="ride.status === 'in_progress'"
                    type="button"
                    class="tool tool--sos"
                    aria-label="Botón de emergencia"
                    @click="sosOpen = true"
                >
                    <AppIcon name="siren" :size="20" />
                </button>
            </div>
        </div>

        <MapSheet v-model:expanded="sheetExpanded" peek="17.5rem" max-height="76dvh">
            <template #default>
                <div v-if="loading" class="loading">
                    <span class="ui-skeleton" style="height: 1.1rem; width: 100%" />
                    <span class="ui-skeleton" style="height: 3.25rem; width: 100%" />
                    <span class="ui-skeleton" style="height: 3.375rem; width: 100%" />
                </div>

                <template v-else-if="ride">
                    <StepTracker v-if="!isOver" :steps="steps" :current="currentStep" />

                    <!-- Hacia dónde se va ahora mismo. Es lo que se mira de
                         reojo mientras se maneja, así que va en grande. -->
                    <section class="target">
                        <span class="target__icon">
                            <AppIcon :name="ride.picked_up_at ? 'flag' : 'pin'" :size="18" />
                        </span>
                        <div class="target__copy">
                            <small>{{ ride.picked_up_at ? 'Destino' : 'Punto de recogida' }}</small>
                            <strong class="ui-clamp-2">{{ targetLabel }}</strong>
                        </div>
                    </section>

                    <!-- La otra persona del viaje -->
                    <section class="person">
                        <AppAvatar
                            :name="ride.is_driver ? ride.client.name : ride.driver.name"
                            :photo="(ride.is_driver ? ride.client.avatar_url : ride.driver.avatar_url) || ''"
                            :size="44"
                        />
                        <div class="person__copy">
                            <small>{{ ride.is_driver ? 'Pasajero' : 'Conductor' }}</small>
                            <strong class="ui-clamp-1">{{ ride.is_driver ? ride.client.name : ride.driver.name }}</strong>
                            <!-- Para el pasajero, el auto es el dato que le
                                 permite identificar quién llegó. -->
                            <small v-if="!ride.is_driver && (vehicleLabel || vehiclePlate)" class="person__vehicle">
                                <span v-if="vehicleLabel" class="ui-clamp-1">{{ vehicleLabel }}</span>
                                <b v-if="vehiclePlate" class="ui-num">{{ vehiclePlate }}</b>
                            </small>
                        </div>
                        <div class="person__price">
                            <strong class="ui-num">{{ money(ride.price) }}</strong>
                            <small>{{ ride.payment_method === 'transferencia' ? 'Transferencia' : 'Efectivo' }}</small>
                        </div>
                    </section>

                    <dl class="facts">
                        <div v-if="ride.distance_km">
                            <dt>Distancia</dt>
                            <dd class="ui-num">{{ ride.distance_km }} km</dd>
                        </div>
                        <div v-if="ride.cooperative">
                            <dt>Cooperativa</dt>
                            <dd class="ui-clamp-1">{{ ride.cooperative.name }}</dd>
                        </div>
                        <div v-if="ride.destination_address && !ride.picked_up_at">
                            <dt>Luego hacia</dt>
                            <dd class="ui-clamp-1">{{ ride.destination_address }}</dd>
                        </div>
                    </dl>

                    <button v-if="!isOver && trackingUrl" type="button" class="row-button" @click="shareTrip">
                        <span class="row-button__icon"><AppIcon name="upload" :size="18" /></span>
                        <span class="row-button__copy">
                            <strong>Compartir mi viaje</strong>
                            <small>Manda un enlace para que te sigan en vivo</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </button>

                    <button v-if="paymentRelevant" type="button" class="row-button" @click="paymentOpen = true">
                        <span class="row-button__icon">
                            <AppIcon :name="ride.payment_method === 'transferencia' ? 'transfer' : 'cash'" :size="18" />
                        </span>
                        <span class="row-button__copy">
                            <strong>Pago de la carrera</strong>
                            <small>
                                {{ showPaymentFlow ? paymentStatusMeta.label : 'Ver la cuenta para transferir' }}
                            </small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </button>

                    <button
                        v-if="ride.status === 'completed' && !ride.has_reviewed"
                        type="button"
                        class="row-button"
                        @click="reviewOpen = true"
                    >
                        <span class="row-button__icon"><AppIcon name="star" :size="18" /></span>
                        <span class="row-button__copy">
                            <strong>Calificar {{ ride.is_driver ? 'al pasajero' : 'al conductor' }}</strong>
                            <small>Toma menos de un minuto</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </button>

                    <p v-if="error" class="mobile-alert">{{ error }}</p>

                    <!-- Cancelar queda abajo y en texto, no como botón: es una
                         salida, no una acción que se ofrezca. -->
                    <button
                        v-if="['scheduled', 'in_progress'].includes(ride.status)"
                        type="button"
                        class="cancel-link"
                        @click="cancelOpen = true"
                    >
                        Cancelar la carrera
                    </button>
                </template>
            </template>

            <!-- Una sola acción principal, siempre en el mismo lugar. -->
            <template #action>
                <template v-if="ride && ride.is_driver">
                    <AppButton
                        v-if="ride.status === 'scheduled'"
                        size="lg"
                        block
                        icon="navigation"
                        :loading="acting"
                        @click="start"
                    >
                        Iniciar la carrera
                    </AppButton>

                    <template v-else-if="ride.status === 'in_progress'">
                        <AppButton
                            v-if="!ride.heading_to_passenger_at"
                            size="lg"
                            block
                            icon="car"
                            :loading="acting"
                            @click="headingToPassenger"
                        >
                            Voy por el pasajero
                        </AppButton>
                        <AppButton
                            v-else-if="!ride.arrived_at"
                            size="lg"
                            block
                            icon="pin"
                            :loading="acting"
                            @click="arrived"
                        >
                            Llegué al punto
                        </AppButton>
                        <AppButton
                            v-else-if="!ride.picked_up_at"
                            size="lg"
                            block
                            icon="check"
                            :loading="acting"
                            @click="pickedUp"
                        >
                            El pasajero subió
                        </AppButton>
                        <!-- Último paso: deslizar, no tocar. Completar por
                             accidente le corta el viaje al cliente. -->
                        <SwipeConfirm
                            v-else
                            label="Desliza para completar"
                            icon="flag"
                            :loading="acting"
                            @confirm="complete"
                        />
                    </template>

                    <AppButton v-else size="lg" block variant="secondary" :to="{ name: 'home' }">
                        Volver al inicio
                    </AppButton>
                </template>

                <template v-else-if="ride">
                    <AppButton
                        v-if="!isOver"
                        size="lg"
                        block
                        icon="chat"
                        @click="chatOpen = true"
                    >
                        Escribir al conductor
                    </AppButton>
                    <AppButton v-else size="lg" block variant="secondary" :to="{ name: 'home' }">
                        Volver al inicio
                    </AppButton>
                </template>
            </template>
        </MapSheet>

        <!-- ================= Mensajes ================= -->
        <AppSheet :open="chatOpen" eyebrow="Mensajes" :title="ride?.is_driver ? 'Chat con el pasajero' : 'Chat con el conductor'" @close="chatOpen = false">
            <div ref="chatList" class="chat ui-scroll">
                <p v-if="!chatMessages.length" class="chat__empty">
                    Todavía no hay mensajes. Usa una respuesta rápida para empezar.
                </p>
                <div
                    v-for="message in chatMessages"
                    :key="message.id"
                    class="bubble"
                    :class="{ mine: message.is_mine }"
                >
                    <span>{{ message.body }}</span>
                </div>
            </div>

            <div class="quick-replies">
                <button
                    v-for="reply in quickReplies"
                    :key="reply"
                    type="button"
                    :disabled="chatSending || !chatIsOpen"
                    @click="sendChatMessage(reply)"
                >
                    {{ reply }}
                </button>
            </div>

            <p v-if="chatError" class="mobile-alert">{{ chatError }}</p>

            <template #footer>
                <form class="chat-form" @submit.prevent="sendChatMessage()">
                    <input
                        v-model="chatBody"
                        class="mobile-input"
                        type="text"
                        maxlength="500"
                        placeholder="Escribe un mensaje…"
                        :disabled="!chatIsOpen"
                        enterkeyhint="send"
                    >
                    <button type="submit" class="chat-send" :disabled="chatSending || !chatBody.trim()" aria-label="Enviar">
                        <AppIcon name="send" :size="20" />
                    </button>
                </form>
            </template>
        </AppSheet>

        <!-- ================= Pago ================= -->
        <AppSheet :open="paymentOpen" eyebrow="Pago" title="Pago de la carrera" @close="paymentOpen = false">
            <div v-if="ride" class="payment">
                <div class="payment__total">
                    <span>Total del viaje</span>
                    <strong class="ui-num">{{ money(ride.price) }}</strong>
                </div>

                <div v-if="showPaymentFlow" class="payment__status">
                    <span class="ui-dim">Estado</span>
                    <span class="ui-pill" :class="paymentStatusMeta.class">{{ paymentStatusMeta.label }}</span>
                </div>

                <!-- Cuentas para transferir -->
                <template v-if="showTransferAccounts">
                    <p v-if="ride.cooperative" class="ui-dim">
                        La cooperativa recibe el total y liquida internamente el valor del conductor.
                    </p>
                    <article
                        v-for="account in ride.transfer_accounts"
                        :key="account.id"
                        class="account"
                        :class="{ favorite: account.is_favorite }"
                    >
                        <header>
                            <AppIcon v-if="account.is_favorite" name="star" :size="14" filled />
                            <strong>{{ account.bank_name }}</strong>
                        </header>
                        <dl>
                            <div><dt>Titular</dt><dd>{{ account.account_holder_name }}</dd></div>
                            <div><dt>Tipo</dt><dd>{{ account.account_type === 'ahorros' ? 'Ahorros' : 'Corriente' }}</dd></div>
                            <div><dt>Número</dt><dd class="ui-num">{{ account.account_number }}</dd></div>
                            <div><dt>Cédula/RUC</dt><dd class="ui-num">{{ account.identity_number }}</dd></div>
                        </dl>
                    </article>
                </template>

                <!-- Comprobante y confirmación: solo en carreras de cooperativa -->
                <template v-if="showPaymentFlow">
                    <template v-if="ride.payment_method === 'transferencia'">
                        <p v-if="ride.is_driver" class="ui-dim">
                            Se marcará como pagada cuando la cooperativa confirme el comprobante del cliente.
                        </p>
                        <template v-else>
                            <p v-if="ride.payment_status === 'rejected'" class="mobile-alert">{{ ride.payment_rejection_reason }}</p>

                            <form v-if="['pending', 'rejected'].includes(ride.payment_status)" class="proof" @submit.prevent="submitProof">
                                <label class="proof__picker">
                                    <AppIcon name="camera" :size="18" />
                                    <span class="ui-clamp-1">{{ proofFile?.name || 'Elegir imagen del comprobante' }}</span>
                                    <input type="file" accept="image/jpeg,image/png,image/webp" @change="selectProofFile">
                                </label>
                                <p v-if="proofError" class="mobile-alert">{{ proofError }}</p>
                                <AppButton type="submit" block :loading="proofUploading" icon="upload">Enviar comprobante</AppButton>
                            </form>

                            <AppButton
                                v-else-if="ride.payment_proof_url"
                                variant="secondary"
                                block
                                icon="receipt"
                                @click="openProof"
                            >
                                Ver comprobante enviado
                            </AppButton>
                        </template>
                    </template>

                    <template v-else>
                        <p v-if="!ride.is_driver" class="ui-dim">El conductor confirmará cuando reciba el efectivo.</p>
                        <template v-else-if="ride.payment_status === 'pending'">
                            <p v-if="cashError" class="mobile-alert">{{ cashError }}</p>
                            <AppButton block :loading="cashConfirming" icon="cash" @click="confirmCash">
                                Confirmar que recibí el efectivo
                            </AppButton>
                        </template>
                    </template>
                </template>
            </div>
        </AppSheet>

        <!-- ================= Emergencia ================= -->
        <AppSheet :open="sosOpen" eyebrow="Seguridad" title="Alerta de emergencia" @close="sosOpen = false">
            <p v-if="sosResult" class="sos-result">{{ sosResult }}</p>
            <template v-else>
                <p class="ui-dim">
                    Avisamos por correo a tus contactos de confianza con la ubicación del vehículo y los datos del
                    viaje. Úsalo solo si estás en una situación de riesgo.
                </p>
                <div class="sos-swipe">
                    <SwipeConfirm
                        label="Desliza para activar la alerta"
                        icon="siren"
                        variant="danger"
                        :loading="sosSending"
                        @confirm="confirmSos"
                    />
                </div>
            </template>
        </AppSheet>

        <!-- ================= Cancelar ================= -->
        <AppSheet :open="cancelOpen" eyebrow="Cancelación" title="¿Por qué cancelas?" @close="cancelOpen = false">
            <div class="reasons">
                <button
                    v-for="reason in cancelReasons"
                    :key="reason"
                    type="button"
                    class="reason"
                    :class="{ active: cancelReason === reason }"
                    @click="cancelReason = reason"
                >
                    <span>{{ reason }}</span>
                    <AppIcon v-if="cancelReason === reason" name="check-circle" :size="18" />
                </button>
            </div>
            <template #footer>
                <AppButton variant="danger" size="lg" block :loading="acting" :disabled="!cancelReason" @click="confirmCancel">
                    Confirmar la cancelación
                </AppButton>
            </template>
        </AppSheet>

        <!-- ================= Completar lejos del destino ================= -->
        <AppSheet
            :open="completionOpen"
            eyebrow="Confirmación"
            title="Estás lejos del destino"
            @close="completionOpen = false"
        >
            <p class="ui-dim">Elige el motivo para completar la carrera acá:</p>
            <div class="reasons">
                <button
                    v-for="reason in EARLY_COMPLETION_REASONS"
                    :key="reason"
                    type="button"
                    class="reason"
                    :class="{ active: completionReason === reason }"
                    @click="completionReason = reason"
                >
                    <span>{{ reason }}</span>
                    <AppIcon v-if="completionReason === reason" name="check-circle" :size="18" />
                </button>
            </div>
            <template #footer>
                <AppButton size="lg" block :loading="acting" :disabled="!completionReason" @click="confirmCompleteWithReason">
                    Completar igual
                </AppButton>
            </template>
        </AppSheet>

        <!-- ================= Calificación ================= -->
        <AppSheet
            :open="reviewOpen"
            eyebrow="Tu opinión"
            :title="`¿Cómo fue con ${ride?.is_driver ? 'el pasajero' : 'tu conductor'}?`"
            @close="reviewOpen = false"
        >
            <div class="stars" role="radiogroup" aria-label="Calificación">
                <button
                    v-for="star in 5"
                    :key="star"
                    type="button"
                    role="radio"
                    :aria-checked="star === reviewRating"
                    :aria-label="`${star} estrella${star > 1 ? 's' : ''}`"
                    :class="{ on: star <= reviewRating }"
                    @click="reviewRating = star"
                >
                    <AppIcon name="star" :size="30" :filled="star <= reviewRating" />
                </button>
            </div>

            <label v-if="reviewRating < 5" class="mobile-field">
                <span>¿Qué se puede mejorar?</span>
                <select v-model="reviewReasonId" class="mobile-input">
                    <option :value="null" disabled>Selecciona un motivo</option>
                    <option v-for="reason in ride?.rating_reasons ?? []" :key="reason.id" :value="reason.id">
                        {{ reason.text }}
                    </option>
                </select>
            </label>

            <label class="mobile-field review-comment">
                <span>Comentario (opcional)</span>
                <textarea v-model="reviewComment" class="mobile-input" rows="3" placeholder="Cuéntanos cómo fue el viaje" />
            </label>

            <template #footer>
                <AppButton size="lg" block :loading="reviewSending" @click="submitReview">Enviar calificación</AppButton>
            </template>
        </AppSheet>
    </MobileShell>
</template>

<style scoped>
.map-area { position: relative; flex: 1 1 auto; min-height: 0; }
.map-skeleton { position: absolute; inset: 0; border-radius: 0; }

.map-tools {
    position: absolute;
    z-index: var(--z-map-ui);
    right: .75rem;
    bottom: .75rem;
    display: grid;
    gap: var(--sp-2);
}

.tool {
    position: relative;
    width: 2.9rem;
    height: 2.9rem;
    display: grid;
    place-items: center;
    border: 1px solid var(--arka-border);
    border-radius: 50%;
    background: var(--arka-elevated);
    color: var(--arka-text);
    box-shadow: var(--sh-2);
}

.tool--sos { border-color: color-mix(in srgb, var(--arka-danger) 40%, transparent); color: var(--arka-danger); }

.tool__badge {
    position: absolute;
    top: -.2rem;
    right: -.2rem;
    min-width: 1.15rem;
    height: 1.15rem;
    padding: 0 .25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-full);
    background: var(--arka-danger);
    color: #fff;
    font-size: var(--fs-micro);
    font-weight: 800;
}

.loading { display: grid; gap: var(--sp-3); padding-top: .2rem; }

.target {
    margin-top: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-3);
}

.target__icon {
    width: 2.5rem;
    height: 2.5rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}

.target__copy { min-width: 0; display: grid; gap: .1rem; }
.target__copy small { color: var(--arka-faint); font-size: var(--fs-micro); font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
.target__copy strong { font-size: var(--fs-body); line-height: 1.3; }

.person {
    margin-top: var(--sp-3);
    padding: var(--sp-2);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card-strong);
}

.person__copy { min-width: 0; display: grid; gap: .1rem; }
.person__copy small { color: var(--arka-faint); font-size: var(--fs-micro); font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
.person__copy strong { font-size: var(--fs-sm); }
.person__vehicle { display: flex; align-items: center; gap: .35rem; color: var(--arka-muted); font-size: var(--fs-xs); text-transform: none; letter-spacing: 0; font-weight: 600; }
.person__vehicle b {
    padding: .05rem .3rem;
    border: 1px solid var(--arka-border-strong);
    border-radius: .25rem;
    font-size: var(--fs-micro);
    font-weight: 800;
    letter-spacing: .04em;
}
.person__price { display: grid; justify-items: end; }
.person__price strong { color: var(--arka-primary); font-size: var(--fs-body); }
.person__price small { color: var(--arka-muted); font-size: var(--fs-micro); }

.facts { margin: var(--sp-3) 0 0; display: grid; gap: .1rem; }
.facts > div {
    min-height: 2.6rem;
    padding: .45rem 0;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-4);
    border-bottom: 1px solid var(--arka-border);
}
.facts > div:last-child { border-bottom: 0; }
.facts dt { color: var(--arka-muted); font-size: var(--fs-sm); }
.facts dd { margin: 0; font-size: var(--fs-sm); font-weight: 650; text-align: right; }

.row-button {
    width: 100%;
    margin-top: var(--sp-3);
    min-height: 3.5rem;
    padding: .55rem .7rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-md);
    background: var(--arka-card);
    color: var(--arka-text);
    text-align: left;
}

.row-button__icon {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-sm);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.row-button__copy { min-width: 0; display: grid; gap: .1rem; }
.row-button__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.row-button__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

.cancel-link {
    width: 100%;
    margin: var(--sp-4) 0 var(--sp-2);
    padding: .7rem;
    border: 0;
    background: transparent;
    color: var(--arka-danger);
    font-size: var(--fs-sm);
    font-weight: 650;
}

/* --- Chat --- */
.chat { max-height: 42dvh; display: grid; gap: var(--sp-2); align-content: start; padding: .2rem 0 var(--sp-3); }
.chat__empty { margin: var(--sp-4) 0; color: var(--arka-muted); font-size: var(--fs-sm); text-align: center; }

.bubble {
    max-width: 85%;
    padding: .55rem .75rem;
    justify-self: start;
    border-radius: var(--r-lg) var(--r-lg) var(--r-lg) .3rem;
    background: var(--arka-surface);
    color: var(--arka-text);
    font-size: var(--fs-sm);
    line-height: 1.4;
}

/* Mis mensajes a la derecha y en color de marca: la convención que todo el
   mundo ya conoce de cualquier app de mensajería. */
.bubble.mine {
    justify-self: end;
    border-radius: var(--r-lg) var(--r-lg) .3rem var(--r-lg);
    background: var(--arka-primary);
    color: var(--arka-on-primary);
}

.quick-replies { display: flex; gap: var(--sp-2); overflow-x: auto; padding: .3rem 0; scrollbar-width: none; }
.quick-replies::-webkit-scrollbar { height: 0; }
.quick-replies button {
    flex: 0 0 auto;
    min-height: 2.2rem;
    padding: 0 .7rem;
    border: 1px solid var(--arka-border-strong);
    border-radius: var(--r-full);
    background: var(--arka-card);
    color: var(--arka-text);
    font-size: var(--fs-xs);
    font-weight: 650;
    white-space: nowrap;
}

.chat-form { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: var(--sp-2); }
.chat-send {
    width: 3.25rem;
    height: 3.25rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: var(--r-md);
    background: var(--arka-primary);
    color: var(--arka-on-primary);
}
.chat-send:disabled { opacity: .45; }

/* --- Pago --- */
.payment { display: grid; gap: var(--sp-3); }
.payment__total {
    padding: var(--sp-3);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--arka-primary-soft);
    color: var(--arka-text);
}
.payment__total strong { color: var(--arka-primary); font-size: 1.35rem; }
.payment__status { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-3); }

.account { padding: var(--sp-3); border: 1px solid var(--arka-border); border-radius: var(--r-lg); background: var(--arka-card-strong); }
.account.favorite { border-color: var(--arka-primary-ring); }
.account header { display: flex; align-items: center; gap: .35rem; margin-bottom: var(--sp-2); color: var(--arka-primary); }
.account header strong { color: var(--arka-text); font-size: var(--fs-sm); }
.account dl { margin: 0; display: grid; gap: .3rem; }
.account dl > div { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-3); }
.account dt { color: var(--arka-muted); font-size: var(--fs-xs); }
.account dd { margin: 0; font-size: var(--fs-xs); font-weight: 700; text-align: right; word-break: break-all; }

.proof { display: grid; gap: var(--sp-2); }
.proof__picker {
    min-height: 3.25rem;
    padding: 0 .85rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-2);
    border: 1px dashed var(--arka-border-strong);
    border-radius: var(--r-md);
    color: var(--arka-text);
    font-size: var(--fs-sm);
}
.proof__picker :deep(.app-icon) { color: var(--arka-primary); }
.proof__picker input { display: none; }

/* --- Emergencia --- */
.sos-swipe { margin-top: var(--sp-3); }
.sos-result { margin: 0; padding: var(--sp-3); border-radius: var(--r-md); background: var(--arka-primary-soft); color: var(--arka-text); font-size: var(--fs-sm); }

/* --- Motivos --- */
.reasons { display: grid; gap: var(--sp-2); }
.reason {
    width: 100%;
    min-height: 3rem;
    padding: .6rem .8rem;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-2);
    border: 1.5px solid var(--arka-border);
    border-radius: var(--r-md);
    background: var(--arka-card);
    color: var(--arka-text);
    font-size: var(--fs-sm);
    text-align: left;
    line-height: 1.35;
}
.reason.active { border-color: var(--arka-primary); background: var(--arka-primary-soft); color: var(--arka-text); }
.reason :deep(.app-icon) { color: var(--arka-primary); }

/* --- Calificación --- */
.stars { display: flex; justify-content: center; gap: .2rem; padding: var(--sp-2) 0 var(--sp-4); }
.stars button {
    width: 3rem;
    height: 3rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: var(--r-md);
    background: transparent;
    color: var(--arka-track);
    transition: transform var(--t-fast) var(--ease-spring), color var(--t-fast) linear;
}
.stars button.on { color: var(--arka-warning); }
.stars button:active { transform: scale(.88); }

.review-comment { margin-top: var(--sp-3); }
</style>
