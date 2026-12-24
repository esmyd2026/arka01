<script setup>
import { useForm, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';

const props = defineProps({
    cooperative: { type: Object, required: true },
    cities: { type: Array, required: true },
});

const STATUS_LABEL = {
    pending: 'Pendiente de aprobación',
    approved: 'Aprobado',
    rejected: 'Rechazado',
    suspended: 'Suspendido',
};

const form = useForm({
    name: props.cooperative.name ?? '',
    legal_name: props.cooperative.legal_name ?? '',
    tax_id: props.cooperative.tax_id ?? '',
    main_address: props.cooperative.main_address ?? '',
    city_id: props.cooperative.city_id ?? '',
    phone: props.cooperative.phone ?? '',
    email: props.cooperative.email ?? '',
    stand_lat: props.cooperative.stand_lat ?? '',
    stand_lng: props.cooperative.stand_lng ?? '',
    max_request_distance_km: props.cooperative.max_request_distance_km ?? '',
    rate_per_km: props.cooperative.rate_per_km ?? '',
    // Pedido explícito del usuario: "las cooperativas [puedan] construir
    // su tabla de costos... parametrizados, no directamente el costo por
    // cada km" — alternativa a la tarifa plana de arriba.
    rate_tiers: (props.cooperative.rate_tiers ?? []).map((tier) => ({
        from_km: tier.from_km, to_km: tier.to_km ?? '', price: tier.price,
    })),
    courier_pay_rate_per_km: props.cooperative.courier_pay_rate_per_km ?? '',
    logo: null,
});

function addTier() {
    const last = form.rate_tiers[form.rate_tiers.length - 1];
    form.rate_tiers.push({ from_km: last?.to_km ?? '', to_km: '', price: '' });
}

function removeTier(index) {
    form.rate_tiers.splice(index, 1);
}

function submit() {
    form.post(route('delivery-cooperative.profile.update'), { forceFormData: true });
}
</script>

<template>
    <Head title="Mi cooperativa de motorizados" />

    <AuthenticatedLayout>
        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-4 rounded-arka" :class="cooperative.status === 'approved' ? 'bg-arka-primary/10' : 'bg-arka-warning/10'">
                    <p class="text-sm font-medium" :class="cooperative.status === 'approved' ? 'text-arka-primary' : 'text-arka-warning'">
                        Estado: {{ STATUS_LABEL[cooperative.status] ?? cooperative.status }}
                    </p>
                    <p v-if="cooperative.status !== 'approved'" class="mt-1 text-xs text-arka-text-muted">
                        {{ cooperative.status === 'rejected' || cooperative.status === 'suspended'
                            ? cooperative.rejection_reason
                            : 'Complete los datos de su cooperativa — un administrador debe aprobarla antes de que pueda operar.' }}
                    </p>
                    <div v-else class="mt-2 flex flex-wrap gap-4 text-sm">
                        <Link :href="route('delivery-cooperative.couriers.index')" class="text-arka-primary hover:text-arka-primary-bright">
                            Ver mis motorizados &rarr;
                        </Link>
                        <Link :href="route('delivery-cooperative.deliveries.index')" class="text-arka-primary hover:text-arka-primary-bright">
                            Panel de entregas &rarr;
                        </Link>
                        <Link :href="route('delivery-cooperative.delivery-zones.index')" class="text-arka-primary hover:text-arka-primary-bright">
                            Mis zonas de riesgo &rarr;
                        </Link>
                    </div>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <form @submit.prevent="submit" class="space-y-4">
                        <div>
                            <InputLabel value="Nombre comercial" />
                            <TextInput class="mt-1 block w-full" v-model="form.name" required />
                            <InputError class="mt-1" :message="form.errors.name" />
                        </div>
                        <div>
                            <InputLabel value="Razón social (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="form.legal_name" />
                        </div>
                        <div>
                            <InputLabel value="RUC / identificador tributario (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="form.tax_id" />
                            <InputError class="mt-1" :message="form.errors.tax_id" />
                        </div>
                        <div>
                            <InputLabel value="Dirección principal (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="form.main_address" />
                        </div>
                        <div>
                            <InputLabel value="Ciudad (opcional)" />
                            <select v-model="form.city_id" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option value="">Sin ciudad</option>
                                <option v-for="city in cities" :key="city.id" :value="city.id">{{ city.name }}</option>
                            </select>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Teléfono" />
                                <TextInput class="mt-1 block w-full" v-model="form.phone" />
                            </div>
                            <div>
                                <InputLabel value="Correo" />
                                <TextInput type="email" class="mt-1 block w-full" v-model="form.email" />
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Latitud del stand (opcional)" />
                                <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="form.stand_lat" />
                            </div>
                            <div>
                                <InputLabel value="Longitud del stand (opcional)" />
                                <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="form.stand_lng" />
                            </div>
                        </div>
                        <div>
                            <InputLabel value="Radio máximo de cobertura en km (opcional)" />
                            <TextInput type="number" min="1" max="500" class="mt-1 block w-full" v-model="form.max_request_distance_km" />
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Tarifa al negocio por km (opcional)" />
                                <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.rate_per_km" :disabled="form.rate_tiers.length > 0" />
                                <p v-if="form.rate_tiers.length" class="mt-1 text-xs text-arka-text-muted">Reemplazada por la tabla de tramos de abajo.</p>
                            </div>
                            <div>
                                <InputLabel value="Pago al motorizado por km (opcional)" />
                                <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.courier_pay_rate_per_km" />
                            </div>
                        </div>

                        <div class="pt-2 border-t border-arka-border">
                            <InputLabel value="Tabla de tramos por distancia (opcional)" />
                            <p class="mt-1 text-xs text-arka-text-muted">
                                Desde qué km hasta qué km cuesta cuánto. Dejar "hasta" vacío = "en adelante". Si arma
                                esta tabla, reemplaza la tarifa plana por km de arriba al cotizar una entrega que se
                                despache directo a su cooperativa.
                            </p>
                            <div class="mt-3 space-y-2">
                                <div v-for="(tier, index) in form.rate_tiers" :key="index" class="flex items-center gap-2">
                                    <TextInput type="number" step="0.1" min="0" placeholder="Desde (km)" class="block w-full" v-model="tier.from_km" />
                                    <TextInput type="number" step="0.1" min="0" placeholder="Hasta (km)" class="block w-full" v-model="tier.to_km" />
                                    <TextInput type="number" step="0.01" min="0" placeholder="Precio" class="block w-full" v-model="tier.price" />
                                    <DangerButton type="button" @click="removeTier(index)">×</DangerButton>
                                </div>
                            </div>
                            <SecondaryButton type="button" class="mt-2" @click="addTier">+ Agregar tramo</SecondaryButton>
                            <InputError class="mt-1" :message="form.errors.rate_tiers" />
                        </div>

                        <div>
                            <InputLabel value="Logo (opcional)" />
                            <input type="file" accept="image/*" class="mt-1 block w-full text-sm text-arka-text-muted" @input="form.logo = $event.target.files[0]" />
                        </div>
                        <PrimaryButton :disabled="form.processing">Guardar</PrimaryButton>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
