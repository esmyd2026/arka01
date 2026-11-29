<script setup>
import AppIcon from './AppIcon.vue';
import { toasts, dismissToast } from '../../services/feedback';

// Se monta una sola vez en App.vue. Los avisos salen arriba y no abajo a
// propósito: abajo están la barra de navegación y la hoja del viaje, que es
// justo donde está el dedo — un aviso ahí taparía el botón que la persona
// acaba de tocar.
</script>

<template>
    <Teleport to="body">
        <div class="toast-host" role="status" aria-live="polite">
            <TransitionGroup name="toast">
                <button
                    v-for="toast in toasts"
                    :key="toast.id"
                    type="button"
                    class="toast"
                    :class="`toast--${toast.type}`"
                    @click="dismissToast(toast.id)"
                >
                    <AppIcon v-if="toast.icon" :name="toast.icon" :size="18" />
                    <span>{{ toast.message }}</span>
                </button>
            </TransitionGroup>
        </div>
    </Teleport>
</template>

<style scoped>
.toast-host {
    position: fixed;
    z-index: var(--z-toast);
    top: calc(.6rem + env(safe-area-inset-top));
    right: .75rem;
    left: .75rem;
    display: grid;
    gap: var(--sp-2);
    justify-items: center;
    /* El contenedor no intercepta toques; cada aviso sí, para poder cerrarlo. */
    pointer-events: none;
}

.toast {
    pointer-events: auto;
    max-width: min(32rem, 100%);
    padding: .7rem .9rem;
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-md);
    background: var(--arka-elevated);
    color: var(--arka-text);
    box-shadow: var(--sh-3);
    font-size: var(--fs-sm);
    font-weight: 600;
    text-align: left;
    line-height: 1.4;
}

.toast--success { border-color: var(--arka-primary-ring); color: var(--arka-text); }
.toast--success :deep(.app-icon) { color: var(--arka-primary); }
.toast--error { border-color: color-mix(in srgb, var(--arka-danger) 34%, transparent); }
.toast--error :deep(.app-icon) { color: var(--arka-danger); }

.toast-enter-active, .toast-leave-active { transition: transform var(--t-base) var(--ease-out), opacity var(--t-base) linear; }
.toast-enter-from, .toast-leave-to { transform: translateY(-.6rem); opacity: 0; }
.toast-leave-active { position: absolute; }
</style>
