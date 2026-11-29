<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Geolocation } from '@capacitor/geolocation';
import { fetchFleet, searchDrivers } from '../services/fleet';
import { createRideRequest, fetchRideRequestCooperatives } from '../services/rides';
import { fetchDirectory } from '../services/directory';
import { getLastPaymentMethod, rememberPaymentMethod } from '../services/ridePreferences';
import { rememberDestination } from '../services/recentDestinations';
import { getStoredUser } from '../services/auth';
import { formatCurrency } from '../utils/currency';
import { estimatedFareFloor } from '../utils/fare';
import AddressAutocomplete from '../components/AddressAutocomplete.vue';
import MobileShell from '../components/MobileShell.vue';
import MobileMap from '../components/MobileMap.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import MapSheet from '../components/ui/MapSheet.vue';
import { notify, tapFeedback } from '../services/feedback';

// Pedir una carrera. Implementa el flujo de ARKA01_Rediseno_UX_Flujo_Carreras.md:
// destino → conductor → Pedir ahora, en un máximo de tres acciones.
//
// Antes era una página larga con el mapa dentro del scroll, el editor de ruta,
// un <details> de opciones, tres pestañas de proveedor, el pago y el botón al
// fondo: había que recorrerla entera para pedir, y al bajar a elegir el pago el
// mapa ya no se veía.
//
// Ahora el mapa manda y el panel inferior tiene dos estados:
//   1. Ruta — de dónde a dónde (se salta si el destino ya viene del inicio).
//   2. Confirmar — quién lleva, cómo se paga y el botón de pedir.
//
// Lo que casi nadie cambia (pasajeros, equipaje, ida y vuelta, notas, horario)
// vive en la hoja "Opciones del viaje" (§18 y §19 del documento): nunca es un
// paso obligatorio, pero no se perdió ninguna función.
const router = useRouter();
const route = useRoute();

// --- Ruta ------------------------------------------------------------------
// Origen: se detecta solo (§4 del documento) — nada que escribir la mayoría de
// las veces, que es justo el punto de pedir la carrera desde el teléfono.
const locating = ref(true);
const locationError = ref(null);
const origin = ref(null); // { lat, lng }
const originAddress = ref('Tu ubicación actual');

const destinationAddress = ref('');
const destination = ref(null); // { lat, lng, address }
const stops = ref([]);
const editingRoute = ref(true);
const sheetExpanded = ref(true);
const routeInfo = ref(null); // { distanceKm, durationMin } que calculó Google

// --- Opciones del viaje (todas con un valor por defecto usable) ------------
const paymentMethod = ref('efectivo');
const passengerCount = ref(1);
const needsTrunk = ref(false);
const roundTrip = ref(false);
const notes = ref('');
const isScheduled = ref(false);
const scheduledDate = ref('');
const scheduledTime = ref('');
const optionsOpen = ref(false);
const paymentOpen = ref(false);

// --- Quién lleva -----------------------------------------------------------
// `category` es lo único que elige la persona; de ahí se derivan los campos que
// espera el servidor (provider_type / dispatch_pool / driver_user_id).
//   fleet       → mi flota           (dispatch_pool 'fleet')
//   cooperative → una cooperativa    (provider_type 'cooperative')
//   public      → directorio público (dispatch_pool 'public')
//   all         → todos              (dispatch_pool 'both')
const category = ref('fleet');
const fleetId = ref(null);
const fleetMembers = ref([]);
const cooperatives = ref([]);
const publicDrivers = ref([]);
const publicDriversLoading = ref(true);
const fleetLoading = ref(true);

const chosenDriver = ref(null); // { driverUserId, name, ... } o null = la categoría entera
const chosenCooperative = ref(null);

const driverQuery = ref('');
const driverResults = ref(null);
const searchingDrivers = ref(false);

const submitting = ref(false);
const error = ref(null);
const userCountry = ref(null);
const money = (value) => formatCurrency(value, userCountry.value);

const hasRoute = computed(() => Boolean(origin.value && destination.value));
const hasUnresolvedStop = computed(() => stops.value.some((stop) => stop.lat == null || stop.lng == null));
const canConfirmRoute = computed(() => hasRoute.value && !hasUnresolvedStop.value);
const canSubmit = computed(() => Boolean(
    origin.value
    && destination.value
    && !hasUnresolvedStop.value
    && (category.value !== 'cooperative' || chosenCooperative.value)
    && (!isScheduled.value || (scheduledDate.value && scheduledTime.value))
));

// Alto que tapa el panel, para que el mapa encuadre la ruta en la franja que
// queda visible y no por debajo del panel.
const sheetPad = computed(() => (sheetExpanded.value ? 460 : 260));

const etaLabel = computed(() => {
    if (!routeInfo.value) return null;
    return `${routeInfo.value.distanceKm} km · ${routeInfo.value.durationMin} min aprox.`;
});

// --- Categorías de conductor (§6 y §29 del documento) ----------------------
// El orden es fijo: flota → cooperativas → públicos → todos. La flota va
// primero porque es el diferenciador de Arka01, y se muestra como la
// recomendada, no como una opción equivalente a las otras tres.
const availableFleetDrivers = computed(() => fleetMembers.value.filter((member) => member.is_available));
const availablePublicDrivers = computed(() => publicDrivers.value.filter((driver) => driver.is_available !== false));
const cooperativeDriverCount = computed(() => cooperatives.value.reduce((total, item) => total + (item.driver_count ?? 0), 0));

const categories = computed(() => [
    {
        value: 'fleet',
        icon: 'users',
        label: 'Conductores de tu flota',
        hint: 'Personas que ya conoces',
        count: availableFleetDrivers.value.length,
        total: fleetMembers.value.length,
        loading: fleetLoading.value,
        recommended: true,
    },
    ...(cooperatives.value.length ? [{
        value: 'cooperative',
        icon: 'building',
        label: 'Cooperativas',
        hint: 'Organizaciones de transporte cercanas',
        count: cooperatives.value.length,
        total: cooperativeDriverCount.value,
        countLabel: `${cooperatives.value.length} disponible${cooperatives.value.length === 1 ? '' : 's'}`,
    }] : []),
    {
        value: 'public',
        icon: 'user',
        label: 'Conductores públicos',
        hint: 'Perfiles verificados de la red',
        count: availablePublicDrivers.value.length,
        total: publicDrivers.value.length,
        loading: publicDriversLoading.value,
    },
    {
        value: 'all',
        icon: 'map',
        label: 'Todos',
        hint: 'Tu flota y la red pública a la vez',
        count: availableFleetDrivers.value.length + availablePublicDrivers.value.length,
        total: fleetMembers.value.length + publicDrivers.value.length,
    },
]);

// Conductores que se listan debajo de las categorías, según la elegida.
const listedDrivers = computed(() => {
    if (category.value === 'fleet') return fleetMembers.value;
    if (category.value === 'public') return publicDrivers.value.slice(0, 8);
    // "Todos": primero los de la flota (§29: la confianza va delante).
    if (category.value === 'all') return [...fleetMembers.value, ...publicDrivers.value.slice(0, 6)];
    return [];
});

// Aviso de §30: la flota sin nadie disponible no deja a la persona bloqueada —
// se le dice y se le ofrece la siguiente categoría que sí tiene gente.
const fleetEmptyNotice = computed(() => {
    if (fleetLoading.value || availableFleetDrivers.value.length > 0) return null;
    if (cooperatives.value.length) {
        return `Ningún conductor de tu flota está disponible ahora. Hay ${cooperatives.value.length} cooperativa(s) cerca.`;
    }
    if (availablePublicDrivers.value.length) {
        return `Ningún conductor de tu flota está disponible ahora. Hay ${availablePublicDrivers.value.length} conductor(es) públicos cerca.`;
    }
    return 'Ningún conductor de tu flota está disponible ahora. Igual puedes pedir y buscamos al más cercano.';
});

const optionsSummary = computed(() => {
    const parts = [`${passengerCount.value} ${passengerCount.value > 1 ? 'pasajeros' : 'pasajero'}`];
    if (needsTrunk.value) parts.push('con equipaje');
    if (roundTrip.value) parts.push('ida y vuelta');
    if (isScheduled.value) parts.push('programado');
    if (notes.value.trim()) parts.push('con nota');
    return parts.join(' · ');
});

const paymentLabel = computed(() => (paymentMethod.value === 'transferencia' ? 'Transferencia' : 'Efectivo'));

/** Piso de tarifa para un conductor: ver utils/fare.js (siempre "desde"). */
function fareFor(ratePerKm) {
    return estimatedFareFloor(routeInfo.value?.distanceKm, ratePerKm);
}

// Un identificador único por fila, porque "Todos" mezcla dos orígenes de datos
// con formas distintas (la flota trae driver_user_id; el directorio, user_id).
function driverIdOf(driver) {
    return driver.driver_user_id ?? driver.user_id;
}

function isChosen(driver) {
    return chosenDriver.value?.driverUserId === driverIdOf(driver);
}

function numberFromQuery(value) {
    const parsed = Number(Array.isArray(value) ? value[0] : value);
    return Number.isFinite(parsed) ? parsed : null;
}

async function detectLocation() {
    locating.value = true;
    locationError.value = null;
    try {
        const permission = await Geolocation.checkPermissions();
        if (permission.location !== 'granted' && permission.coarseLocation !== 'granted') {
            const requested = await Geolocation.requestPermissions();
            if (requested.location !== 'granted' && requested.coarseLocation !== 'granted') {
                locationError.value = 'Sin permiso de ubicación no podemos detectar tu origen. Actívalo en Ajustes.';
                locating.value = false;
                return;
            }
        }

        const position = await Geolocation.getCurrentPosition({ enableHighAccuracy: true, timeout: 15000 });
        origin.value = { lat: position.coords.latitude, lng: position.coords.longitude };
        originAddress.value = 'Tu ubicación actual';
    } catch {
        locationError.value = 'No se pudo detectar tu ubicación. Revisa el GPS e inténtalo de nuevo.';
    } finally {
        locating.value = false;
    }
}

onMounted(async () => {
    userCountry.value = (await getStoredUser())?.country ?? null;
    // Último método de pago usado (§18): no se vuelve a preguntar cada viaje.
    paymentMethod.value = await getLastPaymentMethod();

    isScheduled.value = route.query.programar === '1';
    const originLat = numberFromQuery(route.query.origin_lat);
    const originLng = numberFromQuery(route.query.origin_lng);
    const destinationLat = numberFromQuery(route.query.destination_lat);
    const destinationLng = numberFromQuery(route.query.destination_lng);

    if (originLat != null && originLng != null) {
        origin.value = { lat: originLat, lng: originLng };
        originAddress.value = String(route.query.origin_address || 'Tu ubicación actual');
        locating.value = false;
    } else {
        detectLocation();
    }

    // Destino que viene del inicio o de una ruta guardada: se salta el paso de
    // la ruta y se abre directo la selección de conductor (§5: después del
    // destino no debe aparecer un formulario).
    if (destinationLat != null && destinationLng != null) {
        destinationAddress.value = String(route.query.destination_address || 'Destino seleccionado');
        destination.value = { lat: destinationLat, lng: destinationLng, address: destinationAddress.value };
        editingRoute.value = false;
    }

    try {
        const data = await fetchFleet();
        fleetId.value = data.fleets[0]?.id ?? null;
        fleetMembers.value = data.fleets[0]?.members ?? [];

        const preselected = sessionStorage.getItem('arka-preselected-driver');
        if (preselected) {
            try {
                const parsed = JSON.parse(preselected);
                chosenDriver.value = {
                    driverUserId: parsed.driver_user_id ?? parsed.user_id,
                    name: parsed.name,
                    ratePerKm: parsed.rate_per_km ?? null,
                };
            } finally {
                sessionStorage.removeItem('arka-preselected-driver');
            }
        }
    } catch {
        // Sin flota disponible todavía no bloquea pedir "a toda la flota" — el
        // servidor la crea sola si hace falta (mismo respaldo que la web, ver
        // RideRequestCreator::resolveFleet()).
    } finally {
        fleetLoading.value = false;
    }

    try {
        cooperatives.value = await fetchRideRequestCooperatives(origin.value?.lat, origin.value?.lng);
    } catch {
        // Sin cooperativas disponibles no bloquea el resto de la pantalla.
    }

    try {
        const directory = await fetchDirectory(1, origin.value);
        publicDrivers.value = directory.drivers ?? [];
    } catch {
        // El despacho público sigue disponible aunque falle el listado.
    } finally {
        publicDriversLoading.value = false;
    }
});

// Si la flota quedó vacía, la categoría recomendada pasa a ser la siguiente que
// sí tiene gente — en vez de dejar seleccionada una lista en blanco (§30).
watch([fleetLoading, publicDriversLoading], () => {
    if (fleetLoading.value || chosenDriver.value) return;
    if (availableFleetDrivers.value.length > 0) return;
    if (cooperatives.value.length) category.value = 'cooperative';
    else if (availablePublicDrivers.value.length) category.value = 'public';
});

function onRouteCalculated(info) {
    routeInfo.value = info;
}

function onDestinationSelected(place) {
    destination.value = { lat: place.lat, lng: place.lng, address: place.address };
}

function onDestinationCleared() {
    destination.value = null;
    routeInfo.value = null;
}

function onOriginSelected(place) {
    originAddress.value = place.address;
    origin.value = { lat: place.lat, lng: place.lng };
    locationError.value = null;
    locating.value = false;
}

function onOriginCleared() {
    origin.value = null;
}

function addStop() {
    if (stops.value.length >= 4) return;
    stops.value.push({ address: '', lat: null, lng: null });
}

function selectStop(index, place) {
    stops.value[index] = { address: place.address, lat: place.lat, lng: place.lng };
}

function clearStop(index) {
    stops.value[index] = { ...stops.value[index], lat: null, lng: null };
}

function removeStop(index) {
    stops.value.splice(index, 1);
}

function swapOriginDestination() {
    if (!origin.value || !destination.value) return;
    const previousOrigin = { ...origin.value };
    const previousOriginAddress = originAddress.value;
    origin.value = { lat: destination.value.lat, lng: destination.value.lng };
    originAddress.value = destination.value.address || destinationAddress.value;
    destination.value = { ...previousOrigin, address: previousOriginAddress };
    destinationAddress.value = previousOriginAddress;
    stops.value.reverse();
    tapFeedback();
}

function confirmRoute() {
    if (!canConfirmRoute.value) {
        const message = hasUnresolvedStop.value
            ? 'Completa cada parada eligiendo una sugerencia.'
            : 'Elige el origen y el destino de la lista de sugerencias.';
        error.value = message;
        notify.error(message);
        return;
    }
    error.value = null;
    editingRoute.value = false;
}

function editRoute() {
    editingRoute.value = true;
    sheetExpanded.value = true;
}

function selectCategory(value) {
    if (category.value === value) return;
    tapFeedback();
    category.value = value;
    chosenDriver.value = null;
    chosenCooperative.value = null;
    driverResults.value = null;
    driverQuery.value = '';
}

function pickDriver(driver) {
    tapFeedback();
    const id = driverIdOf(driver);

    // Volver a tocar el conductor elegido lo deselecciona: así se vuelve a
    // "cualquiera de esta categoría" sin buscar otro botón.
    if (chosenDriver.value?.driverUserId === id) {
        chosenDriver.value = null;
        return;
    }

    chosenDriver.value = {
        driverUserId: id,
        name: driver.name,
        ratePerKm: driver.rate_per_km ?? null,
        avatarUrl: driver.avatar_url ?? null,
    };
    chosenCooperative.value = null;
}

function pickCooperative(cooperative) {
    tapFeedback();
    chosenCooperative.value = chosenCooperative.value?.id === cooperative.id ? null : cooperative;
    chosenDriver.value = null;
}

async function choosePayment(method) {
    paymentMethod.value = method;
    paymentOpen.value = false;
    await rememberPaymentMethod(method);
}

// Búsqueda dentro de la flota mientras se escribe, con debounce y sin botón
// "Buscar" (pedido explícito del usuario) — mismo patrón que AddressAutocomplete.
let debounceTimer = null;
let searchRequestId = 0;

onBeforeUnmount(() => clearTimeout(debounceTimer));

function onDriverQueryInput() {
    clearTimeout(debounceTimer);

    const term = driverQuery.value.trim();
    if (term.length < 2) {
        driverResults.value = null;
        return;
    }

    debounceTimer = setTimeout(runDriverSearch, 300);
}

async function runDriverSearch() {
    if (!fleetId.value) return;

    const requestId = ++searchRequestId;
    searchingDrivers.value = true;

    try {
        const data = await searchDrivers(fleetId.value, driverQuery.value.trim());
        if (requestId !== searchRequestId) return;
        driverResults.value = data;
    } catch (e) {
        if (requestId !== searchRequestId) return;
        error.value = e.message;
    } finally {
        if (requestId === searchRequestId) searchingDrivers.value = false;
    }
}

async function submit() {
    if (!origin.value) {
        error.value = 'Todavía no se detectó tu ubicación de origen.';
        return notify.error(error.value);
    }
    if (!destination.value) {
        error.value = 'Elige un destino de la lista de sugerencias.';
        return notify.error(error.value);
    }
    if (category.value === 'cooperative' && !chosenCooperative.value) {
        error.value = 'Elige una cooperativa de la lista.';
        return notify.error(error.value);
    }

    submitting.value = true;
    error.value = null;

    try {
        const payload = {
            origin_lat: origin.value.lat,
            origin_lng: origin.value.lng,
            origin_address: originAddress.value || null,
            destination_lat: destination.value.lat,
            destination_lng: destination.value.lng,
            destination_address: destination.value.address,
            payment_method: paymentMethod.value,
            passenger_count: passengerCount.value,
            needs_trunk: needsTrunk.value,
            round_trip: roundTrip.value,
            notes: notes.value.trim() || null,
            is_scheduled: isScheduled.value,
            stops: stops.value.map((stop) => ({
                lat: stop.lat,
                lng: stop.lng,
                address: stop.address || null,
            })),
        };

        // Distancia real de la ruta de Google en vez de la línea recta: el
        // servidor ya acepta este campo (RideRequestCreator valida
        // `route_distance_km` y lo usa si es coherente con la haversine), y así
        // el precio sale del recorrido que la persona vio en el mapa. La app
        // móvil no lo estaba enviando, así que cobraba siempre por línea recta.
        if (routeInfo.value?.distanceKm) {
            payload.route_distance_km = routeInfo.value.distanceKm;
        }

        if (category.value === 'cooperative' && chosenCooperative.value) {
            payload.provider_type = 'cooperative';
            payload.cooperative_id = chosenCooperative.value.id;
        } else if (chosenDriver.value) {
            payload.driver_user_id = chosenDriver.value.driverUserId;
        } else {
            // 'both' es el valor que el servidor usa para "flota + red pública"
            // (RideRequestCreator: in:fleet,public,both).
            payload.dispatch_pool = category.value === 'all' ? 'both' : category.value;
        }

        const rideRequest = await createRideRequest(payload);

        // Queda como destino reciente en el inicio, para que el próximo viaje
        // al mismo lugar sea un solo toque (ver services/recentDestinations.js).
        await rememberDestination({
            lat: destination.value.lat,
            lng: destination.value.lng,
            address: destination.value.address,
        });

        router.push({ name: 'ride-status', params: { id: rideRequest.id } });
    } catch (e) {
        error.value = e.message;
        notify.error(e.message);
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <MobileShell
        role="cliente"
        :title="editingRoute ? '¿A dónde vas?' : 'Elige tu conductor'"
        :subtitle="editingRoute ? 'El origen lo tomamos de tu ubicación' : etaLabel || 'Tu flota aparece primero'"
        back
        flush
        hide-nav
    >
        <div class="map-area">
            <MobileMap
                :center="origin"
                :destination="destination"
                :stops="stops"
                :zoom="14"
                :pad-bottom="sheetPad"
                @route="onRouteCalculated"
            />

            <!-- Distancia y tiempo sobre el mapa: antes no había ninguna
                 referencia del tamaño del viaje antes de pedirlo. -->
            <div v-if="etaLabel" class="map-chip">
                <AppIcon name="route" :size="15" />
                <span class="ui-num">{{ etaLabel }}</span>
            </div>
        </div>

        <MapSheet v-model:expanded="sheetExpanded" :peek="editingRoute ? '20rem' : '18rem'" max-height="78dvh">
            <template #default>
                <!-- ============ PASO 1: la ruta ============ -->
                <template v-if="editingRoute">
                    <div class="route-form">
                        <!-- Los puntos y la línea que los une hacen leer los
                             campos como un recorrido, no como tres cajas. -->
                        <div class="route-rail" aria-hidden="true">
                            <span class="dot dot--origin" />
                            <span class="rail" />
                            <template v-for="(stop, index) in stops" :key="`rail-${index}`">
                                <span class="dot dot--stop" />
                                <span class="rail" />
                            </template>
                            <span class="dot dot--destination" />
                        </div>

                        <div class="route-fields">
                            <label class="route-field">
                                <span class="ui-label">Te recogemos en</span>
                                <AddressAutocomplete
                                    v-model="originAddress"
                                    placeholder="Escribe el punto de partida"
                                    @place-selected="onOriginSelected"
                                    @clear="onOriginCleared"
                                />
                                <small v-if="locating" class="route-state">
                                    <span class="mobile-spinner" /> Detectando tu ubicación…
                                </small>
                                <button v-else-if="locationError" type="button" class="route-retry" @click="detectLocation">
                                    <AppIcon name="locate" :size="14" /> {{ locationError }} Reintentar
                                </button>
                            </label>

                            <label v-for="(stop, index) in stops" :key="`stop-${index}`" class="route-field">
                                <span class="ui-label">Parada {{ index + 1 }}</span>
                                <div class="stop-row">
                                    <AddressAutocomplete
                                        v-model="stop.address"
                                        placeholder="Escribe la parada"
                                        @place-selected="selectStop(index, $event)"
                                        @clear="clearStop(index)"
                                    />
                                    <button
                                        type="button"
                                        class="stop-remove"
                                        :aria-label="`Quitar parada ${index + 1}`"
                                        @click="removeStop(index)"
                                    >
                                        <AppIcon name="close" :size="16" />
                                    </button>
                                </div>
                            </label>

                            <label class="route-field">
                                <span class="ui-label">Destino</span>
                                <AddressAutocomplete
                                    v-model="destinationAddress"
                                    placeholder="Escribe tu destino"
                                    @place-selected="onDestinationSelected"
                                    @clear="onDestinationCleared"
                                />
                            </label>
                        </div>
                    </div>

                    <div class="route-tools">
                        <AppButton variant="ghost" size="sm" icon="plus" :disabled="stops.length >= 4" @click="addStop">
                            Agregar parada
                        </AppButton>
                        <AppButton variant="ghost" size="sm" icon="swap" :disabled="!hasRoute" @click="swapOriginDestination">
                            Invertir
                        </AppButton>
                    </div>

                    <p v-if="hasUnresolvedStop" class="mobile-alert">Completa cada parada eligiendo una sugerencia.</p>
                    <p v-else-if="error" class="mobile-alert">{{ error }}</p>
                </template>

                <!-- ============ PASO 2: elegir y confirmar ============ -->
                <template v-else>
                    <!-- Origen y destino quedan visibles hasta enviar la
                         solicitud (§32), y tocarlos vuelve a editar la ruta. -->
                    <button type="button" class="route-summary" @click="editRoute">
                        <span class="route-summary__rail" aria-hidden="true">
                            <i class="dot dot--origin" /><i class="rail" /><i class="dot dot--destination" />
                        </span>
                        <span class="route-summary__text">
                            <strong class="ui-clamp-1">{{ originAddress }}</strong>
                            <small v-if="stops.length" class="ui-clamp-1">
                                {{ stops.length }} parada{{ stops.length > 1 ? 's' : '' }} en el camino
                            </small>
                            <strong class="ui-clamp-1">{{ destination.address }}</strong>
                        </span>
                        <span class="route-summary__edit">Cambiar</span>
                    </button>

                    <!-- Categorías en orden fijo: flota primero y marcada como
                         recomendada (§6, §7 y §29). -->
                    <section class="block">
                        <h2 class="ui-label">¿Con quién quieres viajar?</h2>

                        <button
                            v-for="item in categories"
                            :key="item.value"
                            type="button"
                            class="category"
                            :class="{ active: category === item.value }"
                            @click="selectCategory(item.value)"
                        >
                            <span class="category__icon"><AppIcon :name="item.icon" :size="18" /></span>
                            <span class="category__copy">
                                <strong>
                                    {{ item.label }}
                                    <em v-if="item.recommended" class="category__tag">Recomendado</em>
                                </strong>
                                <small v-if="item.loading">Buscando…</small>
                                <small v-else>
                                    {{ item.countLabel || `${item.count} disponible${item.count === 1 ? '' : 's'}` }}
                                    · {{ item.hint }}
                                </small>
                            </span>
                            <AppIcon :name="category === item.value ? 'check-circle' : 'chevron-right'" :size="18" class="category__state" />
                        </button>

                        <p v-if="category === 'fleet' && fleetEmptyNotice" class="notice">
                            <AppIcon name="info" :size="15" />
                            {{ fleetEmptyNotice }}
                        </p>
                    </section>

                    <!-- Conductores de la categoría elegida. Elegir uno es
                         opcional: sin elección, el servidor busca al más
                         cercano de esa categoría. -->
                    <section class="block">
                        <div class="block__head">
                            <h2 class="ui-label">
                                {{ category === 'cooperative' ? 'Cooperativas cerca' : 'Conductores disponibles' }}
                            </h2>
                            <small class="ui-dim">Opcional</small>
                        </div>

                        <!-- Cooperativas -->
                        <template v-if="category === 'cooperative'">
                            <button
                                v-for="cooperative in cooperatives"
                                :key="cooperative.id"
                                type="button"
                                class="driver"
                                :class="{ active: chosenCooperative?.id === cooperative.id }"
                                @click="pickCooperative(cooperative)"
                            >
                                <AppAvatar :name="cooperative.name" :photo="cooperative.logo_url || ''" :size="40" />
                                <span class="driver__copy">
                                    <strong class="ui-clamp-1">{{ cooperative.name }}</strong>
                                    <small>
                                        {{ cooperative.driver_count }} conductor(es)
                                        <template v-if="cooperative.distance_km != null"> · a {{ cooperative.distance_km }} km</template>
                                    </small>
                                </span>
                                <span class="driver__fare">
                                    <strong v-if="fareFor(cooperative.rate_per_km)" class="ui-num">
                                        desde {{ money(fareFor(cooperative.rate_per_km)) }}
                                    </strong>
                                    <AppIcon v-else :name="chosenCooperative?.id === cooperative.id ? 'check-circle' : 'chevron-right'" :size="18" />
                                </span>
                            </button>
                        </template>

                        <template v-else>
                            <!-- Opción por defecto, ya seleccionada: pedir sin
                                 elegir a nadie en concreto. -->
                            <button
                                type="button"
                                class="driver driver--any"
                                :class="{ active: !chosenDriver }"
                                @click="chosenDriver = null"
                            >
                                <span class="driver__icon"><AppIcon name="locate" :size="18" /></span>
                                <span class="driver__copy">
                                    <strong>El más cercano disponible</strong>
                                    <small>Lo buscamos entre {{ category === 'fleet' ? 'tu flota' : category === 'public' ? 'la red pública' : 'tu flota y la red' }}</small>
                                </span>
                                <AppIcon :name="!chosenDriver ? 'check-circle' : 'chevron-right'" :size="18" />
                            </button>

                            <div v-if="fleetLoading && category !== 'public'" class="loading-rows">
                                <span class="ui-skeleton" style="height: 3.75rem" />
                                <span class="ui-skeleton" style="height: 3.75rem" />
                            </div>

                            <!-- Tarjeta compacta (§33): quién es, si es de
                                 confianza, su calificación, su vehículo y
                                 cuánto cuesta. -->
                            <button
                                v-for="driver in listedDrivers"
                                :key="driverIdOf(driver)"
                                type="button"
                                class="driver"
                                :class="{ active: isChosen(driver) }"
                                @click="pickDriver(driver)"
                            >
                                <AppAvatar :name="driver.name" :photo="driver.avatar_url || ''" :size="40" />
                                <span class="driver__copy">
                                    <strong class="ui-clamp-1">{{ driver.name }}</strong>
                                    <small class="driver__meta">
                                        <span v-if="driver.average_rating" class="driver__rating">
                                            <AppIcon name="star" :size="11" filled /> {{ driver.average_rating }}
                                        </span>
                                        <span v-if="driver.vehicle_type">{{ driver.vehicle_type }}</span>
                                        <span v-if="driver.distance_km != null" class="ui-num">a {{ driver.distance_km }} km</span>
                                        <span v-if="driver.driver_user_id" class="driver__badge">De tu flota</span>
                                    </small>
                                </span>
                                <span class="driver__fare">
                                    <strong v-if="fareFor(driver.rate_per_km)" class="ui-num">
                                        desde {{ money(fareFor(driver.rate_per_km)) }}
                                    </strong>
                                    <small v-if="driver.is_available === false" class="driver__busy">Ocupado</small>
                                </span>
                            </button>

                            <p v-if="!fleetLoading && !listedDrivers.length" class="ui-dim empty-row">
                                No hay conductores para mostrar en esta categoría. Igual puedes pedir y buscamos al más cercano.
                            </p>

                            <!-- Buscar un conductor puntual de la flota por
                                 nombre o código de socio. -->
                            <div v-if="category === 'fleet' || category === 'all'" class="search-row">
                                <AppIcon name="search" :size="17" />
                                <input
                                    v-model="driverQuery"
                                    type="text"
                                    placeholder="Buscar por nombre o código de socio"
                                    @input="onDriverQueryInput"
                                >
                                <span v-if="searchingDrivers" class="mobile-spinner" />
                            </div>

                            <template v-if="driverResults">
                                <p v-if="!driverResults.length" class="ui-dim empty-row">No encontramos conductores con ese nombre.</p>
                                <button
                                    v-for="driver in driverResults"
                                    :key="`found-${driver.user_id}`"
                                    type="button"
                                    class="driver"
                                    :class="{ active: isChosen(driver) }"
                                    @click="pickDriver(driver)"
                                >
                                    <AppAvatar :name="driver.name" :photo="driver.avatar_url || ''" :size="40" />
                                    <span class="driver__copy">
                                        <strong class="ui-clamp-1">{{ driver.name }}</strong>
                                        <small class="driver__meta">
                                            <span v-if="driver.average_rating" class="driver__rating">
                                                <AppIcon name="star" :size="11" filled /> {{ driver.average_rating }}
                                            </span>
                                            <span v-if="driver.member_code">Socio #{{ driver.member_code }}</span>
                                        </small>
                                    </span>
                                    <span class="driver__fare">
                                        <strong v-if="fareFor(driver.rate_per_km)" class="ui-num">
                                            desde {{ money(fareFor(driver.rate_per_km)) }}
                                        </strong>
                                    </span>
                                </button>
                            </template>
                        </template>
                    </section>

                    <!-- Pago y opciones: una fila cada uno, con su valor actual
                         a la vista (§11 y §19). -->
                    <section class="block rows">
                        <button type="button" class="row" @click="paymentOpen = true">
                            <span class="row__icon">
                                <AppIcon :name="paymentMethod === 'transferencia' ? 'transfer' : 'cash'" :size="18" />
                            </span>
                            <span class="row__copy">
                                <strong>Método de pago</strong>
                                <small>{{ paymentLabel }}</small>
                            </span>
                            <AppIcon name="chevron-right" :size="18" />
                        </button>

                        <button type="button" class="row" @click="optionsOpen = true">
                            <span class="row__icon"><AppIcon name="sliders" :size="18" /></span>
                            <span class="row__copy">
                                <strong>Opciones del viaje</strong>
                                <small class="ui-clamp-1">{{ optionsSummary }}</small>
                            </span>
                            <AppIcon name="chevron-right" :size="18" />
                        </button>
                    </section>

                    <p v-if="error" class="mobile-alert">{{ error }}</p>
                </template>
            </template>

            <!-- La acción principal es un hijo directo del panel: un slot con
                 nombre no puede vivir dentro de un <template v-if>. -->
            <template #action>
                <AppButton
                    v-if="editingRoute"
                    size="lg"
                    block
                    :disabled="!canConfirmRoute"
                    icon-right="arrow-right"
                    @click="confirmRoute"
                >
                    Continuar
                </AppButton>
                <template v-else>
                    <!-- Resumen de lo que se va a pedir, pegado al botón: lo
                         último que se lee antes de confirmar. -->
                    <p class="confirm-line">
                        <span class="ui-clamp-1">
                            {{ chosenDriver ? chosenDriver.name : chosenCooperative ? chosenCooperative.name : 'Conductor más cercano' }}
                            · {{ paymentLabel }}
                        </span>
                        <strong v-if="fareFor(chosenDriver?.ratePerKm ?? chosenCooperative?.rate_per_km)" class="ui-num">
                            desde {{ money(fareFor(chosenDriver?.ratePerKm ?? chosenCooperative?.rate_per_km)) }}
                        </strong>
                    </p>
                    <AppButton
                        size="lg"
                        block
                        :loading="submitting"
                        :disabled="!canSubmit || locating"
                        :icon="isScheduled ? 'calendar' : 'car'"
                        @click="submit"
                    >
                        {{ isScheduled ? 'Programar carrera' : 'Pedir ahora' }}
                    </AppButton>
                </template>
            </template>
        </MapSheet>

        <!-- Hoja de método de pago -->
        <AppSheet :open="paymentOpen" eyebrow="Pago" title="¿Cómo vas a pagar?" @close="paymentOpen = false">
            <p class="ui-dim">Lo recordamos para tus próximos viajes.</p>
            <div class="pay-options">
                <button
                    type="button"
                    class="pay"
                    :class="{ active: paymentMethod === 'efectivo' }"
                    @click="choosePayment('efectivo')"
                >
                    <span class="pay__icon"><AppIcon name="cash" :size="20" /></span>
                    <span class="pay__copy">
                        <strong>Efectivo</strong>
                        <small>Le pagas al conductor al terminar</small>
                    </span>
                    <AppIcon v-if="paymentMethod === 'efectivo'" name="check-circle" :size="18" />
                </button>
                <button
                    type="button"
                    class="pay"
                    :class="{ active: paymentMethod === 'transferencia' }"
                    @click="choosePayment('transferencia')"
                >
                    <span class="pay__icon"><AppIcon name="transfer" :size="20" /></span>
                    <span class="pay__copy">
                        <strong>Transferencia</strong>
                        <small>Verás la cuenta durante el viaje</small>
                    </span>
                    <AppIcon v-if="paymentMethod === 'transferencia'" name="check-circle" :size="18" />
                </button>
            </div>
        </AppSheet>

        <!-- Hoja de opciones del viaje -->
        <AppSheet :open="optionsOpen" eyebrow="Detalles" title="Opciones del viaje" @close="optionsOpen = false">
            <div class="options">
                <div class="option">
                    <span class="option__copy">
                        <strong>Pasajeros</strong>
                        <small>Incluyéndote</small>
                    </span>
                    <div class="counter">
                        <button
                            type="button"
                            aria-label="Un pasajero menos"
                            :disabled="passengerCount <= 1"
                            @click="passengerCount = Math.max(1, passengerCount - 1)"
                        >
                            <AppIcon name="minus" :size="16" :stroke="2.4" />
                        </button>
                        <strong class="ui-num">{{ passengerCount }}</strong>
                        <button
                            type="button"
                            aria-label="Un pasajero más"
                            :disabled="passengerCount >= 8"
                            @click="passengerCount = Math.min(8, passengerCount + 1)"
                        >
                            <AppIcon name="plus" :size="16" :stroke="2.4" />
                        </button>
                    </div>
                </div>

                <label class="option">
                    <span class="option__copy">
                        <strong>Necesito cajuela</strong>
                        <small>Para equipaje o bultos</small>
                    </span>
                    <input v-model="needsTrunk" type="checkbox" class="switch">
                </label>

                <label class="option">
                    <span class="option__copy">
                        <strong>Ida y vuelta</strong>
                        <small>El conductor te espera y te regresa</small>
                    </span>
                    <input v-model="roundTrip" type="checkbox" class="switch">
                </label>

                <label class="option">
                    <span class="option__copy">
                        <strong>Programar para después</strong>
                        <small>Elige el día y la hora</small>
                    </span>
                    <input v-model="isScheduled" type="checkbox" class="switch">
                </label>

                <div v-if="isScheduled" class="schedule">
                    <label class="mobile-field">
                        <span>Día</span>
                        <input v-model="scheduledDate" class="mobile-input" type="date">
                    </label>
                    <label class="mobile-field">
                        <span>Hora</span>
                        <input v-model="scheduledTime" class="mobile-input" type="time">
                    </label>
                </div>

                <label class="mobile-field">
                    <span>Nota para el conductor</span>
                    <textarea
                        v-model="notes"
                        class="mobile-input"
                        maxlength="500"
                        rows="3"
                        placeholder="Ej. Llevo una maleta, entra por la puerta lateral"
                    />
                </label>
            </div>

            <template #footer>
                <AppButton size="lg" block @click="optionsOpen = false">Listo</AppButton>
            </template>
        </AppSheet>
    </MobileShell>
</template>

<style scoped>
.map-area { position: relative; flex: 1 1 auto; min-height: 0; }

.map-chip {
    position: absolute;
    z-index: var(--z-map-ui);
    top: .7rem;
    left: 50%;
    transform: translateX(-50%);
    padding: .4rem .75rem;
    display: flex;
    align-items: center;
    gap: .35rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-full);
    background: var(--arka-elevated);
    color: var(--arka-text);
    box-shadow: var(--sh-2);
    font-size: var(--fs-xs);
    font-weight: 700;
    white-space: nowrap;
}
.map-chip :deep(.app-icon) { color: var(--arka-primary); }

/* --- Paso 1: los campos como un recorrido --- */
.route-form { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-3); padding-top: .2rem; }
.route-rail { display: grid; justify-items: center; align-content: start; padding-top: 2.4rem; }
.dot { width: .6rem; height: .6rem; flex: 0 0 auto; border-radius: 50%; background: var(--arka-primary); }
.dot--stop { background: var(--arka-card); border: 2px solid var(--arka-primary); }
.dot--destination { border-radius: .1rem; background: var(--arka-danger); transform: rotate(45deg); }
.rail { width: 2px; height: 3.4rem; background: var(--arka-border-strong); }

.route-fields { min-width: 0; display: grid; gap: var(--sp-3); }
.route-field { min-width: 0; display: grid; gap: .3rem; }
.route-state { display: flex; align-items: center; gap: .4rem; color: var(--arka-muted); font-size: var(--fs-xs); }
.route-retry {
    display: flex;
    align-items: center;
    gap: .35rem;
    border: 0;
    padding: 0;
    background: transparent;
    color: var(--arka-danger);
    font-size: var(--fs-xs);
    text-align: left;
    line-height: 1.4;
}

.stop-row { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: var(--sp-2); }
.stop-remove {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: var(--arka-surface);
    color: var(--arka-muted);
}

.route-tools { margin-top: var(--sp-2); display: flex; gap: var(--sp-2); }

/* --- Paso 2 --- */
.route-summary {
    width: 100%;
    margin-top: .2rem;
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card-strong);
    color: var(--arka-text);
    text-align: left;
}
.route-summary__rail { display: grid; justify-items: center; gap: .2rem; }
.route-summary__rail .rail { height: 1.3rem; }
.route-summary__text { min-width: 0; display: grid; gap: .25rem; }
.route-summary__text strong { font-size: var(--fs-sm); font-weight: 700; }
.route-summary__text small { color: var(--arka-muted); font-size: var(--fs-xs); }
.route-summary__edit { color: var(--arka-primary); font-size: var(--fs-xs); font-weight: 750; }

.block { margin-top: var(--sp-4); display: grid; gap: var(--sp-2); }
.block__head { display: flex; align-items: baseline; justify-content: space-between; gap: var(--sp-3); }
.block__head small { font-size: var(--fs-xs); }

/* Categorías de conductor: la recomendada se distingue con una etiqueta, no
   solo por estar primera. */
.category {
    width: 100%;
    min-height: 3.6rem;
    padding: .6rem .7rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1.5px solid var(--arka-border);
    border-radius: var(--r-md);
    background: var(--arka-card);
    color: var(--arka-text);
    text-align: left;
    transition: border-color var(--t-fast) linear, background var(--t-fast) linear;
}
.category.active { border-color: var(--arka-primary); background: var(--arka-primary-soft); }
.category__icon {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-sm);
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.category.active .category__icon { background: var(--arka-primary); color: var(--arka-on-primary); }
.category__copy { min-width: 0; display: grid; gap: .1rem; }
.category__copy strong { display: flex; align-items: center; gap: .4rem; font-size: var(--fs-sm); font-weight: 700; }
.category__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.category__tag {
    padding: .1rem .35rem;
    border-radius: var(--r-sm);
    background: var(--arka-primary);
    color: var(--arka-on-primary);
    font-size: var(--fs-micro);
    font-style: normal;
    font-weight: 800;
    letter-spacing: .02em;
    text-transform: uppercase;
}
.category__state { color: var(--arka-faint); }
.category.active .category__state { color: var(--arka-primary); }

.notice {
    margin: 0;
    padding: .6rem .7rem;
    display: flex;
    align-items: flex-start;
    gap: .4rem;
    border-radius: var(--r-md);
    background: var(--arka-warning-soft);
    color: var(--arka-text);
    font-size: var(--fs-xs);
    line-height: 1.45;
}
.notice :deep(.app-icon) { margin-top: .1rem; color: var(--arka-warning); }

/* Tarjeta de conductor: foto, nombre, calificación, vehículo y tarifa. */
.driver {
    width: 100%;
    min-height: 3.75rem;
    padding: .55rem .7rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1.5px solid var(--arka-border);
    border-radius: var(--r-md);
    background: var(--arka-card);
    color: var(--arka-text);
    text-align: left;
    transition: border-color var(--t-fast) linear, background var(--t-fast) linear;
}
.driver.active { border-color: var(--arka-primary); background: var(--arka-primary-soft); }
.driver--any { border-style: dashed; }
.driver__icon {
    width: 2.5rem;
    height: 2.5rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.driver.active .driver__icon { background: var(--arka-primary); color: var(--arka-on-primary); }
.driver__copy { min-width: 0; display: grid; gap: .15rem; }
.driver__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.driver__meta { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; color: var(--arka-muted); font-size: var(--fs-xs); }
.driver__rating { display: inline-flex; align-items: center; gap: .15rem; color: var(--arka-warning); font-weight: 700; }
.driver__badge {
    padding: .05rem .3rem;
    border-radius: var(--r-sm);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
    font-size: var(--fs-micro);
    font-weight: 750;
}
.driver__fare { display: grid; justify-items: end; gap: .1rem; color: var(--arka-faint); }
.driver__fare strong { color: var(--arka-primary); font-size: var(--fs-xs); font-weight: 800; white-space: nowrap; }
.driver__busy { color: var(--arka-muted); font-size: var(--fs-micro); }

.loading-rows { display: grid; gap: var(--sp-2); }
.empty-row { margin: 0; padding: .2rem 0 .4rem; }

.search-row {
    min-height: 3rem;
    padding: 0 .75rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-2);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-md);
    background: var(--arka-field);
    color: var(--arka-faint);
}
.search-row input { min-width: 0; border: 0; background: transparent; outline: none; color: var(--arka-text); font-size: var(--fs-sm); }

.rows { gap: .1rem; }
.row {
    width: 100%;
    min-height: 3.5rem;
    padding: .55rem .7rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 0;
    border-radius: var(--r-md);
    background: var(--arka-card-strong);
    color: var(--arka-text);
    text-align: left;
}
.row__icon {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-sm);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.row__copy { min-width: 0; display: grid; gap: .1rem; }
.row__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.row__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

/* Línea de resumen sobre el botón de pedir */
.confirm-line {
    margin: 0 0 .1rem;
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--sp-3);
    color: var(--arka-muted);
    font-size: var(--fs-xs);
}
.confirm-line strong { color: var(--arka-primary); font-size: var(--fs-sm); white-space: nowrap; }

/* --- Hojas --- */
.pay-options { display: grid; gap: var(--sp-2); }
.pay {
    width: 100%;
    min-height: 4rem;
    padding: .7rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1.5px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card);
    color: var(--arka-text);
    text-align: left;
}
.pay.active { border-color: var(--arka-primary); background: var(--arka-primary-soft); }
.pay__icon {
    width: 2.5rem;
    height: 2.5rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.pay.active .pay__icon { background: var(--arka-primary); color: var(--arka-on-primary); }
.pay__copy { min-width: 0; display: grid; gap: .1rem; }
.pay__copy strong { font-size: var(--fs-body); font-weight: 750; }
.pay__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.pay :deep(.app-icon:last-child) { color: var(--arka-primary); }

.options { display: grid; gap: .1rem; }
.option {
    min-height: 3.5rem;
    padding: var(--sp-2) 0;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border-bottom: 1px solid var(--arka-border);
}
.option:last-of-type { border-bottom: 0; }
.option__copy { min-width: 0; display: grid; gap: .1rem; }
.option__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.option__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

/* Interruptor nativo restilizado: el checkbox cuadrado por defecto se lee como
   "formulario web", y acá conviven cuatro seguidos. */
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

.counter { display: flex; align-items: center; gap: .2rem; }
.counter button {
    width: 2.4rem;
    height: 2.4rem;
    display: grid;
    place-items: center;
    border: 1px solid var(--arka-border);
    border-radius: 50%;
    background: var(--arka-card);
    color: var(--arka-text);
}
.counter button:disabled { opacity: .4; }
.counter strong { min-width: 2rem; text-align: center; font-size: var(--fs-body); }

.schedule { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sp-2); padding-bottom: var(--sp-3); }
</style>
