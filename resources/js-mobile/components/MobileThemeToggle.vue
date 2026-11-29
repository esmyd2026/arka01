<script setup>
import { ref } from 'vue';
import { toggleTheme } from '../services/theme';
import AppIcon from './ui/AppIcon.vue';
import { tapFeedback } from '../services/feedback';

const dark = ref(document.documentElement.classList.contains('dark'));

async function changeTheme() {
    tapFeedback();
    dark.value = (await toggleTheme()) === 'dark';
}
</script>

<template>
    <button
        class="theme-toggle"
        type="button"
        :aria-label="dark ? 'Usar tema claro' : 'Usar tema oscuro'"
        @click="changeTheme"
    >
        <!-- El ícono muestra a qué tema se va a cambiar, no en cuál estás: es la
             convención de los sistemas operativos y evita la duda de "¿esto me
             dice el estado o la acción?". -->
        <AppIcon :name="dark ? 'sun' : 'moon'" :size="19" />
    </button>
</template>

<style scoped>
.theme-toggle {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
    transition: transform var(--t-fast) var(--ease-spring);
}

.theme-toggle:active { transform: scale(.92); }
</style>
