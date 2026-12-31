<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { fetchCourierDeliveries, claimCourierDelivery, rejectCourierDelivery } from '../services/courierDeliveries';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import { notify, successFeedback, tapFeedback } from '../services/feedback';

const router = useRouter();
const user = ref(null);
const available = ref([]);
const assigned = ref([]);
const loading = ref(true);
const refreshing = ref(false);
const error = ref('');
const actionId = ref(null);
let pollTimer;

const active = computed(() => assigned.value[0] ?? null);
const total = computed(() => assigned.value.length + available.value.length);

const status = {
    courier_assigned: 'Asignada', to_pickup: 'Ve a recoger', arrived_pickup: 'En recogida',
    picked_up: 'Paquete recogido', in_transit: 'En ruta', arrived_destination: 'En destino',
};

function address(delivery, kind) {
    return kind === 'origin'
        ? (delivery.origin_address || 'Punto de recogida')
        : (delivery.destination_address || 'Destino sin dirección');
}

async function load(silent = false) {
    if (!silent) loading.value = true;
    try {
        const data = await fetchCourierDeliveries();
        available.value = data.available ?? [];
        assigned.value = data.assigned ?? [];
        if (silent) refreshing.value = false;
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

function schedulePoll() {
    clearTimeout(pollTimer);
    pollTimer = setTimeout(async () => { await load(true); schedulePoll(); }, 12000);
}

async function refresh() {
    refreshing.value = true;
    await load(true);
}

function open(delivery) {
    tapFeedback();
    router.push({ name: 'courier-delivery', params: { id: delivery.id } });
}

async function claim(delivery) {
    actionId.value = delivery.id;
    try {
        const { delivery: claimed } = await claimCourierDelivery(delivery.id);
        successFeedback();
        router.push({ name: 'courier-delivery', params: { id: claimed.id } });
    } catch (e) { notify.error(e.message); await load(true); }
    finally { actionId.value = null; }
}

async function reject(delivery) {
    actionId.value = delivery.id;
    try { await rejectCourierDelivery(delivery.id); notify.info('Oferta rechazada.'); await load(true); }
    catch (e) { notify.error(e.message); }
    finally { actionId.value = null; }
}

onMounted(async () => { user.value = await getStoredUser(); await load(); schedulePoll(); });
onBeforeUnmount(() => clearTimeout(pollTimer));
</script>

<template>
    <MobileShell role="conductor" :user-name="user?.name || ''" title="Entregas" :subtitle="total ? `${total} por revisar` : 'Tu operación al día'" back>
        <main class="mobile-page deliveries-page">
            <section class="operation-summary" aria-label="Resumen de entregas">
                <div class="operation-summary__item">
                    <strong>{{ active ? 1 : 0 }}</strong>
                    <span>En curso</span>
                </div>
                <div class="operation-summary__item operation-summary__item--accent">
                    <strong>{{ available.length }}</strong>
                    <span>Nuevas</span>
                </div>
                <div class="operation-summary__item">
                    <strong>{{ total }}</strong>
                    <span>Por revisar</span>
                </div>
            </section>

            <section v-if="active" class="active-card" @click="open(active)">
                <div class="active-card__top">
                    <span class="active-card__icon"><AppIcon name="navigation" :size="20" /></span>
                    <span><small>ENTREGA EN CURSO</small><strong>{{ status[active.status] || 'En proceso' }}</strong></span>
                    <AppIcon name="chevron-right" :size="20" />
                </div>
                <p class="ui-clamp-1"><AppIcon name="pin" :size="15" /> {{ address(active, active.status === 'picked_up' || active.status === 'in_transit' || active.status === 'arrived_destination' ? 'destination' : 'origin') }}</p>
                <AppButton size="lg" block icon="arrow-right">Continuar entrega</AppButton>
            </section>

            <div class="section-head">
                <div><p class="ui-label">Siguiente acción</p><h2 class="ui-section-title">Solicitudes nuevas</h2></div>
                <button class="refresh" type="button" :aria-label="refreshing ? 'Actualizando' : 'Actualizar entregas'" :disabled="refreshing" @click="refresh"><AppIcon name="refresh" :size="18" /></button>
            </div>

            <div v-if="loading" class="skeletons"><span class="ui-skeleton" /><span class="ui-skeleton" /></div>
            <p v-else-if="error" class="mobile-alert">{{ error }}</p>
            <section v-else-if="!available.length" class="empty ui-card">
                <span><AppIcon name="check-circle" :size="27" /></span>
                <h3 class="ui-section-title">No hay entregas esperando</h3>
                <p class="ui-dim">Cuando un negocio de tu flota publique una, aparecerá aquí. Esta lista se actualiza automáticamente.</p>
            </section>

            <ul v-else class="delivery-list">
                <li v-for="delivery in available" :key="delivery.id" class="delivery-card">
                    <button class="delivery-card__body" type="button" @click="open(delivery)">
                        <span class="business-mark"><AppIcon name="briefcase" :size="19" /></span>
                        <span class="delivery-copy"><strong class="ui-clamp-1">{{ delivery.business?.name || 'Negocio' }}</strong><small class="ui-clamp-1">{{ address(delivery, 'origin') }}</small></span>
                        <span class="distance ui-num">{{ delivery.distance_km ? `${delivery.distance_km} km` : 'Ver ruta' }}</span>
                    </button>
                    <div class="route-line"><span /><i /><span /><div><p class="ui-clamp-1">{{ address(delivery, 'origin') }}</p><p class="ui-clamp-1">{{ address(delivery, 'destination') }}</p></div></div>
                    <p v-if="delivery.courier_user_id" class="priority"><AppIcon name="bell" :size="14" />Esta oferta llegó primero para ti.</p>
                    <div class="delivery-actions">
                        <AppButton v-if="delivery.courier_user_id" variant="ghost" :disabled="actionId === delivery.id" @click="reject(delivery)">Rechazar</AppButton>
                        <AppButton size="lg" block icon="check" :loading="actionId === delivery.id" @click="claim(delivery)">Aceptar entrega</AppButton>
                    </div>
                </li>
            </ul>
        </main>
    </MobileShell>
</template>

<style scoped>
.deliveries-page { display: grid; gap: var(--sp-4); align-content: start; }
.operation-summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.5rem;padding:.45rem;border:1px solid var(--arka-border);border-radius:var(--r-xl);background:var(--arka-card);box-shadow:var(--sh-1)}.operation-summary__item{display:grid;gap:.12rem;padding:.55rem .45rem;text-align:center;border-radius:var(--r-md);background:var(--arka-base)}.operation-summary__item strong{font-size:1.15rem;line-height:1;font-weight:850;color:var(--arka-text)}.operation-summary__item span{font-size:var(--fs-micro);font-weight:700;color:var(--arka-muted)}.operation-summary__item--accent{background:var(--arka-primary-soft)}.operation-summary__item--accent strong,.operation-summary__item--accent span{color:var(--arka-primary)}
.active-card { padding: var(--sp-4); display: grid; gap: var(--sp-3); border-radius: var(--r-xl); background: var(--arka-status-panel); border: 1px solid var(--arka-primary-ring); box-shadow: var(--sh-2); cursor: pointer; }
.active-card__top { display:grid; grid-template-columns:auto minmax(0,1fr) auto; align-items:center; gap:var(--sp-3); }.active-card__top span:nth-child(2){display:grid;gap:.08rem}.active-card__top small{color:var(--arka-primary);font-size:var(--fs-micro);font-weight:800;letter-spacing:.08em}.active-card__top strong{font-size:var(--fs-section)}.active-card__icon,.business-mark{display:grid;place-items:center;width:2.55rem;height:2.55rem;border-radius:var(--r-md);background:var(--arka-primary);color:var(--arka-on-primary)}.active-card>p{margin:0;display:flex;gap:.35rem;align-items:center;color:var(--arka-muted);font-size:var(--fs-sm)}.active-card>p :deep(.app-icon){color:var(--arka-primary)}
.section-head{display:flex;justify-content:space-between;align-items:end}.section-head h2{margin-top:.18rem}.refresh{width:2.5rem;height:2.5rem;display:grid;place-items:center;border:1px solid var(--arka-border);border-radius:50%;background:var(--arka-card);color:var(--arka-muted)}.refresh:disabled :deep(svg){animation:spin .8s linear infinite}@keyframes spin{to{transform:rotate(360deg)}}
.skeletons{display:grid;gap:var(--sp-3)}.skeletons span{height:12rem}.empty{padding:var(--sp-6);display:grid;justify-items:center;gap:var(--sp-2);text-align:center}.empty>span{display:grid;place-items:center;width:3.2rem;height:3.2rem;border-radius:50%;background:var(--arka-primary-soft);color:var(--arka-primary)}.empty p{margin:0;max-width:19rem}
.delivery-list{display:grid;gap:var(--sp-3);padding:0;margin:0;list-style:none}.delivery-card{padding:var(--sp-3);border:1px solid var(--arka-border);border-radius:var(--r-xl);background:var(--arka-card);box-shadow:var(--sh-1)}.delivery-card__body{width:100%;padding:0;display:grid;grid-template-columns:auto minmax(0,1fr) auto;align-items:center;gap:var(--sp-3);border:0;background:transparent;color:var(--arka-text);text-align:left}.delivery-copy{display:grid;gap:.13rem}.delivery-copy strong{font-size:var(--fs-sm)}.delivery-copy small{color:var(--arka-muted);font-size:var(--fs-xs)}.distance{color:var(--arka-primary);font-size:var(--fs-xs);font-weight:800}.route-line{margin:var(--sp-3) 0;display:grid;grid-template-columns:.7rem 1px .7rem minmax(0,1fr);grid-template-rows:1fr 1fr;column-gap:.5rem;align-items:center;color:var(--arka-muted);font-size:var(--fs-xs)}.route-line>span{width:.5rem;height:.5rem;border:2px solid var(--arka-primary);border-radius:50%;grid-column:1}.route-line>span:first-child{grid-row:1}.route-line>span:nth-child(3){grid-row:2;background:var(--arka-primary)}.route-line>i{grid-row:1 / 3;grid-column:2;height:100%;border-left:1px dashed var(--arka-border-strong)}.route-line>div{grid-row:1 / 3;grid-column:4;display:grid;gap:.4rem}.route-line p{margin:0}.priority{margin:0 0 var(--sp-3);display:flex;align-items:center;gap:.35rem;color:var(--arka-warning);font-size:var(--fs-xs);font-weight:650}.delivery-actions{display:flex;align-items:center;gap:var(--sp-2)}.delivery-actions .btn--ghost{padding-inline:.25rem}
</style>
