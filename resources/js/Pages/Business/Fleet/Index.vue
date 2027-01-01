<script setup>
import { ref } from 'vue';
import { useForm, router, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import CourierFleetCard from '@/Components/CourierFleetCard.vue';
import { confirmDialog } from '@/Utils/confirmDialog';

const props = defineProps({
    fleet: { type: Object, required: true },
    // Pedido explícito del usuario: foto + indicadores de cada motorizado
    // de la flota, igual que ya se ve con los conductores — keyed por
    // courier_user_id, ver BusinessDeliveryFleetController::index().
    courierStats: { type: Object, required: true },
    payoutEnabled: { type: Boolean, required: true },
    autoReassignCourier: { type: Boolean, required: true },
    offerTimeoutSeconds: { type: Number, required: true },
});

const inviteForm = useForm({ invite_code: '', message: '' });

// Buscador flexible (nombre, apellido, usuario o código) — pedido
// explícito del usuario ("necesito que sea flexible... autocomplete"),
// calco del buscador de conductores (Components/FleetRoster.vue).
const searchTerm = ref('');
const searchResults = ref([]);
const searching = ref(false);
const lastSearchedTerm = ref('');
const invitingUserId = ref(null);
let searchTimeout = null;

async function fetchSearchResults(term) {
    searching.value = true;
    try {
        const { data } = await window.axios.get(route('business.fleet.search-couriers'), { params: { q: term } });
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

function inviteFromSearch(courier) {
    invitingUserId.value = courier.user_id;
    router.post(
        route('business.fleet.invite'),
        { courier_user_id: courier.user_id },
        {
            preserveScroll: true,
            onFinish: () => {
                invitingUserId.value = null;
                // Refresca el estado (member/pending) de los resultados ya
                // listados, sin perder lo que se estaba buscando.
                if (searchTerm.value.trim().length >= 2) fetchSearchResults(searchTerm.value);
            },
        },
    );
}

const showNotFound = () =>
    !searching.value && searchTerm.value.trim().length >= 2 && lastSearchedTerm.value === searchTerm.value && searchResults.value.length === 0;

const STATUS_LABEL = { member: 'Ya está en tu flota', pending: 'Invitación pendiente' };

// Billetera de pagos Delivery — cuánto le paga este negocio a los
// motorizados de su flota por km (nunca CourierProfile.rate_per_km, que es
// solo lo que el motorizado declara). Solo tiene efecto real si el admin
// activó el pago periódico para este negocio.
const payRateForm = useForm({ courier_pay_rate_per_km: props.fleet.courier_pay_rate_per_km ?? '' });

function submitPayRate() {
    payRateForm.patch(route('business.fleet.pay-rate'));
}

// Asignación automática al reconectarse (pedido explícito del usuario: "el
// que esté más cercano, que esté disponible, se le pueda asignar
// automáticamente si llega. Pero eso sí, yo lo puedo activar o no") — solo
// tiene efecto cuando tu flota se agotó sin encontrar a nadie; mientras
// tanto, el despacho automático al crear la entrega sigue igual que
// siempre, prendido o apagado este switch.
const togglingDispatch = ref(false);

function toggleAutoReassign() {
    togglingDispatch.value = true;
    router.patch(route('business.fleet.dispatch-settings'), { auto_reassign_courier: !props.autoReassignCourier }, {
        preserveScroll: true,
        onFinish: () => (togglingDispatch.value = false),
    });
}

// Tiempo de vencimiento de cada oferta puntual (pedido explícito del
// usuario: "permite que el negocio pueda colocar el tiempo de
// vencimiento... o simplemente no colocarle tiempo") — 0 es "sin límite"
// (ver Business::offerTimeoutSeconds() del backend). Presets nombrados por
// el propio usuario al pedirlo (30/90/180), más un par intermedios
// razonables — no un número libre: un valor mal tipeado (ej. "3" segundos)
// dejaría una oferta prácticamente imposible de alcanzar a responder.
const OFFER_TIMEOUT_OPTIONS = [
    { value: 30, label: '30 segundos (como hasta ahora)' },
    { value: 60, label: '1 minuto' },
    { value: 90, label: '90 segundos' },
    { value: 180, label: '3 minutos' },
    { value: 300, label: '5 minutos' },
    { value: 0, label: 'Sin límite — nunca vence sola' },
];
const offerTimeoutSeconds = ref(props.offerTimeoutSeconds);
const savingOfferTimeout = ref(false);

function saveOfferTimeout() {
    savingOfferTimeout.value = true;
    router.patch(route('business.fleet.offer-timeout'), { offer_timeout_seconds: offerTimeoutSeconds.value }, {
        preserveScroll: true,
        onFinish: () => (savingOfferTimeout.value = false),
    });
}

function submitInvite() {
    inviteForm.post(route('business.fleet.invite'), {
        onSuccess: () => inviteForm.reset(),
    });
}

async function removeMember(member) {
    if (! (await confirmDialog(`¿Quitar a ${member.courier?.full_name ?? 'este motorizado'} de la flota?`, { danger: true }))) return;
    router.delete(route('business.fleet.members.remove', member.id));
}

async function cancelInvitation(invitation) {
    if (! (await confirmDialog('¿Cancelar esta invitación?', { danger: true }))) return;
    router.delete(route('business.fleet.invitations.cancel', invitation.id));
}

function acceptJoinRequest(invitation) {
    router.post(route('business.fleet.requests.accept', invitation.id));
}

async function rejectJoinRequest(invitation) {
    if (! (await confirmDialog('¿Rechazar esta solicitud?', { danger: true }))) return;
    router.post(route('business.fleet.requests.reject', invitation.id));
}
</script>

<template>
    <Head title="Mi flota de motorizados" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('business.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi negocio
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">{{ fleet.name }}</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="flex justify-end gap-4">
                    <Link :href="route('business.delivery-pricing.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                        Tarifa de envío &rarr;
                    </Link>
                    <Link :href="route('business.delivery-cooperative.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                        Cooperativa de respaldo &rarr;
                    </Link>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Invitar motorizado</h3>
                    <div>
                        <InputLabel value="Buscar por nombre, usuario o código" />
                        <TextInput class="mt-1 block w-full" v-model="searchTerm" placeholder="Ej. Juan Pérez, jperez o FMRQWYPF" @input="runSearch" />
                        <p class="mt-1 text-xs text-arka-text-muted">Solo aparecen motorizados ya aprobados por el admin.</p>
                    </div>

                    <p v-if="searching" class="text-sm text-arka-text-muted">Buscando…</p>

                    <div v-else-if="searchResults.length" class="space-y-2">
                        <div v-for="courier in searchResults" :key="courier.user_id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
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
                                size="sm"
                                :disabled="invitingUserId === courier.user_id"
                                @click="inviteFromSearch(courier)"
                            >
                                {{ invitingUserId === courier.user_id ? 'Invitando…' : 'Invitar' }}
                            </PrimaryButton>
                            <span v-else class="shrink-0 text-xs text-arka-text-muted">{{ STATUS_LABEL[courier.status] }}</span>
                        </div>
                    </div>

                    <p v-else-if="showNotFound()" class="text-sm text-arka-text-muted">
                        No encontramos ningún motorizado con ese dato. Si ya tiene cuenta y perfil aprobado, pedile su código de
                        invitación y usá la opción de abajo.
                    </p>

                    <details class="pt-2">
                        <summary class="cursor-pointer text-sm text-arka-primary hover:text-arka-primary-bright">
                            ¿Tienes el código del motorizado? Invítalo directo
                        </summary>
                        <form @submit.prevent="submitInvite" class="mt-4 space-y-4">
                            <div>
                                <InputLabel value="Código de invitación del motorizado" />
                                <TextInput class="mt-1 block w-full" v-model="inviteForm.invite_code" required />
                                <InputError class="mt-1" :message="inviteForm.errors.invite_code" />
                                <p class="mt-1 text-xs text-arka-text-muted">Pídale al motorizado su código — está en su perfil.</p>
                            </div>
                            <div>
                                <InputLabel value="Mensaje (opcional)" />
                                <TextInput class="mt-1 block w-full" v-model="inviteForm.message" />
                            </div>
                            <PrimaryButton :disabled="inviteForm.processing">Invitar</PrimaryButton>
                        </form>
                    </details>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-3">
                    <h3 class="text-lg font-medium text-arka-text">Tarifa de pago al motorizado</h3>
                    <p v-if="!payoutEnabled" class="text-sm text-arka-text-muted">
                        Todavía no tiene el pago periódico activado — pedile a soporte que lo active para que la
                        plataforma le pague a sus motorizados y usted liquide después, en vez de pagarle directo.
                    </p>
                    <form @submit.prevent="submitPayRate" class="flex items-end gap-3">
                        <div class="flex-1">
                            <InputLabel value="Por km (lo que gana el motorizado en cada entrega)" />
                            <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="payRateForm.courier_pay_rate_per_km" />
                            <InputError class="mt-1" :message="payRateForm.errors.courier_pay_rate_per_km" />
                        </div>
                        <PrimaryButton :disabled="payRateForm.processing">Guardar</PrimaryButton>
                    </form>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <h3 class="text-lg font-medium text-arka-text">Asignación automática al reconectarse</h3>
                            <p class="mt-1 text-sm text-arka-text-muted">
                                Si tu flota se agota sin encontrar a nadie, ofrécele la entrega automáticamente al primer
                                motorizado de tu flota que se conecte y sea elegible (más cercano, disponible) — sin
                                esperar a que él mismo la vea y la reclame a mano.
                            </p>
                        </div>
                        <button
                            type="button"
                            role="switch"
                            :aria-checked="autoReassignCourier"
                            :disabled="togglingDispatch"
                            @click="toggleAutoReassign"
                            class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors disabled:opacity-60"
                            :class="autoReassignCourier ? 'bg-arka-primary' : 'bg-arka-border'"
                        >
                            <span class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform" :class="autoReassignCourier ? 'translate-x-6' : 'translate-x-1'" />
                        </button>
                    </div>
                </div>

                <!-- Pedido explícito del usuario: "permite que el negocio
                     pueda colocar el tiempo de vencimiento de cada
                     solicitud que se le envía a un motorizado... o
                     simplemente no colocarle tiempo" -->
                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text">Tiempo para responder una oferta</h3>
                    <p class="mt-1 text-sm text-arka-text-muted">
                        Cuánto espera cada motorizado antes de que la oferta pase al siguiente de la fila (o, si la
                        asignaste a mano, antes de que vuelva a quedar sin nadie). Solo afecta a las ofertas nuevas,
                        nunca a las que ya están en curso.
                    </p>
                    <div class="mt-3 flex items-end gap-3">
                        <select
                            v-model.number="offerTimeoutSeconds"
                            class="block w-full rounded-arka border-arka-border bg-arka-base text-arka-text sm:max-w-xs"
                        >
                            <option v-for="option in OFFER_TIMEOUT_OPTIONS" :key="option.value" :value="option.value">
                                {{ option.label }}
                            </option>
                        </select>
                        <PrimaryButton :disabled="savingOfferTimeout" @click="saveOfferTimeout">
                            {{ savingOfferTimeout ? 'Guardando…' : 'Guardar' }}
                        </PrimaryButton>
                    </div>
                    <p v-if="offerTimeoutSeconds === 0" class="mt-2 text-xs text-arka-warning">
                        Sin límite: si un motorizado no responde, tenés que reasignarla vos mismo desde la entrega.
                    </p>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Motorizados activos</h3>
                    <div v-for="member in fleet.active_members" :key="member.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <CourierFleetCard
                            :courier="{ ...member.courier, name: member.courier?.full_name }"
                            :vehicle-type="member.courier?.courier_profile?.vehicle_type"
                            :vehicle-plate="member.courier?.courier_profile?.vehicle_plate"
                            :trust="courierStats[member.courier_user_id]?.trust"
                            :average-rating="courierStats[member.courier_user_id]?.average_rating ?? 0"
                            :review-count="courierStats[member.courier_user_id]?.review_count ?? 0"
                        />
                        <span v-if="member.requests_disabled" class="shrink-0 text-xs text-arka-warning">Pausado</span>
                        <DangerButton @click="removeMember(member)">Quitar</DangerButton>
                    </div>
                    <p v-if="!fleet.active_members?.length" class="text-sm text-arka-text-muted">Todavía no tiene motorizados en su flota.</p>
                </div>

                <div v-if="fleet.invitations?.length" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Invitaciones pendientes</h3>
                    <div v-for="invitation in fleet.invitations" :key="invitation.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <div>
                            <p class="text-arka-text font-medium">{{ invitation.courier?.full_name }}</p>
                            <p class="text-sm text-arka-text-muted">
                                {{ invitation.initiated_by === 'courier' ? 'Pidió unirse' : 'Invitado por el negocio' }}
                            </p>
                        </div>
                        <div v-if="invitation.initiated_by === 'courier'" class="flex gap-2">
                            <PrimaryButton @click="acceptJoinRequest(invitation)">Aceptar</PrimaryButton>
                            <DangerButton @click="rejectJoinRequest(invitation)">Rechazar</DangerButton>
                        </div>
                        <DangerButton v-else @click="cancelInvitation(invitation)">Cancelar</DangerButton>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
