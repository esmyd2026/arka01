<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import Modal from '@/Components/Modal.vue';
import TrustScoreBadge from '@/Components/TrustScoreBadge.vue';
import CourierFleetCard from '@/Components/CourierFleetCard.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { confirmDialog } from '@/Utils/confirmDialog';

const props = defineProps({
    business: { type: Object, required: true },
    fleetMembers: { type: Array, required: true },
});
const reason = ref('');

function action(name, needsReason = false) {
    router.post(route(`admin.businesses.${name}`, props.business.id), needsReason ? { reason: reason.value } : {}, { preserveScroll: true });
}

// Eliminar negocio (pedido explícito del usuario) — el backend ya bloquea
// el borrado si todavía tiene sucursales cargadas (Admin\BusinessController::destroy()).
async function destroyBusiness() {
    if (!(await confirmDialog(`¿Eliminar "${props.business.name}" para siempre? Esto no se puede deshacer.`, { danger: true }))) return;
    router.delete(route('admin.businesses.destroy', props.business.id));
}

// Flota de este negocio (pedido explícito del usuario: "ver la lista de
// motorizados acá... poder desvincular... y poder agregar también... ver
// el estatus de cada motorizado con el negocio y sus indicadores") — mismo
// buscador flexible que ya usa el propio negocio desde /negocio/flota
// (Business/Fleet/Index.vue), solo que acá agrega directo sin invitación
// (Admin\CourierController::addToFleet(), mismo criterio que el resto del
// panel admin de motorizados).
const searchTerm = ref('');
const searchResults = ref([]);
const searching = ref(false);
const lastSearchedTerm = ref('');
const addingUserId = ref(null);
let searchTimeout = null;

async function fetchSearchResults(term) {
    searching.value = true;
    try {
        const { data } = await window.axios.get(route('admin.businesses.search-couriers', props.business.id), { params: { q: term } });
        searchResults.value = data.couriers;
        lastSearchedTerm.value = term;
    } finally {
        searching.value = false;
    }
}

function runSearch() {
    clearTimeout(searchTimeout);
    if (searchTerm.value.trim().length < 2) {
        searchResults.value = [];
        lastSearchedTerm.value = '';
        return;
    }
    searchTimeout = setTimeout(() => fetchSearchResults(searchTerm.value), 300);
}

const showNotFound = () =>
    !searching.value && searchTerm.value.trim().length >= 2 && lastSearchedTerm.value === searchTerm.value && searchResults.value.length === 0;

function addToFleet(courier) {
    addingUserId.value = courier.user_id;
    router.post(
        route('admin.couriers.fleets.add', courier.courier_profile_id),
        { business_id: props.business.id },
        {
            preserveScroll: true,
            onFinish: () => {
                addingUserId.value = null;
                if (searchTerm.value.trim().length >= 2) fetchSearchResults(searchTerm.value);
            },
        },
    );
}

async function removeFromFleet(member) {
    if (!(await confirmDialog(`¿Quitar a ${member.name} de la flota de ${props.business.name}?`, { danger: true }))) return;
    router.delete(route('admin.couriers.fleets.remove', member.member_id), { preserveScroll: true });
}

// Historial de un motorizado al hacer clic en su tarjeta (pedido explícito
// del usuario) — se carga bajo demanda, no en el show() inicial.
const viewingMember = ref(null);
const history = ref(null);
const loadingHistory = ref(false);

async function openHistory(member) {
    viewingMember.value = member;
    history.value = null;
    loadingHistory.value = true;
    try {
        const { data } = await window.axios.get(route('admin.couriers.history', member.courier_profile_id));
        history.value = data;
    } finally {
        loadingHistory.value = false;
    }
}

function closeHistory() {
    viewingMember.value = null;
    history.value = null;
}

const DELIVERY_STATUS_LABEL = {
    created: 'Creado',
    searching_courier: 'Buscando motorizado',
    courier_assigned: 'Asignado',
    to_pickup: 'Yendo a recoger',
    arrived_pickup: 'En el punto de recogida',
    picked_up: 'Recogido',
    in_transit: 'En camino',
    arrived_destination: 'Llegó al destino',
    delivered: 'Entregado',
    cancelled: 'Cancelado',
    delivery_failed: 'Entrega fallida',
};
</script>

<template>
    <Head :title="`Admin · ${business.name || 'Negocio'}`" />
    <AdminLayout title="Revisión de negocio">
        <div class="py-10"><div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6">
            <section class="overflow-hidden rounded-arka bg-arka-card shadow-xl">
                <div class="flex flex-col gap-4 bg-gradient-to-r from-arka-primary/20 to-transparent p-6 sm:flex-row sm:items-center">
                    <img v-if="business.logo_url" :src="business.logo_url" class="h-20 w-20 rounded-xl bg-white object-contain p-1" alt="Logo" />
                    <div class="flex-1">
                        <p class="text-xs uppercase text-arka-primary">{{ business.status }}</p>
                        <h1 class="mt-1 text-2xl font-bold text-arka-text">{{ business.name || 'Registro incompleto' }}</h1>
                        <p class="mt-1 text-sm text-arka-text-muted">{{ business.legal_name }} · {{ business.tax_id || 'Sin RUC' }}</p>
                    </div>
                </div>
                <div class="grid gap-4 p-6 text-sm sm:grid-cols-2">
                    <p><span class="text-arka-text-muted">Dueño:</span> <span class="text-arka-text">{{ business.user?.name }} ({{ business.user?.phone }})</span></p>
                    <p><span class="text-arka-text-muted">Contacto:</span> <span class="text-arka-text">{{ business.phone }} · {{ business.email }}</span></p>
                </div>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Sucursales</h2>
                <p v-if="!business.branches.length" class="mt-3 text-sm text-arka-text-muted">Sin sucursales todavía.</p>
                <div v-else class="mt-3 divide-y divide-arka-border">
                    <div v-for="branch in business.branches" :key="branch.id" class="flex justify-between py-3 text-sm">
                        <span class="text-arka-text">{{ branch.name }}</span>
                        <span class="text-arka-text-muted">{{ branch.address }}</span>
                    </div>
                </div>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Billetera de pagos Delivery</h2>
                <p class="mt-2 text-sm text-arka-text-muted">
                    Si está activo, la plataforma le paga al motorizado en cada entrega y este negocio le queda
                    debiendo a ELLA (liquidación periódica) en vez de pagarle directo. Es un fiado real.
                </p>
                <p class="mt-3 text-sm">
                    <span class="text-arka-text-muted">Estado:</span>
                    <span class="font-semibold" :class="business.delivery_payout_enabled_at ? 'text-arka-primary' : 'text-arka-text-muted'">
                        {{ business.delivery_payout_enabled_at ? 'Activado' : 'Desactivado' }}
                    </span>
                </p>
                <div class="mt-3 flex gap-2">
                    <PrimaryButton v-if="!business.delivery_payout_enabled_at" @click="action('payout.enable')">Activar pago periódico</PrimaryButton>
                    <DangerButton v-else @click="action('payout.disable')">Desactivar pago periódico</DangerButton>
                </div>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Decisión administrativa</h2>
                <p v-if="business.rejection_reason" class="mt-2 rounded-arka bg-arka-danger/10 p-3 text-sm text-arka-danger">{{ business.rejection_reason }}</p>
                <TextInput v-model="reason" class="mt-4 w-full" placeholder="Motivo obligatorio para rechazar o suspender" />
                <div class="mt-4 flex flex-wrap gap-2">
                    <PrimaryButton v-if="['pending', 'rejected'].includes(business.status)" @click="action('approve')">Aprobar negocio</PrimaryButton>
                    <DangerButton v-if="business.status === 'pending'" :disabled="!reason" @click="action('reject', true)">Rechazar</DangerButton>
                    <DangerButton v-if="business.status === 'approved'" :disabled="!reason" @click="action('suspend', true)">Suspender</DangerButton>
                    <PrimaryButton v-if="business.status === 'suspended'" @click="action('reactivate')">Reactivar</PrimaryButton>
                </div>
            </section>

            <!-- Flota de motorizados de este negocio (pedido explícito del
                 usuario) — buscar/agregar directo, quitar, y ver el
                 historial de cada uno con un clic. -->
            <section class="rounded-arka bg-arka-card p-6 shadow-xl space-y-4">
                <h2 class="text-lg font-semibold text-arka-text">Flota de motorizados ({{ fleetMembers.length }})</h2>

                <div>
                    <TextInput
                        v-model="searchTerm"
                        class="block w-full"
                        placeholder="Buscar motorizado por nombre, usuario o código para agregar…"
                        @input="runSearch"
                    />
                    <p v-if="searching" class="mt-2 text-sm text-arka-text-muted">Buscando…</p>
                    <div v-else-if="searchResults.length" class="mt-2 space-y-2">
                        <div
                            v-for="courier in searchResults"
                            :key="courier.user_id"
                            class="flex items-center justify-between gap-3 rounded-arka bg-arka-base/50 p-3"
                        >
                            <CourierFleetCard
                                :courier="courier"
                                :vehicle-type="courier.vehicle_type"
                                :trust="courier.trust"
                                :average-rating="courier.average_rating"
                                :review-count="courier.review_count"
                                avatar-size-class="h-11 w-11 text-sm"
                            />
                            <PrimaryButton
                                v-if="courier.status === 'not_invited'"
                                :disabled="addingUserId === courier.user_id"
                                @click="addToFleet(courier)"
                            >
                                {{ addingUserId === courier.user_id ? 'Agregando…' : 'Agregar' }}
                            </PrimaryButton>
                            <span v-else class="shrink-0 text-xs text-arka-text-muted">
                                {{ courier.status === 'member' ? 'Ya está en esta flota' : 'Invitación pendiente' }}
                            </span>
                        </div>
                    </div>
                    <p v-else-if="showNotFound()" class="mt-2 text-sm text-arka-text-muted">No encontramos ningún motorizado con ese dato.</p>
                </div>

                <p v-if="!fleetMembers.length" class="text-sm text-arka-text-muted">Todavía no tiene motorizados en su flota.</p>
                <div v-for="member in fleetMembers" :key="member.member_id" class="flex items-center justify-between gap-3 rounded-arka bg-arka-base/50 p-3">
                    <button type="button" class="min-w-0 flex-1 text-left hover:opacity-90" @click="openHistory(member)">
                        <CourierFleetCard
                            :courier="member"
                            :vehicle-type="member.vehicle_type"
                            :vehicle-plate="member.vehicle_plate"
                            :trust="member.trust_index"
                            :average-rating="member.average_rating"
                            :review-count="member.review_count"
                            :suspended="!!member.suspended_at"
                        />
                    </button>
                    <DangerButton @click="removeFromFleet(member)">Quitar</DangerButton>
                </div>
            </section>

            <!-- Zona de peligro (pedido explícito del usuario) — bloqueado
                 por el backend si el negocio todavía tiene sucursales cargadas. -->
            <section class="rounded-arka border border-arka-danger/30 bg-arka-danger/10 p-6 shadow-xl">
                <p class="font-medium text-arka-danger">Zona de peligro</p>
                <p class="mt-1 text-sm text-arka-text-muted">
                    Elimina este negocio para siempre. No se puede deshacer, y solo se permite si ya no tiene
                    sucursales cargadas.
                </p>
                <DangerButton class="mt-3" @click="destroyBusiness">Eliminar negocio</DangerButton>
            </section>
        </div></div>

        <!-- Historial de un motorizado puntual -->
        <Modal :show="viewingMember !== null" @close="closeHistory">
            <div class="p-6" v-if="viewingMember">
                <h3 class="text-lg font-semibold text-arka-text">{{ viewingMember.name }} — historial</h3>

                <div v-if="loadingHistory" class="mt-6 text-sm text-arka-text-muted">Cargando…</div>
                <div v-else-if="history" class="mt-4 space-y-4">
                    <div class="flex items-center gap-3">
                        <UserAvatar :user="history.profile" size-class="h-14 w-14 text-base" />
                        <div>
                            <p class="font-medium text-arka-text">{{ history.profile.vehicle_type }} · {{ history.profile.vehicle_plate || 'sin placa' }}</p>
                            <p class="text-sm text-arka-text-muted">{{ history.profile.phone }}</p>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <TrustScoreBadge :trust="history.trust_index" />
                        <span class="text-sm text-arka-text-muted">
                            <span v-if="history.review_count > 0" class="text-arka-lime">★ {{ history.average_rating.toFixed(1) }}</span>
                            <span v-else>Sin calificaciones</span>
                            · {{ history.trust_index.delivered_count }} entregas · {{ history.trust_index.incident_count }} incidencias (90 días)
                        </span>
                    </div>

                    <div>
                        <h4 class="text-sm font-semibold uppercase tracking-wide text-arka-text-muted">Últimas entregas</h4>
                        <p v-if="!history.recent_deliveries.length" class="mt-2 text-sm text-arka-text-muted">Todavía no tiene entregas.</p>
                        <div v-for="delivery in history.recent_deliveries" :key="delivery.id" class="mt-2 rounded-arka bg-arka-base/50 p-3 text-sm">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-medium text-arka-text">{{ delivery.business_name }}</span>
                                <span class="text-xs text-arka-text-muted">{{ DELIVERY_STATUS_LABEL[delivery.status] || delivery.status }}</span>
                            </div>
                            <p class="mt-1 text-arka-text-muted">
                                {{ delivery.external_order_number ? `Pedido ${delivery.external_order_number} · ` : '' }}${{ delivery.price }}
                                <span v-if="delivery.rating"> · {{ delivery.rating }}/5</span>
                            </p>
                        </div>
                    </div>
                </div>

                <div class="mt-6 flex justify-end">
                    <SecondaryButton @click="closeHistory">Cerrar</SecondaryButton>
                </div>
            </div>
        </Modal>
    </AdminLayout>
</template>
