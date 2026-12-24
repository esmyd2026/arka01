<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, useForm, usePage, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { confirmDialog } from '@/Utils/confirmDialog';

const props = defineProps({
    courierProfile: { type: Object, default: null },
    vehicleTypes: { type: Object, required: true },
    // Cuentas bancarias (pedido explícito del usuario: "si acepta
    // transferencia hay que pedirle el banco, tipo de cuenta, número de
    // cuenta, nombres") — mismo patrón que Driver/Profile.vue, la cuenta es
    // del usuario, no del rol, así que reusa el mismo backend.
    bankAccounts: { type: Array, default: () => [] },
    banks: { type: Array, default: () => [] },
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

// Cuentas bancarias — calco de Driver/Profile.vue (form propio, aparte del
// principal, porque postea a un endpoint distinto).
const bankAccountForm = useForm({
    account_holder_name: usePage().props.auth.user.full_name,
    identity_number: '',
    bank_name: '',
    account_type: 'ahorros',
    account_number: '',
});

const selectedBank = ref('');
const customBankName = ref('');
watch([selectedBank, customBankName], () => {
    bankAccountForm.bank_name = selectedBank.value === 'Otro' ? customBankName.value : selectedBank.value;
});

function submitBankAccount() {
    bankAccountForm.post(route('courier.bank-accounts.store'), {
        preserveScroll: true,
        onSuccess: () => {
            bankAccountForm.reset();
            bankAccountForm.account_holder_name = usePage().props.auth.user.full_name;
            selectedBank.value = '';
            customBankName.value = '';
        },
    });
}

function markBankAccountFavorite(account) {
    router.patch(route('courier.bank-accounts.favorite', account.id), {}, { preserveScroll: true });
}

function deleteBankAccount(account) {
    confirmDialog(`¿Eliminar la cuenta ${account.bank_name} · ${account.account_number}?`, {
        danger: true,
        confirmLabel: 'Eliminar',
    }).then((confirmed) => {
        if (confirmed) router.delete(route('courier.bank-accounts.destroy', account.id), { preserveScroll: true });
    });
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
                    <Link :href="route('courier.risk-zones.index')" class="mt-1 block text-sm text-arka-primary hover:text-arka-primary-bright">
                        Mis zonas de riesgo &rarr;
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

                        <div v-if="form.accepts_transfer" class="rounded-arka border border-arka-border bg-arka-base/25 p-4 space-y-4">
                            <div>
                                <p class="text-sm font-medium text-arka-text">Cuentas bancarias</p>
                                <p class="mt-0.5 text-xs text-arka-text-muted">
                                    El negocio las ve (la favorita primero) para transferirte el pago del envío.
                                </p>
                            </div>

                            <div v-if="bankAccounts.length" class="space-y-2">
                                <div
                                    v-for="account in bankAccounts"
                                    :key="account.id"
                                    class="flex items-center justify-between gap-3 rounded-xl border p-3"
                                    :class="account.is_favorite ? 'border-arka-primary bg-arka-primary/5' : 'border-arka-border'"
                                >
                                    <div class="min-w-0">
                                        <p class="flex items-center gap-1.5 text-sm font-medium text-arka-text">
                                            <span v-if="account.is_favorite" class="text-arka-primary" aria-label="Favorita">★</span>
                                            {{ account.bank_name }}
                                        </p>
                                        <p class="text-xs text-arka-text-muted">
                                            {{ account.account_holder_name }} ·
                                            {{ account.account_type === 'ahorros' ? 'Ahorros' : 'Corriente' }} · {{ account.account_number }}
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-2">
                                        <button v-if="!account.is_favorite" type="button" class="text-xs font-medium text-arka-primary hover:underline" @click="markBankAccountFavorite(account)">Marcar favorita</button>
                                        <button type="button" class="text-xs font-medium text-arka-danger hover:underline" @click="deleteBankAccount(account)">Eliminar</button>
                                    </div>
                                </div>
                            </div>

                            <div class="space-y-3 border-t border-arka-border pt-4">
                                <p class="text-sm font-medium text-arka-text">Agregar una cuenta</p>
                                <div>
                                    <InputLabel value="Nombre del titular de la cuenta" />
                                    <TextInput class="mt-1 block w-full" v-model="bankAccountForm.account_holder_name" maxlength="120" />
                                    <InputError class="mt-1" :message="bankAccountForm.errors.account_holder_name" />
                                </div>
                                <div>
                                    <InputLabel value="Cédula del titular" />
                                    <TextInput class="mt-1 block w-full" v-model="bankAccountForm.identity_number" maxlength="10" />
                                    <InputError class="mt-1" :message="bankAccountForm.errors.identity_number" />
                                </div>
                                <div>
                                    <InputLabel value="Banco" />
                                    <select v-model="selectedBank" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                        <option value="" disabled>Seleccione un banco</option>
                                        <option v-for="bank in banks" :key="bank" :value="bank">{{ bank }}</option>
                                    </select>
                                    <TextInput
                                        v-if="selectedBank === 'Otro'"
                                        class="mt-2 block w-full"
                                        v-model="customBankName"
                                        placeholder="Nombre del banco o cooperativa"
                                    />
                                    <InputError class="mt-1" :message="bankAccountForm.errors.bank_name" />
                                </div>
                                <div>
                                    <InputLabel value="Tipo de cuenta" />
                                    <select v-model="bankAccountForm.account_type" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                        <option value="ahorros">Ahorros</option>
                                        <option value="corriente">Corriente</option>
                                    </select>
                                    <InputError class="mt-1" :message="bankAccountForm.errors.account_type" />
                                </div>
                                <div>
                                    <InputLabel value="Número de cuenta" />
                                    <TextInput class="mt-1 block w-full" v-model="bankAccountForm.account_number" />
                                    <InputError class="mt-1" :message="bankAccountForm.errors.account_number" />
                                </div>
                                <SecondaryButton type="button" :disabled="bankAccountForm.processing" @click="submitBankAccount">Agregar cuenta</SecondaryButton>
                            </div>
                        </div>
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
