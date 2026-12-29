<script setup>
import { computed, nextTick, ref, shallowRef, onBeforeUnmount, onMounted } from 'vue';
import { loadGooglePlaces } from '../utils/googleMaps';
import AppIcon from './ui/AppIcon.vue';
import { getStoredUser } from '../services/auth';

// Versión móvil de resources/js/Components/AddressAutocomplete.vue: misma
// lógica de Google Places (sesión de autocompletado, debounce, token de
// selección contra respuestas fuera de orden), sin las clases de Tailwind
// del resto de la web — este proyecto móvil todavía no usa Tailwind.
const props = defineProps({
    modelValue: { type: String, default: '' },
    placeholder: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'place-selected', 'clear']);

let placesLib = null;
let placesLoading = null;
let sessionToken = null;
let debounceTimer = null;
let suggestionRequest = 0;
let selectionToken = 0;

const suggestions = shallowRef([]);
const open = ref(false);
const inputEl = ref(null);
const suggestionBox = ref({});

// El buscador vive dentro de una hoja con scroll. Un dropdown absoluto queda
// recortado por esa hoja y, en algunas pantallas, termina apareciendo arriba
// del campo. Lo posicionamos en coordenadas de viewport para que siga al
// input y sólo suba cuando no queda espacio debajo.
const suggestionStyle = computed(() => suggestionBox.value);

function positionSuggestions() {
    if (!open.value || !inputEl.value) return;

    const rect = inputEl.value.getBoundingClientRect();
    const gap = 6;
    const below = window.innerHeight - rect.bottom - 12;
    const above = rect.top - 12;
    const placeAbove = below < 150 && above > below;
    const maxHeight = Math.min(256, Math.max(120, placeAbove ? above : below));

    suggestionBox.value = {
        left: `${rect.left}px`,
        width: `${rect.width}px`,
        top: `${placeAbove ? Math.max(8, rect.top - maxHeight - gap) : rect.bottom + gap}px`,
        maxHeight: `${maxHeight}px`,
    };
}

async function revealSuggestions() {
    await nextTick();
    positionSuggestions();
}

// Región de búsqueda de Google Places (pedido explícito del usuario: "arka01
// debe funcionar en cualquier país") — antes 'ec' fijo acá, ahora sale del
// país del usuario (cacheado en Preferences, ver UserResource/services/auth.js).
// Sin usuario logueado (ej. registro) se queda en el default de Ecuador.
const geocodingRegionCode = ref('ec');
onMounted(async () => {
    const user = await getStoredUser();
    if (user?.country?.geocoding_region_code) {
        geocodingRegionCode.value = user.country.geocoding_region_code;
    }
});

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

    if (!value.trim() || value.trim().length < 3) {
        suggestions.value = [];
        open.value = false;
        return;
    }

    debounceTimer = setTimeout(async () => {
        await ensurePlacesLoaded();
        fetchSuggestions(value);
    }, 300);
}

async function fetchSuggestions(text) {
    if (!placesLib?.AutocompleteSuggestion) return;

    const requestId = ++suggestionRequest;

    try {
        const { suggestions: results } = await placesLib.AutocompleteSuggestion.fetchAutocompleteSuggestions({
            input: text,
            sessionToken: sessionToken ?? newSessionToken(),
            includedRegionCodes: [geocodingRegionCode.value],
        });

        if (requestId !== suggestionRequest) return;
        suggestions.value = results ?? [];
        open.value = suggestions.value.length > 0;
        revealSuggestions();
    } catch (error) {
        console.warn('Arka01: Google Places respondió pero no se pudieron armar las sugerencias.', error);
        if (requestId !== suggestionRequest) return;
        suggestions.value = [];
        open.value = false;
    }
}

async function selectSuggestion(suggestion) {
    const myToken = ++selectionToken;
    open.value = false;

    try {
        const place = suggestion.placePrediction.toPlace();
        await place.fetchFields({ fields: ['location', 'formattedAddress'] });
        if (myToken !== selectionToken) return;

        emit('update:modelValue', place.formattedAddress ?? suggestion.placePrediction.text.text);
        emit('place-selected', {
            lat: place.location.lat(),
            lng: place.location.lng(),
            address: place.formattedAddress ?? suggestion.placePrediction.text.text,
        });
    } catch {
        if (myToken !== selectionToken) return;
        emit('update:modelValue', suggestion.placePrediction.text.text);
    }

    if (myToken !== selectionToken) return;
    suggestions.value = [];
    sessionToken = null;
}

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

onMounted(() => {
    window.addEventListener('resize', positionSuggestions, { passive: true });
    window.addEventListener('scroll', positionSuggestions, { passive: true, capture: true });
});

onBeforeUnmount(() => {
    clearTimeout(debounceTimer);
    window.removeEventListener('resize', positionSuggestions);
    window.removeEventListener('scroll', positionSuggestions, true);
});
</script>

<template>
    <div class="address-autocomplete">
        <input
            type="text"
            ref="inputEl"
            :value="modelValue"
            :placeholder="placeholder"
            autocomplete="off"
            @input="onInput"
            @keydown.escape="close"
            @focus="() => { ensurePlacesLoaded(); open = suggestions.length > 0; revealSuggestions(); }"
        />
        <button v-if="modelValue?.trim()" type="button" class="clear-btn" aria-label="Limpiar" @click="clearField">
            <AppIcon name="close" :size="15" :stroke="2.2" />
        </button>

        <div v-if="open" class="backdrop" @click="close" />

        <ul v-if="open && suggestions.length" class="suggestions" :style="suggestionStyle">
            <li v-for="suggestion in suggestions" :key="suggestion.placePrediction.placeId">
                <button type="button" @click="selectSuggestion(suggestion)">
                    <AppIcon name="pin" :size="16" />
                    <span>{{ suggestion.placePrediction.text.text }}</span>
                </button>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.address-autocomplete { position: relative; }

input {
    width: 100%;
    min-height: 3.25rem;
    padding: .75rem 2.75rem .75rem .9rem;
    border: 1px solid var(--arka-border-strong);
    border-radius: var(--r-md);
    outline: none;
    background: var(--arka-field);
    color: var(--arka-text);
    font-size: var(--fs-body);
    box-sizing: border-box;
    transition: border-color var(--t-fast) linear, box-shadow var(--t-fast) linear;
}

input:focus { border-color: var(--arka-primary); box-shadow: 0 0 0 3px var(--arka-primary-ring); }
input::placeholder { color: var(--arka-faint); }

.clear-btn {
    position: absolute;
    top: 50%;
    right: .4rem;
    width: 2.1rem;
    height: 2.1rem;
    display: grid;
    place-items: center;
    transform: translateY(-50%);
    border: 0;
    border-radius: 50%;
    background: var(--arka-surface);
    color: var(--arka-muted);
    padding: 0;
}

.backdrop { position: fixed; inset: 0; z-index: 30; }

.suggestions {
    position: fixed;
    z-index: 40;
    top: 0;
    right: auto;
    left: 0;
    max-height: 16rem;
    overflow-y: auto;
    margin: 0;
    padding: .25rem;
    list-style: none;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-elevated);
    box-shadow: var(--sh-3);
}

/* Cada sugerencia con su ícono de lugar y alto táctil cómodo: es una lista que
   se toca con el pulgar mientras el teclado está abierto. */
.suggestions li button {
    width: 100%;
    min-height: 2.9rem;
    padding: .5rem .6rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-2);
    border: 0;
    border-radius: var(--r-md);
    background: none;
    color: var(--arka-text);
    font-size: var(--fs-sm);
    text-align: left;
    line-height: 1.35;
}

.suggestions li button :deep(.app-icon) { color: var(--arka-primary); }
.suggestions li button:active { background: var(--arka-primary-soft); }
</style>
