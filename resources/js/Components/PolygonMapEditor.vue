<script setup>
// Editor de polígono sobre Google Maps (vertical Delivery — zonas de
// riesgo). Calco del patrón imperativo de GoogleFleetMap.vue (sin wrapper
// Vue-Google-Maps, misma inicialización en onMounted): esa es la
// implementación que corre de verdad en producción porque la API key del
// navegador ya está configurada (ver resources/js/Utils/googleMaps.js).
//
// A diferencia de Places (que ya usa `maps.importLibrary('places')`), la
// librería "drawing" se carga igual, on-demand, sin tener que tocar el
// script bootstrap que arma loadGoogleMaps() — así no se roza código que
// ya funciona para el resto de los mapas de la app.
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { loadGoogleMaps } from '@/Utils/googleMaps';
import SecondaryButton from '@/Components/SecondaryButton.vue';

const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    center: { type: Object, default: () => ({ lat: -0.1807, lng: -78.4678 }) },
    zoom: { type: Number, default: 12 },
    height: { type: String, default: '360px' },
});

const emit = defineEmits(['update:modelValue']);

const mapEl = ref(null);
const unavailable = ref(false);
let map = null;
let drawingLib = null;
let drawingManager = null;
let polygon = null;
let pathListeners = [];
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

function startDrawing() {
    clearPolygon();
    drawingManager?.setDrawingMode(drawingLib?.OverlayType.POLYGON ?? google.maps.drawing?.OverlayType.POLYGON);
}

function drawExistingPolygon(points) {
    clearPolygon();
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

        // Pedido explícito del usuario: el polígono no se dibujaba al hacer
        // clic. Orden recomendado por Google para carga modular: crear el
        // mapa, importar la librería, y pasarle el mapa al DrawingManager
        // DIRECTO en el constructor (la opción `map` adentro) en vez de
        // instanciarlo sin mapa y asociarlo después con `.setMap()` — ese
        // segundo patrón es el que trae reportes de que el DrawingManager
        // queda "enganchado" sin escuchar los clics reales del mapa.
        map = new google.maps.Map(mapEl.value, {
            center: { lat: Number(props.center.lat), lng: Number(props.center.lng) },
            zoom: props.zoom,
            mapTypeControl: false,
            streetViewControl: false,
            fullscreenControl: false,
            clickableIcons: false,
        });

        drawingLib = await maps.importLibrary('drawing');
        if (!drawingLib?.DrawingManager) {
            console.error('Arka01: la librería "drawing" de Google Maps no devolvió DrawingManager — revise que el proyecto de Google Cloud tenga habilitada la Maps JavaScript API.');
            unavailable.value = true;
            return;
        }

        drawingManager = new drawingLib.DrawingManager({
            map,
            drawingMode: null,
            drawingControl: false,
            polygonOptions: {
                editable: true,
                draggable: true,
                strokeColor: '#2f9e6b',
                fillColor: '#2f9e6b',
                fillOpacity: 0.25,
            },
        });

        drawingManager.addListener('overlaycomplete', (event) => {
            drawingManager.setDrawingMode(null);
            if (event.type !== drawingLib.OverlayType.POLYGON) {
                event.overlay.setMap(null);
                return;
            }
            clearPolygon();
            polygon = event.overlay;
            attachPathListeners();
            emitFromPath();
        });

        if (props.modelValue.length >= 3) {
            drawExistingPolygon(props.modelValue);
        } else {
            startDrawing();
        }
    } catch (error) {
        // Antes, un error acá (ej. "drawing" no habilitada, o un problema de
        // red a mitad de carga) quedaba como una promesa rechazada sin
        // capturar — el mapa podía llegar a verse, pero el dibujo nunca se
        // activaba, sin ningún rastro de por qué.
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
    polygon?.setMap(null);
    drawingManager?.setMap(null);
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
                <SecondaryButton type="button" @click="startDrawing">
                    {{ modelValue.length >= 3 ? 'Redibujar polígono' : 'Dibujar polígono' }}
                </SecondaryButton>
                <p class="text-xs text-arka-text-muted">Haga clic en el mapa para marcar cada punto, y doble clic para cerrar el polígono. Puede arrastrar los vértices después.</p>
            </div>
        </template>
    </div>
</template>
