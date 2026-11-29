<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import MobileShell from '../components/MobileShell.vue';
import { getStoredUser } from '../services/auth';
import {
    acceptClientInvitation,
    fetchDriverClients,
    inviteClient,
    leaveClientFleet,
    rejectClientInvitation,
    searchClients,
    toggleClientRequests,
} from '../services/driverClients';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import { notify, successFeedback, tapFeedback } from '../services/feedback';

// Mis clientes (lado conductor): invitaciones recibidas y cartera de confianza.
//
// Antes todo convivía en una columna: el resumen del plan, el buscador para
// invitar, las invitaciones recibidas y la cartera con sus filtros. Lo urgente
// —una invitación esperando respuesta— quedaba después del buscador, que es lo
// que menos se usa. Ahora las invitaciones van primero y con su propio bloque,
// buscar pasó a una hoja, y las acciones destructivas piden confirmación.
const user = ref(null);
const data = ref(null);
const loading = ref(true);
const error = ref(null);
const filter = ref('todos');
const acting = ref(null);

const searchOpen = ref(false);
const query = ref('');
const results = ref(null);
const searching = ref(false);
const membershipToLeave = ref(null);

let timer = null;
let searchId = 0;

const FILTERS = [
    { value: 'todos', label: 'Todos' },
    { value: 'nuevos', label: 'Nuevos' },
    { value: 'con_carreras', label: 'Con carreras' },
    { value: 'sin_carreras', label: 'Sin carreras' },
];

const memberships = computed(() => data.value?.active_memberships || []);
const pendingInvitations = computed(() => data.value?.pending_invitations || []);

const clientName = (item) => item?.fleet?.owner?.full_name
    || [item?.fleet?.owner?.name, item?.fleet?.owner?.last_name].filter(Boolean).join(' ')
    || 'Cliente de confianza';

const clientAvatar = (item) => item?.fleet?.owner?.avatar_url || '';

async function load() {
    loading.value = true;
    error.value = null;
    try {
        data.value = await fetchDriverClients(filter.value);
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

function changeFilter(value) {
    if (filter.value === value) return;
    tapFeedback();
    filter.value = value;
    load();
}

function onSearch() {
    clearTimeout(timer);
    const term = query.value.trim();

    if (term.length < 2) {
        results.value = null;
        return;
    }

    // Debounce de 300ms + id de pedido para descartar una respuesta vieja que
    // llegue después de una más nueva (mismo patrón que el resto de la app).
    timer = setTimeout(async () => {
        const id = ++searchId;
        searching.value = true;
        try {
            const response = await searchClients(term);
            if (id === searchId) results.value = response.clients;
        } catch (e) {
            if (id === searchId) notify.error(e.message);
        } finally {
            if (id === searchId) searching.value = false;
        }
    }, 300);
}

async function action(key, fn, successMessage) {
    acting.value = key;
    error.value = null;
    try {
        await fn();
        await load();
        if (successMessage) notify.success(successMessage);
    } catch (e) {
        error.value = e.message;
        notify.error(e.message);
    } finally {
        acting.value = null;
    }
}

async function send(client) {
    await action(`client-${client.user_id}`, () => inviteClient(client.user_id), `Invitación enviada a ${client.name}.`);
    client.status = 'pending';
}

async function accept(invitation) {
    successFeedback();
    await action(`accept-${invitation.id}`, () => acceptClientInvitation(invitation.id), 'Cliente agregado a tu cartera.');
}

async function reject(invitation) {
    await action(`reject-${invitation.id}`, () => rejectClientInvitation(invitation.id), 'Invitación rechazada.');
}

async function toggleRequests(member) {
    await action(
        `toggle-${member.id}`,
        () => toggleClientRequests(member.id),
        member.requests_disabled ? 'Vas a recibir sus solicitudes de nuevo.' : 'Pausamos sus solicitudes.',
    );
}

async function confirmLeave() {
    const member = membershipToLeave.value;
    if (!member) return;

    await action(`leave-${member.id}`, () => leaveClientFleet(member.id), 'Saliste de esa flota.');
    membershipToLeave.value = null;
}

async function shareInvite() {
    const code = data.value?.invite_code;
    if (!code) return;

    const text = `Soy conductor en Arka01. Agrégame a tu flota de confianza con mi código ${code}.`;
    try {
        if (navigator.share) {
            await navigator.share({ title: 'Agregar conductor Arka01', text });
            return;
        }
        await navigator.clipboard?.writeText(text);
        notify.success('Invitación copiada.');
    } catch {
        // Cancelar el diálogo de compartir no es un error que haya que avisar.
    }
}

onMounted(async () => {
    user.value = await getStoredUser();
    await load();
});

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <MobileShell
        v-if="user"
        role="conductor"
        :user-name="user.name"
        title="Mis clientes"
        :subtitle="data ? `${data.active_membership_stats?.total || 0} de ${data.max_clients ?? '∞'} clientes activos` : 'Tu cartera de confianza'"
    >
        <template #header-action>
            <button type="button" class="head-action" aria-label="Buscar un cliente" @click="searchOpen = true">
                <AppIcon name="user-plus" :size="19" />
            </button>
        </template>

        <main class="mobile-page clients">
            <p v-if="error" class="mobile-alert">{{ error }}</p>

            <!-- Invitaciones recibidas: lo único que requiere una respuesta, así
                 que va arriba de todo y con las dos acciones a la vista. -->
            <section v-if="pendingInvitations.length" class="group">
                <h2 class="ui-label">Te invitaron a su flota</h2>
                <article v-for="invitation in pendingInvitations" :key="invitation.id" class="invite">
                    <header class="invite__head">
                        <AppAvatar
                            :name="invitation.fleet?.owner?.full_name || invitation.fleet?.owner?.name || 'Cliente'"
                            :photo="invitation.fleet?.owner?.avatar_url || ''"
                            :size="40"
                        />
                        <div class="invite__copy">
                            <strong class="ui-clamp-1">
                                {{ invitation.fleet?.owner?.full_name || invitation.fleet?.owner?.name || 'Cliente' }}
                            </strong>
                            <small class="ui-clamp-1">Te invita a {{ invitation.fleet?.name || 'su flota' }}</small>
                            <small v-if="invitation.client_rating" class="invite__rating">
                                <AppIcon name="star" :size="11" filled /> {{ invitation.client_rating }}
                                · {{ invitation.driver_count || 0 }} conductores
                            </small>
                        </div>
                    </header>
                    <div class="invite__actions">
                        <AppButton
                            size="sm"
                            icon="check"
                            :loading="acting === `accept-${invitation.id}`"
                            @click="accept(invitation)"
                        >
                            Aceptar
                        </AppButton>
                        <AppButton
                            variant="ghost"
                            size="sm"
                            :loading="acting === `reject-${invitation.id}`"
                            @click="reject(invitation)"
                        >
                            Rechazar
                        </AppButton>
                    </div>
                </article>
            </section>

            <!-- Cartera activa -->
            <section class="group">
                <div class="group__head">
                    <h2 class="ui-label">Cartera activa</h2>
                    <AppButton v-if="data?.invite_code" variant="ghost" size="sm" icon="upload" @click="shareInvite">
                        Mi código
                    </AppButton>
                </div>

                <div class="chips">
                    <button
                        v-for="chip in FILTERS"
                        :key="chip.value"
                        type="button"
                        class="chip"
                        :class="{ active: filter === chip.value }"
                        @click="changeFilter(chip.value)"
                    >
                        {{ chip.label }}
                    </button>
                </div>

                <div v-if="loading" class="loading">
                    <span class="ui-skeleton" style="height: 6rem" />
                    <span class="ui-skeleton" style="height: 6rem" />
                </div>

                <section v-else-if="!memberships.length" class="empty">
                    <span class="empty__icon"><AppIcon name="users" :size="24" /></span>
                    <p class="ui-dim">
                        {{ filter === 'todos'
                            ? 'Todavía no tienes clientes. Comparte tu código para que te agreguen a su flota.'
                            : 'Ningún cliente en esta categoría.' }}
                    </p>
                    <AppButton v-if="filter === 'todos' && data?.invite_code" icon="upload" @click="shareInvite">
                        Compartir mi código
                    </AppButton>
                </section>

                <article v-for="member in memberships" :key="member.id" class="client">
                    <header class="client__head">
                        <AppAvatar :name="clientName(member)" :photo="clientAvatar(member)" :size="44" />
                        <div class="client__copy">
                            <strong class="ui-clamp-1">{{ clientName(member) }}</strong>
                            <small class="ui-clamp-1">{{ member.fleet?.name }}</small>
                        </div>
                        <span v-if="member.requests_disabled" class="ui-pill ui-pill--warn">En pausa</span>
                    </header>

                    <p class="client__meta">
                        <span v-if="member.client_rating" class="client__rating">
                            <AppIcon name="star" :size="12" filled /> {{ member.client_rating }}
                            <small>({{ member.client_review_count }})</small>
                        </span>
                        <span v-else>Sin calificaciones</span>
                        <span class="ui-num">{{ member.rides_together_count || 0 }} carreras juntos</span>
                        <span v-if="member.mutual_clients_count" class="ui-num">{{ member.mutual_clients_count }} en común</span>
                    </p>

                    <div class="client__actions">
                        <AppButton
                            variant="secondary"
                            size="sm"
                            :icon="member.requests_disabled ? 'bell' : 'clock'"
                            :loading="acting === `toggle-${member.id}`"
                            @click="toggleRequests(member)"
                        >
                            {{ member.requests_disabled ? 'Activar solicitudes' : 'Pausar solicitudes' }}
                        </AppButton>
                        <button
                            type="button"
                            class="client__leave"
                            :aria-label="`Salir de la flota de ${clientName(member)}`"
                            @click="membershipToLeave = member"
                        >
                            <AppIcon name="logout" :size="17" />
                        </button>
                    </div>
                </article>
            </section>
        </main>

        <!-- ============ Buscar cliente ============ -->
        <AppSheet :open="searchOpen" eyebrow="Agregar" title="Buscar un cliente" @close="searchOpen = false">
            <p class="ui-dim">Por nombre, usuario o código. También puedes compartirle tu código para que te agregue.</p>

            <div class="search">
                <AppIcon name="search" :size="18" />
                <input v-model="query" type="text" placeholder="Nombre, usuario o código" autocomplete="off" @input="onSearch">
                <span v-if="searching" class="mobile-spinner" />
            </div>

            <template v-if="results">
                <p v-if="!results.length" class="ui-dim empty-row">No encontramos clientes con ese dato.</p>

                <div v-for="client in results" :key="client.user_id" class="found">
                    <AppAvatar :name="client.name" :photo="client.avatar_url || ''" :size="40" />
                    <div class="found__copy">
                        <strong class="ui-clamp-1">{{ client.name }}</strong>
                        <small class="ui-clamp-1">
                            {{ client.username ? `@${client.username}` : client.city || 'Cliente Arka01' }}
                            <template v-if="client.average_rating"> · ★ {{ client.average_rating }}</template>
                        </small>
                    </div>
                    <AppButton
                        v-if="client.status === 'not_invited'"
                        size="sm"
                        :loading="acting === `client-${client.user_id}`"
                        @click="send(client)"
                    >
                        Invitar
                    </AppButton>
                    <span v-else-if="client.status === 'member'" class="ui-pill">Ya es cliente</span>
                    <span v-else-if="client.status === 'cooperative_locked'" class="ui-pill ui-pill--muted">Por cooperativa</span>
                    <span v-else class="ui-pill ui-pill--warn">Pendiente</span>
                </div>
            </template>

            <template #footer>
                <AppButton v-if="data?.invite_code" variant="secondary" size="lg" block icon="upload" @click="shareInvite">
                    Compartir mi código {{ data.invite_code }}
                </AppButton>
            </template>
        </AppSheet>

        <!-- ============ Salir de una flota ============ -->
        <AppSheet
            :open="Boolean(membershipToLeave)"
            eyebrow="Confirmar"
            :title="`¿Salir de la flota de ${membershipToLeave ? clientName(membershipToLeave) : ''}?`"
            @close="membershipToLeave = null"
        >
            <p class="ui-dim">
                Dejarás de recibir sus solicitudes directas. Si cambias de idea, el cliente tendrá que invitarte de nuevo.
            </p>

            <template #footer>
                <div class="confirm-actions">
                    <AppButton variant="ghost" @click="membershipToLeave = null">Quedarme</AppButton>
                    <AppButton
                        variant="danger"
                        size="lg"
                        block
                        :loading="acting === `leave-${membershipToLeave?.id}`"
                        @click="confirmLeave"
                    >
                        Sí, salir
                    </AppButton>
                </div>
            </template>
        </AppSheet>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 6rem" />
        <span class="ui-skeleton" style="height: 6rem" />
    </main>
</template>

<style scoped>
.clients { display: grid; gap: var(--sp-4); align-content: start; }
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

.group { display: grid; gap: var(--sp-2); }
.group__head { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-3); }

/* Invitación recibida: borde de marca, porque es lo que espera una respuesta. */
.invite {
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-3);
    border: 1.5px solid var(--arka-primary-ring);
    border-radius: var(--r-xl);
    background: var(--arka-status-panel);
}
.invite__head { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: var(--sp-3); }
.invite__copy { min-width: 0; display: grid; gap: .1rem; }
.invite__copy strong { font-size: var(--fs-body); font-weight: 750; }
.invite__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.invite__rating { display: inline-flex; align-items: center; gap: .2rem; color: var(--arka-warning); font-weight: 700; }
.invite__actions { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: var(--sp-2); }

.chips { display: flex; gap: var(--sp-2); overflow-x: auto; padding-bottom: .2rem; scrollbar-width: none; }
.chips::-webkit-scrollbar { height: 0; }
.chip {
    flex: 0 0 auto;
    min-height: 2.2rem;
    padding: 0 .7rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-full);
    background: var(--arka-card);
    color: var(--arka-muted);
    font-size: var(--fs-xs);
    font-weight: 650;
}
.chip.active { border-color: var(--arka-primary); background: var(--arka-primary-soft); color: var(--arka-primary); font-weight: 750; }

.client {
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-2);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}
.client__head { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: var(--sp-3); }
.client__copy { min-width: 0; display: grid; gap: .1rem; }
.client__copy strong { font-size: var(--fs-body); font-weight: 750; }
.client__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

.client__meta {
    margin: 0;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: .25rem .8rem;
    color: var(--arka-muted);
    font-size: var(--fs-xs);
}
.client__rating { display: inline-flex; align-items: center; gap: .2rem; color: var(--arka-warning); font-weight: 700; }
.client__rating small { color: var(--arka-muted); font-weight: 600; }

.client__actions { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: var(--sp-2); }
.client__leave {
    width: 2.4rem;
    height: 2.4rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: var(--arka-faint);
}
.client__leave:active { background: var(--arka-danger-soft); color: var(--arka-danger); }

.empty { padding: var(--sp-6) var(--sp-4); display: grid; justify-items: center; gap: var(--sp-2); text-align: center; }
.empty__icon {
    width: 3rem;
    height: 3rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.empty p { max-width: 21rem; margin-bottom: var(--sp-1); }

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
.found__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

.empty-row { margin: var(--sp-3) 0; }
.confirm-actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }
</style>
