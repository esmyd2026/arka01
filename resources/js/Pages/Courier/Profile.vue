<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const props = defineProps({
    courierProfile: { type: Object, default: null },
    vehicleTypes: { type: Object, required: true },
});

const VERIFICATION_LABEL = {
    pending: 'Pendiente de verificación',
    approved: 'Verificado',
    rejected: 'Rechazado',
};

const form = useForm({
    vehicle_type: props.courierProfile?.vehicle_type ?? 'moto',
    vehicle_plate: props.courierProfile?.vehicle_plate ?? '',
    cargo_capacity_kg: props.courierProfile?.cargo_capacity_kg ?? '',
    rate_per_km: props.courierProfile?.rate_per_km ?? '',
    minimum_fare: props.courierProfile?.minimum_fare ?? '',
    accepts_cash: props.courierProfile?.accepts_cash ?? true,
    accepts_transfer: props.courierProfile?.accepts_transfer ?? false,
    max_request_distance_km: props.courierProfile?.max_request_distance_km ?? '',
    identity_document: null,
    license_photo: null,
    vehicle_registration: null,
});

function submit() {
    form.post(route('courier.profile.update'), { forceFormData: true });
}

function togglePause() {
    const routeName = props.courierProfile?.deactivated_at ? 'courier.profile.reactivate' : 'courier.profile.deactivate';
    form.post(route(routeName));
}
</script>

<template>
    <Head title="Mi perfil de motorizado" />

    <AuthenticatedLayout>
        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div v-if="courierProfile" class="p-4 rounded-arka" :class="courierProfile.verification_status === 'approved' ? 'bg-arka-primary/10' : 'bg-arka-warning/10'">
                    <p class="text-sm font-medium" :class="courierProfile.verification_status === 'approved' ? 'text-arka-primary' : 'text-arka-warning'">
                        Estado: {{ VERIFICATION_LABEL[courierProfile.verification_status] ?? courierProfile.verification_status }}
                        <span v-if="courierProfile.deactivated_at" class="text-arka-text-muted">· pausado</span>
                    </p>
                    <p v-if="courierProfile.verification_rejection_reason" class="mt-1 text-xs text-arka-danger">{{ courierProfile.verification_rejection_reason }}</p>
                    <p class="mt-1 text-xs text-arka-text-muted">
                        Su código de invitación: <span class="font-mono font-medium text-arka-text">{{ courierProfile.invite_code }}</span>
                        — compártalo con un negocio para que lo agregue a su flota.
                    </p>
                    <Link :href="route('courier.fleets.index')" class="mt-2 inline-block text-sm text-arka-primary hover:text-arka-primary-bright">
                        Ver mis flotas &rarr;
                    </Link>
                    <Link :href="route('courier.cooperatives.index')" class="mt-1 block text-sm text-arka-primary hover:text-arka-primary-bright">
                        Ver mis cooperativas &rarr;
                    </Link>
                    <Link :href="route('courier.deliveries.index')" class="mt-1 block text-sm text-arka-primary hover:text-arka-primary-bright">
                        Ver mis entregas &rarr;
                    </Link>
                    <Link :href="route('courier.wallet')" class="mt-1 block text-sm text-arka-primary hover:text-arka-primary-bright">
                        Ver mi billetera &rarr;
                    </Link>
                </div>
                <p v-else class="text-sm text-arka-text-muted">
                    Complete sus datos para activar su perfil de motorizado — un administrador debe verificarlo antes de que pueda conectarse a recibir entregas.
                </p>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <form @submit.prevent="submit" class="space-y-4">
                        <div>
                            <InputLabel value="Tipo de vehículo" />
                            <select v-model="form.vehicle_type" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option v-for="(label, key) in vehicleTypes" :key="key" :value="key">{{ label }}</option>
                            </select>
                            <InputError class="mt-1" :message="form.errors.vehicle_type" />
                        </div>
                        <div>
                            <InputLabel value="Placa (opcional para bici/a pie)" />
                            <TextInput class="mt-1 block w-full" v-model="form.vehicle_plate" />
                        </div>
                        <div>
                            <InputLabel value="Capacidad de carga en kg (opcional)" />
                            <TextInput type="number" step="0.1" min="0" class="mt-1 block w-full" v-model="form.cargo_capacity_kg" />
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Tarifa por km" />
                                <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.rate_per_km" required />
                                <InputError class="mt-1" :message="form.errors.rate_per_km" />
                            </div>
                            <div>
                                <InputLabel value="Tarifa mínima (opcional)" />
                                <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.minimum_fare" />
                            </div>
                        </div>
                        <div>
                            <InputLabel value="Radio máximo propio en km (opcional, deja en blanco para usar el de la plataforma)" />
                            <TextInput type="number" min="1" max="500" class="mt-1 block w-full" v-model="form.max_request_distance_km" />
                        </div>
                        <label class="flex items-center gap-2 text-sm text-arka-text">
                            <input type="checkbox" v-model="form.accepts_cash" /> Acepta efectivo
                        </label>
                        <label class="flex items-center gap-2 text-sm text-arka-text">
                            <input type="checkbox" v-model="form.accepts_transfer" /> Acepta transferencia
                        </label>
                        <div>
                            <InputLabel value="Cédula o documento de identidad (opcional)" />
                            <input type="file" accept="image/*,.pdf" class="mt-1 block w-full text-sm text-arka-text-muted" @input="form.identity_document = $event.target.files[0]" />
                        </div>
                        <div>
                            <InputLabel value="Licencia (opcional)" />
                            <input type="file" accept="image/*,.pdf" class="mt-1 block w-full text-sm text-arka-text-muted" @input="form.license_photo = $event.target.files[0]" />
                        </div>
                        <div>
                            <InputLabel value="Matrícula del vehículo (opcional)" />
                            <input type="file" accept="image/*,.pdf" class="mt-1 block w-full text-sm text-arka-text-muted" @input="form.vehicle_registration = $event.target.files[0]" />
                        </div>
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="form.processing">{{ courierProfile ? 'Guardar' : 'Activar perfil de motorizado' }}</PrimaryButton>
                            <SecondaryButton v-if="courierProfile" type="button" @click="togglePause">
                                {{ courierProfile.deactivated_at ? 'Reactivar' : 'Pausar' }}
                            </SecondaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
