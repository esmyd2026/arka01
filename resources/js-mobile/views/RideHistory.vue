<script setup>
import { computed, onMounted, ref } from 'vue';
import MobileShell from '../components/MobileShell.vue';
import { getStoredUser } from '../services/auth';
import { fetchRideHistory } from '../services/rides';
import { formatCurrency } from '../utils/currency';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';

// Historial de viajes: el cierre del flujo.
//
// Dos cambios de fondo respecto de la lista anterior:
//  - Las carreras que quedaron sin calificar van primero y con una etiqueta
//    propia. Antes se mezclaban con el resto y la etiqueta "Calificar" se
//    perdía entre el texto, así que quedaban pendientes para siempre.
//  - Cada fila se lee como un recorrido (origen → destino) en vez de dos líneas
//    de texto sin relación, y el precio tiene su propia columna alineada.
const user = ref(null);
const rides = ref([]);
const loading = ref(true);
const error = ref(null);

// Moneda del propio país del usuario logueado (pedido explícito del usuario:
// "arka01 debe funcionar en cualquier país") — antes "$" fijo acá.
const money = (value) => formatCurrency(value, user.value?.country);

// Fecha legible del viaje. `occurred_at` ya venía en el historial y no se
// estaba mostrando: sin fecha, dos viajes al mismo destino son idénticos en la
// lista y no hay forma de encontrar el de ayer.
function dayLabel(iso) {
    if (!iso) return '';

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '';

    const today = new Date();
    const sameDay = date.toDateString() === today.toDateString();
    if (sameDay) {
        return `Hoy, ${date.toLocaleTimeString('es', { hour: '2-digit', minute: '2-digit' })}`;
    }

    const yesterday = new Date(today);
    yesterday.setDate(today.getDate() - 1);
    if (date.toDateString() === yesterday.toDateString()) {
        return `Ayer, ${date.toLocaleTimeString('es', { hour: '2-digit', minute: '2-digit' })}`;
    }

    return date.toLocaleDateString('es', { day: 'numeric', month: 'short', year: date.getFullYear() === today.getFullYear() ? undefined : 'numeric' });
}

const pendingReview = computed(() => rides.value.filter((ride) => ride.needs_my_review));
const rest = computed(() => rides.value.filter((ride) => !ride.needs_my_review));

function statusTone(ride) {
    if (ride.status === 'completed') return '';
    if (ride.status === 'cancelled') return 'ui-pill--danger';
    if (ride.status === 'in_progress') return 'ui-pill--info';
    return 'ui-pill--muted';
}

onMounted(async () => {
    user.value = await getStoredUser();
    try {
        rides.value = await fetchRideHistory();
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
});
</script>

<template>
    <MobileShell v-if="user" :role="user.role" :user-name="user.name" title="Mis viajes">
        <main class="mobile-page history">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 5.5rem" />
                <span class="ui-skeleton" style="height: 5.5rem" />
                <span class="ui-skeleton" style="height: 5.5rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <section v-else-if="!rides.length" class="empty">
                <span class="empty__icon"><AppIcon name="car" :size="26" /></span>
                <h2 class="ui-section-title">Todavía no tienes viajes</h2>
                <p class="ui-dim">Cuando pidas tu primera carrera, la vas a encontrar acá con su detalle y su comprobante.</p>
                <AppButton icon="car" :to="{ name: 'request-ride' }">Pedir una carrera</AppButton>
            </section>

            <template v-else>
                <!-- Pendientes de calificar, arriba y aparte. -->
                <section v-if="pendingReview.length" class="group">
                    <h2 class="ui-label">Te falta calificar</h2>
                    <RouterLink
                        v-for="ride in pendingReview"
                        :key="ride.id"
                        class="trip trip--pending"
                        :to="{ name: 'active-ride', params: { id: ride.id } }"
                    >
                        <div class="trip__top">
                            <span class="ui-pill"><AppIcon name="star" :size="13" /> Calificar</span>
                            <strong class="trip__price ui-num">{{ money(ride.price) }}</strong>
                        </div>
                        <div class="trip__route">
                            <span class="trip__rail" aria-hidden="true">
                                <i class="dot dot--origin" /><i class="rail" /><i class="dot dot--destination" />
                            </span>
                            <div class="trip__route-copy">
                                <span class="ui-clamp-1">{{ ride.origin_address || 'Tu ubicación' }}</span>
                                <span class="ui-clamp-1">{{ ride.destination_address || 'Destino del viaje' }}</span>
                            </div>
                            <AppIcon name="chevron-right" :size="18" class="trip__arrow" />
                        </div>
                    </RouterLink>
                </section>

                <section class="group">
                    <h2 v-if="pendingReview.length" class="ui-label">Historial</h2>
                    <RouterLink
                        v-for="ride in rest"
                        :key="ride.id"
                        class="trip"
                        :to="{ name: 'active-ride', params: { id: ride.id } }"
                    >
                        <div class="trip__top">
                            <span class="ui-pill" :class="statusTone(ride)">{{ ride.status_label || ride.status }}</span>
                            <strong class="trip__price ui-num">{{ money(ride.price) }}</strong>
                        </div>
                        <div class="trip__route">
                            <span class="trip__rail" aria-hidden="true">
                                <i class="dot dot--origin" /><i class="rail" /><i class="dot dot--destination" />
                            </span>
                            <div class="trip__route-copy">
                                <span class="ui-clamp-1">{{ ride.origin_address || 'Tu ubicación' }}</span>
                                <span class="ui-clamp-1">{{ ride.destination_address || 'Destino del viaje' }}</span>
                            </div>
                            <AppIcon name="chevron-right" :size="18" class="trip__arrow" />
                        </div>
                        <p class="trip__meta">
                            <span v-if="ride.occurred_at">{{ dayLabel(ride.occurred_at) }}</span>
                            <span v-if="ride.distance_km" class="ui-num">{{ ride.distance_km }} km</span>
                        </p>
                    </RouterLink>
                </section>
            </template>
        </main>
    </MobileShell>
</template>

<style scoped>
.history { display: grid; gap: var(--sp-4); align-content: start; }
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
.empty p { max-width: 20rem; margin-bottom: var(--sp-2); }

.group { display: grid; gap: var(--sp-2); }

.trip {
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-2);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
    color: var(--arka-text);
    text-decoration: none;
}

.trip--pending { border-color: var(--arka-primary-ring); background: var(--arka-status-panel); }

.trip__top { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-2); }
.trip__price { font-size: var(--fs-section); }

.trip__route { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: var(--sp-3); }
.trip__rail { display: grid; justify-items: center; align-content: center; gap: .15rem; }
.dot { width: .5rem; height: .5rem; border-radius: 50%; background: var(--arka-primary); }
.dot--destination { border-radius: .1rem; background: var(--arka-danger); transform: rotate(45deg); }
.rail { width: 2px; height: 1rem; background: var(--arka-border-strong); }

.trip__route-copy { min-width: 0; display: grid; gap: .3rem; font-size: var(--fs-sm); }
.trip__route-copy span:last-child { color: var(--arka-muted); }
.trip__arrow { color: var(--arka-faint); }

.trip__meta { margin: 0; display: flex; gap: .6rem; color: var(--arka-faint); font-size: var(--fs-xs); }
</style>
