<script setup>
import { ref } from 'vue';
import { useForm, Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { formatCurrency } from '@/Utils/currency';

const props = defineProps({
    deliveries: { type: Object, required: true },
    branches: { type: Array, required: true },
    country: { type: Object, required: true },
});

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
const form = useForm({
    business_branch_id: '',
    origin_lat: '',
    origin_lng: '',
    origin_address: '',
    destination_lat: '',
    destination_lng: '',
    destination_address: '',
    recipient_name: '',
    recipient_phone: '',
    package_description: '',
    package_weight_kg: '',
});

function submit() {
    form.post(route('business.deliveries.store'), {
        onSuccess: () => {
            creating.value = false;
            form.reset();
            quote.value = null;
        },
    });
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
</script>

<template>
    <Head title="Entregas" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Entregas</h2>
                <PrimaryButton v-if="!creating" @click="creating = true">Nueva entrega</PrimaryButton>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <form v-if="creating" @submit.prevent="submit" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <div v-if="branches.length">
                        <InputLabel value="Recoger en sucursal (opcional)" />
                        <select v-model="form.business_branch_id" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                            <option value="">Otra dirección</option>
                            <option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
                        </select>
                    </div>
                    <div v-if="!form.business_branch_id" class="grid grid-cols-2 gap-3">
                        <div>
                            <InputLabel value="Latitud de recogida" />
                            <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="form.origin_lat" required />
                            <InputError class="mt-1" :message="form.errors.origin_lat" />
                        </div>
                        <div>
                            <InputLabel value="Longitud de recogida" />
                            <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="form.origin_lng" required />
                            <InputError class="mt-1" :message="form.errors.origin_lng" />
                        </div>
                        <div class="col-span-2">
                            <InputLabel value="Dirección de recogida (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="form.origin_address" />
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <InputLabel value="Latitud de destino" />
                            <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="form.destination_lat" required />
                            <InputError class="mt-1" :message="form.errors.destination_lat" />
                        </div>
                        <div>
                            <InputLabel value="Longitud de destino" />
                            <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="form.destination_lng" required />
                            <InputError class="mt-1" :message="form.errors.destination_lng" />
                        </div>
                        <div class="col-span-2">
                            <InputLabel value="Dirección de destino (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="form.destination_address" />
                        </div>
                    </div>

                    <div class="flex items-center gap-3">
                        <SecondaryButton type="button" :disabled="quoting || !form.destination_lat || !form.destination_lng" @click="fetchQuote">
                            {{ quoting ? 'Cotizando…' : 'Ver precio estimado' }}
                        </SecondaryButton>
                        <p v-if="quote" class="text-sm text-arka-text">
                            {{ quote.distance_km }} km — <strong>{{ formatCurrency(quote.total_price, country) }}</strong>
                            <span v-if="quote.is_night" class="text-arka-warning">(incluye recargo nocturno)</span>
                            <span v-if="quote.risk_surcharge > 0" class="text-arka-warning">(incluye recargo por zona)</span>
                        </p>
                        <p v-if="quoteError" class="text-sm text-arka-danger">{{ quoteError }}</p>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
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

                    <div>
                        <InputLabel value="Descripción del paquete (opcional)" />
                        <TextInput class="mt-1 block w-full" v-model="form.package_description" />
                    </div>
                    <div>
                        <InputLabel value="Peso en kg (opcional)" />
                        <TextInput type="number" step="0.1" min="0" class="mt-1 block w-full" v-model="form.package_weight_kg" />
                    </div>

                    <div class="flex gap-2">
                        <PrimaryButton :disabled="form.processing">Crear entrega</PrimaryButton>
                        <SecondaryButton type="button" @click="creating = false">Cancelar</SecondaryButton>
                    </div>
                </form>

                <div class="bg-arka-card shadow rounded-arka divide-y divide-arka-border">
                    <Link v-for="delivery in deliveries.data" :key="delivery.id" :href="route('business.deliveries.show', delivery.id)" class="flex items-center justify-between gap-4 p-4 hover:bg-arka-base/30">
                        <div>
                            <p class="text-arka-text font-medium">{{ delivery.recipient_name }}</p>
                            <p class="text-sm text-arka-text-muted">{{ delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}` }}</p>
                            <p class="text-xs text-arka-text-muted">{{ delivery.distance_km }} km<span v-if="delivery.price != null"> · {{ formatCurrency(delivery.price, country) }}</span></p>
                        </div>
                        <span class="text-sm text-arka-text-muted">{{ STATUS_LABEL[delivery.status] ?? delivery.status }}</span>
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
