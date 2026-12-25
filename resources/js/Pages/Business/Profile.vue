<script setup>
import { ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import AddressAutocomplete from '@/Components/AddressAutocomplete.vue';
import AdminNavIcon from '@/Components/AdminNavIcon.vue';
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
                </div>

                <div v-if="business.status === 'approved'" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <Link :href="route('business.deliveries.index')" class="group flex min-h-28 items-start gap-4 rounded-2xl border border-arka-border bg-arka-card p-5 transition hover:-translate-y-0.5 hover:border-arka-primary/35 hover:shadow-lg">
                        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-arka-primary/10 text-arka-primary-bright group-hover:bg-arka-primary/15"><span class="h-6 w-6"><AdminNavIcon icon="route" /></span></span>
                        <span class="min-w-0 flex-1">
                            <strong class="block text-base text-arka-text">Entregas</strong>
                            <span class="mt-1 block text-xs leading-5 text-arka-text-muted">Pedir y seguir tus envíos</span>
                        </span>
                    </Link>
                    <Link :href="route('business.fleet.index')" class="group flex min-h-28 items-start gap-4 rounded-2xl border border-arka-border bg-arka-card p-5 transition hover:-translate-y-0.5 hover:border-arka-primary/35 hover:shadow-lg">
                        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-arka-primary/10 text-arka-primary-bright group-hover:bg-arka-primary/15"><span class="h-6 w-6"><AdminNavIcon icon="people" /></span></span>
                        <span class="min-w-0 flex-1">
                            <strong class="block text-base text-arka-text">Mi flota</strong>
                            <span class="mt-1 block text-xs leading-5 text-arka-text-muted">Motorizados de confianza invitados</span>
                        </span>
                    </Link>
                    <Link :href="route('courier-directory.index')" class="group flex min-h-28 items-start gap-4 rounded-2xl border border-arka-border bg-arka-card p-5 transition hover:-translate-y-0.5 hover:border-arka-primary/35 hover:shadow-lg">
                        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-arka-primary/10 text-arka-primary-bright group-hover:bg-arka-primary/15"><span class="h-6 w-6"><AdminNavIcon icon="route" /></span></span>
                        <span class="min-w-0 flex-1">
                            <strong class="block text-base text-arka-text">Buscar motorizados</strong>
                            <span class="mt-1 block text-xs leading-5 text-arka-text-muted">Directorio público por confianza y entregas</span>
                        </span>
                    </Link>
                    <Link :href="route('business.wallet')" class="group flex min-h-28 items-start gap-4 rounded-2xl border border-arka-border bg-arka-card p-5 transition hover:-translate-y-0.5 hover:border-arka-primary/35 hover:shadow-lg">
                        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-arka-primary/10 text-arka-primary-bright group-hover:bg-arka-primary/15"><span class="h-6 w-6"><AdminNavIcon icon="wallet" /></span></span>
                        <span class="min-w-0 flex-1">
                            <strong class="block text-base text-arka-text">Billetera</strong>
                            <span class="mt-1 block text-xs leading-5 text-arka-text-muted">Saldo y movimientos</span>
                        </span>
                    </Link>
                    <Link :href="route('business.api-keys.index')" class="group flex min-h-28 items-start gap-4 rounded-2xl border border-arka-border bg-arka-card p-5 transition hover:-translate-y-0.5 hover:border-arka-primary/35 hover:shadow-lg">
                        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-arka-primary/10 text-arka-primary-bright group-hover:bg-arka-primary/15"><span class="h-6 w-6"><AdminNavIcon icon="key" /></span></span>
                        <span class="min-w-0 flex-1">
                            <strong class="block text-base text-arka-text">API keys</strong>
                            <span class="mt-1 block text-xs leading-5 text-arka-text-muted">Integración externa por API</span>
                        </span>
                    </Link>
                    <Link :href="route('business.webhooks.index')" class="group flex min-h-28 items-start gap-4 rounded-2xl border border-arka-border bg-arka-card p-5 transition hover:-translate-y-0.5 hover:border-arka-primary/35 hover:shadow-lg">
                        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-arka-primary/10 text-arka-primary-bright group-hover:bg-arka-primary/15"><span class="h-6 w-6"><AdminNavIcon icon="webhook" /></span></span>
                        <span class="min-w-0 flex-1">
                            <strong class="block text-base text-arka-text">Webhooks</strong>
                            <span class="mt-1 block text-xs leading-5 text-arka-text-muted">Avisos automáticos a tu sistema</span>
                        </span>
                    </Link>
                    <Link :href="route('business.delivery-zones.index')" class="group flex min-h-28 items-start gap-4 rounded-2xl border border-arka-border bg-arka-card p-5 transition hover:-translate-y-0.5 hover:border-arka-primary/35 hover:shadow-lg">
                        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-arka-primary/10 text-arka-primary-bright group-hover:bg-arka-primary/15"><span class="h-6 w-6"><AdminNavIcon icon="shield" /></span></span>
                        <span class="min-w-0 flex-1">
                            <strong class="block text-base text-arka-text">Zonas de riesgo</strong>
                            <span class="mt-1 block text-xs leading-5 text-arka-text-muted">Dónde no entregar o recargar el envío</span>
                        </span>
                    </Link>
                    <Link :href="route('business.delivery-pricing.edit')" class="group flex min-h-28 items-start gap-4 rounded-2xl border border-arka-border bg-arka-card p-5 transition hover:-translate-y-0.5 hover:border-arka-primary/35 hover:shadow-lg">
                        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-arka-primary/10 text-arka-primary-bright group-hover:bg-arka-primary/15"><span class="h-6 w-6"><AdminNavIcon icon="tag" /></span></span>
                        <span class="min-w-0 flex-1">
                            <strong class="block text-base text-arka-text">Tarifa de envío</strong>
                            <span class="mt-1 block text-xs leading-5 text-arka-text-muted">Costo por km y tramos por distancia</span>
                        </span>
                    </Link>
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
                            <div class="col-span-2">
                                <InputLabel value="Dirección" />
                                <AddressAutocomplete
                                    class="mt-1"
                                    v-model="branchForm.address"
                                    placeholder="Buscar la dirección de la sucursal…"
                                    @place-selected="(place) => { branchForm.lat = place.lat; branchForm.lng = place.lng; branchForm.address = place.address; }"
                                    @clear="() => { branchForm.lat = ''; branchForm.lng = ''; }"
                                />
                                <InputError class="mt-1" :message="branchForm.errors.lat" />
                                <p v-if="!branchForm.lat" class="mt-1 text-xs text-arka-text-muted">Elegí una sugerencia de la lista para fijar la ubicación exacta.</p>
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
                            <PrimaryButton :disabled="branchForm.processing || !branchForm.lat">Crear</PrimaryButton>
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
                                    <AddressAutocomplete
                                        class="mt-1"
                                        v-model="editBranchForm.address"
                                        placeholder="Buscar dirección…"
                                        @place-selected="(place) => { editBranchForm.lat = place.lat; editBranchForm.lng = place.lng; editBranchForm.address = place.address; }"
                                        @clear="() => { editBranchForm.lat = ''; editBranchForm.lng = ''; }"
                                    />
                                    <p v-if="!editBranchForm.lat" class="mt-1 text-xs text-arka-text-muted">Elegí una sugerencia para actualizar la ubicación.</p>
                                </div>
                            </div>
                            <label class="flex items-center gap-2 text-sm text-arka-text">
                                <input type="checkbox" v-model="editBranchForm.is_active" /> Activa
                            </label>
                            <div class="flex gap-2">
                                <PrimaryButton :disabled="editBranchForm.processing || !editBranchForm.lat">Guardar</PrimaryButton>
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
