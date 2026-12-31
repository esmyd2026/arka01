<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { loadGooglePlaces } from '@/Utils/googleMaps';

// Input de dirección con sugerencias de Google Places (decisión explícita del
// usuario: Google se usa SOLO acá, para autocompletar — el mapa y el trazado
// de ruta siguen siendo Leaflet + OSRM, gratis, ver Components/FleetMap.vue).
// Sin VITE_GOOGLE_MAPS_API_KEY configurada, se comporta como un campo de
// texto libre normal, sin sugerencias (no rompe nada).
const props = defineProps({
    modelValue: { type: String, default: '' },
    placeholder: { type: String, default: '' },
    id: { type: String, default: null },
    // Centro para preferir resultados cercanos (ej. la ciudad elegida en el
    // formulario de carrera) — solo una preferencia, no restringe el resto.
    cityBias: { type: Object, default: null },
    // Pedido explícito del usuario ("guardá las que ya ha realizado para que
    // aparezcan como favoritas"): direcciones que este cliente ya usó antes —
    // [{ address, lat, lng, sector_id }]. Aparecen al enfocar el campo VACÍO,
    // antes de escribir nada (mismo criterio que "lugares recientes" de
    // cualquier app de viajes), y no gastan cuota de Google porque no
    // disparan ninguna búsqueda — ya se sabe lat/lng de antes.
    favorites: { type: Array, default: () => [] },
    // Pedido explícito del usuario (bosquejo de referencia): la tarjeta de
    // búsqueda de Inicio (Dashboard.vue) flota sobre el mapa con un fondo
    // blanco cálido, mientras el resto de la app sigue oscura — este
    // componente se reutiliza en las dos, así que en vez de duplicarlo
    // entero solo cambia de paleta con esta prop, sin tocar su lógica.
    light: { type: Boolean, default: false },
    // Rediseño puramente visual del buscador de Inicio (pedido explícito del
    // usuario: "no quiero que parezca un mapa de Google con un formulario
    // debajo"). Variante propia en vez de tocar `light` de arriba porque
    // `light` ya se reutiliza tal cual en Ride/Request.vue (origen, destino,
    // paradas) — cambiarla ahí habría corrido ese rediseño a una pantalla
    // que no lo pidió. `flat` implica el mismo comportamiento de `light`
    // (lupa fija a la izquierda, dropdown claro) con su propia paleta.
    flat: { type: Boolean, default: false },
});

// `focus` es nuevo (pedido explícito del usuario: la card compacta de
// Inicio revela Recientes recién cuando el cliente toca el buscador) — no
// reemplaza ni cambia el manejo interno de foco de este componente (abrir
// favoritos/sugerencias), solo le avisa al padre que puede reaccionar visualmente.
const emit = defineEmits(['update:modelValue', 'place-selected', 'clear', 'selection-loading', 'focus']);

// Región de búsqueda de Google Places (pedido explícito del usuario: "arka01
// debe funcionar en cualquier país") — antes 'ec' fijo acá, ahora sale del
// país del usuario logueado (o el predeterminado del sistema sin sesión),
// compartido por HandleInertiaRequests::share() en TODA página Inertia, así
// que no hace falta que cada pantalla que usa este componente se lo pase a
// mano. Ver App\Models\Country::publicPayload().
const geocodingRegionCode = computed(() => usePage().props.auth?.country?.geocoding_region_code ?? 'ec');

let placesLib = null;
let placesLoading = null;
let sessionToken = null;
let debounceTimer = null;
let suggestionRequest = 0;

// Pedido explícito del usuario: pegar una coordenada o un link de Google Maps
// directamente en el campo (en vez de buscar el lugar por nombre) y que fije
// la ubicación exacta igual que si se hubiera elegido una sugerencia — útil
// para direcciones que Google Places no encuentra bien (urbanizaciones,
// recintos) pero que el cliente ya tiene como link compartido desde Maps.
// Cubre los tres formatos que de verdad comparte la gente:
// 1. "lat,lng" suelto (lo que se copia al mantener presionado un pin en Maps).
// 2. "...maps?q=lat,lng..." (compartir "Ubicación" desde la app de Maps).
// 3. "...maps/@lat,lng,15z..." (la URL que queda en la barra al mover el mapa).
function extractCoordinatesFromText(text) {
    const value = text.trim();
    const bare = value.match(/^(-?\d{1,3}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)$/);
    const queryParam = value.match(/[?&]q=(-?\d{1,3}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)/);
    const atSign = value.match(/@(-?\d{1,3}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)/);
    const match = bare ?? queryParam ?? atSign;
    if (!match) return null;

    const lat = Number(match[1]);
    const lng = Number(match[2]);
    if (Number.isNaN(lat) || Number.isNaN(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) return null;

    return { lat, lng };
}

// Bug real reportado por el usuario (lista de sugerencias con datos válidos
// en la respuesta de Google, pero "Unhandled error during execution of
// render function" al pintarla): un ref() común envuelve su contenido en un
// Proxy reactivo de Vue — los objetos que devuelve el SDK de Google
// (AutocompleteSuggestion/PlacePrediction) dependen de estado interno
// atado a su identidad real, y ese Proxy se la cambia, rompiendo sus
// getters. shallowRef() reacciona igual (reemplazamos la lista entera, nunca
// mutamos un elemento suelto) pero deja el contenido tal cual, sin envolver.
const suggestions = shallowRef([]);
const open = ref(false);
const loading = ref(false);
const inputRef = ref(null);
const mobileDropdownStyle = ref({});

// En pantallas angostas el teclado puede dejar apenas unos píxeles debajo
// del campo. La bandeja se posiciona dentro del visual viewport real: debajo
// si cabe y, si no, arriba del input. Así nunca queda escondida por el teclado.
function positionMobileDropdown() {
    if (typeof window === 'undefined' || window.innerWidth >= 640 || !inputRef.value) return;

    const viewport = window.visualViewport;
    const viewportTop = viewport?.offsetTop ?? 0;
    const viewportHeight = viewport?.height ?? window.innerHeight;
    const viewportBottom = viewportTop + viewportHeight;
    const rect = inputRef.value.getBoundingClientRect();
    const gap = 6;
    const edge = 10;
    const desiredHeight = 224;
    const minimumUsefulHeight = 112;
    const availableBelow = viewportBottom - rect.bottom - gap - edge;
    const availableAbove = rect.top - viewportTop - gap - edge;
    const width = Math.min(rect.width, window.innerWidth - edge * 2);
    const left = Math.max(edge, Math.min(rect.left, window.innerWidth - width - edge));

    if (availableBelow >= minimumUsefulHeight) {
        mobileDropdownStyle.value = {
            left: `${left}px`,
            top: `${rect.bottom + gap}px`,
            width: `${width}px`,
            maxHeight: `${Math.min(desiredHeight, availableBelow)}px`,
        };
        return;
    }

    const height = Math.max(88, Math.min(desiredHeight, availableAbove));
    mobileDropdownStyle.value = {
        left: `${left}px`,
        top: `${Math.max(viewportTop + edge, rect.top - gap - height)}px`,
        width: `${width}px`,
        maxHeight: `${height}px`,
    };
}

function refreshMobileDropdownPosition() {
    if (!open.value) return;
    nextTick(positionMobileDropdown);
}

onMounted(() => {
    window.addEventListener('resize', refreshMobileDropdownPosition);
    window.visualViewport?.addEventListener('resize', refreshMobileDropdownPosition);
    window.visualViewport?.addEventListener('scroll', refreshMobileDropdownPosition);
});

// No descargar Google Maps al abrir una pantalla. En móvil es uno de los
// recursos externos más pesados y muchas personas ni siquiera tocarán este
// campo. Se carga una sola vez, recién al enfocarlo o empezar a escribir.
function ensurePlacesLoaded() {
    if (placesLib) return Promise.resolve(placesLib);
    if (!placesLoading) {
        placesLoading = loadGooglePlaces().then((lib) => {
            placesLib = lib;
            return lib;
        });
    }
    return placesLoading;
}

function newSessionToken() {
    if (!placesLib) return null;
    sessionToken = new placesLib.AutocompleteSessionToken();
    return sessionToken;
}

function onInput(event) {
    const value = event.target.value;
    emit('update:modelValue', value);

    clearTimeout(debounceTimer);

    if (!value.trim()) {
        // Campo vaciado de nuevo: volver a ofrecer los favoritos en vez de
        // dejar el dropdown cerrado sin más.
        suggestions.value = [];
        open.value = props.favorites.length > 0;
        return;
    }

    // Coordenada o link de Google Maps pegado: fija la ubicación de una,
    // sin pasar por Places (no hay nada que "autocompletar" acá, el punto ya
    // viene exacto).
    const coordinates = extractCoordinatesFromText(value);
    if (coordinates) {
        suggestions.value = [];
        open.value = false;
        const address = `Ubicación (${coordinates.lat.toFixed(6)}, ${coordinates.lng.toFixed(6)})`;
        emit('update:modelValue', address);
        emit('place-selected', { lat: coordinates.lat, lng: coordinates.lng, address });
        return;
    }

    if (value.trim().length < 3) {
        suggestions.value = [];
        open.value = false;
        return;
    }

    debounceTimer = setTimeout(async () => {
        await ensurePlacesLoaded();
        fetchSuggestions(value);
    }, 300);
}

const showFavorites = computed(() => open.value && !props.modelValue?.trim() && props.favorites.length > 0);
const showSuggestions = computed(() => open.value && !showFavorites.value && suggestions.value.length > 0);

watch([open, suggestions, showFavorites], refreshMobileDropdownPosition);

function selectFavorite(place) {
    emit('update:modelValue', place.address);
    // sectorId solo viene en favoritos (ya se sabía de cuando se usó antes) —
    // una sugerencia de Google en vivo no tiene forma de saber el sector.
    // branchId viaja solo cuando el favorito es una sucursal declarada (ver
    // Business/Deliveries/Index.vue), para que el padre pueda fijar
    // business_branch_id igual que si se hubiera elegido del selector.
    emit('place-selected', {
        lat: place.lat,
        lng: place.lng,
        address: place.address,
        sectorId: place.sector_id ?? null,
        branchId: place.type === 'branch' ? place.id : null,
    });
    open.value = false;
}

async function fetchSuggestions(text) {
    // Bug real reportado: con la key mal configurada del lado de Google
    // Cloud (falta habilitar "Places API (New)" o la facturación), esta
    // clase puede faltar aunque la librería haya cargado — llamarla igual
    // tira un error dentro del propio SDK de Google que no se puede atrapar
    // desde acá. Mejor no intentarlo — mismo comportamiento que sin key.
    if (!placesLib?.AutocompleteSuggestion) return;

    const requestId = ++suggestionRequest;
    loading.value = true;

    try {
        const request = {
            input: text,
            sessionToken: sessionToken ?? newSessionToken(),
            includedRegionCodes: [geocodingRegionCode.value],
        };

        // Preferir resultados cerca de la ciudad elegida, sin restringir el
        // resto del país (alguien puede escribir una referencia de otra ciudad).
        if (props.cityBias?.lat != null) {
            request.locationBias = {
                center: { lat: props.cityBias.lat, lng: props.cityBias.lng },
                radius: 30000,
            };
        }

        const { suggestions: results } = await placesLib.AutocompleteSuggestion.fetchAutocompleteSuggestions(request);
        // Una respuesta vieja no debe reemplazar la búsqueda más reciente.
        if (requestId !== suggestionRequest) return;
        suggestions.value = results ?? [];
        open.value = suggestions.value.length > 0;
    } catch (error) {
        // Si la API falla (key inválida, cuota, red), no rompemos el
        // formulario — el campo sigue funcionando como texto libre. Pedido
        // explícito del usuario ("coloca log también"): sin este log, un
        // error acá quedaba completamente invisible (el pedido a Google
        // podía llegar a verse "exitoso" en Network y sin embargo esto
        // fallar después, al armar los objetos de sugerencia).
        console.warn('Arka01: Google Places respondió pero no se pudieron armar las sugerencias.', error);
        if (requestId !== suggestionRequest) return;
        suggestions.value = [];
        open.value = false;
    } finally {
        if (requestId === suggestionRequest) loading.value = false;
    }
}

// Pedido explícito del usuario: que la dirección sea más descriptiva para
// el motorizado — "si va a Mapasingue, que diga Mapasingue" — en vez de
// solo la dirección cruda de Google (que a veces viene vacía o poco clara).
// `addressComponents` viene en la MISMA respuesta de fetchFields(), sin
// costo ni llamada extra — se busca el componente más parecido a un
// sector/barrio, de más a menos específico. Cuando Google no lo tenga
// mapeado (pasa seguido en Ecuador) queda null y lo completa después un
// job en segundo plano vía OpenStreetMap — ver App\Jobs\ResolveDeliverySector.
const SECTOR_COMPONENT_TYPES = ['sublocality_level_1', 'sublocality', 'neighborhood', 'sublocality_level_2'];

function extractSector(addressComponents) {
    for (const type of SECTOR_COMPONENT_TYPES) {
        const match = addressComponents?.find((component) => component.types.includes(type));
        if (match) return match.longText;
    }
    return null;
}

// Bug real reportado ("el precio se queda pegado en un valor anterior"):
// fetchFields() es asíncrono — si el cliente toca una sugerencia y, antes de
// que resuelva, toca otra (o la misma dos veces seguidas), la que resuelve
// último "gana" sin importar cuál se tocó último de verdad, pudiendo dejar
// lat/lng de una sugerencia vieja. Un token de selección descarta cualquier
// resultado que ya no sea el más reciente.
let selectionToken = 0;

async function selectSuggestion(suggestion) {
    const myToken = ++selectionToken;
    // Cierra ya mismo, no al final: evita poder tocar una segunda sugerencia
    // mientras la primera todavía está resolviendo sus coordenadas.
    open.value = false;
    // La ficha detallada (coordenadas + dirección formal) puede tardar unos
    // segundos aunque la sugerencia ya se haya mostrado. El padre necesita
    // conocer este estado para no dejar la pantalla aparentemente congelada.
    emit('selection-loading', true);

    try {
        const place = suggestion.placePrediction.toPlace();
        await place.fetchFields({ fields: ['location', 'formattedAddress', 'addressComponents'] });
        if (myToken !== selectionToken) return;

        emit('update:modelValue', place.formattedAddress ?? suggestion.placePrediction.text.text);
        emit('place-selected', {
            lat: place.location.lat(),
            lng: place.location.lng(),
            address: place.formattedAddress ?? suggestion.placePrediction.text.text,
            sector: extractSector(place.addressComponents),
        });
    } catch {
        // Se pudo listar la sugerencia pero no resolver sus coordenadas — se
        // deja el texto nomás, el cliente puede marcar el punto en el mapa.
        if (myToken !== selectionToken) return;
        emit('update:modelValue', suggestion.placePrediction.text.text);
    } finally {
        // Una selección anterior nunca debe apagar el loading de una más
        // reciente que todavía se esté resolviendo.
        if (myToken === selectionToken) emit('selection-loading', false);
    }

    if (myToken !== selectionToken) return;
    suggestions.value = [];
    // Nueva sesión para la próxima búsqueda (así se factura como una sola
    // sesión de autocompletado + selección, no una por cada tecla).
    sessionToken = null;
}

// Botón "X" (pedido explícito del usuario): antes había que borrar el texto
// a mano, y encima eso NO limpiaba lat/lng/sector ya elegidos — quien
// escuchaba este componente (Ride/Request.vue) seguía calculando el precio
// sobre el punto viejo aunque el campo se viera vacío. El evento `clear` le
// avisa al padre que también tiene que soltar esos datos, no solo el texto.
function clearField() {
    emit('update:modelValue', '');
    emit('clear');
    suggestions.value = [];
    open.value = false;
    sessionToken = null;
}

function close() {
    open.value = false;
}

onBeforeUnmount(() => {
    clearTimeout(debounceTimer);
    window.removeEventListener('resize', refreshMobileDropdownPosition);
    window.visualViewport?.removeEventListener('resize', refreshMobileDropdownPosition);
    window.visualViewport?.removeEventListener('scroll', refreshMobileDropdownPosition);
});
</script>

<template>
    <div class="relative">
        <input
            ref="inputRef"
            :id="id"
            type="text"
            :value="modelValue"
            :placeholder="placeholder"
            class="relative z-[1501] w-full focus:ring-arka-primary"
            :class="
                flat
                    ? 'min-h-[52px] rounded-[15px] ps-11 pe-10 border border-transparent bg-[#F5F7F6] text-arka-ink placeholder:text-[#8D9793] transition-colors duration-200 focus:border-arka-primary/40 focus:bg-white'
                    : light
                        ? 'min-h-12 rounded-full ps-11 pe-10 border border-arka-ink/[0.06] bg-white text-arka-ink placeholder:text-arka-ink/40 shadow-[0_8px_24px_rgba(15,23,42,0.06)] focus:border-arka-primary focus:shadow-[0_10px_28px_rgba(52,211,153,0.12)]'
                        : 'rounded-arka pe-9 border-arka-border bg-transparent text-arka-text focus:border-arka-primary'
            "
            autocomplete="off"
            @input="onInput"
            @keydown.escape="close"
            @focus="() => { ensurePlacesLoaded(); open = !modelValue?.trim() ? favorites.length > 0 : suggestions.length > 0; refreshMobileDropdownPosition(); emit('focus'); }"
        />

        <!-- Ícono de lupa: pedido explícito del usuario, con imagen de
             referencia — en la variante clara vive SIEMPRE a la izquierda,
             como cualquier barra de búsqueda (no se esconde al escribir, ese
             es el trabajo del botón de limpiar a la derecha). En la
             variante oscura se mantiene el comportamiento de siempre
             (a la derecha, solo mientras el campo está vacío), sin tocar
             ninguna otra pantalla que ya la usa así. -->
        <span
            v-if="light || flat || !modelValue?.trim()"
            class="pointer-events-none absolute inset-y-0 z-[1502] flex items-center"
            :class="flat ? 'left-0 ps-4 text-[#737D79]' : light ? 'left-0 ps-4 text-arka-ink/40' : 'right-0 px-3 text-arka-text-muted'"
        >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="7" stroke-linecap="round" stroke-linejoin="round" />
                <path stroke-linecap="round" stroke-linejoin="round" d="m20 20-3.5-3.5" />
            </svg>
        </span>

        <!-- Limpiar el campo (pedido explícito del usuario): borra el texto Y
             lo que ya se había elegido (lat/lng/sector), no solo lo visible. -->
        <button
            v-if="modelValue?.trim()"
            type="button"
            class="absolute inset-y-0 right-0 z-[1502] flex items-center px-2.5"
            :class="flat ? 'text-[#737D79] hover:text-arka-ink/70' : light ? 'text-arka-ink/40 hover:text-arka-ink/70' : 'text-arka-text-muted hover:text-arka-text'"
            aria-label="Limpiar"
            tabindex="-1"
            @click="clearField"
        >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 6l12 12M18 6 6 18" />
            </svg>
        </button>

        <!-- Bug reportado por el usuario: el mapa de Leaflet (Components/FleetMap.vue,
             más abajo en la pantalla) trae sus propios controles internos con
             z-index hasta 1000 (.leaflet-control) — con el z-40/z-50 de acá,
             el mapa terminaba tapando el desplegable. Subido bien por encima
             de eso para que gane siempre, sin importar qué mapa haya debajo. -->
        <div v-if="open" class="fixed inset-0 z-[1400]" @click="close" />

        <!-- Lugares ya usados antes (pedido explícito del usuario) — solo
             antes de escribir nada, como "lugares recientes". -->
        <!-- Bug real reportado por el usuario ("se ven las cosas como encima de
             otras y no se nota muy bien"): sin línea divisoria entre ítems, una
             dirección larga que ocupa 2 líneas quedaba pegada a la siguiente, sin
             ningún espacio que marque dónde termina una y empieza otra. -->
        <ul
            v-if="showFavorites"
            class="absolute z-[1500] mt-1 hidden w-full max-h-56 overflow-y-auto rounded-arka border shadow-lg py-1 divide-y sm:block"
            :class="light || flat ? 'border-arka-ink/10 bg-white divide-arka-ink/10' : 'border-arka-border bg-arka-card divide-arka-border'"
        >
            <li v-for="place in favorites" :key="place.address">
                <button
                    type="button"
                    class="w-full px-3 py-2.5 text-start text-sm flex items-start gap-2"
                    :class="light || flat ? 'text-arka-ink hover:bg-arka-cream' : 'text-arka-text hover:bg-arka-base'"
                    @click="selectFavorite(place)"
                >
                    <span class="text-arka-primary-bright shrink-0">{{ place.type === 'branch' ? '🏢' : '★' }}</span>
                    <span class="line-clamp-2 leading-snug">
                        <span v-if="place.type === 'branch'" class="font-semibold">{{ place.name }} — </span>{{ place.address }}
                    </span>
                </button>
            </li>
        </ul>

        <ul
            v-else-if="showSuggestions"
            class="absolute z-[1500] mt-1 hidden w-full max-h-56 overflow-y-auto rounded-arka border shadow-lg py-1 divide-y sm:block"
            :class="light || flat ? 'border-arka-ink/10 bg-white divide-arka-ink/10' : 'border-arka-border bg-arka-card divide-arka-border'"
        >
            <li v-for="suggestion in suggestions" :key="suggestion.placePrediction.placeId">
                <button
                    type="button"
                    class="w-full px-3 py-2.5 text-start text-sm"
                    :class="light || flat ? 'text-arka-ink hover:bg-arka-cream' : 'text-arka-text hover:bg-arka-base'"
                    @click="selectSuggestion(suggestion)"
                >
                    <span class="line-clamp-2 leading-snug">{{ suggestion.placePrediction.text.text }}</span>
                </button>
            </li>
        </ul>

        <!-- En móvil se teletransporta al body para que ningún contenedor con
             overflow/transform la recorte y se mantiene dentro del espacio
             visible que deja el teclado. -->
        <Teleport to="body">
            <ul
                v-if="showFavorites"
                class="fixed z-[1600] overflow-y-auto overscroll-contain rounded-2xl border border-arka-ink/10 bg-white py-1 shadow-2xl sm:hidden"
                :style="mobileDropdownStyle"
            >
                <li class="sticky top-0 border-b border-arka-ink/10 bg-white px-3 py-2 text-[10px] font-bold uppercase tracking-[0.14em] text-arka-ink/45">Lugares recientes</li>
                <li v-for="place in favorites" :key="place.address">
                    <button type="button" class="flex w-full items-center gap-2 px-3 py-3 text-start text-sm text-arka-ink active:bg-arka-cream" @click="selectFavorite(place)">
                        <span class="shrink-0 text-arka-primary">{{ place.type === 'branch' ? '🏢' : '★' }}</span>
                        <span class="line-clamp-2">
                            <span v-if="place.type === 'branch'" class="font-semibold">{{ place.name }} — </span>{{ place.address }}
                        </span>
                    </button>
                </li>
            </ul>

            <ul
                v-else-if="showSuggestions"
                class="fixed z-[1600] overflow-y-auto overscroll-contain rounded-2xl border border-arka-ink/10 bg-white py-1 shadow-2xl sm:hidden"
                :style="mobileDropdownStyle"
            >
                <li class="sticky top-0 border-b border-arka-ink/10 bg-white px-3 py-2 text-[10px] font-bold uppercase tracking-[0.14em] text-arka-ink/45">Direcciones encontradas</li>
                <li v-for="suggestion in suggestions" :key="suggestion.placePrediction.placeId">
                    <button type="button" class="flex w-full items-start gap-2.5 px-3 py-3 text-start text-sm text-arka-ink active:bg-arka-cream" @click="selectSuggestion(suggestion)">
                        <svg class="mt-0.5 h-4 w-4 shrink-0 text-arka-primary" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg>
                        <span class="line-clamp-2 leading-snug">{{ suggestion.placePrediction.text.text }}</span>
                    </button>
                </li>
            </ul>
        </Teleport>
    </div>
</template>
