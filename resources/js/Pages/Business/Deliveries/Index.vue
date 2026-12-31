<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useForm, Head, Link, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import AddressAutocomplete from '@/Components/AddressAutocomplete.vue';
import FleetMap from '@/Components/FleetMap.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import DeliveryPriceBreakdown from '@/Components/DeliveryPriceBreakdown.vue';
import { formatCurrency } from '@/Utils/currency';

const props = defineProps({
    deliveries: { type: Object, required: true },
    branches: { type: Array, required: true },
    recentDestinations: { type: Array, default: () => [] },
    country: { type: Object, required: true },
    riskZones: { type: Array, default: () => [] },
    bucket: { type: String, required: true },
    bucketCounts: { type: Object, required: true },
    bucketLabels: { type: Object, required: true },
});

// Pedido explícito del usuario: que el campo de dirección también ofrezca
// las sucursales declaradas y los destinos ya usados antes, no solo lo que
// se escribe — AddressAutocomplete ya sabe mostrar "favoritos" al enfocar un
// campo vacío (ver su prop `favorites`), acá solo se arma la lista
// combinada. Las sucursales llevan `type: 'branch'` para el ícono distinto
// en el dropdown (ver AddressAutocomplete.vue).
const branchFavorites = computed(() => props.branches.map((branch) => ({
    type: 'branch',
    id: branch.id,
    name: branch.name,
    address: branch.address,
    lat: branch.lat,
    lng: branch.lng,
})));
const originFavorites = branchFavorites;
const destinationFavorites = computed(() => [...branchFavorites.value, ...props.recentDestinations]);

function goToBucket(bucket) {
    router.get(route('business.deliveries.index'), { bucket }, { preserveState: true, replace: true });
}

const STATUS_LABEL = {
    created: 'Creada',
    searching_courier: 'Buscando motorizado',
    courier_assigned: 'Motorizado asignado',
    to_pickup: 'En camino a recoger',
    arrived_pickup: 'Llegó a recoger',
    picked_up: 'Paquete recogido',
    in_transit: 'En camino al destino',
    arrived_destination: 'Llegó al destino',
    delivered: 'Entregada',
    cancelled: 'Cancelada',
    delivery_failed: 'Entrega fallida',
};

const creating = ref(false);
const createStep = ref(1);
const form = useForm({
    business_branch_id: '',
    origin_lat: '',
    origin_lng: '',
    origin_address: '',
    origin_sector: '',
    destination_lat: '',
    destination_lng: '',
    destination_address: '',
    destination_sector: '',
    recipient_name: '',
    recipient_phone: '',
    secondary_contact_name: '',
    secondary_contact_phone: '',
    package_description: '',
    order_payment_method: '',
    cash_to_collect: '',
});

function submit() {
    form.post(route('business.deliveries.store'), {
        onSuccess: () => {
            creating.value = false;
            createStep.value = 1;
            form.reset();
            quote.value = null;
        },
    });
}

function closeCreate() {
    creating.value = false;
    createStep.value = 1;
    quote.value = null;
    quoteError.value = '';
    form.clearErrors();
}

function nextCreateStep() {
    if (createStep.value === 1) {
        if (!form.destination_lat || (!form.business_branch_id && !form.origin_lat)) {
            quoteError.value = 'Selecciona el origen y el destino desde las sugerencias del mapa.';
            return;
        }
        quoteError.value = '';
    }

    if (createStep.value === 2 && !form.recipient_name.trim()) {
        form.setError('recipient_name', 'Indica quién recibirá el pedido.');
        return;
    }

    createStep.value = Math.min(3, createStep.value + 1);
}

function previousCreateStep() {
    createStep.value = Math.max(1, createStep.value - 1);
}

// Cotizador (vertical Delivery, Fase 7) — preview de precio sin crear la
// entrega todavía, solo para que el negocio vea el número antes de
// confirmar. JSON puro, sin navegar (axios en vez de form.post).
const quote = ref(null);
const quoteError = ref('');
const quoting = ref(false);

async function fetchQuote() {
    quoting.value = true;
    quote.value = null;
    quoteError.value = '';
    try {
        const { data } = await axios.post(route('business.deliveries.quote'), {
            business_branch_id: form.business_branch_id || null,
            origin_lat: form.origin_lat || null,
            origin_lng: form.origin_lng || null,
            origin_address: form.origin_address || null,
            destination_lat: form.destination_lat,
            destination_lng: form.destination_lng,
            destination_address: form.destination_address || null,
        });
        quote.value = data;
    } catch (error) {
        quoteError.value = error.response?.data?.errors?.destination_lat?.[0] ?? 'No se pudo cotizar esta entrega.';
    } finally {
        quoting.value = false;
    }
}

// Tiempo real (vertical Delivery) — mi propio canal personal: ahí llega
// cada cambio de estado de cualquiera de mis entregas (ver
// app/Events/DeliveryStatusUpdated.php), para refrescar la lista sin que
// el negocio tenga que recargar la página a mano.
let personalChannel = null;

onMounted(() => {
    const userId = usePage().props.auth.user.id;
    personalChannel = window.Echo.private(`App.Models.User.${userId}`);
    personalChannel.listen('.delivery.status.updated', () => router.reload({ only: ['deliveries'] }));
});

onBeforeUnmount(() => {
    if (personalChannel) window.Echo.leave(`App.Models.User.${usePage().props.auth.user.id}`);
});
</script>

<template>
    <Head title="Entregas" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="font-semibold text-xl text-arka-text leading-tight">Entregas</h2>
                    <p class="mt-1 text-sm text-arka-text-muted">Tu operación, en un solo lugar.</p>
                </div>
                <PrimaryButton v-if="!creating" @click="creating = true">+ Nueva entrega</PrimaryButton>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <section v-if="!creating" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <button
                        v-for="card in [
                            { key: 'new', label: 'Nuevas', hint: 'Por asignar', tone: 'text-arka-primary' },
                            { key: 'managing', label: 'En gestión', hint: 'En camino', tone: 'text-arka-warning' },
                            { key: 'delivered', label: 'Entregadas', hint: 'Completadas', tone: 'text-arka-primary' },
                            { key: 'closed', label: 'Cerradas', hint: 'Canceladas o fallidas', tone: 'text-arka-text-muted' },
                        ]"
                        :key="card.key"
                        type="button"
                        class="group rounded-2xl border bg-arka-card p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md"
                        :class="bucket === card.key ? 'border-arka-primary ring-2 ring-arka-primary/10' : 'border-arka-border'"
                        @click="goToBucket(card.key)"
                    >
                        <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-arka-text-muted">{{ card.label }}</p>
                        <p class="mt-2 text-2xl font-extrabold" :class="card.tone">{{ bucketCounts[card.key] ?? 0 }}</p>
                        <p class="mt-0.5 text-xs text-arka-text-muted">{{ card.hint }}</p>
                    </button>
                </section>

                <form v-if="creating" @submit.prevent="submit" class="overflow-hidden bg-arka-card shadow rounded-arka">
                    <div class="border-b border-arka-border bg-arka-base/40 px-4 py-5 sm:px-6">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <p class="text-xs font-semibold uppercase tracking-wider text-arka-primary">Nueva entrega</p>
                                <h3 class="mt-1 text-lg font-semibold text-arka-text">Armemos tu envío en 3 pasos</h3>
                                <p class="mt-1 text-sm text-arka-text-muted">Primero la ruta, luego el destinatario y finalmente la confirmación.</p>
                            </div>
                            <button type="button" class="rounded-full p-2 text-arka-text-muted hover:bg-arka-card hover:text-arka-text" aria-label="Cerrar" @click="closeCreate">✕</button>
                        </div>
                        <div class="mt-5 grid grid-cols-3 gap-2">
                            <button v-for="step in 3" :key="step" type="button" class="text-left" @click="step < createStep && (createStep = step)">
                                <div class="mb-2 h-1.5 rounded-full" :class="step <= createStep ? 'bg-arka-primary' : 'bg-arka-border'"></div>
                                <span class="text-xs font-medium" :class="step === createStep ? 'text-arka-primary' : 'text-arka-text-muted'">
                                    {{ step === 1 ? 'Ruta' : step === 2 ? 'Destinatario' : 'Confirmar' }}
                                </span>
                            </button>
                        </div>
                    </div>

                    <div class="space-y-5 p-4 sm:p-6">
                    <div v-show="createStep === 1" class="space-y-5">
                    <div v-if="branches.length">
                        <InputLabel value="Recoger en sucursal (opcional)" />
                        <select v-model="form.business_branch_id" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                            <option value="">Otra dirección</option>
                            <option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
                        </select>
                    </div>
                    <div v-if="!form.business_branch_id">
                        <InputLabel value="Dirección de recogida" />
                        <AddressAutocomplete
                            class="mt-1"
                            v-model="form.origin_address"
                            placeholder="Buscar dirección, pegar coordenadas o un link de Google Maps…"
                            :favorites="originFavorites"
                            @place-selected="(place) => { form.origin_lat = place.lat; form.origin_lng = place.lng; form.origin_address = place.address; form.origin_sector = place.sector ?? ''; if (place.branchId) form.business_branch_id = place.branchId; }"
                            @clear="() => { form.origin_lat = ''; form.origin_lng = ''; }"
                        />
                        <InputError class="mt-1" :message="form.errors.origin_lat" />
                        <p v-if="!form.origin_lat" class="mt-1 text-xs text-arka-text-muted">Elegí una sugerencia de la lista para fijar la ubicación exacta.</p>
                    </div>

                    <div>
                        <InputLabel value="Dirección de destino" />
                        <AddressAutocomplete
                            class="mt-1"
                            v-model="form.destination_address"
                            placeholder="Buscar dirección, pegar coordenadas o un link de Google Maps…"
                            :favorites="destinationFavorites"
                            @place-selected="(place) => { form.destination_lat = place.lat; form.destination_lng = place.lng; form.destination_address = place.address; form.destination_sector = place.sector ?? ''; }"
                            @clear="() => { form.destination_lat = ''; form.destination_lng = ''; }"
                        />
                        <InputError class="mt-1" :message="form.errors.destination_lat" />
                        <p v-if="!form.destination_lat" class="mt-1 text-xs text-arka-text-muted">Elegí una sugerencia de la lista para fijar la ubicación exacta.</p>
                    </div>

                    <!-- Zonas de riesgo (pedido explícito del usuario: "que se
                         pueda ver en un mapa trazado las zonas de riesgo...
                         al negocio igualmente") — de un vistazo, antes de
                         confirmar, si el origen o destino cae cerca de una
                         zona que bloquea o recarga el envío (misma regla que
                         ya aplica DeliveryQuoteCalculator al cotizar). -->
                    <div v-if="riskZones.length && (form.origin_lat || form.destination_lat)" class="overflow-hidden rounded-arka">
                        <FleetMap
                            :markers="[
                                ...(form.origin_lat ? [{ id: 'origin', type: 'origin', lat: form.origin_lat, lng: form.origin_lng }] : []),
                                ...(form.destination_lat ? [{ id: 'destination', type: 'destination', lat: form.destination_lat, lng: form.destination_lng }] : []),
                            ]"
                            :zones="riskZones"
                            :dark="false"
                            height="220px"
                        />
                        <p class="mt-1 text-xs text-arka-text-muted">Las áreas sombreadas son zonas de riesgo — pueden bloquear el envío o sumar un recargo.</p>
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <SecondaryButton type="button" :disabled="quoting || !form.destination_lat || !form.destination_lng" @click="fetchQuote">
                            {{ quoting ? 'Cotizando…' : 'Ver precio estimado' }}
                        </SecondaryButton>
                        <p v-if="quote" class="text-sm text-arka-text-muted">{{ quote.distance_km }} km</p>
                        <p v-if="quoteError" class="text-sm text-arka-danger">{{ quoteError }}</p>
                    </div>
                    <DeliveryPriceBreakdown v-if="quote" :breakdown="quote" :country="country" title="Precio estimado" />
                    </div>

                    <div v-show="createStep === 2" class="space-y-5">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel value="Nombre del destinatario" />
                            <TextInput class="mt-1 block w-full" v-model="form.recipient_name" required />
                            <InputError class="mt-1" :message="form.errors.recipient_name" />
                        </div>
                        <div>
                            <InputLabel value="Teléfono del destinatario (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="form.recipient_phone" />
                        </div>
                    </div>

                    <!-- Si el pedido es para otra persona (ej. un regalo) y quien
                         recibe no contesta, el motorizado necesita a quién más
                         llamar — pedido de un integrador externo (dpikeos). -->
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <InputLabel value="Contacto secundario (opcional)" />
                            <TextInput class="mt-1 block w-full" placeholder="Quien hizo el pedido" v-model="form.secondary_contact_name" />
                        </div>
                        <div>
                            <InputLabel value="Teléfono del contacto secundario" />
                            <TextInput class="mt-1 block w-full" v-model="form.secondary_contact_phone" />
                        </div>
                    </div>

                    <div>
                        <InputLabel value="Qué estás enviando (opcional)" />
                        <!-- Pedido explícito del usuario: "tiene que ser un text area...
                             que tenga bastante longitud, porque puede ir toda la
                             descripción del pedido" — un campo de una sola línea se
                             quedaba corto para un pedido con varios ítems. -->
                        <textarea
                            v-model="form.package_description"
                            rows="4"
                            maxlength="2000"
                            placeholder="Ej: 2 hamburguesas, una Coca-Cola grande, sin cebolla en una de las hamburguesas…"
                            class="mt-1 block w-full rounded-arka border-arka-text-muted/30 bg-arka-card text-arka-text shadow-sm placeholder:text-arka-text-muted focus:border-arka-primary focus:ring-arka-primary"
                        ></textarea>
                        <InputError class="mt-1" :message="form.errors.package_description" />
                    </div>
                    </div>

                    <!-- Cobro contra entrega (pedido explícito del usuario): si es
                         transferencia el motorizado no cobra nada; si es efectivo,
                         cuánto cobrarle al cliente. -->
                    <div v-show="createStep === 3" class="space-y-5">
                    <div class="rounded-arka border border-arka-primary/30 bg-arka-primary/10 p-4">
                        <p class="text-sm font-semibold text-arka-primary">Revisa antes de crear</p>
                        <p class="mt-1 text-xs text-arka-text-muted">La entrega se publicará para los motorizados elegibles de tu flota.</p>
                    </div>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel value="Cómo paga el cliente (opcional)" />
                            <select v-model="form.order_payment_method" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option value="">Sin especificar</option>
                                <option value="transfer">Transferencia (ya pagado)</option>
                                <option value="cash">Efectivo contra entrega</option>
                            </select>
                        </div>
                        <div v-if="form.order_payment_method === 'cash'">
                            <InputLabel value="Cuánto cobrarle" />
                            <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.cash_to_collect" />
                            <InputError class="mt-1" :message="form.errors.cash_to_collect" />
                        </div>
                    </div>
                    </div>

                    <div class="flex flex-col-reverse gap-3 border-t border-arka-border pt-5 sm:flex-row sm:justify-between">
                        <SecondaryButton type="button" @click="createStep === 1 ? closeCreate() : previousCreateStep()">
                            {{ createStep === 1 ? 'Cancelar' : 'Atrás' }}
                        </SecondaryButton>
                        <PrimaryButton v-if="createStep < 3" type="button" @click="nextCreateStep">
                            Continuar <span aria-hidden="true">→</span>
                        </PrimaryButton>
                        <PrimaryButton v-else :disabled="form.processing || (!form.business_branch_id && !form.origin_lat) || !form.destination_lat">
                            {{ form.processing ? 'Creando…' : 'Crear entrega' }}
                        </PrimaryButton>
                    </div>
                    </div>
                </form>

                <!-- Reporte dividido (pedido explícito del usuario: "las entregas
                     debería existir un reporte dividido por lo entregado, lo que
                     está en gestión y las nuevas solicitudes"). -->
                <div class="flex items-center gap-2 overflow-x-auto pb-1">
                    <button
                        v-for="(label, key) in bucketLabels"
                        :key="key"
                        type="button"
                        class="shrink-0 rounded-xl border px-3.5 py-2 text-sm font-semibold transition"
                        :class="bucket === key ? 'border-arka-primary bg-arka-primary text-white shadow-sm' : 'border-arka-border bg-arka-card text-arka-text-muted hover:border-arka-primary/40 hover:text-arka-text'"
                        @click="goToBucket(key)"
                    >
                        {{ label }} <span class="ml-1 opacity-80">({{ bucketCounts[key] ?? 0 }})</span>
                    </button>
                </div>

                <div class="grid gap-3">
                    <Link v-for="delivery in deliveries.data" :key="delivery.id" :href="route('business.deliveries.show', delivery.id)" class="flex items-center justify-between gap-4 rounded-2xl border border-arka-border bg-arka-card p-4 shadow-sm transition hover:-translate-y-0.5 hover:border-arka-primary/40 hover:shadow-md">
                        <div>
                            <p class="font-semibold text-arka-text">
                                {{ delivery.recipient_name }}
                                <!-- Pedido de integración (ej. Piqueo): para reconocer de un
                                     vistazo a qué pedido externo corresponde cada fila, sin
                                     tener que entrar al detalle. -->
                                <span v-if="delivery.external_order_number" class="text-xs font-normal text-arka-text-muted">· {{ delivery.external_order_number }}</span>
                            </p>
                            <p class="mt-1 max-w-xl text-sm text-arka-text-muted">{{ [delivery.destination_sector, delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}`].filter(Boolean).join(' — ') }}</p>
                            <p class="mt-1 text-xs font-medium text-arka-text-muted">{{ delivery.distance_km }} km<span v-if="delivery.price != null"> · {{ formatCurrency(delivery.price, country) }}</span></p>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <template v-if="delivery.courier">
                                <UserAvatar :user="delivery.courier" size-class="h-7 w-7 text-xs" />
                                <span class="text-sm text-arka-text-muted">{{ delivery.courier.name }}</span>
                            </template>
                            <span class="rounded-full bg-arka-primary/10 px-2.5 py-1 text-xs font-bold text-arka-primary">{{ STATUS_LABEL[delivery.status] ?? delivery.status }}</span>
                            <span class="text-arka-text-muted" aria-hidden="true">→</span>
                        </div>
                    </Link>
                    <p v-if="!deliveries.data.length" class="p-8 text-center text-sm text-arka-text-muted">Todavía no tiene entregas.</p>
                </div>

                <div class="flex justify-between text-sm">
                    <Link v-if="deliveries.prev_page_url" :href="deliveries.prev_page_url" class="text-arka-primary">&larr; Anterior</Link>
                    <span v-else />
                    <Link v-if="deliveries.next_page_url" :href="deliveries.next_page_url" class="text-arka-primary">Siguiente &rarr;</Link>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
