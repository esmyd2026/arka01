<script setup>
// Editor de polígono sobre Google Maps (vertical Delivery — zonas de
// riesgo). Calco del patrón imperativo de GoogleFleetMap.vue (sin wrapper
// Vue-Google-Maps, misma inicialización en onMounted): esa es la
// implementación que corre de verdad en producción porque la API key del
// navegador ya está configurada (ver resources/js/Utils/googleMaps.js).
//
// Dibujo manual, sin la librería "drawing" de Google Maps (pedido explícito
// del usuario, con el error real de consola: "The DrawingManager
// functionality is no longer available in the Maps JavaScript API as of
// version 3.65") — Google discontinuó `google.maps.drawing.DrawingManager`
// por completo, no era un bug de inicialización como se pensó la vez
// anterior. El reemplazo recomendado por Google es construir el polígono a
// mano: escuchar clics del mapa y agregar cada punto al `path`, que es
// exactamente lo que ya hacía `drawExistingPolygon()` para un polígono ya
// guardado — acá se generaliza ese mismo mecanismo también para dibujar uno
// nuevo desde cero.
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { loadGoogleMaps } from '@/Utils/googleMaps';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';

const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    center: { type: Object, default: () => ({ lat: -0.1807, lng: -78.4678 }) },
    zoom: { type: Number, default: 12 },
    height: { type: String, default: '360px' },
});

const emit = defineEmits(['update:modelValue']);

const mapEl = ref(null);
const unavailable = ref(false);
const isDrawing = ref(false);
const drawingPointCount = ref(0);
const jsonText = ref('');
// Por defecto GeoJSON ([lng, lat]) — es el formato que de verdad sueltan
// las herramientas de IA al pedirles "coordenadas en JSON" para un barrio
// (confirmado con el ejemplo real que mandó el usuario), y el heurístico
// de "automático" no sirve para Ecuador: tanto latitud (~-5 a 1) como
// longitud (~-75 a -92) entran en el rango ±90, así que no hay forma de
// distinguirlas por magnitud.
const jsonOrder = ref('lnglat');
const jsonError = ref(null);
let map = null;
let polygon = null;
let pathListeners = [];
let mapClickListener = null;
// Puntos en construcción mientras se dibuja a mano — un arreglo plano
// propio, no el path interno del polígono de Google. Antes se empujaba
// directo a `polygon.getPath()` creado con `paths: []`, y en producción
// ese path vacío llegaba a quedar `undefined` (consola: "Cannot read
// properties of undefined (reading 'push')" justo al hacer clic en el
// mapa) — controlar nosotros el arreglo y pisar el path entero con
// `setPath()` en cada clic es inmune a eso.
let drawingPoints = [];
// Evita el loop: cuando el polígono dibujado emite su propio cambio, no
// hace falta volver a redibujarlo al recibir ese mismo valor de vuelta por
// `modelValue` (los inputs lat/lng de abajo son la única otra fuente real
// de cambios externos que sí necesitan redibujar).
let suppressNextSync = false;

function pathToPoints() {
    if (!polygon) return [];

    const path = polygon.getPath();
    const points = [];
    for (let i = 0; i < path.getLength(); i++) {
        const point = path.getAt(i);
        points.push({ lat: point.lat(), lng: point.lng() });
    }

    return points;
}

function emitFromPath() {
    suppressNextSync = true;
    emit('update:modelValue', pathToPoints());
}

function attachPathListeners() {
    pathListeners.forEach((listener) => listener.remove());
    pathListeners = [];
    const path = polygon.getPath();
    ['set_at', 'insert_at', 'remove_at'].forEach((event) => {
        pathListeners.push(path.addListener(event, emitFromPath));
    });
}

function clearPolygon() {
    pathListeners.forEach((listener) => listener.remove());
    pathListeners = [];
    polygon?.setMap(null);
    polygon = null;
}

/** Arranca un polígono vacío y entra en modo dibujo: cada clic en el mapa agrega un punto. */
function startDrawing() {
    clearPolygon();
    isDrawing.value = true;
    drawingPointCount.value = 0;
    drawingPoints = [];
    // No editable/draggable mientras se dibuja — si no, el primer clic
    // podría interpretarse como un intento de arrastrar un vértice en vez
    // de agregar uno nuevo.
    polygon = new google.maps.Polygon({
        map,
        editable: false,
        draggable: false,
        strokeColor: '#2f9e6b',
        fillColor: '#2f9e6b',
        fillOpacity: 0.25,
    });
    map.setOptions({ draggableCursor: 'crosshair' });
}

function handleMapClick(event) {
    if (!isDrawing.value || !polygon || !event.latLng) return;
    // En zonas con muchos íconos de negocios (POIs), un clic encima de uno
    // dispara además la ficha informativa propia de Google — la cancelamos
    // para que el único efecto visible sea agregar el punto.
    event.stop?.();
    drawingPoints.push({ lat: event.latLng.lat(), lng: event.latLng.lng() });
    polygon.setPath(drawingPoints);
    drawingPointCount.value = drawingPoints.length;
}

/** Cierra el polígono que se estaba dibujando y lo vuelve editable (arrastrar vértices). */
function finishDrawing() {
    if (!polygon || drawingPointCount.value < 3) return;
    isDrawing.value = false;
    map.setOptions({ draggableCursor: null });
    polygon.setOptions({ editable: true, draggable: true });
    attachPathListeners();
    emitFromPath();
}

function drawExistingPolygon(points) {
    clearPolygon();
    isDrawing.value = false;
    const path = points.map((point) => ({ lat: Number(point.lat), lng: Number(point.lng) }));
    polygon = new google.maps.Polygon({
        paths: path,
        editable: true,
        draggable: true,
        strokeColor: '#2f9e6b',
        fillColor: '#2f9e6b',
        fillOpacity: 0.25,
        map,
    });
    attachPathListeners();

    // Encuadra el mapa en el polígono recién trazado — así, al editar una
    // zona existente o al pegar coordenadas en JSON, se ve de entrada (sin
    // tener que buscarlo a mano con zoom/paneo).
    if (map && path.length) {
        const bounds = new google.maps.LatLngBounds();
        path.forEach((point) => bounds.extend(point));
        map.fitBounds(bounds);
    }
}

/**
 * Admite tres formas de JSON (pedido explícito del usuario: "qué otra
 * opción de poder colocar las coordenadas... con un JSON", viendo que
 * herramientas de IA arman listas de puntos para un barrio):
 *   - objetos [{lat, lng}, ...] (también admite latitude/longitude/lon)
 *   - pares [[lat, lng], ...]
 *   - pares [[lng, lat], ...] — el orden GeoJSON — o un GeoJSON Polygon/
 *     Feature completo, tomando su primer anillo de coordenadas.
 */
function parseJsonPolygon(raw, order) {
    const data = JSON.parse(raw);

    let coords = data;
    if (data && !Array.isArray(data) && typeof data === 'object') {
        if (data.type === 'Feature') {
            coords = data.geometry?.coordinates?.[0];
        } else if (data.type === 'Polygon') {
            coords = data.coordinates?.[0];
        }
    }

    if (!Array.isArray(coords) || coords.length < 3) {
        throw new Error('Se necesitan al menos 3 puntos.');
    }

    const points = coords.map((item) => {
        if (Array.isArray(item)) {
            const [a, b] = item;
            let lngFirst = order === 'lnglat';
            if (order === 'auto') {
                // Si el primer valor no entra en el rango de latitud
                // (±90), tiene que ser longitud sí o sí — si no, se asume
                // [lat, lng], el orden más intuitivo para tipear a mano.
                lngFirst = Math.abs(a) > 90;
            }
            return lngFirst ? { lat: Number(b), lng: Number(a) } : { lat: Number(a), lng: Number(b) };
        }
        if (item && typeof item === 'object') {
            const lat = item.lat ?? item.latitude;
            const lng = item.lng ?? item.lon ?? item.longitude;
            return { lat: Number(lat), lng: Number(lng) };
        }
        throw new Error('No se reconoce el formato de uno de los puntos.');
    });

    if (points.some((p) => !Number.isFinite(p.lat) || !Number.isFinite(p.lng) || Math.abs(p.lat) > 90 || Math.abs(p.lng) > 180)) {
        throw new Error('Hay coordenadas fuera de rango (latitud ±90, longitud ±180) — revise el orden elegido.');
    }

    return points;
}

function applyJsonPolygon() {
    jsonError.value = null;
    try {
        const points = parseJsonPolygon(jsonText.value, jsonOrder.value);
        drawExistingPolygon(points);
        emitFromPath();
    } catch (error) {
        jsonError.value = error.message || 'JSON inválido.';
    }
}

async function init() {
    try {
        const maps = await loadGoogleMaps();
        if (!maps) {
            unavailable.value = true;
            return;
        }

        map = new google.maps.Map(mapEl.value, {
            center: { lat: Number(props.center.lat), lng: Number(props.center.lng) },
            zoom: props.zoom,
            mapTypeControl: false,
            streetViewControl: false,
            fullscreenControl: false,
        });

        mapClickListener = map.addListener('click', handleMapClick);

        if (props.modelValue.length >= 3) {
            drawExistingPolygon(props.modelValue);
        } else {
            startDrawing();
        }
    } catch (error) {
        // Antes, un error acá (ej. un problema de red a mitad de carga)
        // quedaba como una promesa rechazada sin capturar — el mapa podía
        // llegar a verse, pero el dibujo nunca se activaba, sin ningún
        // rastro de por qué.
        console.error('Arka01: no se pudo inicializar el editor de polígono.', error);
        unavailable.value = true;
    }
}

onMounted(init);

watch(
    () => props.modelValue,
    (points) => {
        if (suppressNextSync) {
            suppressNextSync = false;
            return;
        }
        if (!map) return;
        if (points.length >= 3) {
            drawExistingPolygon(points);
        } else {
            clearPolygon();
        }
    },
    { deep: true },
);

// Recentra el mapa cuando el país/ciudad de arriba cambia (pedido
// explícito del usuario: "coloco país y ciudad y el mapa sigue estando en
// Quito") — solo mientras no hay nada dibujado todavía, para no mover de
// golpe la vista de una zona que ya se está editando.
watch(
    () => props.center,
    (center) => {
        if (!map || props.modelValue.length >= 3 || center?.lat == null || center?.lng == null) return;
        map.panTo({ lat: Number(center.lat), lng: Number(center.lng) });
        map.setZoom(props.zoom);
    },
);

onBeforeUnmount(() => {
    pathListeners.forEach((listener) => listener.remove());
    mapClickListener?.remove();
    polygon?.setMap(null);
});
</script>

<template>
    <div>
        <div v-if="unavailable" class="p-4 rounded-arka bg-arka-warning/10 text-sm text-arka-warning">
            No se pudo cargar el mapa — complete los puntos del polígono a mano en la lista de abajo.
        </div>
        <template v-else>
            <div ref="mapEl" class="w-full rounded-arka overflow-hidden" :style="{ height }"></div>
            <div class="mt-2 flex items-center gap-2">
                <SecondaryButton v-if="!isDrawing" type="button" @click="startDrawing">
                    {{ modelValue.length >= 3 ? 'Redibujar polígono' : 'Dibujar polígono' }}
                </SecondaryButton>
                <PrimaryButton v-else type="button" :disabled="drawingPointCount < 3" @click="finishDrawing">
                    Terminar polígono ({{ drawingPointCount }}{{ drawingPointCount < 3 ? '/3 puntos mínimo' : ' puntos' }})
                </PrimaryButton>
                <p class="text-xs text-arka-text-muted">
                    {{ isDrawing
                        ? 'Haga clic en el mapa para marcar cada punto. Cuando tenga al menos 3, toque "Terminar polígono".'
                        : 'Puede arrastrar los vértices para ajustar el polígono.' }}
                </p>
            </div>

            <details class="mt-3">
                <summary class="cursor-pointer text-xs text-arka-text-muted">Pegar coordenadas en JSON (opcional)</summary>
                <div class="mt-2 space-y-2">
                    <p class="text-xs text-arka-text-muted">
                        Pegue un arreglo de puntos — admite objetos <code>{lat, lng}</code>, pares <code>[lat, lng]</code>
                        o el orden GeoJSON <code>[lng, lat]</code> (el que arma cualquier IA al pedirle las coordenadas
                        de un barrio). Al aplicarlo, el mapa se encuadra solo en el polígono resultante y después se
                        puede seguir ajustando arrastrando los vértices.
                    </p>
                    <textarea
                        v-model="jsonText"
                        rows="4"
                        class="block w-full rounded-arka border-arka-text-muted/30 bg-arka-card font-mono text-xs text-arka-text shadow-sm focus:border-arka-primary focus:ring-arka-primary"
                        placeholder='[[-79.9385, -2.0765], [-79.9145, -2.0755], [-79.9118, -2.0850]]'
                    ></textarea>
                    <div class="flex flex-wrap items-center gap-2">
                        <select v-model="jsonOrder" class="rounded-arka border-arka-border bg-arka-base text-xs text-arka-text">
                            <option value="lnglat">Pares [longitud, latitud] (GeoJSON)</option>
                            <option value="latlng">Pares [latitud, longitud]</option>
                            <option value="auto">Orden automático</option>
                        </select>
                        <SecondaryButton type="button" @click="applyJsonPolygon">Aplicar JSON</SecondaryButton>
                    </div>
                    <p v-if="jsonError" class="text-xs text-arka-danger">{{ jsonError }}</p>
                </div>
            </details>
        </template>
    </div>
</template>
