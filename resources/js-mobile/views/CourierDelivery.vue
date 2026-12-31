<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Browser } from '@capacitor/browser';
import { useRouter } from 'vue-router';
import { advanceCourierDelivery, fetchCourierDelivery, reportCourierIncident } from '../services/courierDeliveries';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import MobileMap from '../components/MobileMap.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import StepTracker from '../components/ui/StepTracker.vue';
import { notify, successFeedback } from '../services/feedback';

const props = defineProps({ id: { type: [String, Number], required: true } });
const router = useRouter();
const user = ref(null); const delivery = ref(null); const loading = ref(true); const error = ref(''); const acting = ref(false);
const incidentOpen = ref(false); const incidentType = ref('otro'); const incidentDescription = ref(''); const reporting = ref(false); const sheetOpen = ref(false);
let pollTimer;

const labels = { courier_assigned: 'Asignada', to_pickup: 'Ve al punto de recogida', arrived_pickup: 'Confirma la recogida', picked_up: 'Paquete recogido', in_transit: 'En ruta al destino', arrived_destination: 'Confirma la entrega', delivered: 'Entrega completada', delivery_failed: 'Entrega no completada' };
const next = { courier_assigned: ['to_pickup', 'Salir a recoger'], to_pickup: ['arrived_pickup', 'Llegué al punto'], arrived_pickup: ['picked_up', 'Confirmar paquete recogido'], picked_up: ['in_transit', 'Salir hacia el destino'], in_transit: ['arrived_destination', 'Llegué al destino'], arrived_destination: ['delivered', 'Confirmar entrega'] };
const stage = computed(() => next[delivery.value?.status] ?? null);
const destination = computed(() => ['picked_up', 'in_transit', 'arrived_destination'].includes(delivery.value?.status));
const mapCenter = computed(() => delivery.value ? (destination.value ? { lat: delivery.value.destination_lat, lng: delivery.value.destination_lng } : { lat: delivery.value.origin_lat, lng: delivery.value.origin_lng }) : null);
const steps = computed(() => [
    { key: 'pickup', label: 'Recoger', done: ['picked_up','in_transit','arrived_destination','delivered'].includes(delivery.value?.status) },
    { key: 'route', label: 'En ruta', done: ['arrived_destination','delivered'].includes(delivery.value?.status) },
    { key: 'deliver', label: 'Entregar', done: delivery.value?.status === 'delivered' },
]);
const stepIndex = computed(() => steps.value.findIndex((item) => !item.done));

async function load(silent = false) { if (!silent) loading.value = true; try { delivery.value = (await fetchCourierDelivery(props.id)).delivery; } catch (e) { error.value = e.message; } finally { loading.value = false; } }
function schedule() { clearTimeout(pollTimer); pollTimer = setTimeout(async () => { await load(true); if (stage.value) schedule(); }, 12000); }
async function advance() { if (!stage.value) return; acting.value = true; try { delivery.value = (await advanceCourierDelivery(delivery.value.id, stage.value[0])).delivery; successFeedback(); notify.success(stage.value[0] === 'delivered' ? 'Entrega completada.' : 'Estado actualizado.'); if (stage.value) schedule(); } catch (e) { notify.error(e.message); } finally { acting.value = false; } }
async function navigate() { const point = destination.value ? `${delivery.value.destination_lat},${delivery.value.destination_lng}` : `${delivery.value.origin_lat},${delivery.value.origin_lng}`; await Browser.open({ url: `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(point)}` }); }
async function report() { if (!incidentDescription.value.trim()) return; reporting.value = true; try { await reportCourierIncident(delivery.value.id, incidentType.value, incidentDescription.value.trim()); incidentOpen.value = false; incidentDescription.value = ''; notify.success('Problema reportado.'); await load(true); } catch (e) { notify.error(e.message); } finally { reporting.value = false; } }
onMounted(async () => { user.value = await getStoredUser(); await load(); if (stage.value) schedule(); }); onBeforeUnmount(() => clearTimeout(pollTimer));
</script>

<template>
    <MobileShell role="conductor" :user-name="user?.name || ''" :title="delivery?.business?.name || 'Entrega'" :subtitle="labels[delivery?.status] || 'Cargando'" back flush>
        <div v-if="loading" class="loading"><span class="ui-skeleton" /><span class="ui-skeleton" /></div>
        <div v-else-if="error" class="mobile-page"><p class="mobile-alert">{{ error }}</p></div>
        <template v-else-if="delivery">
            <div class="map-area"><MobileMap :center="mapCenter" :destination="destination ? mapCenter : { lat: delivery.destination_lat, lng: delivery.destination_lng }" :stops="destination ? [{ lat: delivery.origin_lat, lng: delivery.origin_lng }] : []" :pad-bottom="350" /><button class="navigate" type="button" @click="navigate"><AppIcon name="navigation" :size="19" />Abrir navegación</button></div>
            <section class="panel">
                <StepTracker :steps="steps" :current="stepIndex" />
                <div class="target"><span class="target__icon"><AppIcon :name="destination ? 'flag' : 'luggage'" :size="20" /></span><div><small>{{ destination ? 'ENTREGAR EN' : 'RECOGER EN' }}</small><strong class="ui-clamp-2">{{ destination ? (delivery.destination_address || 'Destino') : (delivery.origin_address || 'Punto de recogida') }}</strong></div></div>
                <div class="trip-summary" aria-label="Resumen de la entrega">
                    <div><small>Recorrido</small><strong>{{ delivery.distance_km ? `${delivery.distance_km} km` : 'Pendiente' }}</strong></div>
                    <div><small>Pedido</small><strong>#{{ delivery.id }}</strong></div>
                    <div><small>Parada</small><strong>{{ destination ? 'Destino' : 'Recogida' }}</strong></div>
                </div>
                <div class="recipient"><span><AppIcon name="user" :size="17" /></span><p><strong>{{ delivery.recipient_name }}</strong><small>{{ delivery.recipient_phone || 'Sin teléfono registrado' }}</small></p><a v-if="delivery.recipient_phone" :href="`tel:${delivery.recipient_phone}`"><AppIcon name="phone" :size="19" /></a></div>
                <div v-if="stage" class="actions"><AppButton size="lg" block :icon="stage[0] === 'delivered' ? 'check' : 'arrow-right'" :loading="acting" @click="advance">{{ stage[1] }}</AppButton><button type="button" class="problem" @click="incidentOpen = true"><AppIcon name="alert" :size="17" />Reportar un problema</button></div>
                <div v-else class="done"><AppIcon name="check-circle" :size="23" /><strong>{{ labels[delivery.status] }}</strong></div>
                <button type="button" class="details" @click="sheetOpen = true">Ver datos del paquete <AppIcon name="chevron-right" :size="17" /></button>
            </section>
        </template>
    </MobileShell>
    <AppSheet :open="sheetOpen" eyebrow="Detalles" title="Información de la entrega" @close="sheetOpen = false">
        <div v-if="delivery" class="details-sheet">
            <div class="details-sheet__hero"><small>Pedido #{{ delivery.id }}</small><strong>{{ delivery.package_description || 'Sin descripción adicional' }}</strong></div>
            <div class="details-sheet__grid">
                <div><small>Peso</small><strong>{{ delivery.package_weight_kg ? `${delivery.package_weight_kg} kg` : 'No especificado' }}</strong></div>
                <div><small>Recorrido</small><strong>{{ delivery.distance_km ? `${delivery.distance_km} km` : 'No especificado' }}</strong></div>
            </div>
            <div v-if="delivery.branch?.name"><small>Sucursal de recogida</small><strong>{{ delivery.branch.name }}</strong></div>
            <div v-if="delivery.incidents?.length"><small>Problemas reportados</small><p v-for="incident in delivery.incidents" :key="incident.id">{{ incident.description }}</p></div>
        </div>
    </AppSheet>
    <AppSheet :open="incidentOpen" eyebrow="Ayuda operativa" title="Reportar un problema" @close="incidentOpen = false"><form class="incident-form" @submit.prevent="report"><label>Tipo<select v-model="incidentType" class="mobile-input"><option value="paquete_danado">Paquete dañado</option><option value="direccion_incorrecta">Dirección incorrecta</option><option value="destinatario_no_responde">Destinatario no responde</option><option value="otro">Otro</option></select></label><label>¿Qué ocurrió?<textarea v-model="incidentDescription" class="mobile-input" rows="4" maxlength="1000" placeholder="Describe el problema para que el negocio pueda ayudarte." /></label><AppButton type="submit" block size="lg" :loading="reporting" icon="send">Enviar reporte</AppButton></form></AppSheet>
</template>

<style scoped>
.loading{padding:var(--sp-4);display:grid;gap:var(--sp-3)}.loading span{height:12rem}.map-area{position:relative;flex:1;min-height:0}.navigate{position:absolute;top:var(--sp-3);right:var(--sp-3);z-index:var(--z-map-ui);display:flex;align-items:center;gap:.4rem;padding:.65rem .8rem;border:1px solid var(--arka-border);border-radius:var(--r-full);background:var(--arka-elevated);color:var(--arka-text);box-shadow:var(--sh-2);font-size:var(--fs-xs);font-weight:750}.navigate :deep(.app-icon){color:var(--arka-primary)}.panel{position:relative;z-index:var(--z-map-ui);margin-top:-.5rem;padding:var(--sp-4) var(--sp-4) calc(var(--sp-4) + env(safe-area-inset-bottom));display:grid;gap:var(--sp-4);border-radius:var(--r-xl) var(--r-xl) 0 0;background:var(--arka-card);box-shadow:var(--sh-4)}.target{display:grid;grid-template-columns:auto minmax(0,1fr);gap:var(--sp-3);align-items:center}.target__icon{width:2.7rem;height:2.7rem;display:grid;place-items:center;border-radius:var(--r-md);background:var(--arka-primary-soft);color:var(--arka-primary)}.target div{display:grid;gap:.12rem}.target small,.details-sheet small{color:var(--arka-faint);font-size:var(--fs-micro);font-weight:800;letter-spacing:.08em}.target strong{font-size:var(--fs-sm)}.recipient{display:grid;grid-template-columns:auto minmax(0,1fr) auto;align-items:center;gap:var(--sp-2);padding:var(--sp-3);border-radius:var(--r-lg);background:var(--arka-card-strong)}.recipient>span{color:var(--arka-muted)}.recipient p{display:grid;gap:.06rem;margin:0}.recipient strong{font-size:var(--fs-sm)}.recipient small{font-size:var(--fs-xs);color:var(--arka-muted)}.recipient a{padding:.45rem;color:var(--arka-primary)}.actions{display:grid;gap:var(--sp-2)}.problem{display:flex;align-items:center;justify-content:center;gap:.35rem;border:0;background:transparent;color:var(--arka-muted);font-size:var(--fs-xs);font-weight:700}.done{display:flex;justify-content:center;align-items:center;gap:.5rem;padding:var(--sp-3);border-radius:var(--r-lg);background:var(--arka-primary-soft);color:var(--arka-primary)}.details{display:flex;align-items:center;justify-content:space-between;padding:.1rem 0;border:0;background:transparent;color:var(--arka-muted);font-size:var(--fs-sm);font-weight:700}.details-sheet{display:grid;gap:var(--sp-3)}.details-sheet>div{display:grid;gap:.2rem;padding-bottom:var(--sp-3);border-bottom:1px solid var(--arka-border)}.details-sheet strong{font-size:var(--fs-sm)}.details-sheet p{margin:0;color:var(--arka-muted);font-size:var(--fs-sm)}.incident-form{display:grid;gap:var(--sp-4)}.incident-form label{display:grid;gap:var(--sp-2);color:var(--arka-text);font-size:var(--fs-sm);font-weight:700}.incident-form textarea{resize:vertical}
.trip-summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.5rem}.trip-summary>div{display:grid;gap:.15rem;padding:.65rem .55rem;border:1px solid var(--arka-border);border-radius:var(--r-md);background:var(--arka-card-strong)}.trip-summary small{font-size:var(--fs-micro);font-weight:800;letter-spacing:.07em;color:var(--arka-faint)}.trip-summary strong{font-size:var(--fs-xs);color:var(--arka-text)}.details-sheet__hero{padding:var(--sp-3);border:0!important;border-radius:var(--r-lg);background:var(--arka-primary-soft)}.details-sheet__hero small{color:var(--arka-primary)}.details-sheet__hero strong{font-size:var(--fs-sm)}.details-sheet__grid{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr));gap:var(--sp-3)!important;border:0!important;padding:0!important}.details-sheet__grid>div{display:grid;gap:.2rem;padding:var(--sp-3);border:1px solid var(--arka-border);border-radius:var(--r-md)}
</style>
