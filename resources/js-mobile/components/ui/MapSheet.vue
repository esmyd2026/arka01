<script setup>
import { computed, ref } from 'vue';
import { tapFeedback } from '../../services/feedback';

// Panel inferior fijo sobre el mapa: la pieza central del rediseño.
//
// Antes, pedir una carrera y seguir un viaje eran páginas de formulario con el
// mapa como una tarjeta más dentro del scroll. Al bajar para elegir el pago o
// para ver el botón del paso actual, el mapa se iba de la pantalla — justo lo
// único que hay que mirar mientras alguien te va a buscar. Acá el mapa ocupa
// toda la pantalla y el contenido vive en este panel, que se arrastra entre
// dos alturas: asomado (lo imprescindible y la acción) y expandido (el detalle
// completo).
const props = defineProps({
    expanded: { type: Boolean, default: false },
    // Alto del panel cuando está asomado. Cada pantalla pide el suyo según
    // cuántas líneas tenga que mostrar sin que haya que expandirlo.
    peek: { type: String, default: '13rem' },
    maxHeight: { type: String, default: '78dvh' },
    // `collapsible` en false lo deja fijo: sirve en las pantallas donde todo
    // el contenido ya cabe y un asa sugeriría que hay algo más escondido.
    collapsible: { type: Boolean, default: true },
});

const emit = defineEmits(['update:expanded']);

const dragOffset = ref(0);
const dragging = ref(false);
let startY = 0;

const height = computed(() => (props.expanded ? props.maxHeight : props.peek));

function toggle() {
    if (!props.collapsible) return;
    tapFeedback();
    emit('update:expanded', !props.expanded);
}

function onPointerDown(event) {
    if (!props.collapsible) return;
    dragging.value = true;
    startY = event.clientY;
    event.currentTarget.setPointerCapture?.(event.pointerId);
}

function onPointerMove(event) {
    if (!dragging.value) return;
    // Arrastrar hacia arriba expande, hacia abajo colapsa: el signo se invierte
    // según el estado para que el panel siga al dedo en los dos sentidos.
    const delta = event.clientY - startY;
    dragOffset.value = props.expanded ? Math.max(0, delta) : Math.min(0, delta);
}

function onPointerUp() {
    if (!dragging.value) return;
    dragging.value = false;

    // 48px de recorrido alcanzan para cambiar de estado; menos que eso se
    // trata como un toque en el asa (que también alterna).
    if (Math.abs(dragOffset.value) > 48) {
        tapFeedback();
        emit('update:expanded', !props.expanded);
    } else if (Math.abs(dragOffset.value) < 6) {
        toggle();
    }

    dragOffset.value = 0;
}
</script>

<template>
    <section
        class="map-sheet"
        :style="{
            height,
            maxHeight,
            transform: dragOffset ? `translateY(${dragOffset}px)` : undefined,
            transition: dragging ? 'none' : undefined,
        }"
    >
        <header
            v-if="collapsible"
            class="map-sheet__grip"
            role="button"
            tabindex="0"
            :aria-expanded="expanded"
            aria-label="Mostrar u ocultar el detalle"
            @pointerdown="onPointerDown"
            @pointermove="onPointerMove"
            @pointerup="onPointerUp"
            @pointercancel="onPointerUp"
            @keydown.enter.prevent="toggle"
            @keydown.space.prevent="toggle"
        >
            <span class="map-sheet__handle" aria-hidden="true" />
        </header>
        <div v-else class="map-sheet__pad" />

        <div class="map-sheet__body ui-scroll">
            <slot />
        </div>

        <footer v-if="$slots.action" class="map-sheet__action">
            <slot name="action" />
        </footer>
    </section>
</template>

<style scoped>
.map-sheet {
    position: relative;
    z-index: var(--z-sheet);
    flex: 0 0 auto;
    width: 100%;
    max-width: 560px;
    margin: 0 auto;
    display: flex;
    flex-direction: column;
    min-height: 0;
    border: 1px solid var(--arka-border);
    border-bottom: 0;
    border-radius: var(--r-2xl) var(--r-2xl) 0 0;
    background: var(--arka-card);
    box-shadow: var(--sh-4);
    transition: height var(--t-base) var(--ease-out), transform var(--t-base) var(--ease-out);
}

.map-sheet__grip {
    flex: 0 0 auto;
    padding: .6rem 0 .3rem;
    display: grid;
    place-items: center;
    touch-action: none;
    cursor: grab;
}

.map-sheet__handle {
    width: 2.5rem;
    height: .25rem;
    border-radius: var(--r-full);
    background: var(--arka-border-strong);
}

.map-sheet__pad { height: var(--sp-4); flex: 0 0 auto; }

.map-sheet__body {
    flex: 1 1 auto;
    min-height: 0;
    padding: 0 var(--sp-4);
}

/* La acción principal queda siempre pegada abajo y visible, incluso con el
   panel asomado y el contenido scrolleando por detrás. */
.map-sheet__action {
    flex: 0 0 auto;
    padding: var(--sp-3) var(--sp-4) calc(var(--sp-3) + env(safe-area-inset-bottom));
    display: grid;
    gap: var(--sp-2);
    background: linear-gradient(to top, var(--arka-card) 70%, transparent);
}

.map-sheet__body:last-child { padding-bottom: calc(var(--sp-4) + env(safe-area-inset-bottom)); }
</style>
