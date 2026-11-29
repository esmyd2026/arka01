<script setup>
import { computed, ref, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { browseVanTrips, reserveVanTripSeats } from '../services/vanTrips';
import { fetchCities } from '../services/profile';
import { getStoredUser } from '../services/auth';
import { formatCurrency } from '../utils/currency';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import { notify, successFeedback } from '../services/feedback';

// Van y buseta: viajes programados por asiento.
//
// Tres cambios de fondo:
//  - Reservar ahora pasa por una confirmación que muestra el TOTAL (asientos ×
//    precio). Antes se escribía un número en una casilla y se tocaba "Reservar"
//    sin ver nunca cuánto se iba a pagar en total.
//  - Los filtros viven en una hoja, con la ruta buscada visible en una píldora:
//    antes tres selectores fijos ocupaban el lugar de los resultados.
//  - La tarjeta del viaje se armaba dos veces (resultados y alternativas) con
//    el mismo markup duplicado; ahora las dos listas comparten una sola.
const router = useRouter();

const user = ref(null);
const loading = ref(true);
const error = ref(null);

const cities = ref([]);
const originCityId = ref('');
const destinationCityId = ref('');
const travelDate = ref('');
const filtersOpen = ref(false);

const trips = ref([]);
const fallbackTrips = ref([]);
const searchSaved = ref(false);

const tripToReserve = ref(null);
const seats = ref(1);
const reserving = ref(false);

// Moneda del propio país del usuario logueado (pedido explícito del usuario:
// "arka01 debe funcionar en cualquier país") — antes "$" fijo acá.
const money = (value) => formatCurrency(value, user.value?.country);

function seatsAvailable(trip) {
    return trip.total_seats - (trip.reserved_seats_count || 0);
}

function cityName(id) {
    return cities.value.find((city) => String(city.id) === String(id))?.name ?? null;
}

const filterSummary = computed(() => {
    const parts = [];
    const from = cityName(originCityId.value);
    const to = cityName(destinationCityId.value);
    if (from || to) parts.push(`${from || 'Cualquier origen'} → ${to || 'cualquier destino'}`);
    if (travelDate.value) parts.push(new Date(`${travelDate.value}T00:00:00`).toLocaleDateString('es-EC', { day: 'numeric', month: 'short' }));
    return parts.join(' · ');
});

// Las dos listas (resultados y alternativas) comparten la misma tarjeta.
const sections = computed(() => [
    { key: 'main', title: null, items: trips.value },
    { key: 'fallback', title: 'Otros viajes disponibles', items: fallbackTrips.value },
].filter((section) => section.items.length));

const reserveTotal = computed(() => {
    if (!tripToReserve.value) return 0;
    return Number(tripToReserve.value.price_per_seat || 0) * Number(seats.value || 1);
});

async function search() {
    loading.value = true;
    error.value = null;
    try {
        const data = await browseVanTrips({
            origin_city_id: originCityId.value || null,
            destination_city_id: destinationCityId.value || null,
            travel_date: travelDate.value || null,
        });
        trips.value = data.trips;
        fallbackTrips.value = data.fallbackTrips || [];
        searchSaved.value = data.searchSaved;
    } catch (e) {
        error.value = e.message || 'No se pudieron cargar los viajes.';
    } finally {
        loading.value = false;
    }
}

async function applyFilters() {
    filtersOpen.value = false;
    await search();
}

async function clearFilters() {
    originCityId.value = '';
    destinationCityId.value = '';
    travelDate.value = '';
    filtersOpen.value = false;
    await search();
}

onMounted(async () => {
    user.value = await getStoredUser();
    if (user.value?.role === 'conductor') {
        router.replace({ name: 'home' });
        return;
    }

    try {
        cities.value = await fetchCities();
    } catch {
        // Sin bloquear la búsqueda si el catálogo de ciudades falla.
    }

    await search();
});

function openReserve(trip) {
    tripToReserve.value = trip;
    seats.value = 1;
}

async function confirmReserve() {
    const trip = tripToReserve.value;
    if (!trip) return;

    reserving.value = true;
    try {
        await reserveVanTripSeats(trip.id, Number(seats.value || 1));
        tripToReserve.value = null;
        successFeedback();
        notify.success(`Reserva confirmada con ${trip.driver?.full_name || 'el conductor'}.`);
        await search();
    } catch (e) {
        notify.error(e.message || 'No se pudo reservar.');
    } finally {
        reserving.value = false;
    }
}
</script>

<template>
    <MobileShell
        v-if="user"
        :role="user.role"
        :user-name="user.name"
        title="Van y buseta"
        subtitle="Viajes por asiento"
        back
    >
        <template #header-action>
            <button
                type="button"
                class="head-action"
                :class="{ on: filterSummary }"
                aria-label="Filtrar viajes"
                @click="filtersOpen = true"
            >
                <AppIcon name="sliders" :size="19" />
            </button>
        </template>

        <main class="mobile-page van">
            <button v-if="filterSummary" type="button" class="filter-pill" @click="filtersOpen = true">
                <AppIcon name="route" :size="14" />
                <span class="ui-clamp-1">{{ filterSummary }}</span>
                <AppIcon name="edit" :size="13" />
            </button>

            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 8rem" />
                <span class="ui-skeleton" style="height: 8rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <template v-else>
                <!-- Ruta sin viajes: el servidor guarda la búsqueda y avisa a
                     los conductores, así que se explica en vez de dejar un
                     "sin resultados" seco. -->
                <section v-if="searchSaved" class="saved">
                    <span class="saved__icon"><AppIcon name="bell" :size="20" /></span>
                    <p class="ui-dim">
                        No hay viajes para esa ruta todavía. Guardamos tu búsqueda y les avisamos a los conductores que
                        alguien la está pidiendo.
                    </p>
                </section>

                <section v-if="!sections.length && !searchSaved" class="empty">
                    <span class="empty__icon"><AppIcon name="van" :size="26" /></span>
                    <h2 class="ui-section-title">Sin viajes publicados</h2>
                    <p class="ui-dim">Todavía no hay viajes de van o buseta disponibles. Prueba con otra fecha o ruta.</p>
                    <AppButton v-if="filterSummary" variant="secondary" @click="clearFilters">Ver todos los viajes</AppButton>
                </section>

                <section v-for="section in sections" :key="section.key" class="group">
                    <h2 v-if="section.title" class="ui-label">{{ section.title }}</h2>

                    <article v-for="trip in section.items" :key="trip.id" class="trip">
                        <header class="trip__when">
                            <span class="trip__date">
                                <AppIcon name="calendar" :size="14" />
                                <span class="ui-num">{{ trip.travel_date }}</span>
                            </span>
                            <span class="trip__time ui-num">
                                <AppIcon name="clock" :size="14" />
                                {{ trip.departure_time }}
                            </span>
                        </header>

                        <div class="trip__route">
                            <span class="trip__rail" aria-hidden="true">
                                <i class="dot dot--origin" /><i class="rail" /><i class="dot dot--destination" />
                            </span>
                            <div class="trip__copy">
                                <span class="ui-clamp-1">{{ trip.origin_address || trip.origin_city?.name }}</span>
                                <span class="ui-clamp-1">{{ trip.destination_address || trip.destination_city?.name }}</span>
                            </div>
                        </div>

                        <div class="trip__driver">
                            <AppAvatar :name="trip.driver?.full_name || trip.driver?.name || 'Conductor'" :size="32" />
                            <span class="ui-clamp-1">{{ trip.driver?.full_name || trip.driver?.name }}</span>
                            <span v-if="trip.is_own_fleet" class="ui-pill">De tu flota</span>
                        </div>

                        <p v-if="trip.description" class="trip__desc ui-clamp-2">{{ trip.description }}</p>

                        <footer class="trip__foot">
                            <span class="trip__seats" :class="{ few: seatsAvailable(trip) <= 2 }">
                                <AppIcon name="users" :size="14" />
                                {{ seatsAvailable(trip) }} libre(s)
                            </span>
                            <strong class="trip__price ui-num">{{ money(trip.price_per_seat) }}<small>/asiento</small></strong>
                            <AppButton
                                size="sm"
                                :disabled="seatsAvailable(trip) < 1"
                                @click="openReserve(trip)"
                            >
                                {{ seatsAvailable(trip) < 1 ? 'Completo' : 'Reservar' }}
                            </AppButton>
                        </footer>
                    </article>
                </section>
            </template>
        </main>

        <!-- ============ Filtros ============ -->
        <AppSheet :open="filtersOpen" eyebrow="Buscar" title="¿A dónde viajas?" @close="filtersOpen = false">
            <div class="form">
                <label class="mobile-field">
                    <span>Desde</span>
                    <select v-model="originCityId" class="mobile-input">
                        <option value="">Cualquier origen</option>
                        <option v-for="city in cities" :key="city.id" :value="city.id">{{ city.name }}</option>
                    </select>
                </label>

                <label class="mobile-field">
                    <span>Hasta</span>
                    <select v-model="destinationCityId" class="mobile-input">
                        <option value="">Cualquier destino</option>
                        <option v-for="city in cities" :key="city.id" :value="city.id">{{ city.name }}</option>
                    </select>
                </label>

                <label class="mobile-field">
                    <span>Fecha</span>
                    <input v-model="travelDate" type="date" class="mobile-input">
                </label>
            </div>

            <template #footer>
                <div class="confirm-actions">
                    <AppButton variant="ghost" @click="clearFilters">Limpiar</AppButton>
                    <AppButton size="lg" block icon="search" @click="applyFilters">Buscar viajes</AppButton>
                </div>
            </template>
        </AppSheet>

        <!-- ============ Confirmar reserva ============ -->
        <AppSheet
            :open="Boolean(tripToReserve)"
            eyebrow="Reserva"
            title="¿Cuántos asientos?"
            @close="tripToReserve = null"
        >
            <template v-if="tripToReserve">
                <p class="ui-dim">
                    {{ tripToReserve.origin_address || tripToReserve.origin_city?.name }} →
                    {{ tripToReserve.destination_address || tripToReserve.destination_city?.name }},
                    el {{ tripToReserve.travel_date }} a las {{ tripToReserve.departure_time }}.
                </p>

                <div class="seats">
                    <button
                        type="button"
                        aria-label="Un asiento menos"
                        :disabled="seats <= 1"
                        @click="seats = Math.max(1, Number(seats) - 1)"
                    >
                        <AppIcon name="minus" :size="18" :stroke="2.4" />
                    </button>
                    <strong class="ui-num">{{ seats }}</strong>
                    <button
                        type="button"
                        aria-label="Un asiento más"
                        :disabled="Number(seats) >= seatsAvailable(tripToReserve)"
                        @click="seats = Math.min(seatsAvailable(tripToReserve), Number(seats) + 1)"
                    >
                        <AppIcon name="plus" :size="18" :stroke="2.4" />
                    </button>
                </div>

                <p class="ui-dim seats__hint">
                    {{ seatsAvailable(tripToReserve) }} asiento(s) libre(s) ·
                    {{ money(tripToReserve.price_per_seat) }} cada uno
                </p>

                <!-- El total, que antes no se mostraba en ninguna parte. -->
                <div class="total">
                    <span>Total a pagar</span>
                    <strong class="ui-num">{{ money(reserveTotal) }}</strong>
                </div>
            </template>

            <template #footer>
                <AppButton size="lg" block :loading="reserving" icon="check" @click="confirmReserve">
                    Confirmar reserva
                </AppButton>
            </template>
        </AppSheet>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 8rem" />
        <span class="ui-skeleton" style="height: 8rem" />
    </main>
</template>

<style scoped>
.van { display: grid; gap: var(--sp-3); align-content: start; }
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
    padding: 0 .65rem;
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

.saved {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid color-mix(in srgb, var(--arka-warning) 30%, transparent);
    border-radius: var(--r-xl);
    background: var(--arka-warning-soft);
}
.saved__icon {
    width: 2.5rem;
    height: 2.5rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-card);
    color: var(--arka-warning);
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
.empty p { max-width: 21rem; margin-bottom: var(--sp-2); }

.group { display: grid; gap: var(--sp-2); }

.trip {
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}

/* Fecha y hora arriba: en un viaje programado es el primer dato que se busca. */
.trip__when {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-3);
    color: var(--arka-primary);
    font-size: var(--fs-xs);
    font-weight: 750;
}
.trip__date, .trip__time { display: inline-flex; align-items: center; gap: .3rem; }
.trip__time { color: var(--arka-muted); }

.trip__route { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-3); }
.trip__rail { display: grid; justify-items: center; align-content: center; gap: .15rem; }
.dot { width: .5rem; height: .5rem; border-radius: 50%; background: var(--arka-primary); }
.dot--destination { border-radius: .1rem; background: var(--arka-danger); transform: rotate(45deg); }
.rail { width: 2px; height: 1.1rem; background: var(--arka-border-strong); }
.trip__copy { min-width: 0; display: grid; gap: .35rem; font-size: var(--fs-sm); }
.trip__copy span:last-child { color: var(--arka-muted); }

.trip__driver { display: flex; align-items: center; gap: var(--sp-2); font-size: var(--fs-sm); }
.trip__driver > span:first-of-type { min-width: 0; }

.trip__desc { margin: 0; color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.45; }

.trip__foot {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-2);
    padding-top: var(--sp-2);
    border-top: 1px solid var(--arka-border);
}
.trip__seats {
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    padding: .2rem .5rem;
    border-radius: var(--r-full);
    background: var(--arka-surface);
    color: var(--arka-muted);
    font-size: var(--fs-micro);
    font-weight: 700;
    white-space: nowrap;
}
/* Pocos asientos: se marca en ámbar, que es la señal de "decidite pronto". */
.trip__seats.few { background: var(--arka-warning-soft); color: var(--arka-warning); }
.trip__price { color: var(--arka-primary); font-size: var(--fs-body); text-align: right; }
.trip__price small { color: var(--arka-muted); font-size: var(--fs-micro); font-weight: 600; }

.form { display: grid; gap: var(--sp-3); padding-top: .2rem; }

.seats { margin: var(--sp-4) 0 var(--sp-2); display: flex; align-items: center; justify-content: center; gap: var(--sp-4); }
.seats button {
    width: 3rem;
    height: 3rem;
    display: grid;
    place-items: center;
    border: 1px solid var(--arka-border-strong);
    border-radius: 50%;
    background: var(--arka-card);
    color: var(--arka-text);
}
.seats button:disabled { opacity: .4; }
.seats strong { min-width: 3rem; text-align: center; font-size: 2rem; font-weight: 800; }
.seats__hint { text-align: center; }

.total {
    margin-top: var(--sp-4);
    padding: var(--sp-3);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--arka-primary-soft);
}
.total strong { color: var(--arka-primary); font-size: 1.35rem; }

.confirm-actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }
</style>
