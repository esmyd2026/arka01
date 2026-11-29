<script setup>
import { nextTick, onMounted, ref, watch } from 'vue';

// Casillas para el código de 6 dígitos que llega por WhatsApp.
//
// Un solo campo de texto obligaría a cambiar de app, copiar el código y volver
// a pegarlo sin equivocarse. Acá: teclado numérico de entrada, el foco salta
// solo a la casilla siguiente, Borrar vuelve a la anterior, y pegar el código
// completo (o que Android lo autocomplete desde la notificación) llena las seis
// de una vez y envía el formulario sin un toque más.
const props = defineProps({
    modelValue: { type: String, default: '' },
    length: { type: Number, default: 6 },
    disabled: { type: Boolean, default: false },
    invalid: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'complete']);

const boxes = ref([]);
const digits = ref(Array.from({ length: props.length }, () => ''));

function sync() {
    const value = digits.value.join('');
    emit('update:modelValue', value);
    if (value.length === props.length) emit('complete', value);
}

function focusBox(index) {
    nextTick(() => boxes.value[index]?.focus());
}

function onInput(index, event) {
    const raw = event.target.value.replace(/\D/g, '');

    // Pegado o autocompletado: se reparte el número entero entre las casillas
    // desde la actual, en vez de quedarse con el primer dígito.
    if (raw.length > 1) {
        raw.split('').forEach((digit, offset) => {
            if (index + offset < props.length) digits.value[index + offset] = digit;
        });
        const next = Math.min(props.length - 1, index + raw.length);
        focusBox(next);
        sync();
        return;
    }

    digits.value[index] = raw;
    event.target.value = raw;

    if (raw && index < props.length - 1) focusBox(index + 1);
    sync();
}

function onKeydown(index, event) {
    if (event.key === 'Backspace' && !digits.value[index] && index > 0) {
        // Borrar en una casilla vacía retrocede y limpia la anterior: es lo que
        // la gente espera al corregir un dígito mal tipeado.
        event.preventDefault();
        digits.value[index - 1] = '';
        focusBox(index - 1);
        sync();
        return;
    }
    if (event.key === 'ArrowLeft' && index > 0) focusBox(index - 1);
    if (event.key === 'ArrowRight' && index < props.length - 1) focusBox(index + 1);
}

// Permite limpiar el código desde la vista (ej. tras un código rechazado).
watch(() => props.modelValue, (value) => {
    if (value === digits.value.join('')) return;
    const incoming = (value || '').replace(/\D/g, '').slice(0, props.length).split('');
    digits.value = Array.from({ length: props.length }, (_, index) => incoming[index] ?? '');
});

onMounted(() => focusBox(0));

defineExpose({ focus: () => focusBox(0) });
</script>

<template>
    <div class="code" :class="{ invalid }" role="group" aria-label="Código de verificación">
        <input
            v-for="(digit, index) in digits"
            :key="index"
            :ref="(element) => (boxes[index] = element)"
            :value="digit"
            class="code__box"
            type="text"
            inputmode="numeric"
            autocomplete="one-time-code"
            :aria-label="`Dígito ${index + 1} de ${length}`"
            :disabled="disabled"
            maxlength="6"
            @input="onInput(index, $event)"
            @keydown="onKeydown(index, $event)"
            @focus="$event.target.select()"
        >
    </div>
</template>

<style scoped>
.code {
    display: grid;
    grid-template-columns: repeat(v-bind('length'), 1fr);
    gap: var(--sp-2);
}

.code__box {
    width: 100%;
    min-width: 0;
    height: 3.4rem;
    padding: 0;
    border: 1.5px solid var(--arka-border-strong);
    border-radius: var(--r-md);
    outline: none;
    background: var(--arka-field);
    color: var(--arka-text);
    font-size: 1.35rem;
    font-weight: 750;
    font-variant-numeric: tabular-nums;
    text-align: center;
    transition: border-color var(--t-fast) linear, box-shadow var(--t-fast) linear;
}

.code__box:focus {
    border-color: var(--arka-primary);
    box-shadow: 0 0 0 3px var(--arka-primary-ring);
}

.code.invalid .code__box { border-color: var(--arka-danger); }

@media (max-width: 360px) {
    .code { gap: .3rem; }
    .code__box { height: 3rem; font-size: 1.15rem; }
}
</style>
