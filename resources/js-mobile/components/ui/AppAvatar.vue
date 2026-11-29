<script setup>
import { computed } from 'vue';

// Avatar con inicial. El color de fondo no es aleatorio ni siempre el verde de
// marca: se deriva del nombre, así la misma persona tiene siempre el mismo
// color en la lista de solicitudes, en el chat y en el historial. Eso ayuda a
// reconocer de un vistazo "este es el mismo cliente de antes" sin leer.
const props = defineProps({
    name: { type: String, default: '' },
    size: { type: [Number, String], default: 40 },
    photo: { type: String, default: '' },
});

// Matices que combinan con la paleta (verde, teal, azul, violeta, ámbar,
// terracota) — ninguno compite con el verde primario de las acciones.
const HUES = [162, 186, 210, 266, 32, 10];

const initial = computed(() => props.name?.trim()?.charAt(0)?.toUpperCase() || '?');
const hue = computed(() => {
    const name = props.name || '';
    let sum = 0;
    for (let i = 0; i < name.length; i += 1) sum += name.charCodeAt(i);
    return HUES[sum % HUES.length];
});
const px = computed(() => (typeof props.size === 'number' ? `${props.size}px` : props.size));
</script>

<template>
    <span
        class="avatar"
        :style="{
            width: px,
            height: px,
            '--avatar-hue': hue,
            fontSize: `calc(${px} * .4)`,
        }"
        :aria-label="name || undefined"
        role="img"
    >
        <img v-if="photo" :src="photo" :alt="name" decoding="async" loading="lazy">
        <template v-else>{{ initial }}</template>
    </span>
</template>

<style scoped>
.avatar {
    flex: 0 0 auto;
    display: grid;
    place-items: center;
    overflow: hidden;
    border-radius: 50%;
    background: hsl(var(--avatar-hue) 42% 92%);
    color: hsl(var(--avatar-hue) 52% 26%);
    font-weight: 800;
    letter-spacing: -.02em;
    user-select: none;
}

:global(.dark) .avatar {
    background: hsl(var(--avatar-hue) 34% 20%);
    color: hsl(var(--avatar-hue) 58% 74%);
}

.avatar img { width: 100%; height: 100%; object-fit: cover; }
</style>
