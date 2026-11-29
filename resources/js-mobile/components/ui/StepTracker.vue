<script setup>
import { computed } from 'vue';
import AppIcon from './AppIcon.vue';

// Progreso del viaje en una línea.
//
// Antes eran cuatro círculos numerados (1·2·3·4) con una raya entre ellos: se
// veía cuántos pasos había, pero no cuál era el de ahora. Acá el paso actual
// es el único con nombre visible y con un punto que late; los anteriores
// quedan con un tilde y los siguientes, apagados. Así se responde la única
// pregunta que importa mirando el teléfono de reojo: "¿en qué momento del
// viaje estoy?".
const props = defineProps({
    // [{ key, label, done }]
    steps: { type: Array, required: true },
    // Índice del paso en curso; -1 cuando el viaje terminó o se canceló.
    current: { type: Number, default: 0 },
});

const percent = computed(() => {
    const done = props.steps.filter((step) => step.done).length;
    if (!props.steps.length) return 0;
    return Math.min(100, (done / props.steps.length) * 100);
});
</script>

<template>
    <div class="steps" role="list" :aria-label="`Paso ${current + 1} de ${steps.length}`">
        <div class="steps__track" aria-hidden="true">
            <span class="steps__fill" :style="{ width: `${percent}%` }" />
        </div>
        <ol class="steps__list">
            <li
                v-for="(step, index) in steps"
                :key="step.key"
                role="listitem"
                class="steps__item"
                :class="{ done: step.done, current: index === current }"
            >
                <span class="steps__dot">
                    <AppIcon v-if="step.done" name="check" :size="11" :stroke="3" />
                </span>
                <small>{{ step.label }}</small>
            </li>
        </ol>
    </div>
</template>

<style scoped>
.steps { display: grid; gap: .55rem; }

.steps__track {
    height: .28rem;
    overflow: hidden;
    border-radius: var(--r-full);
    background: var(--arka-track);
}

.steps__fill {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: var(--arka-primary);
    transition: width var(--t-slow) var(--ease-out);
}

.steps__list {
    margin: 0;
    padding: 0;
    display: grid;
    grid-auto-flow: column;
    grid-auto-columns: 1fr;
    gap: .25rem;
    list-style: none;
}

.steps__item {
    min-width: 0;
    display: grid;
    justify-items: center;
    gap: .2rem;
}

.steps__item small {
    color: var(--arka-faint);
    font-size: var(--fs-micro);
    font-weight: 700;
    letter-spacing: .02em;
    text-align: center;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 100%;
}

.steps__dot {
    width: .95rem;
    height: .95rem;
    display: grid;
    place-items: center;
    border: 2px solid var(--arka-track);
    border-radius: 50%;
    background: var(--arka-card);
    color: var(--arka-on-primary);
    transition: background var(--t-base) linear, border-color var(--t-base) linear;
}

.steps__item.done .steps__dot { border-color: var(--arka-primary); background: var(--arka-primary); }
.steps__item.done small { color: var(--arka-muted); }

/* El paso en curso es el único que llama la atención: texto en color de marca
   y un halo que late despacio. */
.steps__item.current .steps__dot {
    border-color: var(--arka-primary);
    background: var(--arka-card);
    animation: step-pulse 1.8s var(--ease-in-out) infinite;
}

.steps__item.current small { color: var(--arka-primary); }

@keyframes step-pulse {
    0%, 100% { box-shadow: 0 0 0 0 var(--arka-primary-ring); }
    50% { box-shadow: 0 0 0 .32rem var(--arka-primary-ring); }
}
</style>
