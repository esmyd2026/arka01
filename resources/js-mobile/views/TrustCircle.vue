<script setup>
import { onBeforeUnmount, ref, onMounted } from 'vue';
import {
    fetchTrustCircle,
    searchTrustCircle,
    sendTrustCircleRequest,
    respondTrustCircleRequest,
    removeTrustCircleConnection,
    inviteRecommendedDriver,
} from '../services/trustCircle';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import { notify, successFeedback } from '../services/feedback';

// Círculo de confianza: familiares y amigos con quienes se comparte la flota y
// la reputación.
//
// Cambios: buscar personas pasó a una hoja (antes el buscador estaba arriba de
// todo, ocupando el lugar de lo que sí requiere atención), las solicitudes
// recibidas van primero, y los conductores que recomienda tu círculo —que es la
// razón de ser de esta pantalla— ahora se muestran con quién los recomendó.
const user = ref(null);
const loading = ref(true);
const error = ref(null);

const data = ref(null);
const searchOpen = ref(false);
const searchTerm = ref('');
const searchResults = ref([]);
const searching = ref(false);
const workingId = ref(null);
const personToRemove = ref(null);

let debounceTimer = null;
let searchId = 0;

async function load() {
    try {
        data.value = await fetchTrustCircle();
    } catch (e) {
        error.value = e.message || 'No se pudo cargar tu círculo de confianza.';
    } finally {
        loading.value = false;
    }
}

onMounted(async () => {
    user.value = await getStoredUser();
    await load();
});

onBeforeUnmount(() => clearTimeout(debounceTimer));

// Busca mientras se escribe, igual que el resto de los buscadores de la app.
function onSearchInput() {
    clearTimeout(debounceTimer);

    if (searchTerm.value.trim().length < 2) {
        searchResults.value = [];
        return;
    }

    debounceTimer = setTimeout(async () => {
        const id = ++searchId;
        searching.value = true;
        try {
            const found = await searchTrustCircle(searchTerm.value.trim());
            if (id === searchId) searchResults.value = found;
        } catch (e) {
            if (id === searchId) notify.error(e.message || 'No se pudo buscar.');
        } finally {
            if (id === searchId) searching.value = false;
        }
    }, 300);
}

async function sendRequest(person) {
    workingId.value = person.user_public_id;
    try {
        await sendTrustCircleRequest(person.user_public_id);
        person.connection_status = 'pending';
        successFeedback();
        notify.success(`Solicitud enviada a ${person.name}.`);
    } catch (e) {
        notify.error(e.message || 'No se pudo enviar la solicitud.');
    } finally {
        workingId.value = null;
    }
}

async function respond(request, action) {
    workingId.value = request.connection_public_id;
    try {
        await respondTrustCircleRequest(request.connection_public_id, action);
        if (action === 'accept') successFeedback();
        notify.success(action === 'accept' ? `${request.name} ya es parte de tu círculo.` : 'Solicitud rechazada.');
        await load();
    } catch (e) {
        notify.error(e.message || 'No se pudo responder la solicitud.');
    } finally {
        workingId.value = null;
    }
}

async function confirmRemove() {
    const person = personToRemove.value;
    if (!person) return;

    workingId.value = person.connection_public_id;
    try {
        await removeTrustCircleConnection(person.connection_public_id);
        personToRemove.value = null;
        notify.info('Conexión eliminada.');
        await load();
    } catch (e) {
        notify.error(e.message || 'No se pudo eliminar la conexión.');
    } finally {
        workingId.value = null;
    }
}

async function inviteDriver(driver) {
    workingId.value = driver.driver_public_id;
    try {
        await inviteRecommendedDriver(driver.driver_public_id);
        successFeedback();
        notify.success(`Invitación enviada a ${driver.name}.`);
    } catch (e) {
        notify.error(e.message || 'No se pudo enviar la invitación.');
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
        title="Círculo de confianza"
        subtitle="Familiares y amigos de tu red"
        back
    >
        <template #header-action>
            <button type="button" class="head-action" aria-label="Buscar personas" @click="searchOpen = true">
                <AppIcon name="user-plus" :size="19" />
            </button>
        </template>

        <main class="mobile-page circle">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 5rem" />
                <span class="ui-skeleton" style="height: 6rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <template v-else-if="data">
                <!-- Resumen -->
                <section class="tiles">
                    <div class="tile">
                        <small class="ui-label">Personas</small>
                        <strong class="ui-num">{{ data.summary.people }}</strong>
                    </div>
                    <div class="tile tile--trust">
                        <small class="ui-label">Mi confianza</small>
                        <strong class="ui-num">{{ data.summary.own_trust.score }}</strong>
                    </div>
                </section>

                <!-- Solicitudes recibidas: lo único que pide respuesta -->
                <section v-if="data.receivedRequests.length" class="group">
                    <h2 class="ui-label">Te invitaron a su círculo</h2>
                    <article v-for="request in data.receivedRequests" :key="request.connection_public_id" class="card card--pending">
                        <header class="card__head">
                            <AppAvatar :name="request.name" :size="42" />
                            <div class="card__copy">
                                <strong class="ui-clamp-1">{{ request.name }}</strong>
                                <small class="ui-clamp-1">{{ request.relationship_label || request.role }}</small>
                            </div>
                        </header>
                        <div class="card__actions">
                            <AppButton
                                size="sm"
                                icon="check"
                                :loading="workingId === request.connection_public_id"
                                @click="respond(request, 'accept')"
                            >
                                Aceptar
                            </AppButton>
                            <AppButton
                                variant="ghost"
                                size="sm"
                                :loading="workingId === request.connection_public_id"
                                @click="respond(request, 'reject')"
                            >
                                Rechazar
                            </AppButton>
                        </div>
                    </article>
                </section>

                <!-- Conductores que recomienda el círculo: el beneficio concreto
                     de tener gente acá. -->
                <section v-if="data.recommendedDrivers?.length" class="group">
                    <h2 class="ui-label">Conductores que recomienda tu círculo</h2>
                    <article v-for="driver in data.recommendedDrivers" :key="driver.driver_public_id" class="card">
                        <AppAvatar :name="driver.name" :size="42" />
                        <div class="card__copy">
                            <strong class="ui-clamp-1">{{ driver.name }}</strong>
                            <small class="ui-clamp-1">
                                Lo recomiendan {{ driver.recommended_by_count }} persona(s) de tu círculo
                            </small>
                        </div>
                        <AppButton
                            size="sm"
                            icon="user-plus"
                            :loading="workingId === driver.driver_public_id"
                            @click="inviteDriver(driver)"
                        >
                            Invitar
                        </AppButton>
                    </article>
                </section>

                <!-- Personas conectadas -->
                <section class="group">
                    <h2 class="ui-label">Mi círculo</h2>

                    <article v-for="person in data.people" :key="person.connection_public_id" class="card">
                        <AppAvatar :name="person.name" :size="42" />
                        <div class="card__copy">
                            <strong class="ui-clamp-1">{{ person.name }}</strong>
                            <small class="ui-clamp-1">{{ person.relationship_label || person.role }}</small>
                            <small v-if="person.trust" class="card__trust">
                                <AppIcon name="shield" :size="11" /> Confianza {{ person.trust.score }}
                            </small>
                        </div>
                        <button
                            type="button"
                            class="card__remove"
                            :aria-label="`Quitar a ${person.name} del círculo`"
                            @click="personToRemove = person"
                        >
                            <AppIcon name="trash" :size="17" />
                        </button>
                    </article>

                    <section v-if="!data.people.length" class="empty">
                        <span class="empty__icon"><AppIcon name="heart" :size="24" /></span>
                        <p class="ui-dim">
                            Todavía no tienes a nadie en tu círculo. Busca a un familiar o amigo para empezar a
                            compartir conductores de confianza.
                        </p>
                        <AppButton icon="user-plus" @click="searchOpen = true">Buscar personas</AppButton>
                    </section>
                </section>

                <!-- Solicitudes que mandé yo -->
                <section v-if="data.sentRequests.length" class="group">
                    <h2 class="ui-label">Esperando respuesta</h2>
                    <article v-for="request in data.sentRequests" :key="request.connection_public_id" class="card card--muted">
                        <AppAvatar :name="request.name" :size="36" />
                        <div class="card__copy">
                            <strong class="ui-clamp-1">{{ request.name }}</strong>
                            <small>Enviada, esperando que acepte</small>
                        </div>
                        <span class="ui-pill ui-pill--warn">Pendiente</span>
                    </article>
                </section>
            </template>
        </main>

        <!-- ============ Buscar personas ============ -->
        <AppSheet :open="searchOpen" eyebrow="Agregar" title="Buscar personas" @close="searchOpen = false">
            <p class="ui-dim">Por nombre, usuario o código de socio.</p>

            <div class="search">
                <AppIcon name="search" :size="18" />
                <input
                    v-model="searchTerm"
                    type="text"
                    placeholder="Nombre, usuario o código"
                    autocomplete="off"
                    @input="onSearchInput"
                >
                <span v-if="searching" class="mobile-spinner" />
            </div>

            <p v-if="searchTerm.trim().length >= 2 && !searching && !searchResults.length" class="ui-dim empty-row">
                No encontramos a nadie con ese dato.
            </p>

            <div v-for="person in searchResults" :key="person.user_public_id" class="found">
                <AppAvatar :name="person.name" :size="40" />
                <div class="found__copy">
                    <strong class="ui-clamp-1">{{ person.name }}</strong>
                    <small class="ui-clamp-1">@{{ person.username }} · {{ person.role }}</small>
                </div>
                <AppButton
                    v-if="!person.connection_status"
                    size="sm"
                    :loading="workingId === person.user_public_id"
                    @click="sendRequest(person)"
                >
                    Invitar
                </AppButton>
                <span v-else-if="person.connection_status === 'pending'" class="ui-pill ui-pill--warn">Pendiente</span>
                <span v-else class="ui-pill">Ya conectado</span>
            </div>
        </AppSheet>

        <!-- ============ Quitar conexión ============ -->
        <AppSheet
            :open="Boolean(personToRemove)"
            eyebrow="Confirmar"
            :title="`¿Quitar a ${personToRemove?.name} de tu círculo?`"
            @close="personToRemove = null"
        >
            <p class="ui-dim">Dejarán de compartir conductores recomendados y reputación entre ustedes.</p>

            <template #footer>
                <div class="confirm-actions">
                    <AppButton variant="ghost" @click="personToRemove = null">Cancelar</AppButton>
                    <AppButton
                        variant="danger"
                        size="lg"
                        block
                        :loading="workingId === personToRemove?.connection_public_id"
                        @click="confirmRemove"
                    >
                        Quitar
                    </AppButton>
                </div>
            </template>
        </AppSheet>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 5rem" />
        <span class="ui-skeleton" style="height: 6rem" />
    </main>
</template>

<style scoped>
.circle { display: grid; gap: var(--sp-4); align-content: start; }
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

.tiles { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sp-2); }
.tile {
    padding: var(--sp-3);
    display: grid;
    gap: .2rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}
.tile strong { font-size: 1.5rem; font-weight: 800; letter-spacing: -.03em; }
.tile--trust { border-color: var(--arka-primary-ring); background: var(--arka-status-panel); }
.tile--trust strong { color: var(--arka-primary); }

.group { display: grid; gap: var(--sp-2); }

.card {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}
.card--muted { box-shadow: none; background: var(--arka-card-strong); }

/* Pendiente de responder: dos filas (datos + acciones) y borde de marca. */
.card--pending {
    grid-template-columns: 1fr;
    border: 1.5px solid var(--arka-primary-ring);
    background: var(--arka-status-panel);
}
.card__head { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: var(--sp-3); }
.card__actions { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: var(--sp-2); }

.card__copy { min-width: 0; display: grid; gap: .15rem; }
.card__copy strong { font-size: var(--fs-body); font-weight: 750; }
.card__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.card__trust { display: inline-flex; align-items: center; gap: .25rem; color: var(--arka-primary) !important; font-weight: 700; }

.card__remove {
    width: 2.4rem;
    height: 2.4rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: var(--arka-faint);
}
.card__remove:active { background: var(--arka-danger-soft); color: var(--arka-danger); }

.empty { padding: var(--sp-5) var(--sp-4); display: grid; justify-items: center; gap: var(--sp-2); text-align: center; }
.empty__icon {
    width: 3rem;
    height: 3rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.empty p { max-width: 22rem; margin-bottom: var(--sp-1); }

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
