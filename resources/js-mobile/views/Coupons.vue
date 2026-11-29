<script setup>
import { ref, onMounted } from 'vue';
import { Browser } from '@capacitor/browser';
import { fetchCoupons } from '../services/coupons';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';

// Cupones y beneficios de aliados.
//
// Cambios: el enlace del cupón abre en el navegador del sistema (antes era un
// <a target="_blank"> que dentro de la app de Capacitor no siempre abre nada), y
// cada cupón avisa cuándo se vence con días restantes en vez de solo la fecha —
// "vence en 3 días" mueve más que "vence el 14 de nov".
const user = ref(null);
const loading = ref(true);
const error = ref(null);
const coupons = ref([]);

function formatExpiry(dateString) {
    return new Date(dateString).toLocaleDateString('es-EC', { day: 'numeric', month: 'short', year: 'numeric' });
}

/** Días que faltan para el vencimiento; negativo si ya pasó. */
function daysLeft(dateString) {
    const diff = new Date(dateString).getTime() - Date.now();
    return Math.ceil(diff / 86400000);
}

function expiryMeta(dateString) {
    const days = daysLeft(dateString);
    if (days < 0) return { label: 'Vencido', tone: 'ui-pill--muted' };
    if (days === 0) return { label: 'Vence hoy', tone: 'ui-pill--danger' };
    if (days <= 3) return { label: `Vence en ${days} día${days === 1 ? '' : 's'}`, tone: 'ui-pill--danger' };
    if (days <= 14) return { label: `Vence en ${days} días`, tone: 'ui-pill--warn' };
    return { label: `Hasta el ${formatExpiry(dateString)}`, tone: 'ui-pill--muted' };
}

function openCoupon(url) {
    // Browser de Capacitor en vez de target="_blank": dentro del WebView de la
    // app, un enlace nuevo no abre ventana y el toque quedaba sin efecto.
    Browser.open({ url });
}

onMounted(async () => {
    user.value = await getStoredUser();
    try {
        coupons.value = await fetchCoupons();
    } catch (e) {
        error.value = e.message || 'No se pudieron cargar los cupones.';
    } finally {
        loading.value = false;
    }
});
</script>

<template>
    <MobileShell
        v-if="user"
        :role="user.role"
        :user-name="user.name"
        title="Cupones"
        :subtitle="`Beneficios para ${user.role === 'conductor' ? 'conductores' : 'clientes'} de Arka01`"
        back
    >
        <main class="mobile-page coupons">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 11rem" />
                <span class="ui-skeleton" style="height: 11rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <section v-else-if="!coupons.length" class="empty">
                <span class="empty__icon"><AppIcon name="ticket" :size="26" /></span>
                <h2 class="ui-section-title">Todavía no hay cupones</h2>
                <p class="ui-dim">
                    Cuando haya promociones de aliados disponibles para ti, las vas a encontrar acá.
                </p>
            </section>

            <article v-for="coupon in coupons" :key="coupon.id" class="coupon">
                <img v-if="coupon.image_url" :src="coupon.image_url" :alt="coupon.title" class="coupon__image" loading="lazy">

                <div class="coupon__body">
                    <div class="coupon__head">
                        <h2 class="ui-section-title">{{ coupon.title }}</h2>
                        <span v-if="coupon.expires_at" class="ui-pill" :class="expiryMeta(coupon.expires_at).tone">
                            {{ expiryMeta(coupon.expires_at).label }}
                        </span>
                    </div>

                    <p v-if="coupon.description" class="ui-dim">{{ coupon.description }}</p>

                    <!-- El código, cuando el cupón trae uno, en un recuadro que
                         se distingue del resto del texto. -->
                    <p v-if="coupon.code" class="coupon__code ui-num">{{ coupon.code }}</p>

                    <AppButton
                        v-if="coupon.button_url"
                        block
                        icon-right="arrow-right"
                        @click="openCoupon(coupon.button_url)"
                    >
                        {{ coupon.button_label || 'Ver el beneficio' }}
                    </AppButton>
                </div>
            </article>
        </main>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 11rem" />
    </main>
</template>

<style scoped>
.coupons { display: grid; gap: var(--sp-3); align-content: start; }
.loading { display: grid; gap: var(--sp-3); }

.empty { padding: var(--sp-8) var(--sp-4); display: grid; justify-items: center; gap: var(--sp-2); text-align: center; }
.empty__icon {
    width: 3.25rem;
    height: 3.25rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.empty p { max-width: 21rem; }

.coupon {
    overflow: hidden;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-2);
}

.coupon__image { display: block; width: 100%; aspect-ratio: 16 / 9; object-fit: cover; background: var(--arka-surface); }
.coupon__body { padding: var(--sp-3); display: grid; gap: var(--sp-2); }
.coupon__head { display: flex; align-items: flex-start; justify-content: space-between; gap: var(--sp-2); }

.coupon__code {
    margin: 0;
    padding: .6rem;
    border: 1px dashed var(--arka-primary-ring);
    border-radius: var(--r-md);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
    font-size: var(--fs-section);
    font-weight: 800;
    letter-spacing: .08em;
    text-align: center;
}
</style>
