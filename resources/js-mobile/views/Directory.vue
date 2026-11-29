<script setup>
import { computed, ref, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { fetchDirectory } from '../services/directory';
import { inviteDriver } from '../services/fleet';
import { fetchCities } from '../services/profile';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import { notify, successFeedback } from '../services/feedback';

// Directorio público: conductores verificados que todavía no están en tu flota.
//
// Dos cambios de fondo: cada tarjeta ahora deja pedirle una carrera directo
// (antes solo se podía invitar a la flota, aunque la pantalla de pedido ya
// acepta un conductor público puntual), y el filtro de sector pasó a una hoja
// con el sector elegido visible en una píldora — antes era un <select> suelto
// que ocupaba un bloque fijo arriba de la lista.
const router = useRouter();

const user = ref(null);
const loading = ref(true);
const error = ref(null);
const drivers = ref([]);
const targetFleetId = ref(null);
const invitingId = ref(null);

// Filtro por sector (pedido explícito del usuario: "el cliente... pueda ver a
// los conductores de su sector") — mismo catálogo ciudad/sector que la web.
const cities = ref([]);
const selectedSectorId = ref('');
const filterOpen = ref(false);

const selectedSectorName = computed(() => {
    if (!selectedSectorId.value) return null;
    for (const city of cities.value) {
        const sector = city.sectors?.find((item) => String(item.id) === String(selectedSectorId.value));
        if (sector) return `${sector.name}, ${city.name}`;
    }
    return null;
});

async function load() {
    loading.value = true;
    try {
        const data = await fetchDirectory(1, null, selectedSectorId.value || null);
        drivers.value = data.drivers;
        targetFleetId.value = data.target_fleet_id;
    } catch (e) {
        error.value = e.message || 'No se pudo cargar el directorio.';
    } finally {
        loading.value = false;
    }
}

async function applySector(sectorId) {
    selectedSectorId.value = sectorId;
    filterOpen.value = false;
    await load();
}

onMounted(async () => {
    user.value = await getStoredUser();
    if (user.value?.role === 'conductor') {
        router.replace({ name: 'home' });
        return;
    }

    await load();

    try {
        cities.value = await fetchCities();
    } catch {
        // El filtro es un extra: si el catálogo falla, el directorio sigue
        // funcionando sin él.
    }
});

async function invite(driver) {
    invitingId.value = driver.user_id;
    try {
        await inviteDriver(targetFleetId.value, driver.user_id);
        driver.status = 'pending';
        successFeedback();
        notify.success(`Invitamos a ${driver.name} a tu flota.`);
    } catch (e) {
        notify.error(e.message || 'No se pudo enviar la invitación.');
    } finally {
        invitingId.value = null;
    }
}

// Pedirle una carrera a este conductor público: se deja preseleccionado y la
// pantalla de pedido lo toma de ahí (ver RequestRide.vue).
function requestRide(driver) {
    sessionStorage.setItem('arka-preselected-driver', JSON.stringify({
        user_id: driver.user_id,
        name: driver.name,
        rate_per_km: driver.rate_per_km,
    }));
    router.push({ name: 'request-ride' });
}
</script>

<template>
    <MobileShell
        v-if="user"
        :role="user.role"
        :user-name="user.name"
        title="Buscar conductores"
        subtitle="Perfiles públicos verificados"
        back
    >
        <template #header-action>
            <button
                type="button"
                class="head-action"
                :class="{ on: selectedSectorId }"
                aria-label="Filtrar por sector"
                @click="filterOpen = true"
            >
                <AppIcon name="sliders" :size="19" />
            </button>
        </template>

        <main class="mobile-page directory">
            <!-- Filtro activo a la vista: sin esto, una lista filtrada se ve
                 igual que una lista vacía y parece un error. -->
            <button v-if="selectedSectorName" type="button" class="filter-pill" @click="applySector('')">
                <AppIcon name="pin" :size="14" />
                <span class="ui-clamp-1">{{ selectedSectorName }}</span>
                <AppIcon name="close" :size="14" />
            </button>

            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 5.5rem" />
                <span class="ui-skeleton" style="height: 5.5rem" />
                <span class="ui-skeleton" style="height: 5.5rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <section v-else-if="!drivers.length" class="empty">
                <span class="empty__icon"><AppIcon name="search" :size="26" /></span>
                <h2 class="ui-section-title">Sin conductores para mostrar</h2>
                <p class="ui-dim">
                    {{ selectedSectorId
                        ? 'No hay conductores públicos en ese sector todavía. Prueba sin filtro.'
                        : 'Todavía no hay conductores públicos disponibles en tu zona.' }}
                </p>
                <AppButton v-if="selectedSectorId" variant="secondary" @click="applySector('')">Quitar el filtro</AppButton>
            </section>

            <article v-for="driver in drivers" :key="driver.user_id" class="driver">
                <header class="driver__head">
                    <AppAvatar :name="driver.name" :photo="driver.avatar_url || ''" :size="44" />
                    <div class="driver__id">
                        <strong class="ui-clamp-1">
                            {{ driver.name }}
                            <span v-if="driver.tier?.badge_emoji" :title="driver.tier.name">{{ driver.tier.badge_emoji }}</span>
                        </strong>
                        <small class="ui-clamp-1">
                            {{ driver.vehicle_type }}
                            <template v-if="driver.cooperative"> · {{ driver.cooperative.name }}</template>
                        </small>
                    </div>
                    <span class="state" :class="{ live: driver.is_available }">
                        <i />{{ driver.is_available ? 'Disponible' : 'Fuera' }}
                    </span>
                </header>

                <p class="driver__meta">
                    <span v-if="driver.average_rating" class="driver__rating">
                        <AppIcon name="star" :size="12" filled /> {{ driver.average_rating }}
                        <small>({{ driver.review_count }})</small>
                    </span>
                    <span v-else>Sin calificaciones</span>
                    <span v-if="driver.rides_count" class="ui-num">{{ driver.rides_count }} carreras</span>
                    <span v-if="driver.distance_km != null" class="ui-num">a {{ driver.distance_km }} km</span>
                </p>

                <p v-if="driver.coverage_sectors?.length" class="driver__zones">
                    <AppIcon name="pin" :size="13" />
                    <span class="ui-clamp-2">Trabaja en: {{ driver.coverage_sectors.map((sector) => sector.name).join(', ') }}</span>
                </p>

                <div class="driver__actions">
                    <AppButton size="sm" icon="car" @click="requestRide(driver)">Pedir carrera</AppButton>
                    <AppButton
                        v-if="driver.status === 'not_invited'"
                        variant="ghost"
                        size="sm"
                        icon="user-plus"
                        :loading="invitingId === driver.user_id"
                        @click="invite(driver)"
                    >
                        Invitar
                    </AppButton>
                    <span v-else-if="driver.status === 'pending'" class="ui-pill ui-pill--warn">Invitación enviada</span>
                    <span v-else-if="driver.status === 'member'" class="ui-pill">Ya en tu flota</span>
                </div>
            </article>
        </main>

        <!-- ============ Filtro de sector ============ -->
        <AppSheet :open="filterOpen" eyebrow="Filtrar" title="Sector de trabajo" @close="filterOpen = false">
            <p class="ui-dim">Muestra solo a los conductores que cubren una zona.</p>

            <button type="button" class="sector" :class="{ active: !selectedSectorId }" @click="applySector('')">
                <span>Todos los sectores</span>
                <AppIcon v-if="!selectedSectorId" name="check-circle" :size="18" />
            </button>

            <div v-for="city in cities" :key="city.id" class="city">
                <h3 class="ui-label">{{ city.name }}</h3>
                <button
                    v-for="sector in city.sectors"
                    :key="sector.id"
                    type="button"
                    class="sector"
                    :class="{ active: String(selectedSectorId) === String(sector.id) }"
                    @click="applySector(sector.id)"
                >
                    <span class="ui-clamp-1">{{ sector.name }}</span>
                    <AppIcon v-if="String(selectedSectorId) === String(sector.id)" name="check-circle" :size="18" />
                </button>
            </div>
        </AppSheet>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 5.5rem" />
        <span class="ui-skeleton" style="height: 5.5rem" />
    </main>
</template>

<style scoped>
.directory { display: grid; gap: var(--sp-3); align-content: start; }
.loading { display: grid; gap: var(--sp-3); }

.head-action {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.head-action.on { background: var(--arka-primary); color: var(--arka-on-primary); }

.filter-pill {
    justify-self: start;
    max-width: 100%;
    min-height: 2.2rem;
    padding: 0 .6rem;
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    border: 1px solid var(--arka-primary-ring);
    border-radius: var(--r-full);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
    font-size: var(--fs-xs);
    font-weight: 700;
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

.driver {
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-2);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}

.driver__head { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: var(--sp-3); }
.driver__id { min-width: 0; display: grid; gap: .1rem; }
.driver__id strong { font-size: var(--fs-body); font-weight: 750; }
.driver__id small { color: var(--arka-muted); font-size: var(--fs-xs); }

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

.driver__meta {
    margin: 0;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: .25rem .8rem;
    color: var(--arka-muted);
    font-size: var(--fs-xs);
}
.driver__rating { display: inline-flex; align-items: center; gap: .2rem; color: var(--arka-warning); font-weight: 700; }
.driver__rating small { color: var(--arka-muted); font-weight: 600; }

.driver__zones {
    margin: 0;
    display: flex;
    align-items: flex-start;
    gap: .35rem;
    color: var(--arka-faint);
    font-size: var(--fs-xs);
    line-height: 1.4;
}
.driver__zones :deep(.app-icon) { margin-top: .1rem; }

.driver__actions { display: flex; align-items: center; gap: var(--sp-2); }

.city { margin-top: var(--sp-3); display: grid; gap: .1rem; }

.sector {
    width: 100%;
    min-height: 2.9rem;
    padding: .5rem .7rem;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-2);
    border: 0;
    border-radius: var(--r-md);
    background: transparent;
    color: var(--arka-text);
    font-size: var(--fs-sm);
    text-align: left;
}
.sector.active { background: var(--arka-primary-soft); color: var(--arka-primary); font-weight: 700; }
.sector :deep(.app-icon) { color: var(--arka-primary); }
</style>
