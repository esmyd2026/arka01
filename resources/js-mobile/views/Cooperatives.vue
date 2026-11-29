<script setup>
import { computed, onBeforeUnmount, ref, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { fetchCooperatives, attachCooperative, detachCooperative } from '../services/cooperatives';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import { notify, successFeedback } from '../services/feedback';

// Cooperativas: directorio para guardar las que quieras poder elegir al pedir
// una carrera.
//
// Dos cambios: la búsqueda ya no necesita tocar un botón "Buscar" (busca
// mientras se escribe, como el resto de la app), y las cooperativas guardadas
// se muestran primero y marcadas — antes se mezclaban con el resto del
// directorio y había que leer el texto del botón para saber si una ya estaba
// agregada.
const router = useRouter();

const user = ref(null);
const loading = ref(true);
const error = ref(null);
const cooperatives = ref([]);
const search = ref('');
const workingId = ref(null);

let debounceTimer = null;

const attached = computed(() => cooperatives.value.filter((item) => item.is_attached));
const rest = computed(() => cooperatives.value.filter((item) => !item.is_attached));

async function load() {
    loading.value = true;
    error.value = null;
    try {
        cooperatives.value = await fetchCooperatives(search.value);
    } catch (e) {
        error.value = e.message || 'No se pudo cargar el directorio.';
    } finally {
        loading.value = false;
    }
}

// Busca sola mientras se escribe, con el mismo debounce de 300ms que el resto
// de los buscadores de la app.
function onSearchInput() {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(load, 300);
}

onMounted(async () => {
    user.value = await getStoredUser();
    if (user.value?.role === 'conductor') {
        router.replace({ name: 'home' });
        return;
    }
    await load();
});

onBeforeUnmount(() => clearTimeout(debounceTimer));

async function toggle(cooperative) {
    workingId.value = cooperative.id;
    error.value = null;
    try {
        if (cooperative.is_attached) {
            await detachCooperative(cooperative.id);
            cooperative.is_attached = false;
            notify.info(`${cooperative.name} ya no está en tus cooperativas.`);
        } else {
            await attachCooperative(cooperative.id);
            cooperative.is_attached = true;
            successFeedback();
            notify.success(`${cooperative.name} agregada. Ya puedes elegirla al pedir.`);
        }
    } catch (e) {
        error.value = e.message || 'No se pudo actualizar la cooperativa.';
        notify.error(error.value);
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
        title="Cooperativas"
        :subtitle="attached.length ? `${attached.length} guardada(s)` : 'Guarda las que quieras poder elegir'"
        back
    >
        <main class="mobile-page coops">
            <div class="search">
                <AppIcon name="search" :size="18" />
                <input
                    v-model="search"
                    type="text"
                    placeholder="Buscar por nombre o ciudad"
                    autocomplete="off"
                    @input="onSearchInput"
                >
                <span v-if="loading" class="mobile-spinner" />
            </div>

            <p v-if="error" class="mobile-alert">{{ error }}</p>

            <div v-if="loading && !cooperatives.length" class="loading">
                <span class="ui-skeleton" style="height: 5rem" />
                <span class="ui-skeleton" style="height: 5rem" />
            </div>

            <section v-else-if="!cooperatives.length" class="empty">
                <span class="empty__icon"><AppIcon name="building" :size="26" /></span>
                <h2 class="ui-section-title">Sin resultados</h2>
                <p class="ui-dim">
                    {{ search ? 'Ninguna cooperativa coincide con esa búsqueda.' : 'Todavía no hay cooperativas publicadas en tu zona.' }}
                </p>
            </section>

            <template v-else>
                <!-- Guardadas primero: son las que aparecen al pedir una carrera. -->
                <section v-if="attached.length" class="group">
                    <h2 class="ui-label">Tus cooperativas</h2>
                    <article v-for="coop in attached" :key="coop.id" class="coop coop--on">
                        <AppAvatar :name="coop.name" :photo="coop.logo_url || ''" :size="44" />
                        <div class="coop__copy">
                            <strong class="ui-clamp-1">{{ coop.name }}</strong>
                            <small class="ui-clamp-1">
                                {{ coop.city || 'Sin ciudad registrada' }}
                                <template v-if="coop.coverage"> · {{ coop.coverage }}</template>
                            </small>
                            <small class="coop__meta">
                                <span v-if="coop.average_rating" class="coop__rating">
                                    <AppIcon name="star" :size="11" filled /> {{ coop.average_rating }}
                                    ({{ coop.review_count }})
                                </span>
                                <span class="ui-num">{{ coop.driver_count }} conductores</span>
                            </small>
                        </div>
                        <AppButton
                            variant="ghost"
                            size="sm"
                            :loading="workingId === coop.id"
                            @click="toggle(coop)"
                        >
                            Quitar
                        </AppButton>
                    </article>
                </section>

                <section v-if="rest.length" class="group">
                    <h2 v-if="attached.length" class="ui-label">Otras cooperativas</h2>
                    <article v-for="coop in rest" :key="coop.id" class="coop">
                        <AppAvatar :name="coop.name" :photo="coop.logo_url || ''" :size="44" />
                        <div class="coop__copy">
                            <strong class="ui-clamp-1">{{ coop.name }}</strong>
                            <small class="ui-clamp-1">
                                {{ coop.city || 'Sin ciudad registrada' }}
                                <template v-if="coop.coverage"> · {{ coop.coverage }}</template>
                            </small>
                            <small class="coop__meta">
                                <span v-if="coop.average_rating" class="coop__rating">
                                    <AppIcon name="star" :size="11" filled /> {{ coop.average_rating }}
                                    ({{ coop.review_count }})
                                </span>
                                <span class="ui-num">{{ coop.driver_count }} conductores</span>
                            </small>
                        </div>
                        <AppButton
                            size="sm"
                            icon="plus"
                            :loading="workingId === coop.id"
                            @click="toggle(coop)"
                        >
                            Agregar
                        </AppButton>
                    </article>
                </section>
            </template>
        </main>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 5rem" />
        <span class="ui-skeleton" style="height: 5rem" />
    </main>
</template>

<style scoped>
.coops { display: grid; gap: var(--sp-4); align-content: start; }
.loading { display: grid; gap: var(--sp-3); }

.search {
    min-height: 3.25rem;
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
.empty p { max-width: 21rem; }

.group { display: grid; gap: var(--sp-2); }

.coop {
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
/* Guardada: borde y fondo de marca, para distinguirla sin leer el botón. */
.coop--on { border-color: var(--arka-primary-ring); background: var(--arka-status-panel); }

.coop__copy { min-width: 0; display: grid; gap: .15rem; }
.coop__copy strong { font-size: var(--fs-body); font-weight: 750; }
.coop__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.coop__meta { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .7rem; }
.coop__rating { display: inline-flex; align-items: center; gap: .15rem; color: var(--arka-warning); font-weight: 700; }
</style>
