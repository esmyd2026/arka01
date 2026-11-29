<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import { fetchFleet, searchDrivers, inviteDriver, removeMember, createFleet, cancelInvitation } from '../services/fleet';
import { getStoredUser } from '../services/auth';
import { formatCurrency } from '../utils/currency';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import SegmentedControl from '../components/ui/SegmentedControl.vue';
import { notify, successFeedback } from '../services/feedback';

// Mi flota: la red de conductores de confianza, que es el diferenciador de
// Arka01 (ARKA01_Rediseno_UX_Flujo_Carreras.md §29).
//
// Antes esta pantalla abría con el buscador para invitar y dejaba la lista de
// conductores al final: lo que se viene a ver (a quién ya tengo) quedaba
// después de lo que se hace una vez cada tanto (agregar a alguien). Ahora la
// lista es la pantalla, y agregar o crear otra flota viven en hojas.
const router = useRouter();

const fleets = ref([]);
const loading = ref(true);
const error = ref(null);
const user = ref(null);

// Moneda del propio país del usuario logueado (pedido explícito del usuario:
// "arka01 debe funcionar en cualquier país") — antes "$" fijo acá.
const money = (value) => formatCurrency(value, user.value?.country);

const limits = ref({ max_fleets: null, max_drivers_per_fleet: null, plan_name: '' });
const selectedFleetId = ref(null);
const newFleetName = ref('');
const creatingFleet = ref(false);
const cancelingInvitationId = ref(null);

const inviteOpen = ref(false);
const createOpen = ref(false);
const memberToRemove = ref(null);

const selectedFleet = computed(() => fleets.value.find((fleet) => fleet.id === selectedFleetId.value) || fleets.value[0]);
const canCreateFleet = computed(() => limits.value.max_fleets === null || fleets.value.length < limits.value.max_fleets);
const availableCount = computed(() => selectedFleet.value?.members.filter((member) => member.is_available).length ?? 0);

const fleetOptions = computed(() => fleets.value.map((fleet) => ({ value: fleet.id, label: fleet.name })));

// Buscador de conductores para invitar — uno solo a la vez, contra la flota
// seleccionada.
//
// Asincrónico (pedido explícito del usuario): busca solo mientras se escribe,
// con debounce, sin botón "Buscar" — mismo patrón que AddressAutocomplete
// (debounce de 300ms + un id de pedido para descartar una respuesta vieja que
// llegue después de una más nueva, si las dos quedaron en vuelo a la vez).
const query = ref('');
const searching = ref(false);
const searchError = ref(null);
const results = ref(null);
const invitingUserId = ref(null);
const removingMemberId = ref(null);

let debounceTimer = null;
let searchRequestId = 0;

async function load() {
    try {
        const data = await fetchFleet();
        fleets.value = data.fleets;
        selectedFleetId.value ||= data.fleets[0]?.id ?? null;
        limits.value = data;
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

onMounted(async () => {
    user.value = await getStoredUser();
    await load();
});

onBeforeUnmount(() => clearTimeout(debounceTimer));

function onQueryInput() {
    clearTimeout(debounceTimer);
    searchError.value = null;

    const term = query.value.trim();
    if (!term) {
        results.value = null;
        searching.value = false;
        return;
    }

    if (term.length < 2) {
        results.value = null;
        return;
    }

    debounceTimer = setTimeout(runSearch, 300);
}

async function runSearch() {
    const requestId = ++searchRequestId;
    searching.value = true;

    try {
        const data = await searchDrivers(selectedFleet.value.id, query.value.trim());
        if (requestId !== searchRequestId) return;
        results.value = data;
        searchError.value = null;
    } catch (e) {
        if (requestId !== searchRequestId) return;
        searchError.value = e.message;
    } finally {
        if (requestId === searchRequestId) searching.value = false;
    }
}

async function invite(driver) {
    invitingUserId.value = driver.user_id;
    try {
        await inviteDriver(selectedFleet.value.id, driver.user_id);
        driver.status = 'pending';
        successFeedback();
        notify.success(`Invitación enviada a ${driver.name}.`);
        await load();
    } catch (e) {
        notify.error(e.message);
    } finally {
        invitingUserId.value = null;
    }
}

async function confirmRemove() {
    const member = memberToRemove.value;
    if (!member) return;

    removingMemberId.value = member.member_id;
    try {
        await removeMember(member.member_id);
        notify.info(`${member.name} ya no está en tu flota.`);
        memberToRemove.value = null;
        await load();
    } catch (e) {
        notify.error(e.message);
    } finally {
        removingMemberId.value = null;
    }
}

async function addFleet() {
    if (!newFleetName.value.trim()) return;
    creatingFleet.value = true;
    try {
        const fleet = await createFleet(newFleetName.value.trim());
        newFleetName.value = '';
        createOpen.value = false;
        await load();
        selectedFleetId.value = fleet.id;
        notify.success('Flota creada.');
    } catch (e) {
        notify.error(e.message);
    } finally {
        creatingFleet.value = false;
    }
}

async function cancelInvitationAction(invitation) {
    cancelingInvitationId.value = invitation.id;
    try {
        await cancelInvitation(invitation.id);
        await load();
        notify.info('Invitación cancelada.');
    } catch (e) {
        notify.error(e.message);
    } finally {
        cancelingInvitationId.value = null;
    }
}

// Pedirle una carrera a este conductor en concreto: se deja preseleccionado y
// la pantalla de pedido lo toma de ahí (ver RequestRide.vue).
function requestRide(member) {
    sessionStorage.setItem('arka-preselected-driver', JSON.stringify({ ...member, user_id: member.driver_user_id }));
    router.push({ name: 'request-ride' });
}

async function recommend(member) {
    const text = `Te recomiendo a ${member.name}, conductor de confianza en Arka01.`;
    try {
        if (navigator.share) {
            await navigator.share({ title: 'Conductor recomendado', text });
            return;
        }
        await navigator.clipboard?.writeText(text);
        notify.success('Recomendación copiada.');
    } catch {
        // Cancelar el diálogo de compartir no es un error que haya que avisar.
    }
}
</script>

<template>
    <MobileShell
        role="cliente"
        :user-name="user?.name"
        title="Mi flota"
        :subtitle="selectedFleet ? `${selectedFleet.members.length} conductor(es) · ${availableCount} disponible(s)` : 'Tu red de confianza'"
    >
        <template #header-action>
            <button type="button" class="head-action" aria-label="Agregar conductor" @click="inviteOpen = true">
                <AppIcon name="user-plus" :size="19" />
            </button>
        </template>

        <main class="mobile-page fleet">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 3.5rem" />
                <span class="ui-skeleton" style="height: 6.5rem" />
                <span class="ui-skeleton" style="height: 6.5rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <template v-else>
                <!-- Varias flotas: selector arriba, para que quede claro a cuál
                     pertenece la lista de abajo. -->
                <SegmentedControl
                    v-if="fleets.length > 1"
                    v-model="selectedFleetId"
                    :options="fleetOptions"
                    aria-label="Elegir flota"
                />

                <section v-if="selectedFleet && !selectedFleet.members.length && !selectedFleet.pending_invitations.length" class="empty">
                    <span class="empty__icon"><AppIcon name="users" :size="26" /></span>
                    <h2 class="ui-section-title">Tu flota está vacía</h2>
                    <p class="ui-dim">
                        Agrega a los conductores en los que confías: cuando pidas una carrera, van a ser los primeros
                        en recibir tu solicitud.
                    </p>
                    <AppButton icon="user-plus" @click="inviteOpen = true">Agregar un conductor</AppButton>
                </section>

                <!-- Conductores de la flota -->
                <section v-else-if="selectedFleet" class="group">
                    <article v-for="member in selectedFleet.members" :key="member.member_id" class="member">
                        <header class="member__head">
                            <AppAvatar :name="member.name" :photo="member.avatar_url || ''" :size="44" />
                            <div class="member__id">
                                <strong class="ui-clamp-1">{{ member.name }}</strong>
                                <small class="ui-clamp-1">{{ member.tier_label || 'Conductor de confianza' }}</small>
                            </div>
                            <!-- Disponible o no: es lo que decide si tiene
                                 sentido pedirle una carrera ahora mismo. -->
                            <span class="state" :class="{ live: member.is_available }">
                                <i />{{ member.is_available ? 'Disponible' : 'Fuera' }}
                            </span>
                        </header>

                        <p class="member__meta">
                            <span v-if="member.average_rating" class="member__rating">
                                <AppIcon name="star" :size="12" filled /> {{ member.average_rating }}
                                <small>({{ member.review_count }})</small>
                            </span>
                            <span v-else>Sin calificaciones</span>
                            <span class="ui-num">{{ member.rides_count }} carreras</span>
                            <span v-if="member.rate_per_km" class="ui-num">{{ money(member.rate_per_km) }}/km</span>
                        </p>

                        <div class="member__actions">
                            <AppButton size="sm" icon="car" @click="requestRide(member)">Pedir carrera</AppButton>
                            <AppButton variant="ghost" size="sm" icon="upload" @click="recommend(member)">Recomendar</AppButton>
                            <button
                                type="button"
                                class="member__remove"
                                :aria-label="`Quitar a ${member.name} de la flota`"
                                @click="memberToRemove = member"
                            >
                                <AppIcon name="trash" :size="17" />
                            </button>
                        </div>
                    </article>
                </section>

                <!-- Invitaciones que todavía nadie respondió -->
                <section v-if="selectedFleet?.pending_invitations.length" class="group">
                    <h2 class="ui-label">Invitaciones enviadas</h2>
                    <div v-for="invitation in selectedFleet.pending_invitations" :key="invitation.id" class="pending">
                        <AppAvatar :name="invitation.driver_name" :size="36" />
                        <div class="pending__copy">
                            <strong class="ui-clamp-1">{{ invitation.driver_name }}</strong>
                            <small>{{ invitation.initiated_by === 'driver' ? 'Pidió unirse a tu flota' : 'Esperando su respuesta' }}</small>
                        </div>
                        <AppButton
                            variant="ghost"
                            size="sm"
                            :loading="cancelingInvitationId === invitation.id"
                            @click="cancelInvitationAction(invitation)"
                        >
                            Cancelar
                        </AppButton>
                    </div>
                </section>

                <!-- Plan y límites: cuántas flotas puedes tener -->
                <section class="plan">
                    <div class="plan__copy">
                        <small class="ui-label">Plan {{ limits.plan_name }}</small>
                        <strong class="ui-num">
                            {{ fleets.length }} de {{ limits.max_fleets ?? '∞' }} flotas
                            <template v-if="limits.max_drivers_per_fleet">
                                · hasta {{ limits.max_drivers_per_fleet }} conductores
                            </template>
                        </strong>
                    </div>
                    <AppButton variant="ghost" size="sm" :to="{ name: 'plan' }">Ver plan</AppButton>
                </section>

                <AppButton
                    v-if="canCreateFleet"
                    variant="secondary"
                    block
                    icon="plus"
                    @click="createOpen = true"
                >
                    Crear otra flota
                </AppButton>
            </template>
        </main>

        <!-- ============ Agregar conductor ============ -->
        <AppSheet :open="inviteOpen" eyebrow="Agregar" title="Buscar un conductor" @close="inviteOpen = false">
            <p class="ui-dim">Búscalo por su código de socio, su nombre o su usuario.</p>

            <div class="search">
                <AppIcon name="search" :size="18" />
                <input
                    v-model="query"
                    type="text"
                    placeholder="Código de socio, nombre o usuario"
                    autocomplete="off"
                    @input="onQueryInput"
                >
                <span v-if="searching" class="mobile-spinner" />
            </div>

            <p v-if="searchError" class="mobile-alert">{{ searchError }}</p>

            <template v-if="results">
                <p v-if="!results.length" class="ui-dim empty-row">No encontramos ningún conductor con ese dato.</p>

                <div v-for="driver in results" :key="driver.user_id" class="found">
                    <AppAvatar :name="driver.name" :photo="driver.avatar_url || ''" :size="40" />
                    <div class="found__copy">
                        <strong class="ui-clamp-1">{{ driver.name }}</strong>
                        <small class="found__meta">
                            <span v-if="driver.member_code" class="ui-num">Socio #{{ driver.member_code }}</span>
                            <span v-if="driver.average_rating" class="found__rating">
                                <AppIcon name="star" :size="11" filled /> {{ driver.average_rating }}
                            </span>
                        </small>
                    </div>
                    <AppButton
                        v-if="driver.status === 'not_invited'"
                        size="sm"
                        :loading="invitingUserId === driver.user_id"
                        @click="invite(driver)"
                    >
                        Invitar
                    </AppButton>
                    <span v-else-if="driver.status === 'pending'" class="ui-pill ui-pill--warn">Pendiente</span>
                    <span v-else-if="driver.status === 'member'" class="ui-pill">En tu flota</span>
                    <span v-else class="ui-pill ui-pill--muted">No disponible</span>
                </div>
            </template>
        </AppSheet>

        <!-- ============ Crear otra flota ============ -->
        <AppSheet :open="createOpen" eyebrow="Organizar" title="Crear otra flota" @close="createOpen = false">
            <p class="ui-dim">Sirve para separar grupos: los del trabajo, los del colegio de los chicos, los de viajes largos.</p>
            <label class="mobile-field create-field">
                <span>Nombre de la flota</span>
                <input v-model="newFleetName" class="mobile-input" placeholder="Ej. Conductores del trabajo" maxlength="100">
            </label>

            <template #footer>
                <AppButton size="lg" block :loading="creatingFleet" :disabled="!newFleetName.trim()" @click="addFleet">
                    Crear flota
                </AppButton>
            </template>
        </AppSheet>

        <!-- ============ Quitar conductor ============ -->
        <AppSheet
            :open="Boolean(memberToRemove)"
            eyebrow="Confirmar"
            :title="`¿Quitar a ${memberToRemove?.name} de tu flota?`"
            @close="memberToRemove = null"
        >
            <p class="ui-dim">
                Dejará de recibir tus solicitudes directas. Puedes volver a invitarlo cuando quieras.
            </p>

            <template #footer>
                <div class="confirm-actions">
                    <AppButton variant="ghost" @click="memberToRemove = null">No, dejarlo</AppButton>
                    <AppButton
                        variant="danger"
                        size="lg"
                        block
                        :loading="removingMemberId === memberToRemove?.member_id"
                        @click="confirmRemove"
                    >
                        Sí, quitar
                    </AppButton>
                </div>
            </template>
        </AppSheet>
    </MobileShell>
</template>

<style scoped>
.fleet { display: grid; gap: var(--sp-4); align-content: start; }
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
.empty p { max-width: 22rem; margin-bottom: var(--sp-2); }

.group { display: grid; gap: var(--sp-2); }

/* Tarjeta de conductor: identidad arriba, datos en una línea, acciones abajo.
   El orden responde a "¿quién es?", "¿cómo trabaja?", "¿qué hago con él?". */
.member {
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}

.member__head { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: var(--sp-3); }
.member__id { min-width: 0; display: grid; gap: .1rem; }
.member__id strong { font-size: var(--fs-body); font-weight: 750; }
.member__id small { color: var(--arka-muted); font-size: var(--fs-xs); }

.state {
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    padding: .2rem .5rem;
    border-radius: var(--r-full);
    background: var(--arka-surface);
    color: var(--arka-muted);
    font-size: var(--fs-micro);
    font-weight: 750;
    white-space: nowrap;
}
.state i { width: .4rem; height: .4rem; border-radius: 50%; background: var(--arka-faint); }
.state.live { background: var(--arka-primary-soft); color: var(--arka-primary); }
.state.live i { background: var(--arka-primary); }

.member__meta {
    margin: 0;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: .25rem .8rem;
    color: var(--arka-muted);
    font-size: var(--fs-xs);
}
.member__rating { display: inline-flex; align-items: center; gap: .2rem; color: var(--arka-warning); font-weight: 700; }
.member__rating small { color: var(--arka-muted); font-weight: 600; }

.member__actions { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; align-items: center; gap: var(--sp-2); }
.member__remove {
    width: 2.4rem;
    height: 2.4rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: var(--arka-faint);
}
.member__remove:active { background: var(--arka-danger-soft); color: var(--arka-danger); }

.pending {
    padding: var(--sp-2) var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px dashed var(--arka-border-strong);
    border-radius: var(--r-lg);
}
.pending__copy { min-width: 0; display: grid; gap: .1rem; }
.pending__copy strong { font-size: var(--fs-sm); }
.pending__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

.plan {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--arka-card-strong);
}
.plan__copy { min-width: 0; display: grid; gap: .15rem; }
.plan__copy strong { font-size: var(--fs-sm); }

.search {
    min-height: 3.25rem;
    margin: var(--sp-3) 0;
    padding: 0 .85rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-2);
    border: 1px solid var(--arka-border-strong);
    border-radius: var(--r-md);
    background: var(--arka-field);
    color: var(--arka-faint);
}
.search input { min-width: 0; border: 0; background: transparent; outline: none; color: var(--arka-text); font-size: var(--fs-body); }

.found {
    padding: var(--sp-2) 0;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border-bottom: 1px solid var(--arka-border);
}
.found:last-child { border-bottom: 0; }
.found__copy { min-width: 0; display: grid; gap: .1rem; }
.found__copy strong { font-size: var(--fs-sm); }
.found__meta { display: flex; align-items: center; gap: .6rem; color: var(--arka-muted); font-size: var(--fs-xs); }
.found__rating { display: inline-flex; align-items: center; gap: .15rem; color: var(--arka-warning); font-weight: 700; }

.empty-row { margin: var(--sp-3) 0; }
.create-field { margin-top: var(--sp-3); }
.confirm-actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }
</style>
