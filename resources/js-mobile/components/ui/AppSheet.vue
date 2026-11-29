<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import AppIcon from './AppIcon.vue';
import { pushOverlay } from '../../services/overlays';
import { tapFeedback } from '../../services/feedback';

// Hoja inferior (bottom sheet): el patrón con el que se resuelven hoy las
// decisiones puntuales en una app de móvil, en vez de mandar a la persona a
// otra pantalla y hacerla volver.
//
// Tres cosas que la hacen sentir nativa y que antes no estaban:
//  1. Se arrastra para cerrar — el dedo ya está abajo, no hay que estirarse
//     hasta una × en la esquina.
//  2. El botón Atrás de Android la cierra en vez de navegar (ver overlays.js).
//  3. Mientras está abierta, el fondo no scrollea, así no se mueve el contenido
//     por debajo al desplazar la hoja.
const props = defineProps({
    open: { type: Boolean, default: false },
    title: { type: String, default: '' },
    eyebrow: { type: String, default: '' },
    // `dismissible` en false es para las hojas que exigen una respuesta
    // (ej. confirmar el motivo de una cancelación ya empezada).
    dismissible: { type: Boolean, default: true },
    maxHeight: { type: String, default: '85dvh' },
});

const emit = defineEmits(['close']);

const dragY = ref(0);
const dragging = ref(false);
let startY = 0;
let releaseOverlay = null;

function close() {
    if (!props.dismissible) return;
    emit('close');
}

// --- Arrastre para cerrar ---------------------------------------------------
// Solo cuenta el arrastre hacia abajo: tirar hacia arriba no estira la hoja
// (daría la impresión falsa de que hay más contenido escondido arriba).
function onPointerDown(event) {
    if (!props.dismissible) return;
    dragging.value = true;
    startY = event.clientY;
    event.currentTarget.setPointerCapture?.(event.pointerId);
}

function onPointerMove(event) {
    if (!dragging.value) return;
    dragY.value = Math.max(0, event.clientY - startY);
}

function onPointerUp() {
    if (!dragging.value) return;
    dragging.value = false;
    // 110px es el umbral: por debajo se entiende como "la moví sin querer" y
    // la hoja vuelve sola a su lugar.
    if (dragY.value > 110) {
        tapFeedback();
        close();
    }
    dragY.value = 0;
}

watch(() => props.open, (open) => {
    dragY.value = 0;
    if (open) {
        releaseOverlay = pushOverlay(close);
    } else {
        releaseOverlay?.();
        releaseOverlay = null;
    }
}, { immediate: true });

onBeforeUnmount(() => releaseOverlay?.());
</script>

<template>
    <Teleport to="body">
        <Transition name="sheet">
            <div v-if="open" class="sheet-layer" role="dialog" aria-modal="true" :aria-label="title || undefined">
                <div class="sheet-scrim" @click="close" />
                <section
                    class="sheet"
                    :style="{
                        maxHeight,
                        transform: dragY ? `translateY(${dragY}px)` : undefined,
                        transition: dragging ? 'none' : undefined,
                    }"
                >
                    <header
                        class="sheet__grip"
                        @pointerdown="onPointerDown"
                        @pointermove="onPointerMove"
                        @pointerup="onPointerUp"
                        @pointercancel="onPointerUp"
                    >
                        <span v-if="dismissible" class="sheet__handle" aria-hidden="true" />
                    </header>

                    <div v-if="title || eyebrow || $slots.header" class="sheet__head">
                        <slot name="header">
                            <div>
                                <p v-if="eyebrow" class="mobile-eyebrow">{{ eyebrow }}</p>
                                <h2 class="ui-title sheet__title">{{ title }}</h2>
                            </div>
                        </slot>
                        <button v-if="dismissible" type="button" class="sheet__close" aria-label="Cerrar" @click="close">
                            <AppIcon name="close" :size="18" />
                        </button>
                    </div>

                    <div class="sheet__body ui-scroll">
                        <slot />
                    </div>

                    <footer v-if="$slots.footer" class="sheet__footer">
                        <slot name="footer" />
                    </footer>
                </section>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
.sheet-layer {
    position: fixed;
    z-index: var(--z-overlay);
    inset: 0;
    display: flex;
    align-items: flex-end;
}

.sheet-scrim {
    position: absolute;
    inset: 0;
    background: var(--arka-scrim);
    backdrop-filter: blur(2px);
}

.sheet {
    position: relative;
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
    transition: transform var(--t-base) var(--ease-out);
}

/* Zona de agarre generosa: el asa se ve de 2.5rem, pero el área que responde
   al dedo ocupa todo el ancho y 1.6rem de alto. */
.sheet__grip {
    flex: 0 0 auto;
    padding: .65rem 0 .35rem;
    display: grid;
    place-items: center;
    touch-action: none;
    cursor: grab;
}

.sheet__handle {
    width: 2.5rem;
    height: .25rem;
    border-radius: var(--r-full);
    background: var(--arka-border-strong);
}

.sheet__head {
    flex: 0 0 auto;
    padding: .1rem var(--sp-4) var(--sp-3);
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--sp-4);
}

.sheet__title { font-size: 1.2rem; }

.sheet__close {
    flex: 0 0 auto;
    width: 2rem;
    height: 2rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: var(--arka-surface);
    color: var(--arka-muted);
}

.sheet__body {
    flex: 1 1 auto;
    min-height: 0;
    padding: 0 var(--sp-4) var(--sp-4);
}

.sheet__footer {
    flex: 0 0 auto;
    padding: var(--sp-3) var(--sp-4) calc(var(--sp-4) + env(safe-area-inset-bottom));
    border-top: 1px solid var(--arka-border);
    background: var(--arka-card);
}

.sheet__body:last-child { padding-bottom: calc(var(--sp-4) + env(safe-area-inset-bottom)); }

/* Entrada y salida: la hoja sube desde abajo mientras el fondo se oscurece. */
.sheet-enter-active .sheet, .sheet-leave-active .sheet { transition: transform var(--t-base) var(--ease-out); }
.sheet-enter-active .sheet-scrim, .sheet-leave-active .sheet-scrim { transition: opacity var(--t-base) linear; }
.sheet-enter-from .sheet, .sheet-leave-to .sheet { transform: translateY(100%); }
.sheet-enter-from .sheet-scrim, .sheet-leave-to .sheet-scrim { opacity: 0; }
</style>
