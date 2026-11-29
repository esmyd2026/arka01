<script setup>
import AppIcon from './AppIcon.vue';

// Selector de una opción entre pocas (2 a 4), al estilo del control segmentado
// nativo. Reemplaza los grupos de botones que cada vista armaba por su cuenta
// ("Mi flota / Cooperativa / Red pública", "Efectivo / Transferencia"), donde
// la opción activa se marcaba solo con un cambio de color apenas visible.
//
// Acá el indicador es una pastilla que se desliza: se entiende cuál está
// elegida incluso de reojo, y el movimiento deja claro que las opciones son
// alternativas entre sí y no tres botones independientes.
const props = defineProps({
    // [{ value, label, icon?, hint? }]
    options: { type: Array, required: true },
    modelValue: { type: [String, Number], default: null },
    ariaLabel: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue']);

function activeIndex() {
    const found = props.options.findIndex((option) => option.value === props.modelValue);
    return found < 0 ? 0 : found;
}
</script>

<template>
    <div class="segmented" role="tablist" :aria-label="ariaLabel || undefined">
        <span
            class="segmented__thumb"
            aria-hidden="true"
            :style="{
                width: `calc((100% - .4rem) / ${options.length})`,
                transform: `translateX(calc(${activeIndex()} * 100%))`,
            }"
        />
        <button
            v-for="option in options"
            :key="option.value"
            type="button"
            role="tab"
            class="segmented__item"
            :class="{ active: option.value === modelValue }"
            :aria-selected="option.value === modelValue"
            @click="emit('update:modelValue', option.value)"
        >
            <AppIcon v-if="option.icon" :name="option.icon" :size="16" />
            <span>{{ option.label }}</span>
        </button>
    </div>
</template>

<style scoped>
.segmented {
    position: relative;
    display: flex;
    padding: .2rem;
    border-radius: var(--r-md);
    background: var(--arka-surface);
}

.segmented__thumb {
    position: absolute;
    z-index: 0;
    top: .2rem;
    left: .2rem;
    bottom: .2rem;
    border-radius: calc(var(--r-md) - .15rem);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
    transition: transform var(--t-base) var(--ease-out);
}

.segmented__item {
    position: relative;
    z-index: 1;
    flex: 1 1 0;
    min-width: 0;
    min-height: 2.4rem;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: .35rem;
    border: 0;
    border-radius: calc(var(--r-md) - .15rem);
    background: transparent;
    color: var(--arka-muted);
    font-size: var(--fs-sm);
    font-weight: 650;
    transition: color var(--t-base) linear;
}

.segmented__item span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.segmented__item.active { color: var(--arka-text); font-weight: 750; }
</style>
