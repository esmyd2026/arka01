<script setup>
import { computed, ref, onMounted } from 'vue';
import { fetchDriverStats } from '../services/driverStats';
import { getStoredUser } from '../services/auth';
import { formatCurrency } from '../utils/currency';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';

// Mis indicadores: ganancias, medalla y desempeño del conductor.
//
// Dos cambios: la ganancia diaria pasó de una lista de números a barras, que es
// como se lee una tendencia de un vistazo ("¿vengo mejor o peor que ayer?"), y
// el progreso hacia la siguiente medalla ahora se ve como barra en vez de una
// frase con una resta ("faltan 37 puntos").
const user = ref(null);
const loading = ref(true);
const error = ref(null);
const stats = ref(null);

const STATUS_LABELS = { completed: 'Completada', cancelled: 'Cancelada', in_progress: 'En curso', scheduled: 'Programada' };

// Moneda del país del conductor (pedido explícito del usuario: "arka01 debe
// funcionar en cualquier país") — antes '$'+toFixed(2) fijo acá.
function money(value) {
    return formatCurrency(value, user.value?.country);
}

function formatDate(dateString) {
    return new Date(dateString).toLocaleDateString('es-EC', { day: 'numeric', month: 'short' });
}

// Progreso hacia la medalla siguiente, en porcentaje sobre el tramo actual
// (no sobre cero): así la barra refleja cuánto falta de este nivel y no el
// total histórico, que siempre se vería casi lleno.
const tierProgress = computed(() => {
    const game = stats.value?.gamification;
    if (!game?.next_tier) return null;

    const floor = game.tier?.min_points ?? 0;
    const ceiling = game.next_tier.min_points;
    const span = ceiling - floor;
    if (span <= 0) return null;

    return {
        percent: Math.min(100, Math.max(0, ((game.total_points - floor) / span) * 100)),
        missing: Math.max(0, ceiling - game.total_points),
        nextName: game.next_tier.name,
    };
});

// Barras de ganancia diaria: la altura es relativa al mejor día del tramo, y
// nunca baja de un mínimo visible para que un día en cero igual se distinga de
// "no hay dato".
const dailyBars = computed(() => {
    const days = stats.value?.daily_earnings ?? [];
    const top = Math.max(...days.map((day) => Number(day.value) || 0), 0);

    return days.map((day) => ({
        label: day.label,
        value: Number(day.value) || 0,
        height: top > 0 ? Math.max(6, (Number(day.value) / top) * 100) : 6,
    }));
});

const bestDay = computed(() => Math.max(...dailyBars.value.map((day) => day.value), 0));

onMounted(async () => {
    user.value = await getStoredUser();
    try {
        stats.value = await fetchDriverStats();
    } catch (e) {
        error.value = e.message || 'No se pudieron cargar tus indicadores.';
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
        title="Mis indicadores"
        subtitle="Tu desempeño como conductor"
        back
    >
        <main class="mobile-page stats">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 5rem" />
                <span class="ui-skeleton" style="height: 9rem" />
                <span class="ui-skeleton" style="height: 7rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <template v-else-if="stats">
                <!-- Medalla y progreso -->
                <section class="tier">
                    <span class="tier__badge">{{ stats.gamification.tier.badge_emoji }}</span>
                    <div class="tier__copy">
                        <small class="ui-label">Medalla actual</small>
                        <strong>{{ stats.gamification.tier.name }}</strong>
                        <span class="ui-num">{{ stats.gamification.total_points }} puntos</span>
                    </div>
                </section>

                <section v-if="tierProgress" class="progress">
                    <div class="progress__row">
                        <span class="ui-dim">Para {{ tierProgress.nextName }}</span>
                        <strong class="ui-num">faltan {{ tierProgress.missing }} pts</strong>
                    </div>
                    <div class="progress__track"><i :style="{ width: `${tierProgress.percent}%` }" /></div>
                </section>

                <!-- Totales -->
                <section class="tiles">
                    <div class="tile tile--wide">
                        <small class="ui-label">Ganancias</small>
                        <strong class="ui-num tile__big">{{ money(stats.totals.earnings) }}</strong>
                    </div>
                    <div class="tile">
                        <small class="ui-label">Completadas</small>
                        <strong class="ui-num">{{ stats.totals.completed }}</strong>
                    </div>
                    <div class="tile">
                        <small class="ui-label">Canceladas</small>
                        <strong class="ui-num">{{ stats.totals.cancelled }}</strong>
                    </div>
                    <div class="tile">
                        <small class="ui-label">Distancia</small>
                        <strong class="ui-num">{{ stats.totals.distance_km.toFixed(1) }} km</strong>
                    </div>
                    <div class="tile">
                        <small class="ui-label">Calificación</small>
                        <strong class="tile__rating">
                            <AppIcon v-if="stats.totals.average_rating" name="star" :size="15" filled />
                            <span class="ui-num">{{ stats.totals.average_rating || '—' }}</span>
                            <em v-if="stats.totals.review_count" class="ui-num">({{ stats.totals.review_count }})</em>
                        </strong>
                    </div>
                </section>

                <!-- Ganancia diaria como barras -->
                <section v-if="dailyBars.length" class="chart">
                    <div class="chart__head">
                        <h2 class="ui-section-title">Ganancia diaria</h2>
                        <small class="ui-dim">Mejor día: <strong class="ui-num">{{ money(bestDay) }}</strong></small>
                    </div>
                    <div class="chart__bars">
                        <div v-for="day in dailyBars" :key="day.label" class="bar">
                            <span class="bar__fill" :style="{ height: `${day.height}%` }" :title="money(day.value)" />
                            <small>{{ day.label }}</small>
                        </div>
                    </div>
                </section>

                <!-- Historial -->
                <section v-if="stats.history.length" class="group">
                    <h2 class="ui-section-title">Carreras recientes</h2>
                    <article v-for="ride in stats.history" :key="ride.id" class="ride">
                        <div class="ride__copy">
                            <strong class="ui-clamp-1">{{ ride.client_name }}</strong>
                            <small class="ui-clamp-1">{{ ride.origin_address }} → {{ ride.destination_address }}</small>
                            <small class="ride__meta">
                                <span>{{ formatDate(ride.date) }}</span>
                                <span class="ui-pill" :class="ride.status === 'cancelled' ? 'ui-pill--danger' : ride.status === 'completed' ? '' : 'ui-pill--muted'">
                                    {{ STATUS_LABELS[ride.status] || ride.status }}
                                </span>
                            </small>
                        </div>
                        <strong class="ride__price ui-num">{{ money(ride.price) }}</strong>
                    </article>
                </section>

                <section v-else class="empty">
                    <span class="empty__icon"><AppIcon name="car" :size="24" /></span>
                    <p class="ui-dim">Todavía no tienes carreras registradas. Cuando completes la primera, vas a ver acá tus números.</p>
                </section>
            </template>
        </main>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 5rem" />
        <span class="ui-skeleton" style="height: 9rem" />
    </main>
</template>

<style scoped>
.stats { display: grid; gap: var(--sp-4); align-content: start; }
.loading { display: grid; gap: var(--sp-3); }

.tier {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-primary-ring);
    border-radius: var(--r-xl);
    background: var(--arka-success-panel);
}
.tier__badge {
    width: 3rem;
    height: 3rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-card);
    font-size: 1.5rem;
}
.tier__copy { min-width: 0; display: grid; gap: .1rem; }
.tier__copy strong { font-size: var(--fs-section); }
.tier__copy span { color: var(--arka-muted); font-size: var(--fs-xs); }

.progress { display: grid; gap: var(--sp-2); }
.progress__row { display: flex; align-items: baseline; justify-content: space-between; gap: var(--sp-3); }
.progress__row strong { color: var(--arka-primary); font-size: var(--fs-xs); }
.progress__track { height: .4rem; overflow: hidden; border-radius: var(--r-full); background: var(--arka-track); }
.progress__track i { display: block; height: 100%; border-radius: inherit; background: var(--arka-primary); transition: width var(--t-slow) var(--ease-out); }

.tiles { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sp-2); }
.tile {
    padding: var(--sp-3);
    display: grid;
    gap: .2rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}
/* Las ganancias ocupan el ancho completo: es el número que el conductor abre
   esta pantalla para ver. */
.tile--wide { grid-column: 1 / -1; background: var(--arka-status-panel); border-color: var(--arka-primary-ring); }
.tile strong { font-size: var(--fs-section); font-weight: 800; }
.tile__big { color: var(--arka-primary); font-size: 1.75rem; letter-spacing: -.03em; }
.tile__rating { display: flex; align-items: center; gap: .25rem; color: var(--arka-text); }
.tile__rating :deep(.app-icon) { color: var(--arka-warning); }
.tile__rating em { color: var(--arka-muted); font-size: var(--fs-xs); font-style: normal; font-weight: 600; }

.chart { display: grid; gap: var(--sp-3); }
.chart__head { display: flex; align-items: baseline; justify-content: space-between; gap: var(--sp-3); }
.chart__head small strong { color: var(--arka-primary); }

.chart__bars {
    height: 7.5rem;
    padding: var(--sp-3) var(--sp-2) 0;
    display: grid;
    grid-auto-flow: column;
    grid-auto-columns: 1fr;
    gap: .35rem;
    align-items: end;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card);
}
.bar { height: 100%; display: grid; grid-template-rows: minmax(0, 1fr) auto; gap: .35rem; align-items: end; justify-items: center; }
.bar__fill {
    width: 100%;
    max-width: 1.75rem;
    border-radius: var(--r-sm) var(--r-sm) .1rem .1rem;
    background: linear-gradient(to top, var(--arka-primary), color-mix(in srgb, var(--arka-primary) 55%, transparent));
}
.bar small { color: var(--arka-faint); font-size: var(--fs-micro); white-space: nowrap; }

.group { display: grid; gap: var(--sp-2); }

.ride {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card);
}
.ride__copy { min-width: 0; display: grid; gap: .15rem; }
.ride__copy strong { font-size: var(--fs-sm); }
.ride__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.ride__meta { display: flex; align-items: center; gap: var(--sp-2); }
.ride__price { color: var(--arka-primary); font-size: var(--fs-body); }

.empty { padding: var(--sp-6) var(--sp-4); display: grid; justify-items: center; gap: var(--sp-2); text-align: center; }
.empty__icon {
    width: 3rem;
    height: 3rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.empty p { max-width: 20rem; }
</style>
