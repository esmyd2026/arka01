<script setup>
import { computed, ref } from 'vue';
import AppIcon from './AppIcon.vue';
import { confirmFeedback, tapFeedback } from '../../services/feedback';

// Deslizar para confirmar, en vez de un toque.
//
// Se usa en las acciones del viaje que no se pueden deshacer: completar la
// carrera y activar la alerta de emergencia. El conductor está manejando y con
// el teléfono en el soporte; un botón normal del ancho de la pantalla se toca
// sin querer con el pulgar al agarrar el aparato, y "completar carrera" por
// accidente le cierra el viaje al cliente a mitad de camino. Deslizar exige una
// intención que un roce no produce, sin agregar un diálogo de confirmación que
// obligue a leer y tocar dos veces más.
const props = defineProps({
    label: { type: String, required: true },
    icon: { type: String, default: 'check' },
    loading: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    variant: { type: String, default: 'primary' }, // primary | danger
});

const emit = defineEmits(['confirm']);

const track = ref(null);
const progress = ref(0); // 0 a 1
const dragging = ref(false);
let startX = 0;
let maxTravel = 0;

const blocked = computed(() => props.disabled || props.loading);
const ready = computed(() => progress.value > .88);

function onPointerDown(event) {
    if (blocked.value) return;
    dragging.value = true;
    startX = event.clientX;
    // El recorrido útil es el ancho de la pista menos el del tirador.
    maxTravel = (track.value?.offsetWidth ?? 280) - 56;
    event.currentTarget.setPointerCapture?.(event.pointerId);
}

function onPointerMove(event) {
    if (!dragging.value || !maxTravel) return;
    const next = Math.min(1, Math.max(0, (event.clientX - startX) / maxTravel));
    // Un pulso al cruzar el punto de no retorno: se siente cuándo soltar, sin
    // tener que mirar la pantalla.
    if (next > .88 && progress.value <= .88) tapFeedback();
    progress.value = next;
}

function onPointerUp() {
    if (!dragging.value) return;
    dragging.value = false;

    if (ready.value) {
        confirmFeedback();
        emit('confirm');
    }

    // Vuelve siempre al inicio: si la acción salió bien, la pantalla cambia de
    // paso; si falló, la pista queda lista para reintentar.
    progress.value = 0;
}
</script>

<template>
    <div
        ref="track"
        class="swipe"
        :class="[`swipe--${variant}`, { blocked, ready }]"
        :style="{ '--swipe-progress': progress }"
        role="button"
        tabindex="0"
        :aria-label="`${label} (desliza para confirmar)`"
        :aria-disabled="blocked"
        :aria-busy="loading"
        @keydown.enter.prevent="!blocked && emit('confirm')"
        @keydown.space.prevent="!blocked && emit('confirm')"
    >
        <span class="swipe__fill" :style="{ width: `${progress * 100}%` }" aria-hidden="true" />

        <span class="swipe__label">
            <template v-if="loading">Procesando…</template>
            <template v-else>{{ label }}</template>
        </span>

        <span
            class="swipe__knob"
            :style="{ transform: `translateX(${progress * ((track?.offsetWidth ?? 280) - 56)}px)`, transition: dragging ? 'none' : undefined }"
            @pointerdown="onPointerDown"
            @pointermove="onPointerMove"
            @pointerup="onPointerUp"
            @pointercancel="onPointerUp"
        >
            <span v-if="loading" class="mobile-spinner" />
            <AppIcon v-else :name="ready ? icon : 'arrow-right'" :size="20" :stroke="2.2" />
        </span>
    </div>
</template>

<style scoped>
.swipe {
    position: relative;
    height: 3.5rem;
    overflow: hidden;
    border-radius: var(--r-md);
    background: var(--arka-primary-soft);
    border: 1px solid var(--arka-primary-ring);
    user-select: none;
    touch-action: pan-y;
}

.swipe.blocked { opacity: .5; }

.swipe__fill {
    position: absolute;
    inset: 0 auto 0 0;
    background: var(--arka-primary);
    opacity: .22;
}

.swipe__label {
    position: absolute;
    inset: 0;
    display: grid;
    place-items: center;
    padding-left: 2.6rem;
    color: var(--arka-primary);
    font-size: var(--fs-body);
    font-weight: 750;
    /* El texto se desvanece mientras el tirador avanza sobre él. */
    opacity: calc(1 - var(--swipe-progress, 0));
    pointer-events: none;
}

.swipe__knob {
    position: absolute;
    top: .3rem;
    left: .3rem;
    width: 2.9rem;
    height: 2.9rem;
    display: grid;
    place-items: center;
    border-radius: calc(var(--r-md) - .15rem);
    background: var(--arka-primary);
    color: var(--arka-on-primary);
    box-shadow: var(--sh-2);
    touch-action: none;
    cursor: grab;
    transition: transform var(--t-base) var(--ease-out);
}

.swipe--danger { background: var(--arka-danger-soft); border-color: color-mix(in srgb, var(--arka-danger) 32%, transparent); }
.swipe--danger .swipe__fill { background: var(--arka-danger); }
.swipe--danger .swipe__label { color: var(--arka-danger); }
.swipe--danger .swipe__knob { background: var(--arka-danger); color: #fff; }
</style>
