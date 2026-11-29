<script setup>
import { ref, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import {
    fetchMyExpressRoutes,
    fetchAvailableExpressRoutes,
    publishExpressRoute,
    pauseExpressRoute,
    resumeExpressRoute,
    cancelExpressRoute,
    applyToExpressRoute,
    acceptExpressApplication,
    rejectExpressApplication,
    fetchExpressRoute,
} from '../services/express';
import { getStoredUser } from '../services/auth';
import { formatCurrency } from '../utils/currency';
import MobileShell from '../components/MobileShell.vue';
import AddressAutocomplete from '../components/AddressAutocomplete.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import { notify, successFeedback } from '../services/feedback';

// Expresos: rutas fijas y recurrentes (la misma ida al trabajo todos los días,
// con el mismo conductor).
//
// Cambios principales: los estados ya no se muestran en inglés crudo
// ("open", "paused"), los días de la semana se ven como chips en vez de quedar
// escondidos en el detalle, y cancelar un Expreso pide confirmación — antes un
// toque cancelaba una ruta recurrente sin preguntar nada.
const router = useRouter();

const user = ref(null);
const loading = ref(true);
const error = ref(null);
const isDriver = ref(false);

// Moneda del propio país del usuario logueado (pedido explícito del usuario:
// "arka01 debe funcionar en cualquier país") — antes "$" fijo acá.
const money = (value) => formatCurrency(value, user.value?.country);

const DAY_LABELS = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];

const STATUS_META = {
    open: { label: 'Buscando conductor', tone: 'ui-pill--warn' },
    active: { label: 'Activo', tone: '' },
    paused: { label: 'En pausa', tone: 'ui-pill--muted' },
    cancelled: { label: 'Cancelado', tone: 'ui-pill--danger' },
    completed: { label: 'Terminado', tone: 'ui-pill--muted' },
};

const APPLICATION_STATUS = {
    pending: 'Pendiente',
    accepted: 'Aceptada',
    rejected: 'Rechazada',
};

// --- Lado cliente ---
const myRoutes = ref([]);
const referenceRate = ref(null);
const minimumFare = ref(null);
const expandedRouteId = ref(null);
const routeDetails = ref({});
const routeToCancel = ref(null);

const formOpen = ref(false);
const form = ref({
    name: '', departure_time: '', is_round_trip: false, return_time: '',
    offered_price: '', share_enabled: false, max_companions: '',
});
const originAddress = ref('');
const origin = ref(null);
const destinationAddress = ref('');
const destination = ref(null);
const daysOfWeek = ref([]);
const saving = ref(false);
const formError = ref(null);

// --- Lado conductor ---
const availableRoutes = ref([]);
const myApplications = ref({});
const assignedRoutes = ref([]);
const canApply = ref(true);
const workingId = ref(null);
const routeToApply = ref(null);
const proposedPrice = ref('');

function statusOf(status) {
    return STATUS_META[status] ?? { label: status, tone: 'ui-pill--muted' };
}

async function loadClient() {
    const data = await fetchMyExpressRoutes();
    myRoutes.value = data.routes;
    referenceRate.value = data.reference_rate_per_km;
    minimumFare.value = data.minimum_fare;
}

async function loadDriver() {
    const data = await fetchAvailableExpressRoutes();
    availableRoutes.value = data.routes;
    myApplications.value = data.my_applications || {};
    assignedRoutes.value = data.assigned_routes;
    canApply.value = data.can_apply;
}

onMounted(async () => {
    user.value = await getStoredUser();
    isDriver.value = user.value?.role === 'conductor';
    try {
        if (isDriver.value) await loadDriver();
        else await loadClient();
    } catch (e) {
        error.value = e.message || 'No se pudieron cargar los Expresos.';
    } finally {
        loading.value = false;
    }
});

function toggleDay(day) {
    const index = daysOfWeek.value.indexOf(day);
    if (index === -1) daysOfWeek.value.push(day);
    else daysOfWeek.value.splice(index, 1);
}

function openForm() {
    form.value = {
        name: '', departure_time: '', is_round_trip: false, return_time: '',
        offered_price: '', share_enabled: false, max_companions: '',
    };
    originAddress.value = '';
    origin.value = null;
    destinationAddress.value = '';
    destination.value = null;
    daysOfWeek.value = [];
    formError.value = null;
    formOpen.value = true;
}

async function publish() {
    if (!origin.value || !destination.value) {
        formError.value = 'Elige el origen y el destino de la lista de sugerencias.';
        return;
    }
    if (!daysOfWeek.value.length) {
        formError.value = 'Elige al menos un día de la semana.';
        return;
    }

    saving.value = true;
    formError.value = null;
    try {
        await publishExpressRoute({
            name: form.value.name,
            origin_lat: origin.value.lat,
            origin_lng: origin.value.lng,
            origin_address: origin.value.address,
            destination_lat: destination.value.lat,
            destination_lng: destination.value.lng,
            destination_address: destination.value.address,
            days_of_week: daysOfWeek.value,
            departure_time: form.value.departure_time,
            is_round_trip: form.value.is_round_trip,
            return_time: form.value.is_round_trip ? form.value.return_time : null,
            offered_price: form.value.offered_price,
            share_enabled: form.value.share_enabled,
            max_companions: form.value.max_companions || null,
        });
        formOpen.value = false;
        successFeedback();
        notify.success('Expreso publicado. Los conductores de tu flota ya pueden postularse.');
        await loadClient();
    } catch (e) {
        formError.value = e.message || 'No se pudo publicar el Expreso.';
    } finally {
        saving.value = false;
    }
}

async function loadRouteDetail(routeId) {
    try {
        const data = await fetchExpressRoute(routeId);
        routeDetails.value = { ...routeDetails.value, [routeId]: data.route };
    } catch (e) {
        notify.error(e.message || 'No se pudo cargar el detalle.');
    }
}

async function toggleExpand(route) {
    if (expandedRouteId.value === route.id) {
        expandedRouteId.value = null;
        return;
    }
    expandedRouteId.value = route.id;
    if (!routeDetails.value[route.id]) await loadRouteDetail(route.id);
}

async function runRouteAction(route, fn, message) {
    workingId.value = route.id;
    try {
        await fn();
        await loadClient();
        notify.success(message);
    } catch (e) {
        notify.error(e.message);
    } finally {
        workingId.value = null;
    }
}

const pause = (route) => runRouteAction(route, () => pauseExpressRoute(route.id), 'Expreso en pausa.');
const resume = (route) => runRouteAction(route, () => resumeExpressRoute(route.id), 'Expreso reanudado.');

async function confirmCancel() {
    const route = routeToCancel.value;
    if (!route) return;
    await runRouteAction(route, () => cancelExpressRoute(route.id), 'Expreso cancelado.');
    routeToCancel.value = null;
}

async function decideApplication(application, decision) {
    workingId.value = application.id;
    try {
        if (decision === 'accept') await acceptExpressApplication(application.id);
        else await rejectExpressApplication(application.id);

        if (decision === 'accept') successFeedback();
        notify.success(decision === 'accept' ? 'Conductor asignado al Expreso.' : 'Postulación rechazada.');

        await loadClient();
        await loadRouteDetail(expandedRouteId.value);
    } catch (e) {
        notify.error(e.message);
    } finally {
        workingId.value = null;
    }
}

function openApply(route) {
    routeToApply.value = route;
    proposedPrice.value = '';
}

async function confirmApply() {
    const route = routeToApply.value;
    if (!route) return;

    workingId.value = route.id;
    try {
        await applyToExpressRoute(route.id, proposedPrice.value || null);
        routeToApply.value = null;
        successFeedback();
        notify.success('Postulación enviada.');
        await loadDriver();
    } catch (e) {
        notify.error(e.message || 'No se pudo postular.');
    } finally {
        workingId.value = null;
    }
}
</script>

<template>
    <MobileShell
        v-if="user"
        :role="user.role"
        :user-name="user.name"
        title="Expresos"
        :subtitle="isDriver ? 'Rutas fijas de tus clientes' : 'Tus rutas fijas y recurrentes'"
        back
    >
        <template v-if="!isDriver" #header-action>
            <button type="button" class="head-action" aria-label="Publicar un Expreso" @click="openForm">
                <AppIcon name="plus" :size="19" />
            </button>
        </template>

        <main class="mobile-page express">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 7rem" />
                <span class="ui-skeleton" style="height: 7rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <!-- ==================== CLIENTE ==================== -->
            <template v-else-if="!isDriver">
                <section v-if="!myRoutes.length" class="empty">
                    <span class="empty__icon"><AppIcon name="zap" :size="26" /></span>
                    <h2 class="ui-section-title">¿Haces siempre el mismo viaje?</h2>
                    <p class="ui-dim">
                        Publica un Expreso con tus días y horarios, y un conductor de tu flota se postula para llevarte
                        siempre. Sin pedir carrera cada día.
                    </p>
                    <AppButton icon="plus" @click="openForm">Publicar un Expreso</AppButton>
                </section>

                <article v-for="route in myRoutes" :key="route.id" class="route">
                    <button type="button" class="route__head" @click="toggleExpand(route)">
                        <div class="route__id">
                            <strong class="ui-clamp-1">{{ route.name }}</strong>
                            <small class="ui-clamp-1">{{ route.origin_address }} → {{ route.destination_address }}</small>
                        </div>
                        <span class="ui-pill" :class="statusOf(route.status).tone">{{ statusOf(route.status).label }}</span>
                        <AppIcon :name="expandedRouteId === route.id ? 'chevron-up' : 'chevron-down'" :size="18" />
                    </button>

                    <!-- Días y hora: lo que define un Expreso, siempre visible. -->
                    <div class="route__when">
                        <div class="days">
                            <span
                                v-for="(label, day) in DAY_LABELS"
                                :key="day"
                                class="day"
                                :class="{ on: route.days_of_week?.includes(day) }"
                            >{{ label.charAt(0) }}</span>
                        </div>
                        <span class="route__time ui-num">
                            <AppIcon name="clock" :size="14" />
                            {{ route.departure_time }}
                            <template v-if="route.is_round_trip && route.return_time"> · vuelve {{ route.return_time }}</template>
                        </span>
                        <strong class="route__price ui-num">{{ money(route.offered_price) }}</strong>
                    </div>

                    <p v-if="route.pending_applications_count" class="route__pending">
                        <AppIcon name="bell" :size="14" />
                        {{ route.pending_applications_count }} postulación(es) esperando tu respuesta
                    </p>

                    <!-- Detalle -->
                    <div v-if="expandedRouteId === route.id" class="route__detail">
                        <template v-if="routeDetails[route.id]?.applications?.length">
                            <h3 class="ui-label">Postulaciones</h3>
                            <div
                                v-for="application in routeDetails[route.id].applications"
                                :key="application.id"
                                class="application"
                            >
                                <AppAvatar :name="application.driver?.name || 'Conductor'" :size="38" />
                                <div class="application__copy">
                                    <strong class="ui-clamp-1">{{ application.driver?.name }}</strong>
                                    <small v-if="application.proposed_price" class="ui-num">
                                        Propone {{ money(application.proposed_price) }}
                                    </small>
                                    <small v-else>Acepta tu precio</small>
                                </div>

                                <div v-if="application.status === 'pending'" class="application__actions">
                                    <AppButton
                                        size="sm"
                                        icon="check"
                                        :loading="workingId === application.id"
                                        @click="decideApplication(application, 'accept')"
                                    >
                                        Aceptar
                                    </AppButton>
                                    <AppButton
                                        variant="ghost"
                                        size="sm"
                                        :loading="workingId === application.id"
                                        @click="decideApplication(application, 'reject')"
                                    >
                                        No
                                    </AppButton>
                                </div>
                                <span v-else class="ui-pill ui-pill--muted">
                                    {{ APPLICATION_STATUS[application.status] || application.status }}
                                </span>
                            </div>
                        </template>

                        <p v-else class="ui-dim">
                            Todavía no se postuló nadie. Los conductores de tu flota ya pueden verlo.
                        </p>

                        <div class="route__actions">
                            <AppButton
                                v-if="['open', 'active'].includes(route.status)"
                                variant="secondary"
                                size="sm"
                                icon="clock"
                                :loading="workingId === route.id"
                                @click="pause(route)"
                            >
                                Pausar
                            </AppButton>
                            <AppButton
                                v-if="route.status === 'paused'"
                                size="sm"
                                icon="refresh"
                                :loading="workingId === route.id"
                                @click="resume(route)"
                            >
                                Reanudar
                            </AppButton>
                            <AppButton
                                v-if="route.status !== 'cancelled'"
                                variant="ghost"
                                size="sm"
                                icon="trash"
                                @click="routeToCancel = route"
                            >
                                Cancelar
                            </AppButton>
                        </div>
                    </div>
                </article>

                <AppButton v-if="myRoutes.length" variant="secondary" block icon="plus" @click="openForm">
                    Publicar otro Expreso
                </AppButton>
            </template>

            <!-- ==================== CONDUCTOR ==================== -->
            <template v-else>
                <section v-if="assignedRoutes.length" class="group">
                    <h2 class="ui-label">Mis Expresos asignados</h2>
                    <article v-for="route in assignedRoutes" :key="route.id" class="route route--mine">
                        <div class="route__head route__head--static">
                            <div class="route__id">
                                <strong class="ui-clamp-1">{{ route.name }}</strong>
                                <small class="ui-clamp-1">{{ route.origin_address }} → {{ route.destination_address }}</small>
                            </div>
                            <span class="ui-pill" :class="statusOf(route.status).tone">{{ statusOf(route.status).label }}</span>
                        </div>
                        <div class="route__when">
                            <div class="days">
                                <span
                                    v-for="(label, day) in DAY_LABELS"
                                    :key="day"
                                    class="day"
                                    :class="{ on: route.days_of_week?.includes(day) }"
                                >{{ label.charAt(0) }}</span>
                            </div>
                            <span class="route__time ui-num"><AppIcon name="clock" :size="14" /> {{ route.departure_time }}</span>
                            <strong class="route__price ui-num">{{ money(route.offered_price) }}</strong>
                        </div>
                    </article>
                </section>

                <p v-if="!canApply" class="notice">
                    <AppIcon name="info" :size="15" />
                    Tu plan actual no permite postularte a Expresos.
                </p>

                <section v-if="availableRoutes.length" class="group">
                    <h2 class="ui-label">Disponibles para postularte</h2>
                    <article v-for="route in availableRoutes" :key="route.id" class="route">
                        <div class="route__head route__head--static">
                            <div class="route__id">
                                <strong class="ui-clamp-1">{{ route.name }}</strong>
                                <small class="ui-clamp-1">{{ route.origin_address }} → {{ route.destination_address }}</small>
                            </div>
                        </div>

                        <div class="route__when">
                            <div class="days">
                                <span
                                    v-for="(label, day) in DAY_LABELS"
                                    :key="day"
                                    class="day"
                                    :class="{ on: route.days_of_week?.includes(day) }"
                                >{{ label.charAt(0) }}</span>
                            </div>
                            <span class="route__time ui-num"><AppIcon name="clock" :size="14" /> {{ route.departure_time }}</span>
                            <strong class="route__price ui-num">{{ money(route.offered_price) }}</strong>
                        </div>

                        <div class="route__client">
                            <AppAvatar :name="route.client?.name || 'Cliente'" :size="32" />
                            <span class="ui-clamp-1">{{ route.client?.name }}</span>
                            <AppButton
                                v-if="!myApplications[route.id]"
                                size="sm"
                                :disabled="!canApply"
                                @click="openApply(route)"
                            >
                                Postularme
                            </AppButton>
                            <span v-else class="ui-pill ui-pill--warn">
                                {{ APPLICATION_STATUS[myApplications[route.id]] || myApplications[route.id] }}
                            </span>
                        </div>
                    </article>
                </section>

                <section v-else-if="!assignedRoutes.length" class="empty">
                    <span class="empty__icon"><AppIcon name="zap" :size="26" /></span>
                    <h2 class="ui-section-title">Sin Expresos abiertos</h2>
                    <p class="ui-dim">
                        Cuando un cliente de tu flota publique una ruta fija, la vas a ver acá para postularte.
                    </p>
                </section>
            </template>
        </main>

        <!-- ============ Publicar Expreso ============ -->
        <AppSheet :open="formOpen" eyebrow="Nuevo" title="Publicar un Expreso" @close="formOpen = false">
            <div class="form">
                <label class="mobile-field">
                    <span>Nombre</span>
                    <input v-model="form.name" class="mobile-input" placeholder="Ej. Ida al trabajo" maxlength="80">
                </label>

                <label class="mobile-field">
                    <span>Desde</span>
                    <AddressAutocomplete
                        v-model="originAddress"
                        placeholder="Escribe el origen"
                        @place-selected="origin = $event"
                        @clear="origin = null"
                    />
                </label>

                <label class="mobile-field">
                    <span>Hasta</span>
                    <AddressAutocomplete
                        v-model="destinationAddress"
                        placeholder="Escribe el destino"
                        @place-selected="destination = $event"
                        @clear="destination = null"
                    />
                </label>

                <fieldset class="block">
                    <legend class="ui-label">Días de la semana</legend>
                    <div class="day-picker">
                        <button
                            v-for="(label, day) in DAY_LABELS"
                            :key="day"
                            type="button"
                            class="day-btn"
                            :class="{ on: daysOfWeek.includes(day) }"
                            :aria-pressed="daysOfWeek.includes(day)"
                            @click="toggleDay(day)"
                        >
                            {{ label }}
                        </button>
                    </div>
                </fieldset>

                <label class="mobile-field">
                    <span>Hora de salida</span>
                    <input v-model="form.departure_time" type="time" class="mobile-input">
                </label>

                <label class="toggle">
                    <span class="toggle__copy">
                        <strong>Ida y vuelta</strong>
                        <small>El conductor también te trae de regreso</small>
                    </span>
                    <input v-model="form.is_round_trip" type="checkbox" class="switch">
                </label>

                <label v-if="form.is_round_trip" class="mobile-field">
                    <span>Hora de regreso</span>
                    <input v-model="form.return_time" type="time" class="mobile-input">
                </label>

                <label class="mobile-field">
                    <span>Precio que ofreces por viaje</span>
                    <input v-model="form.offered_price" type="number" step="0.01" min="0.01" class="mobile-input ui-num">
                    <small v-if="referenceRate" class="field-hint">
                        Tarifa de referencia de tu flota: {{ money(referenceRate) }}/km. Mínimo general: {{ money(minimumFare) }}.
                    </small>
                </label>

                <label class="toggle">
                    <span class="toggle__copy">
                        <strong>Compartir el Expreso</strong>
                        <small>Otros clientes pueden sumarse y dividir el costo</small>
                    </span>
                    <input v-model="form.share_enabled" type="checkbox" class="switch">
                </label>

                <label v-if="form.share_enabled" class="mobile-field">
                    <span>Máximo de acompañantes</span>
                    <input v-model="form.max_companions" type="number" min="1" max="6" class="mobile-input ui-num">
                </label>

                <p v-if="formError" class="mobile-alert">{{ formError }}</p>
            </div>

            <template #footer>
                <AppButton size="lg" block :loading="saving" @click="publish">Publicar Expreso</AppButton>
            </template>
        </AppSheet>

        <!-- ============ Postularme (conductor) ============ -->
        <AppSheet
            :open="Boolean(routeToApply)"
            eyebrow="Postulación"
            :title="`Postularme a ${routeToApply?.name || 'este Expreso'}`"
            @close="routeToApply = null"
        >
            <template v-if="routeToApply">
                <p class="ui-dim">
                    {{ routeToApply.origin_address }} → {{ routeToApply.destination_address }}, a las
                    {{ routeToApply.departure_time }}.
                </p>

                <div class="offer">
                    <span>El cliente ofrece</span>
                    <strong class="ui-num">{{ money(routeToApply.offered_price) }}</strong>
                </div>

                <label class="mobile-field offer-field">
                    <span>Tu precio (opcional)</span>
                    <input
                        v-model="proposedPrice"
                        type="number"
                        step="0.01"
                        min="0.01"
                        class="mobile-input ui-num"
                        placeholder="Déjalo vacío para aceptar el precio ofrecido"
                    >
                    <small class="field-hint">Si propones otro valor, el cliente decide si lo acepta.</small>
                </label>
            </template>

            <template #footer>
                <AppButton size="lg" block :loading="workingId === routeToApply?.id" @click="confirmApply">
                    Enviar postulación
                </AppButton>
            </template>
        </AppSheet>

        <!-- ============ Cancelar Expreso ============ -->
        <AppSheet
            :open="Boolean(routeToCancel)"
            eyebrow="Confirmar"
            :title="`¿Cancelar ${routeToCancel?.name || 'el Expreso'}?`"
            @close="routeToCancel = null"
        >
            <p class="ui-dim">
                Se cancela la ruta recurrente y el conductor asignado deja de tenerla. Si solo quieres parar unos días,
                usa "Pausar" en su lugar.
            </p>

            <template #footer>
                <div class="confirm-actions">
                    <AppButton variant="ghost" @click="routeToCancel = null">Volver</AppButton>
                    <AppButton
                        variant="danger"
                        size="lg"
                        block
                        :loading="workingId === routeToCancel?.id"
                        @click="confirmCancel"
                    >
                        Cancelar Expreso
                    </AppButton>
                </div>
            </template>
        </AppSheet>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 7rem" />
        <span class="ui-skeleton" style="height: 7rem" />
    </main>
</template>

<style scoped>
.express { display: grid; gap: var(--sp-3); align-content: start; }
.loading { display: grid; gap: var(--sp-3); }

.head-action {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}

.empty { padding: var(--sp-6) var(--sp-4); display: grid; justify-items: center; gap: var(--sp-2); text-align: center; }
.empty__icon {
    width: 3.25rem;
    height: 3.25rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.empty p { max-width: 23rem; margin-bottom: var(--sp-2); }

.group { display: grid; gap: var(--sp-2); }

.route {
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}
.route--mine { border-color: var(--arka-primary-ring); background: var(--arka-status-panel); }

.route__head {
    width: 100%;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    align-items: center;
    gap: var(--sp-2);
    border: 0;
    padding: 0;
    background: transparent;
    color: var(--arka-text);
    text-align: left;
}
.route__head--static { grid-template-columns: minmax(0, 1fr) auto; }
.route__id { min-width: 0; display: grid; gap: .1rem; }
.route__id strong { font-size: var(--fs-body); font-weight: 750; }
.route__id small { color: var(--arka-muted); font-size: var(--fs-xs); }

.route__when {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-2);
    padding-top: var(--sp-2);
    border-top: 1px solid var(--arka-border);
}

/* Los siete días siempre visibles, con los activos marcados: se lee de un
   vistazo si el Expreso corre de lunes a viernes o solo algunos días. */
.days { display: flex; gap: .15rem; }
.day {
    width: 1.35rem;
    height: 1.35rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-surface);
    color: var(--arka-faint);
    font-size: var(--fs-micro);
    font-weight: 750;
}
.day.on { background: var(--arka-primary); color: var(--arka-on-primary); }

.route__time { display: inline-flex; align-items: center; gap: .25rem; color: var(--arka-muted); font-size: var(--fs-xs); font-weight: 650; }
.route__price { color: var(--arka-primary); font-size: var(--fs-body); }

.route__pending {
    margin: 0;
    padding: .5rem .7rem;
    display: flex;
    align-items: center;
    gap: .35rem;
    border-radius: var(--r-md);
    background: var(--arka-warning-soft);
    color: var(--arka-text);
    font-size: var(--fs-xs);
    font-weight: 650;
}
.route__pending :deep(.app-icon) { color: var(--arka-warning); }

.route__detail { display: grid; gap: var(--sp-2); padding-top: var(--sp-2); border-top: 1px solid var(--arka-border); }

.application {
    padding: var(--sp-2) 0;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-2);
}
.application__copy { min-width: 0; display: grid; gap: .1rem; }
.application__copy strong { font-size: var(--fs-sm); }
.application__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.application__actions { display: flex; gap: .35rem; }

.route__actions { display: flex; flex-wrap: wrap; gap: var(--sp-2); padding-top: var(--sp-2); }

.route__client { display: flex; align-items: center; gap: var(--sp-2); font-size: var(--fs-sm); }
.route__client > span { min-width: 0; flex: 1 1 auto; }

.notice {
    margin: 0;
    padding: .6rem .7rem;
    display: flex;
    align-items: flex-start;
    gap: .4rem;
    border-radius: var(--r-md);
    background: var(--arka-surface);
    color: var(--arka-muted);
    font-size: var(--fs-xs);
    line-height: 1.45;
}

/* --- Hojas --- */
.form { display: grid; gap: var(--sp-3); padding-top: .2rem; }
.field-hint { color: var(--arka-faint); font-size: var(--fs-xs); line-height: 1.4; }

.block { margin: 0; padding: 0; border: 0; display: grid; gap: var(--sp-2); }
.block legend { padding: 0; }

.day-picker { display: grid; grid-template-columns: repeat(7, 1fr); gap: .25rem; }
.day-btn {
    min-height: 2.6rem;
    padding: 0;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-sm);
    background: var(--arka-card);
    color: var(--arka-muted);
    font-size: var(--fs-micro);
    font-weight: 700;
}
.day-btn.on { border-color: var(--arka-primary); background: var(--arka-primary); color: var(--arka-on-primary); }

.toggle {
    min-height: 3.5rem;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
}
.toggle__copy { min-width: 0; display: grid; gap: .1rem; }
.toggle__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.toggle__copy small { color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.4; }

.switch {
    appearance: none;
    position: relative;
    width: 3rem;
    height: 1.7rem;
    flex: 0 0 auto;
    margin: 0;
    border-radius: var(--r-full);
    background: var(--arka-track);
    transition: background var(--t-base) var(--ease-out);
}
.switch::after {
    content: '';
    position: absolute;
    top: .2rem;
    left: .2rem;
    width: 1.3rem;
    height: 1.3rem;
    border-radius: 50%;
    background: #fff;
    box-shadow: var(--sh-1);
    transition: transform var(--t-base) var(--ease-spring);
}
.switch:checked { background: var(--arka-primary); }
.switch:checked::after { transform: translateX(1.3rem); }

.offer {
    margin: var(--sp-3) 0;
    padding: var(--sp-3);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--arka-primary-soft);
}
.offer strong { color: var(--arka-primary); font-size: 1.35rem; }
.offer-field { margin-top: var(--sp-3); }

.confirm-actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }
</style>
