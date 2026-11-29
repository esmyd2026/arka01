<script setup>
import { ref, computed, onMounted } from 'vue';
import { fetchMyPlan } from '../services/plan';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';

// Mi plan: qué plan tengo, cuánto cupo usé y qué incluye.
//
// Antes el cupo era una frase ("3 / 5 flotas"): hay que leerla y hacer la
// cuenta para saber si queda lugar. Ahora va con una barra, que se entiende sin
// leer, y el estado de la suscripción es una píldora con color en vez de texto
// suelto que se confundía con el nombre del plan.
const user = ref(null);
const loading = ref(true);
const error = ref(null);
const plan = ref(null);

const STATUS_META = {
    active: { label: 'Activo', tone: '' },
    grace: { label: 'En periodo de gracia', tone: 'ui-pill--warn' },
    expired: { label: 'Vencido', tone: 'ui-pill--danger' },
    none: { label: 'Plan gratuito', tone: 'ui-pill--muted' },
};

const status = computed(() => STATUS_META[plan.value?.current_plan?.subscription_status] ?? null);

// Cupo usado según el rol: cada tipo de cuenta mide su límite en otra unidad
// (clientes para el conductor, flotas para el cliente, unidades para la
// cooperativa), pero la forma de mostrarlo es la misma.
const usage = computed(() => {
    if (!plan.value) return null;
    const current = plan.value.current_plan;

    const byOwner = {
        driver: { used: plan.value.used_clients, max: current.max_clients, unit: 'clientes de confianza' },
        client: { used: plan.value.used_fleets, max: current.max_fleets, unit: 'flotas' },
    }[plan.value.owner_type] ?? { used: plan.value.used_units, max: current.max_units, unit: 'unidades' };

    return {
        ...byOwner,
        // Sin límite la barra queda vacía a propósito: no hay nada que "llenar".
        percent: byOwner.max ? Math.min(100, (byOwner.used / byOwner.max) * 100) : 0,
        unlimited: byOwner.max === null,
    };
});

const secondaryLabel = computed(() => {
    if (!plan.value || plan.value.owner_type !== 'client') return null;
    const max = plan.value.current_plan.max_drivers_per_fleet;
    return `Hasta ${max === null ? '∞' : max} conductores por flota`;
});

const features = computed(() => {
    if (!plan.value || plan.value.owner_type !== 'driver') return [];
    const current = plan.value.current_plan;

    return [
        current.public_visibility ? 'Apareces en el directorio público' : null,
        current.priority_listing ? 'Sales primero en el directorio' : null,
        current.verified_badge ? 'Insignia de conductor verificado' : null,
        current.express_enabled ? 'Puedes postularte a Expresos' : null,
        current.van_trips_enabled ? 'Puedes publicar viajes tipo Van' : null,
    ].filter(Boolean);
});

function formatDate(value) {
    return new Date(value).toLocaleDateString('es-EC', { day: 'numeric', month: 'long', year: 'numeric' });
}

onMounted(async () => {
    user.value = await getStoredUser();
    try {
        plan.value = await fetchMyPlan();
    } catch (e) {
        error.value = e.message || 'No se pudo cargar tu plan.';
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
        title="Mi plan"
        subtitle="Suscripción y beneficios"
        back
    >
        <main class="mobile-page plan">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 7rem" />
                <span class="ui-skeleton" style="height: 6rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <template v-else-if="plan">
                <!-- Plan vigente -->
                <section class="current">
                    <div class="current__head">
                        <span class="current__icon"><AppIcon name="crown" :size="20" /></span>
                        <div class="current__copy">
                            <small class="ui-label">Plan vigente</small>
                            <h1 class="ui-title">{{ plan.current_plan.plan_name }}</h1>
                        </div>
                        <span v-if="status" class="ui-pill" :class="status.tone">{{ status.label }}</span>
                    </div>
                    <p v-if="plan.current_plan.expires_at" class="current__expiry">
                        <AppIcon name="calendar" :size="14" />
                        Vence el {{ formatDate(plan.current_plan.expires_at) }}
                    </p>
                </section>

                <!-- Cupo usado, con barra -->
                <section v-if="usage" class="usage">
                    <div class="usage__row">
                        <span class="ui-label">Cupo usado</span>
                        <strong class="ui-num">
                            {{ usage.used }} de {{ usage.unlimited ? '∞' : usage.max }}
                        </strong>
                    </div>
                    <div class="usage__track"><i :style="{ width: `${usage.percent}%` }" /></div>
                    <small class="ui-dim">{{ usage.unit }}{{ usage.unlimited ? ' · sin límite en este plan' : '' }}</small>
                    <small v-if="secondaryLabel" class="ui-dim">{{ secondaryLabel }}</small>
                </section>

                <!-- Beneficios incluidos -->
                <section v-if="features.length" class="features">
                    <h2 class="ui-label">Incluye</h2>
                    <ul>
                        <li v-for="feature in features" :key="feature">
                            <AppIcon name="check-circle" :size="17" />
                            <span>{{ feature }}</span>
                        </li>
                    </ul>
                </section>

                <!-- Historial de cambios -->
                <section v-if="plan.changes?.length" class="history">
                    <h2 class="ui-label">Cambios de plan</h2>
                    <div v-for="change in plan.changes" :key="change.id" class="change">
                        <span class="change__dot" aria-hidden="true" />
                        <div class="change__copy">
                            <strong>{{ change.old_plan?.name || 'Gratis' }} → {{ change.new_plan.name }}</strong>
                            <small>{{ formatDate(change.changed_at) }}</small>
                        </div>
                    </div>
                </section>

                <p class="note">
                    <AppIcon name="info" :size="15" />
                    Los cambios de plan se gestionan desde el sitio web de Arka01 o con el equipo de soporte.
                </p>
            </template>
        </main>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 7rem" />
        <span class="ui-skeleton" style="height: 6rem" />
    </main>
</template>

<style scoped>
.plan { display: grid; gap: var(--sp-4); align-content: start; }
.loading { display: grid; gap: var(--sp-3); }

.current {
    padding: var(--sp-4);
    display: grid;
    gap: var(--sp-3);
    border: 1px solid var(--arka-primary-ring);
    border-radius: var(--r-xl);
    background: var(--arka-success-panel);
}
.current__head { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: var(--sp-3); }
.current__icon {
    width: 2.75rem;
    height: 2.75rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-card);
    color: var(--arka-primary);
}
.current__copy { min-width: 0; display: grid; gap: .1rem; }
.current__expiry { margin: 0; display: flex; align-items: center; gap: .35rem; color: var(--arka-muted); font-size: var(--fs-xs); }

.usage { display: grid; gap: var(--sp-2); }
.usage__row { display: flex; align-items: baseline; justify-content: space-between; gap: var(--sp-3); }
.usage__row strong { font-size: var(--fs-section); }
.usage__track { height: .5rem; overflow: hidden; border-radius: var(--r-full); background: var(--arka-track); }
.usage__track i { display: block; height: 100%; border-radius: inherit; background: var(--arka-primary); transition: width var(--t-slow) var(--ease-out); }

.features { display: grid; gap: var(--sp-2); }
.features ul { margin: 0; padding: 0; display: grid; gap: var(--sp-2); list-style: none; }
.features li { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: var(--sp-2); font-size: var(--fs-sm); }
.features :deep(.app-icon) { color: var(--arka-primary); }

.history { display: grid; gap: var(--sp-2); }
.change { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: var(--sp-3); padding: .4rem 0; }
.change__dot { width: .5rem; height: .5rem; border-radius: 50%; background: var(--arka-primary); }
.change__copy { min-width: 0; display: grid; gap: .1rem; }
.change__copy strong { font-size: var(--fs-sm); }
.change__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

.note {
    margin: 0;
    display: flex;
    align-items: flex-start;
    gap: .4rem;
    color: var(--arka-faint);
    font-size: var(--fs-xs);
    line-height: 1.45;
}
.note :deep(.app-icon) { margin-top: .1rem; }
</style>
