<script setup>
import { onMounted, onBeforeUnmount, ref, watch } from 'vue';
import { loadGoogleMaps } from '../utils/googleMaps';

// Mapa de las pantallas del flujo de carrera.
//
// Qué cambió respecto de la versión anterior, y por qué:
//  - Sigue el tema de la app. Antes el mapa era siempre claro, así que en tema
//    oscuro quedaba un rectángulo blanco deslumbrante ocupando toda la
//    pantalla, justo en los viajes de noche.
//  - La ruta se encuadra sola con margen inferior (`padBottom`). Antes, con el
//    panel de contenido encima, la mitad del recorrido quedaba tapada y había
//    que arrastrar el mapa a mano para ver a dónde se iba.
//  - Marcador propio del conductor, con orientación. Un punto sin dirección no
//    dice si el auto viene hacia ti o se está alejando.
const props = defineProps({
    center: { type: Object, default: null },
    destination: { type: Object, default: null },
    stops: { type: Array, default: () => [] },
    // Posición del vehículo, cuando hay una carrera en curso.
    driver: { type: Object, default: null },
    zoom: { type: Number, default: 14 },
    // Alto en píxeles que ocupa el panel inferior, para que el encuadre deje
    // la ruta completa en la franja visible.
    padBottom: { type: Number, default: 0 },
    // `fitRoute` en false conserva el zoom elegido en vez de encuadrar: lo usa
    // el inicio, donde interesa el entorno inmediato y no una ruta.
    fitRoute: { type: Boolean, default: true },
});

// Distancia y duración que calculó Google para la ruta dibujada. La pantalla de
// pedido las muestra antes de confirmar: saber "12,4 km · 23 min" es lo que
// permite juzgar si el precio que va a proponer el conductor es razonable.
const emit = defineEmits(['route']);

const el = ref(null);
const mapError = ref('');

let map = null;
let originMarker = null;
let destinationMarker = null;
let driverMarker = null;
let stopMarkers = [];
let directions = null;
let renderer = null;
let themeObserver = null;
let destroyed = false;

// Guayaquil como respaldo visual cuando todavía no hay ubicación.
const FALLBACK_CENTER = { lat: -2.1709, lng: -79.9224 };

// Estilos del mapa. Se quitan los puntos de interés comerciales a propósito:
// en una pantalla de "¿a dónde vas?" los logos de locales compiten con la ruta
// y con los marcadores, que es lo único que hay que leer acá.
const LIGHT_STYLE = [
    { featureType: 'poi', stylers: [{ visibility: 'off' }] },
    { featureType: 'transit', stylers: [{ visibility: 'off' }] },
    { featureType: 'road', elementType: 'labels.icon', stylers: [{ visibility: 'off' }] },
    { featureType: 'landscape', elementType: 'geometry', stylers: [{ color: '#f1f5f3' }] },
    { featureType: 'water', elementType: 'geometry', stylers: [{ color: '#cfe0da' }] },
];

const DARK_STYLE = [
    { elementType: 'geometry', stylers: [{ color: '#121a17' }] },
    { elementType: 'labels.text.fill', stylers: [{ color: '#8ca69a' }] },
    { elementType: 'labels.text.stroke', stylers: [{ color: '#0a110e' }] },
    { featureType: 'poi', stylers: [{ visibility: 'off' }] },
    { featureType: 'transit', stylers: [{ visibility: 'off' }] },
    { featureType: 'road', elementType: 'geometry', stylers: [{ color: '#1c2823' }] },
    { featureType: 'road.highway', elementType: 'geometry', stylers: [{ color: '#27362f' }] },
    { featureType: 'road', elementType: 'labels.icon', stylers: [{ visibility: 'off' }] },
    { featureType: 'water', elementType: 'geometry', stylers: [{ color: '#070f0c' }] },
    { featureType: 'landscape', elementType: 'geometry', stylers: [{ color: '#101814' }] },
];

function isDark() {
    return document.documentElement.classList.contains('dark');
}

function palette() {
    return isDark()
        ? { brand: '#34d399', route: '#34d399', ring: '#07110d', pin: '#f87171' }
        : { brand: '#11835b', route: '#11835b', ring: '#ffffff', pin: '#c53434' };
}

function applyTheme() {
    if (!map) return;
    const colors = palette();
    map.setOptions({ styles: isDark() ? DARK_STYLE : LIGHT_STYLE });
    originMarker?.setIcon(originIcon(colors));
    destinationMarker?.setIcon(destinationIcon(colors));
    renderer?.setOptions({ polylineOptions: routeStyle(colors) });
    if (driverMarker) driverMarker.setIcon(driverIcon(colors, driverMarker.get('heading') ?? 0));
}

function originIcon(colors) {
    return {
        path: window.google.maps.SymbolPath.CIRCLE,
        scale: 7,
        fillColor: colors.brand,
        fillOpacity: 1,
        strokeColor: colors.ring,
        strokeWeight: 3,
    };
}

function destinationIcon(colors) {
    // Rombo: se distingue del círculo del origen incluso en blanco y negro o
    // para quien no diferencia el rojo del verde.
    return {
        path: 'M 0,-1 1,0 0,1 -1,0 z',
        scale: 8,
        fillColor: colors.pin,
        fillOpacity: 1,
        strokeColor: colors.ring,
        strokeWeight: 2,
    };
}

function stopIcon(colors) {
    return {
        path: window.google.maps.SymbolPath.CIRCLE,
        scale: 5,
        fillColor: colors.ring,
        fillOpacity: 1,
        strokeColor: colors.brand,
        strokeWeight: 3,
    };
}

function driverIcon(colors, heading) {
    // Triángulo apuntando hacia adelante: con `rotation` muestra el rumbo, así
    // se ve de un vistazo si el vehículo se acerca o se aleja.
    return {
        path: 'M 0,-2.2 1.5,2 0,1.2 -1.5,2 z',
        scale: 6,
        rotation: heading ?? 0,
        fillColor: colors.brand,
        fillOpacity: 1,
        strokeColor: colors.ring,
        strokeWeight: 2,
    };
}

function routeStyle(colors) {
    return {
        strokeColor: colors.route,
        strokeWeight: 5,
        strokeOpacity: .9,
    };
}

async function initialize() {
    try {
        const maps = await loadGoogleMaps();
        if (destroyed || !maps || !el.value) return;

        const colors = palette();
        const center = props.center || FALLBACK_CENTER;

        map = new maps.Map(el.value, {
            center,
            zoom: props.zoom,
            disableDefaultUI: true,
            zoomControl: false,
            clickableIcons: false,
            // `greedy`: un dedo ya arrastra el mapa. Con el valor por defecto
            // dentro de una pantalla scrolleable, Google pide dos dedos y el
            // primer intento de mover el mapa termina scrolleando la página.
            gestureHandling: 'greedy',
            styles: isDark() ? DARK_STYLE : LIGHT_STYLE,
        });

        originMarker = new maps.Marker({ map, position: center, icon: originIcon(colors), zIndex: 2 });
        directions = new maps.DirectionsService();
        renderer = new maps.DirectionsRenderer({
            map,
            suppressMarkers: true,
            preserveViewport: true, // el encuadre lo decide updateRoute()
            polylineOptions: routeStyle(colors),
        });

        // El tema se cambia desde el encabezado en cualquier momento, también
        // con el mapa abierto: se observa la clase del documento para repintar
        // sin tener que pasar el tema como prop por cada pantalla.
        themeObserver = new MutationObserver(applyTheme);
        themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });

        updateRoute();
    } catch (error) {
        console.warn('Arka01: no se pudo iniciar el mapa.', error);
        mapError.value = 'No se pudo cargar el mapa. Puedes seguir escribiendo las direcciones.';
    }
}

function clearStopMarkers() {
    stopMarkers.forEach((marker) => marker.setMap(null));
    stopMarkers = [];
}

function resolvedStops() {
    return props.stops.filter((stop) => stop?.lat != null && stop?.lng != null);
}

function fit(points) {
    const maps = window.google?.maps;
    if (!maps || !map || points.length < 2) return;

    const bounds = new maps.LatLngBounds();
    points.forEach((point) => bounds.extend(point));
    // El margen inferior deja la ruta por encima del panel de contenido, y los
    // laterales evitan que un marcador quede pegado al borde.
    map.fitBounds(bounds, { top: 70, right: 56, bottom: props.padBottom + 32, left: 56 });
}

function updateRoute() {
    if (destroyed || !map) return;
    const maps = window.google?.maps;
    if (!maps) return;

    const colors = palette();

    if (props.center) {
        originMarker?.setPosition(props.center);
        originMarker?.setMap(map);
    }

    // Vehículo del conductor
    if (props.driver?.lat != null) {
        if (!driverMarker) {
            driverMarker = new maps.Marker({ map, zIndex: 4 });
        }
        const heading = props.driver.heading ?? driverMarker.get('heading') ?? 0;
        driverMarker.set('heading', heading);
        driverMarker.setIcon(driverIcon(colors, heading));
        driverMarker.setPosition({ lat: props.driver.lat, lng: props.driver.lng });
        driverMarker.setMap(map);
    } else {
        driverMarker?.setMap(null);
    }

    // Paradas intermedias
    clearStopMarkers();
    const stops = resolvedStops();
    stops.forEach((stop) => {
        stopMarkers.push(new maps.Marker({
            map,
            position: { lat: stop.lat, lng: stop.lng },
            icon: stopIcon(colors),
            zIndex: 3,
        }));
    });

    // Sin destino todavía: solo se centra en el origen.
    if (!props.destination || props.destination.lat == null) {
        destinationMarker?.setMap(null);
        renderer?.set('directions', null);
        if (props.center) map.panTo(props.center);
        return;
    }

    if (!destinationMarker) {
        destinationMarker = new maps.Marker({ icon: destinationIcon(colors), zIndex: 2 });
    }
    destinationMarker.setIcon(destinationIcon(colors));
    destinationMarker.setMap(map);
    destinationMarker.setPosition(props.destination);

    const from = props.driver?.lat != null ? props.driver : props.center;
    if (!from) return;

    directions.route({
        origin: from,
        destination: props.destination,
        waypoints: stops.map((stop) => ({ location: { lat: stop.lat, lng: stop.lng }, stopover: true })),
        optimizeWaypoints: false,
        travelMode: maps.TravelMode.DRIVING,
    }, (result, status) => {
        if (destroyed || !renderer) return;

        if (status === 'OK') {
            renderer.setDirections(result);

            // Se suman los tramos: con paradas intermedias hay un `leg` por
            // tramo, y quedarse con el primero mostraría solo el recorrido
            // hasta la primera parada.
            const legs = result.routes[0]?.legs ?? [];
            if (legs.length) {
                const meters = legs.reduce((total, leg) => total + (leg.distance?.value ?? 0), 0);
                const seconds = legs.reduce((total, leg) => total + (leg.duration?.value ?? 0), 0);
                emit('route', {
                    distanceKm: Math.round((meters / 1000) * 10) / 10,
                    durationMin: Math.round(seconds / 60),
                });
            }

            if (props.fitRoute) {
                const route = result.routes[0]?.bounds;
                if (route) {
                    map.fitBounds(route, { top: 70, right: 56, bottom: props.padBottom + 32, left: 56 });
                    return;
                }
            }
            return;
        }

        // Sin ruta disponible (zona sin cobertura de Directions, cuota agotada)
        // al menos se encuadran los puntos para que se vea la relación entre
        // origen y destino, en vez de dejar el mapa en otro lugar.
        renderer.set('directions', null);
        if (props.fitRoute) fit([from, ...stops.map((s) => ({ lat: s.lat, lng: s.lng })), props.destination]);
    });
}

watch(() => [
    props.center?.lat, props.center?.lng,
    props.destination?.lat, props.destination?.lng,
    props.driver?.lat, props.driver?.lng, props.driver?.heading,
    props.padBottom,
    ...props.stops.flatMap((stop) => [stop?.lat, stop?.lng]),
], updateRoute);

onMounted(initialize);

onBeforeUnmount(() => {
    destroyed = true;
    themeObserver?.disconnect();
    originMarker?.setMap(null);
    destinationMarker?.setMap(null);
    driverMarker?.setMap(null);
    clearStopMarkers();
    renderer?.setMap(null);
    map = null;
    directions = null;
    renderer = null;
});

/** Centra el mapa en un punto (lo usa el botón "mi ubicación"). */
function setView(position, zoom = props.zoom) {
    if (!map || !position) return;
    map.setZoom(zoom);
    map.panTo(position);
}

defineExpose({ setView });
</script>

<template>
    <div ref="el" class="mobile-map">
        <!-- Visible solo hasta que Google Maps pinta encima, o de forma
             permanente si la carga falló. -->
        <div class="map-placeholder">
            <span v-if="!mapError" class="mobile-spinner" />
            <p>{{ mapError || 'Cargando mapa…' }}</p>
        </div>
    </div>
</template>

<style scoped>
.mobile-map {
    position: relative;
    width: 100%;
    min-width: 0;
    max-width: 100%;
    height: 100%;
    min-height: 12rem;
    overflow: hidden;
    background: var(--arka-surface);
}

.map-placeholder {
    height: 100%;
    display: grid;
    place-content: center;
    justify-items: center;
    gap: var(--sp-2);
    padding: var(--sp-4);
    color: var(--arka-muted);
    font-size: var(--fs-sm);
    text-align: center;
}

.map-placeholder p { margin: 0; max-width: 18rem; }
</style>
