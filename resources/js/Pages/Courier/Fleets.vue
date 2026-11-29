<script setup>
import { ref } from 'vue';
import { useForm, router, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import { confirmDialog } from '@/Utils/confirmDialog';

const props = defineProps({
    pendingInvitations: { type: Array, required: true },
    activeMemberships: { type: Array, required: true },
    approvedBusinesses: { type: Array, required: true },
});

const requestForm = useForm({ business_id: '', message: '' });
const requesting = ref(false);

function submitRequest() {
    requestForm.post(route('courier.fleets.request-to-join'), {
        onSuccess: () => {
            requestForm.reset();
            requesting.value = false;
        },
    });
}

function accept(invitation) {
    router.post(route('courier.fleets.invitations.accept', invitation.id));
}

async function reject(invitation) {
    if (! (await confirmDialog('¿Rechazar esta invitación?', { danger: true }))) return;
    router.post(route('courier.fleets.invitations.reject', invitation.id));
}

async function leave(member) {
    if (! (await confirmDialog(`¿Salir de la flota de ${member.delivery_fleet?.business?.name}?`, { danger: true }))) return;
    router.post(route('courier.fleets.members.leave', member.id));
}

function toggleRequests(member) {
    router.post(route('courier.fleets.members.toggle-requests', member.id));
}
</script>

<template>
    <Head title="Mis flotas" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('courier.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi perfil de motorizado
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Mis flotas</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div v-if="pendingInvitations.length" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Invitaciones pendientes</h3>
                    <div v-for="invitation in pendingInvitations" :key="invitation.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <p class="text-arka-text font-medium">{{ invitation.delivery_fleet?.business?.name }}</p>
                        <div class="flex gap-2">
                            <PrimaryButton @click="accept(invitation)">Aceptar</PrimaryButton>
                            <DangerButton @click="reject(invitation)">Rechazar</DangerButton>
                        </div>
                    </div>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Flotas activas</h3>
                    <div v-for="member in activeMemberships" :key="member.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <div>
                            <p class="text-arka-text font-medium">{{ member.delivery_fleet?.business?.name }}</p>
                            <p v-if="member.requests_disabled" class="text-sm text-arka-warning">Solicitudes pausadas</p>
                        </div>
                        <div class="flex gap-2">
                            <SecondaryButton @click="toggleRequests(member)">{{ member.requests_disabled ? 'Reanudar' : 'Pausar' }}</SecondaryButton>
                            <DangerButton @click="leave(member)">Salir</DangerButton>
                        </div>
                    </div>
                    <p v-if="!activeMemberships.length" class="text-sm text-arka-text-muted">Todavía no forma parte de ninguna flota.</p>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-medium text-arka-text">Pedir unirse a un negocio</h3>
                        <PrimaryButton v-if="!requesting" @click="requesting = true">Pedir unirme</PrimaryButton>
                    </div>
                    <form v-if="requesting" @submit.prevent="submitRequest" class="space-y-3">
                        <div>
                            <InputLabel value="Negocio" />
                            <select v-model="requestForm.business_id" required class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option value="" disabled>Seleccione un negocio</option>
                                <option v-for="business in approvedBusinesses" :key="business.id" :value="business.id">{{ business.name }}</option>
                            </select>
                        </div>
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="requestForm.processing">Enviar solicitud</PrimaryButton>
                            <SecondaryButton type="button" @click="requesting = false">Cancelar</SecondaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
