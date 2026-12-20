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
let map = null;
let polygon = null;
let pathListeners = [];
let mapClickListener = null;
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
    // No editable/draggable mientras se dibuja — si no, el primer clic
    // podría interpretarse como un intento de arrastrar un vértice en vez
    // de agregar uno nuevo.
    polygon = new google.maps.Polygon({
        map,
        paths: [],
        editable: false,
        draggable: false,
        strokeColor: '#2f9e6b',
        fillColor: '#2f9e6b',
        fillOpacity: 0.25,
    });
    map.setOptions({ draggableCursor: 'crosshair' });
}

function handleMapClick(event) {
    if (!isDrawing.value || !polygon) return;
    const path = polygon.getPath();
    path.push(event.latLng);
    drawingPointCount.value = path.getLength();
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
    polygon = new google.maps.Polygon({
        paths: points.map((point) => ({ lat: Number(point.lat), lng: Number(point.lng) })),
        editable: true,
        draggable: true,
        strokeColor: '#2f9e6b',
        fillColor: '#2f9e6b',
        fillOpacity: 0.25,
        map,
    });
    attachPathListeners();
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
            clickableIcons: false,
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
        </template>
    </div>
</template>
