<script setup>
import { ref, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { fetchSavedRoutes, addSavedRoute, deleteSavedRoute } from '../services/savedRoutes';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AddressAutocomplete from '../components/AddressAutocomplete.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import { notify, successFeedback } from '../services/feedback';

// Mis rutas: los trayectos frecuentes guardados.
//
// Antes esta pantalla solo servía para guardar y borrar: la ruta guardada no se
// podía usar desde acá, había que volver al inicio y escribir el destino otra
// vez. Ahora cada ruta tiene su botón para pedirla, que es el flujo de §28 del
// documento de rediseño ("Casa → Pedir ahora").
const router = useRouter();

const user = ref(null);
const loading = ref(true);
const error = ref(null);
const routes = ref([]);
const routeToDelete = ref(null);
const deletingId = ref(null);

const formOpen = ref(false);
const alias = ref('');
const originAddress = ref('');
const origin = ref(null);
const destinationAddress = ref('');
const destination = ref(null);
const saving = ref(false);
const formError = ref(null);

async function load() {
    loading.value = true;
    try {
        routes.value = await fetchSavedRoutes();
    } catch (e) {
        error.value = e.message || 'No se pudieron cargar tus rutas.';
    } finally {
        loading.value = false;
    }
}

onMounted(async () => {
    user.value = await getStoredUser();
    if (user.value?.role === 'conductor') {
        router.replace({ name: 'home' });
        return;
    }
    await load();
});

function openForm() {
    alias.value = '';
    originAddress.value = '';
    origin.value = null;
    destinationAddress.value = '';
    destination.value = null;
    formError.value = null;
    formOpen.value = true;
}

async function save() {
    if (!origin.value || !destination.value) {
        formError.value = 'Elige el origen y el destino de la lista de sugerencias.';
        return;
    }

    saving.value = true;
    formError.value = null;
    try {
        const route = await addSavedRoute({
            alias: alias.value || null,
            origin_lat: origin.value.lat,
            origin_lng: origin.value.lng,
            origin_address: origin.value.address,
            destination_lat: destination.value.lat,
            destination_lng: destination.value.lng,
            destination_address: destination.value.address,
        });
        routes.value = [route, ...routes.value];
        formOpen.value = false;
        successFeedback();
        notify.success('Ruta guardada.');
    } catch (e) {
        formError.value = e.message || 'No se pudo guardar la ruta.';
    } finally {
        saving.value = false;
    }
}

async function confirmDelete() {
    const route = routeToDelete.value;
    if (!route) return;

    deletingId.value = route.id;
    try {
        await deleteSavedRoute(route.id);
        routes.value = routes.value.filter((item) => item.id !== route.id);
        routeToDelete.value = null;
        notify.info('Ruta eliminada.');
    } catch (e) {
        notify.error(e.message || 'No se pudo eliminar la ruta.');
    } finally {
        deletingId.value = null;
    }
}

// Pedir la carrera con esta ruta: el origen y el destino ya están, así que la
// pantalla de pedido abre directo en la confirmación.
function useRoute(route) {
    router.push({
        name: 'request-ride',
        query: {
            origin_lat: String(route.origin_lat),
            origin_lng: String(route.origin_lng),
            origin_address: route.origin_address || 'Punto de partida',
            destination_lat: String(route.destination_lat),
            destination_lng: String(route.destination_lng),
            destination_address: route.destination_address || route.alias,
        },
    });
}
</script>

<template>
    <MobileShell
        v-if="user"
        :role="user.role"
        :user-name="user.name"
        title="Mis rutas"
        subtitle="Trayectos frecuentes, listos para pedir"
        back
    >
        <template #header-action>
            <button type="button" class="head-action" aria-label="Guardar una ruta" @click="openForm">
                <AppIcon name="plus" :size="19" />
            </button>
        </template>

        <main class="mobile-page routes">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 6rem" />
                <span class="ui-skeleton" style="height: 6rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <section v-else-if="!routes.length" class="empty">
                <span class="empty__icon"><AppIcon name="route" :size="26" /></span>
                <h2 class="ui-section-title">Guarda tus trayectos de siempre</h2>
                <p class="ui-dim">
                    Casa, el trabajo, el colegio. Una vez guardados, pedir ese viaje es un solo toque desde el inicio.
                </p>
                <AppButton icon="plus" @click="openForm">Guardar una ruta</AppButton>
            </section>

            <template v-else>
                <article v-for="route in routes" :key="route.id" class="route">
                    <header class="route__head">
                        <span class="route__icon"><AppIcon name="pin" :size="17" /></span>
                        <strong class="ui-clamp-1">{{ route.alias || 'Ruta guardada' }}</strong>
                        <button
                            type="button"
                            class="route__delete"
                            :aria-label="`Eliminar ${route.alias || 'la ruta'}`"
                            @click="routeToDelete = route"
                        >
                            <AppIcon name="trash" :size="17" />
                        </button>
                    </header>

                    <div class="route__path">
                        <span class="route__rail" aria-hidden="true">
                            <i class="dot dot--origin" /><i class="rail" /><i class="dot dot--destination" />
                        </span>
                        <div class="route__copy">
                            <span class="ui-clamp-1">{{ route.origin_address || 'Origen' }}</span>
                            <span class="ui-clamp-1">{{ route.destination_address || 'Destino' }}</span>
                        </div>
                    </div>

                    <AppButton block icon="car" @click="useRoute(route)">Pedir esta carrera</AppButton>
                </article>

                <AppButton variant="secondary" block icon="plus" @click="openForm">Guardar otra ruta</AppButton>
            </template>
        </main>

        <!-- ============ Nueva ruta ============ -->
        <AppSheet :open="formOpen" eyebrow="Guardar" title="Nueva ruta" @close="formOpen = false">
            <div class="form">
                <label class="mobile-field">
                    <span>Nombre</span>
                    <input v-model="alias" class="mobile-input" placeholder="Casa, trabajo, colegio…" maxlength="60">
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

                <p v-if="formError" class="mobile-alert">{{ formError }}</p>
            </div>

            <template #footer>
                <AppButton size="lg" block :loading="saving" :disabled="!origin || !destination" @click="save">
                    Guardar ruta
                </AppButton>
            </template>
        </AppSheet>

        <!-- ============ Eliminar ============ -->
        <AppSheet
            :open="Boolean(routeToDelete)"
            eyebrow="Confirmar"
            :title="`¿Eliminar ${routeToDelete?.alias || 'esta ruta'}?`"
            @close="routeToDelete = null"
        >
            <p class="ui-dim">Solo se borra el atajo. Tus viajes anteriores quedan en el historial.</p>

            <template #footer>
                <div class="confirm-actions">
                    <AppButton variant="ghost" @click="routeToDelete = null">Cancelar</AppButton>
                    <AppButton
                        variant="danger"
                        size="lg"
                        block
                        :loading="deletingId === routeToDelete?.id"
                        @click="confirmDelete"
                    >
                        Eliminar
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
.routes { display: grid; gap: var(--sp-3); align-content: start; }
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

.route {
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}

.route__head { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: var(--sp-2); }
.route__icon {
    width: 2.1rem;
    height: 2.1rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-sm);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.route__head strong { font-size: var(--fs-body); font-weight: 750; }
.route__delete {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: var(--arka-faint);
}
.route__delete:active { background: var(--arka-danger-soft); color: var(--arka-danger); }

.route__path { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-3); }
.route__rail { display: grid; justify-items: center; align-content: center; gap: .15rem; }
.dot { width: .5rem; height: .5rem; border-radius: 50%; background: var(--arka-primary); }
.dot--destination { border-radius: .1rem; background: var(--arka-danger); transform: rotate(45deg); }
.rail { width: 2px; height: 1rem; background: var(--arka-border-strong); }
.route__copy { min-width: 0; display: grid; gap: .3rem; font-size: var(--fs-sm); }
.route__copy span:last-child { color: var(--arka-muted); }

.form { display: grid; gap: var(--sp-3); padding-top: .2rem; }
.confirm-actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }
</style>
