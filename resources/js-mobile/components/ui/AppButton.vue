<script setup>
import { computed } from 'vue';
import AppIcon from './AppIcon.vue';

// Una sola jerarquía de botones para toda la app.
//
// Antes convivían ocho clases distintas (mobile-button, primary-btn,
// secondary-btn, danger-btn, ghost-btn, accept-btn, cancel-btn, sos-button),
// cada una con su propio alto, radio y sombra escritos en el CSS de su vista.
// El resultado: en la misma pantalla el botón de confirmar y el de cancelar se
// veían de dos familias distintas, y no había forma de saber de un vistazo
// cuál era la acción principal. Acá hay cuatro niveles y uno solo por pantalla
// puede ser `primary`.
const props = defineProps({
    variant: { type: String, default: 'primary' }, // primary | secondary | ghost | danger
    size: { type: String, default: 'md' },         // sm | md | lg
    icon: { type: String, default: '' },
    iconRight: { type: String, default: '' },
    loading: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    block: { type: Boolean, default: false },
    // Declarado como prop (y no dejado al paso de atributos) para que
    // `type="submit"` y `form="..."` funcionen igual siempre: así un botón que
    // está fuera del <form> —por ejemplo en el pie de una hoja— puede enviarlo.
    type: { type: String, default: 'button' },
    // Renderiza como RouterLink cuando se le pasa un destino, para no tener
    // que duplicar los estilos en los enlaces que se ven como botón.
    to: { type: [Object, String], default: null },
});

const tag = computed(() => (props.to ? 'RouterLink' : 'button'));
const isBlocked = computed(() => props.disabled || props.loading);
const iconSize = computed(() => ({ sm: 16, md: 18, lg: 20 }[props.size] ?? 18));
</script>

<template>
    <component
        :is="tag"
        class="btn"
        :class="[`btn--${variant}`, `btn--${size}`, { 'btn--block': block, 'btn--loading': loading }]"
        :to="to || undefined"
        :type="to ? undefined : type"
        :disabled="to ? undefined : isBlocked"
        :aria-busy="loading ? 'true' : undefined"
        :aria-disabled="isBlocked ? 'true' : undefined"
    >
        <span v-if="loading" class="mobile-spinner" />
        <AppIcon v-else-if="icon" :name="icon" :size="iconSize" />
        <span class="btn__label"><slot /></span>
        <AppIcon v-if="iconRight && !loading" :name="iconRight" :size="iconSize" class="btn__trailing" />
    </component>
</template>

<style scoped>
.btn {
    min-width: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-2);
    border: 1px solid transparent;
    border-radius: var(--r-md);
    font-weight: 700;
    text-decoration: none;
    white-space: nowrap;
    /* El rebote al soltar es lo que hace que un botón se sienta físico. */
    transition: transform var(--t-fast) var(--ease-out),
                opacity var(--t-fast) linear,
                background var(--t-fast) linear;
}

.btn:active:not([aria-disabled='true']) { transform: scale(.97); }
.btn[aria-disabled='true'] { opacity: .45; cursor: default; box-shadow: none; }
.btn--block { width: 100%; }
.btn__label { min-width: 0; overflow: hidden; text-overflow: ellipsis; }
.btn__label:empty { display: none; }
.btn__trailing { margin-left: -.1rem; }

/* Tamaños: `lg` es el alto de las acciones principales del flujo (pedir,
   aceptar, completar); `sm` el de las acciones dentro de una tarjeta. */
.btn--sm { min-height: 2.25rem; padding: 0 .7rem; font-size: var(--fs-sm); }
.btn--md { min-height: 2.875rem; padding: 0 1rem; font-size: var(--fs-body); }
.btn--lg { min-height: 3.375rem; padding: 0 1.25rem; font-size: 1rem; letter-spacing: -.01em; }

.btn--primary {
    background: var(--arka-primary);
    color: var(--arka-on-primary);
    box-shadow: var(--sh-brand);
}

.btn--secondary {
    border-color: var(--arka-primary-ring);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}

.btn--ghost {
    background: transparent;
    color: var(--arka-muted);
}

.btn--ghost:active:not([aria-disabled='true']) { background: var(--arka-surface); }

.btn--danger {
    border-color: color-mix(in srgb, var(--arka-danger) 30%, transparent);
    background: var(--arka-danger-soft);
    color: var(--arka-danger);
}
</style>
