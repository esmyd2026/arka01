<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Geolocation } from '@capacitor/geolocation';
import { getStoredUser, fetchCurrentUser } from '../services/auth';
import { fetchActiveRide } from '../services/activeRide';
import { fetchSavedRoutes } from '../services/savedRoutes';
import { getRecentDestinations } from '../services/recentDestinations';
import { fetchIncomingRideRequests } from '../services/rides';
import MobileShell from '../components/MobileShell.vue';
import MobileMap from '../components/MobileMap.vue';
import AddressAutocomplete from '../components/AddressAutocomplete.vue';
import DriverOnlineCard from '../components/DriverOnlineCard.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import MapSheet from '../components/ui/MapSheet.vue';

// Inicio. Es la pantalla que más se abre, así que su trabajo es que la acción
// principal de cada rol esté a un solo toque:
//  - Pasajero: el mapa a pantalla completa y el campo de destino siempre
//    visible sobre él.
//  - Conductor: el interruptor de disponibilidad acá mismo (antes había que
//    entrar a otra pantalla) y las solicitudes que están esperando.
const router = useRouter();

const user = ref(null);
const checkingSession = ref(true);
const activeRide = ref(null);
const currentPosition = ref(null);
const mapRef = ref(null);
const sheetExpanded = ref(false);
const destinationQuery = ref('');
const preparing = ref(false);
const savedRoutes = ref([]);
const recentDestinations = ref([]);
const incomingCount = ref(0);

const isClient = computed(() => user.value?.role === 'cliente');
const firstName = computed(() => user.value?.name?.split(' ')[0] ?? '');

// Alto que el panel inferior le tapa al mapa: se lo pasa al mapa para que
// encuadre la ruta por encima del panel y no debajo.
const sheetHeight = computed(() => (sheetExpanded.value ? 420 : 230));

async function locateForMap() {
    try {
        const permission = await Geolocation.checkPermissions();
        if (permission.location !== 'granted' && permission.coarseLocation !== 'granted') return;

        const position = await Geolocation.getCurrentPosition({ enableHighAccuracy: true, timeout: 12000 });
        currentPosition.value = { lat: position.coords.latitude, lng: position.coords.longitude };
        mapRef.value?.setView(currentPosition.value, 15);
    } catch {
        // El mapa conserva Guayaquil como respaldo visual.
    }
}

function openRideRequest(scheduled = false, place = null) {
    router.push({
        name: 'request-ride',
        query: {
            ...(scheduled ? { programar: '1' } : {}),
            ...(currentPosition.value ? {
                origin_lat: String(currentPosition.value.lat),
                origin_lng: String(currentPosition.value.lng),
                origin_address: 'Tu ubicación actual',
            } : {}),
            ...(place ? {
                destination_lat: String(place.lat),
                destination_lng: String(place.lng),
                destination_address: place.address,
            } : {}),
        },
    });
}

function chooseDestination(place) {
    preparing.value = true;
    destinationQuery.value = place.address;
    openRideRequest(false, place);
}

// Una ruta guardada ya tiene origen y destino: tocarla salta directo a la
// confirmación del pedido, sin escribir nada.
function useSavedRoute(route) {
    preparing.value = true;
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

onMounted(async () => {
    locateForMap();
    user.value = await getStoredUser();

    const fresh = await fetchCurrentUser();
    checkingSession.value = false;

    if (!fresh) {
        router.replace({ name: 'login' });
        return;
    }
    user.value = fresh;

    // Si ya tiene una carrera programada o en curso (cliente o conductor), se
    // le ofrece de una en vez de que tenga que recordarlo o volver a pedir y
    // aceptar otra por error.
    try {
        activeRide.value = await fetchActiveRide();
    } catch {
        // Sin bloquear el resto del inicio si esto falla.
    }

    if (fresh.role === 'cliente') {
        // Atajos del inicio (ARKA01_Rediseno_UX_Flujo_Carreras.md §4): las
        // rutas guardadas vienen de la cuenta y los destinos recientes del
        // propio teléfono (ver services/recentDestinations.js).
        recentDestinations.value = await getRecentDestinations();

        try {
            savedRoutes.value = await fetchSavedRoutes();
        } catch {
            // Las rutas guardadas son un atajo: si no cargan, el buscador sigue.
        }
    }

    if (fresh.role === 'conductor') {
        try {
            incomingCount.value = (await fetchIncomingRideRequests()).length;
        } catch {
            // El contador es informativo; la pantalla de solicitudes es la fuente real.
        }
    }
});
</script>

<template>
    <MobileShell v-if="user" :role="user.role" :user-name="user.name" :flush="isClient">
        <!-- ===================== PASAJERO ===================== -->
        <template v-if="isClient">
            <div class="map-area">
                <MobileMap
                    ref="mapRef"
                    :center="currentPosition"
                    :zoom="15"
                    :fit-route="false"
                    :pad-bottom="sheetHeight"
                />

                <!-- Viaje en curso: flota sobre el mapa, porque es lo único que
                     puede importar más que pedir uno nuevo. -->
                <RouterLink
                    v-if="activeRide"
                    class="live-trip"
                    :to="{ name: 'active-ride', params: { id: activeRide.id } }"
                >
                    <span class="live-trip__icon"><AppIcon name="car" :size="18" /></span>
                    <span class="live-trip__copy">
                        <small>Carrera en curso</small>
                        <strong>Seguir el viaje</strong>
                    </span>
                    <AppIcon name="chevron-right" :size="18" />
                </RouterLink>

                <button class="map-fab" type="button" aria-label="Centrar en mi ubicación" @click="locateForMap">
                    <AppIcon name="locate" :size="20" />
                </button>
            </div>

            <MapSheet v-model:expanded="sheetExpanded" peek="14.5rem" max-height="72dvh">
                <header class="home-head">
                    <h1 class="ui-title">Hola{{ firstName ? `, ${firstName}` : '' }}</h1>
                    <p class="ui-dim">¿A dónde quieres ir?</p>
                </header>

                <!-- Buscador de destino: el origen se detecta solo, así que lo
                     único que hay que escribir es a dónde se va. -->
                <div class="destination" @click="sheetExpanded = true">
                    <AppIcon name="search" :size="18" />
                    <AddressAutocomplete
                        v-model="destinationQuery"
                        placeholder="Escribe tu destino"
                        @place-selected="chooseDestination"
                        @clear="preparing = false"
                    />
                    <span v-if="preparing" class="mobile-spinner" aria-label="Preparando el recorrido" />
                </div>

                <!-- Rutas guardadas como atajos de un toque. -->
                <div v-if="savedRoutes.length" class="shortcuts">
                    <button
                        v-for="route in savedRoutes.slice(0, 6)"
                        :key="route.id"
                        type="button"
                        class="shortcut"
                        @click="useSavedRoute(route)"
                    >
                        <AppIcon name="pin" :size="15" />
                        <span class="ui-clamp-1">{{ route.alias || route.destination_address }}</span>
                    </button>
                </div>

                <!-- Destinos recientes: volver al mismo lugar es un toque. -->
                <section v-if="recentDestinations.length" class="recents">
                    <h2 class="ui-label">Recientes</h2>
                    <button
                        v-for="place in recentDestinations.slice(0, 4)"
                        :key="place.address"
                        type="button"
                        class="recent"
                        @click="chooseDestination(place)"
                    >
                        <span class="recent__icon"><AppIcon name="clock" :size="16" /></span>
                        <span class="ui-clamp-1">{{ place.address }}</span>
                        <AppIcon name="chevron-right" :size="16" class="recent__arrow" />
                    </button>
                </section>

                <div class="home-actions">
                    <AppButton variant="secondary" icon="calendar" @click="openRideRequest(true)">Programar</AppButton>
                    <AppButton variant="ghost" icon="route" :to="{ name: 'saved-routes' }">Mis rutas</AppButton>
                </div>

                <div class="home-extra">
                    <RouterLink class="ui-row home-extra__row" :to="{ name: 'fleet' }">
                        <span class="home-extra__icon"><AppIcon name="users" :size="18" /></span>
                        <span class="home-extra__copy">
                            <strong>Mi flota de confianza</strong>
                            <small>Pide directo a un conductor que ya conoces</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </RouterLink>
                    <RouterLink class="ui-row home-extra__row" :to="{ name: 'ride-history' }">
                        <span class="home-extra__icon"><AppIcon name="history" :size="18" /></span>
                        <span class="home-extra__copy">
                            <strong>Mis viajes</strong>
                            <small>Historial, calificaciones y comprobantes</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </RouterLink>
                </div>

                <template #action>
                    <AppButton size="lg" block icon="car" @click="openRideRequest(false)">Pedir una carrera</AppButton>
                </template>
            </MapSheet>
        </template>

        <!-- ===================== CONDUCTOR ===================== -->
        <main v-else-if="user.role === 'conductor'" class="mobile-page role-home">
            <header class="role-home__head">
                <p class="mobile-eyebrow">Panel del conductor</p>
                <h1 class="ui-display">Hola{{ firstName ? `, ${firstName}` : '' }}</h1>
            </header>

            <DriverOnlineCard :country="user.country" />

            <RouterLink
                v-if="activeRide"
                class="ui-card live-row"
                :to="{ name: 'active-ride', params: { id: activeRide.id } }"
            >
                <span class="live-row__icon"><AppIcon name="navigation" :size="18" /></span>
                <span class="live-row__copy">
                    <small>Carrera en curso</small>
                    <strong>Continuar el viaje</strong>
                </span>
                <AppIcon name="chevron-right" :size="18" />
            </RouterLink>

            <RouterLink class="ui-card live-row" :to="{ name: 'incoming-rides' }">
                <span class="live-row__icon" :class="{ alert: incomingCount > 0 }">
                    <AppIcon name="bell" :size="18" />
                </span>
                <span class="live-row__copy">
                    <small>Solicitudes</small>
                    <strong>{{ incomingCount > 0 ? `${incomingCount} esperando respuesta` : 'Sin solicitudes ahora' }}</strong>
                </span>
                <AppIcon name="chevron-right" :size="18" />
            </RouterLink>

            <div class="tiles">
                <RouterLink class="tile" :to="{ name: 'driver-stats' }">
                    <AppIcon name="award" :size="20" />
                    <strong>Mis indicadores</strong>
                    <small>Ganancias y medallas</small>
                </RouterLink>
                <RouterLink class="tile" :to="{ name: 'driver-profile' }">
                    <AppIcon name="id-card" :size="20" />
                    <strong>Mi perfil</strong>
                    <small>Vehículo y tarifa</small>
                </RouterLink>
                <RouterLink class="tile" :to="{ name: 'driver-clients' }">
                    <AppIcon name="users" :size="20" />
                    <strong>Mis clientes</strong>
                    <small>Cartera e invitaciones</small>
                </RouterLink>
                <RouterLink class="tile" :to="{ name: 'express-routes' }">
                    <AppIcon name="zap" :size="20" />
                    <strong>Expresos</strong>
                    <small>Rutas fijas</small>
                </RouterLink>
            </div>
        </main>

        <!-- ===================== COOPERATIVA ===================== -->
        <main v-else class="mobile-page role-home">
            <header class="role-home__head">
                <p class="mobile-eyebrow">Panel de cooperativa</p>
                <h1 class="ui-display">Hola{{ firstName ? `, ${firstName}` : '' }}</h1>
                <p class="ui-dim">Gestiona tu cuenta y la red de transporte de tu organización.</p>
            </header>

            <div class="tiles">
                <RouterLink class="tile" :to="{ name: 'profile' }">
                    <AppIcon name="id-card" :size="20" />
                    <strong>Datos de la cuenta</strong>
                    <small>Identidad y seguridad</small>
                </RouterLink>
                <RouterLink class="tile" :to="{ name: 'cooperatives' }">
                    <AppIcon name="building" :size="20" />
                    <strong>Red</strong>
                    <small>Directorio de cooperativas</small>
                </RouterLink>
                <RouterLink class="tile" :to="{ name: 'plan' }">
                    <AppIcon name="crown" :size="20" />
                    <strong>Plan</strong>
                    <small>Beneficios y límites</small>
                </RouterLink>
                <RouterLink class="tile" :to="{ name: 'support' }">
                    <AppIcon name="headset" :size="20" />
                    <strong>Soporte</strong>
                    <small>Ayuda y contacto</small>
                </RouterLink>
            </div>
        </main>
    </MobileShell>

    <!-- Arranque: bloques con la forma de lo que viene, no la palabra
         "Cargando" en una pantalla vacía. -->
    <main v-else-if="checkingSession" class="boot">
        <div class="ui-skeleton boot__map" />
        <div class="boot__sheet">
            <span class="ui-skeleton" style="height: 1.6rem; width: 9rem" />
            <span class="ui-skeleton" style="height: 3.25rem; width: 100%" />
            <span class="ui-skeleton" style="height: 3.375rem; width: 100%" />
        </div>
    </main>
</template>

<style scoped>
/* --- Pasajero: mapa + panel --- */
.map-area { position: relative; flex: 1 1 auto; min-height: 0; }

.live-trip {
    position: absolute;
    z-index: var(--z-map-ui);
    top: .75rem;
    right: .75rem;
    left: .75rem;
    padding: .7rem .85rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-primary-ring);
    border-radius: var(--r-lg);
    background: var(--arka-elevated);
    color: var(--arka-text);
    box-shadow: var(--sh-3);
    text-decoration: none;
}

.live-trip__icon {
    width: 2.1rem;
    height: 2.1rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-sm);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}

.live-trip__copy { min-width: 0; display: grid; }
.live-trip__copy small { color: var(--arka-primary); font-size: var(--fs-micro); font-weight: 800; letter-spacing: .06em; text-transform: uppercase; }
.live-trip__copy strong { font-size: var(--fs-sm); }

.map-fab {
    position: absolute;
    z-index: var(--z-map-ui);
    right: .75rem;
    bottom: .75rem;
    width: 2.9rem;
    height: 2.9rem;
    display: grid;
    place-items: center;
    border: 1px solid var(--arka-border);
    border-radius: 50%;
    background: var(--arka-elevated);
    color: var(--arka-muted);
    box-shadow: var(--sh-2);
}

.home-head { padding: .1rem 0 var(--sp-3); display: grid; gap: .15rem; }

/* El campo de destino es el elemento más grande del panel: es lo que la
   pantalla está pidiendo que hagas. */
.destination {
    min-height: 3.4rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-2);
    padding: 0 .85rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-md);
    background: var(--arka-field);
    color: var(--arka-faint);
}

.destination :deep(.address-autocomplete) { min-width: 0; }
.destination :deep(input) {
    min-height: 3.4rem;
    padding: 0;
    border: 0;
    background: transparent;
    color: var(--arka-text);
    box-shadow: none;
    font-size: var(--fs-body);
}
.destination :deep(.clear-btn) { right: 0; }
/* Las sugerencias salen hacia arriba: hacia abajo quedarían tapadas por el
   borde del panel y por el teclado. */
.destination :deep(.suggestions) {
    top: auto;
    bottom: calc(100% + .5rem);
    max-height: min(17rem, 40dvh);
}

.shortcuts {
    margin-top: var(--sp-3);
    display: flex;
    gap: var(--sp-2);
    overflow-x: auto;
    scrollbar-width: none;
    padding-bottom: .15rem;
}
.shortcuts::-webkit-scrollbar { height: 0; }

.shortcut {
    flex: 0 0 auto;
    max-width: 11rem;
    min-height: 2.3rem;
    padding: 0 .7rem;
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-full);
    background: var(--arka-card-strong);
    color: var(--arka-text);
    font-size: var(--fs-sm);
    font-weight: 650;
}
.shortcut :deep(.app-icon) { color: var(--arka-primary); }

.recents { margin-top: var(--sp-4); display: grid; gap: .1rem; }
.recent {
    width: 100%;
    min-height: 2.9rem;
    padding: .4rem .25rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 0;
    border-radius: var(--r-md);
    background: transparent;
    color: var(--arka-text);
    font-size: var(--fs-sm);
    text-align: left;
}
.recent:active { background: var(--arka-primary-soft); }
.recent__icon {
    width: 1.9rem;
    height: 1.9rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.recent__arrow { color: var(--arka-faint); }

.home-actions { margin-top: var(--sp-3); display: flex; gap: var(--sp-2); }
.home-actions > * { flex: 1 1 0; }

.home-extra { margin-top: var(--sp-3); display: grid; gap: .15rem; border-top: 1px solid var(--arka-border); padding-top: var(--sp-2); }
.home-extra__row { padding-inline: 0; }
.home-extra__icon {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.home-extra__copy { min-width: 0; display: grid; gap: .1rem; }
.home-extra__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.home-extra__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

/* --- Conductor y cooperativa --- */
.role-home { display: grid; gap: var(--sp-3); align-content: start; }
.role-home__head { display: grid; gap: .2rem; padding-bottom: .2rem; }

.live-row {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    color: var(--arka-text);
    text-decoration: none;
}

.live-row__icon {
    width: 2.4rem;
    height: 2.4rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-surface);
    color: var(--arka-muted);
}

.live-row__icon.alert { background: var(--arka-primary-soft); color: var(--arka-primary); }
.live-row__copy { min-width: 0; display: grid; gap: .1rem; }
.live-row__copy small { color: var(--arka-faint); font-size: var(--fs-micro); font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
.live-row__copy strong { font-size: var(--fs-sm); }

.tiles { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sp-2); }

.tile {
    padding: var(--sp-3);
    display: grid;
    gap: .2rem;
    align-content: start;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card);
    color: var(--arka-text);
    text-decoration: none;
    box-shadow: var(--sh-1);
}

.tile :deep(.app-icon) { margin-bottom: .3rem; color: var(--arka-primary); }
.tile strong { font-size: var(--fs-sm); font-weight: 750; }
.tile small { color: var(--arka-muted); font-size: var(--fs-xs); }

/* --- Arranque --- */
.boot { height: 100dvh; display: grid; grid-template-rows: 1fr auto; }
.boot__map { border-radius: 0; }
.boot__sheet {
    padding: var(--sp-4) var(--sp-4) calc(var(--sp-6) + env(safe-area-inset-bottom));
    display: grid;
    gap: var(--sp-3);
    border-radius: var(--r-2xl) var(--r-2xl) 0 0;
    background: var(--arka-card);
}
</style>
