<script setup>
import { ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { confirmDialog } from '@/Utils/confirmDialog';

const props = defineProps({
    business: { type: Object, required: true },
    cities: { type: Array, required: true },
});

const STATUS_LABEL = {
    pending: 'Pendiente de aprobación',
    approved: 'Aprobado',
    rejected: 'Rechazado',
    suspended: 'Suspendido',
};

// Perfil del negocio
const profileForm = useForm({
    name: props.business.name ?? '',
    legal_name: props.business.legal_name ?? '',
    tax_id: props.business.tax_id ?? '',
    phone: props.business.phone ?? '',
    email: props.business.email ?? '',
    logo: null,
});

function submitProfile() {
    profileForm.post(route('business.profile.update'), { forceFormData: true });
}

// Alta de sucursal
const creatingBranch = ref(false);
const branchForm = useForm({ name: '', address: '', lat: '', lng: '', city_id: '', contact_name: '', contact_phone: '' });

function submitBranch() {
    branchForm.post(route('business.branches.store'), {
        onSuccess: () => {
            creatingBranch.value = false;
            branchForm.reset();
        },
    });
}

// Edición de sucursal
const editingBranchId = ref(null);
const editBranchForm = useForm({ name: '', address: '', lat: '', lng: '', city_id: '', contact_name: '', contact_phone: '', is_active: true });

function startEditBranch(branch) {
    editingBranchId.value = branch.id;
    editBranchForm.clearErrors();
    editBranchForm.name = branch.name;
    editBranchForm.address = branch.address ?? '';
    editBranchForm.lat = branch.lat;
    editBranchForm.lng = branch.lng;
    editBranchForm.city_id = branch.city_id ?? '';
    editBranchForm.contact_name = branch.contact_name ?? '';
    editBranchForm.contact_phone = branch.contact_phone ?? '';
    editBranchForm.is_active = branch.is_active;
}

function submitEditBranch(branchId) {
    editBranchForm.patch(route('business.branches.update', branchId), {
        onSuccess: () => (editingBranchId.value = null),
    });
}

async function destroyBranch(branch) {
    if (! (await confirmDialog(`¿Eliminar la sucursal "${branch.name}"?`, { danger: true }))) return;
    router.delete(route('business.branches.destroy', branch.id));
}
</script>

<template>
    <Head title="Mi negocio" />

    <AuthenticatedLayout>
        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-4 rounded-arka" :class="business.status === 'approved' ? 'bg-arka-primary/10' : 'bg-arka-warning/10'">
                    <p class="text-sm font-medium" :class="business.status === 'approved' ? 'text-arka-primary' : 'text-arka-warning'">
                        Estado: {{ STATUS_LABEL[business.status] ?? business.status }}
                    </p>
                    <p v-if="business.status !== 'approved'" class="mt-1 text-xs text-arka-text-muted">
                        {{ business.status === 'rejected' || business.status === 'suspended'
                            ? business.rejection_reason
                            : 'Complete los datos de su negocio — un administrador debe aprobarlo antes de que pueda operar entregas.' }}
                    </p>
                    <template v-else>
                        <Link :href="route('business.fleet.index')" class="mt-2 inline-block text-sm text-arka-primary hover:text-arka-primary-bright">
                            Ver mi flota de motorizados &rarr;
                        </Link>
                        <Link :href="route('business.deliveries.index')" class="mt-1 block text-sm text-arka-primary hover:text-arka-primary-bright">
                            Ver mis entregas &rarr;
                        </Link>
                        <Link :href="route('business.api-keys.index')" class="mt-1 block text-sm text-arka-primary hover:text-arka-primary-bright">
                            Ver mis API keys &rarr;
                        </Link>
                        <Link :href="route('business.webhooks.index')" class="mt-1 block text-sm text-arka-primary hover:text-arka-primary-bright">
                            Ver mis webhooks &rarr;
                        </Link>
                        <Link :href="route('business.wallet')" class="mt-1 block text-sm text-arka-primary hover:text-arka-primary-bright">
                            Ver mi billetera &rarr;
                        </Link>
                    </template>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h2 class="text-lg font-medium text-arka-text mb-4">Datos del negocio</h2>
                    <form @submit.prevent="submitProfile" class="space-y-4">
                        <div>
                            <InputLabel value="Nombre comercial" />
                            <TextInput class="mt-1 block w-full" v-model="profileForm.name" required />
                            <InputError class="mt-1" :message="profileForm.errors.name" />
                        </div>
                        <div>
                            <InputLabel value="Razón social (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="profileForm.legal_name" />
                        </div>
                        <div>
                            <InputLabel value="RUC / identificador tributario (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="profileForm.tax_id" />
                            <InputError class="mt-1" :message="profileForm.errors.tax_id" />
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Teléfono" />
                                <TextInput class="mt-1 block w-full" v-model="profileForm.phone" />
                            </div>
                            <div>
                                <InputLabel value="Correo" />
                                <TextInput type="email" class="mt-1 block w-full" v-model="profileForm.email" />
                            </div>
                        </div>
                        <div>
                            <InputLabel value="Logo (opcional)" />
                            <input type="file" accept="image/*" class="mt-1 block w-full text-sm text-arka-text-muted" @input="profileForm.logo = $event.target.files[0]" />
                        </div>
                        <PrimaryButton :disabled="profileForm.processing">Guardar</PrimaryButton>
                    </form>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <div class="flex items-center justify-between">
                        <h2 class="text-lg font-medium text-arka-text">Sucursales</h2>
                        <PrimaryButton v-if="!creatingBranch && business.status === 'approved'" @click="creatingBranch = true">Nueva sucursal</PrimaryButton>
                    </div>
                    <p v-if="business.status !== 'approved'" class="text-sm text-arka-text-muted">
                        Podrá agregar sucursales apenas un administrador apruebe su negocio.
                    </p>

                    <form v-if="creatingBranch" @submit.prevent="submitBranch" class="p-4 bg-arka-base/50 rounded-arka space-y-3">
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Nombre" />
                                <TextInput class="mt-1 block w-full" v-model="branchForm.name" required />
                                <InputError class="mt-1" :message="branchForm.errors.name" />
                            </div>
                            <div>
                                <InputLabel value="Dirección (opcional)" />
                                <TextInput class="mt-1 block w-full" v-model="branchForm.address" />
                            </div>
                            <div>
                                <InputLabel value="Latitud" />
                                <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="branchForm.lat" required />
                                <InputError class="mt-1" :message="branchForm.errors.lat" />
                            </div>
                            <div>
                                <InputLabel value="Longitud" />
                                <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="branchForm.lng" required />
                                <InputError class="mt-1" :message="branchForm.errors.lng" />
                            </div>
                            <div>
                                <InputLabel value="Contacto (opcional)" />
                                <TextInput class="mt-1 block w-full" v-model="branchForm.contact_name" />
                            </div>
                            <div>
                                <InputLabel value="Teléfono de contacto (opcional)" />
                                <TextInput class="mt-1 block w-full" v-model="branchForm.contact_phone" />
                            </div>
                        </div>
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="branchForm.processing">Crear</PrimaryButton>
                            <SecondaryButton type="button" @click="creatingBranch = false">Cancelar</SecondaryButton>
                        </div>
                    </form>

                    <div v-for="branch in business.branches" :key="branch.id" class="p-4 bg-arka-base/30 rounded-arka">
                        <div v-if="editingBranchId !== branch.id" class="flex items-start justify-between gap-4">
                            <div>
                                <p class="text-arka-text font-medium">
                                    {{ branch.name }}
                                    <span v-if="!branch.is_active" class="text-xs text-arka-warning">· inactiva</span>
                                </p>
                                <p class="text-sm text-arka-text-muted">{{ branch.address }}</p>
                            </div>
                            <div class="flex gap-2 shrink-0">
                                <SecondaryButton @click="startEditBranch(branch)">Editar</SecondaryButton>
                                <DangerButton @click="destroyBranch(branch)">Eliminar</DangerButton>
                            </div>
                        </div>

                        <form v-else @submit.prevent="submitEditBranch(branch.id)" class="space-y-3">
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <InputLabel value="Nombre" />
                                    <TextInput class="mt-1 block w-full" v-model="editBranchForm.name" required />
                                </div>
                                <div>
                                    <InputLabel value="Dirección" />
                                    <TextInput class="mt-1 block w-full" v-model="editBranchForm.address" />
                                </div>
                                <div>
                                    <InputLabel value="Latitud" />
                                    <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="editBranchForm.lat" required />
                                </div>
                                <div>
                                    <InputLabel value="Longitud" />
                                    <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="editBranchForm.lng" required />
                                </div>
                            </div>
                            <label class="flex items-center gap-2 text-sm text-arka-text">
                                <input type="checkbox" v-model="editBranchForm.is_active" /> Activa
                            </label>
                            <div class="flex gap-2">
                                <PrimaryButton :disabled="editBranchForm.processing">Guardar</PrimaryButton>
                                <SecondaryButton type="button" @click="editingBranchId = null">Cancelar</SecondaryButton>
                            </div>
                        </form>
                    </div>

                    <p v-if="!business.branches.length && business.status === 'approved'" class="text-sm text-arka-text-muted">
                        Todavía no tiene sucursales.
                    </p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
