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
    approvedCooperatives: { type: Array, required: true },
});

const requestForm = useForm({ delivery_cooperative_id: '' });
const requesting = ref(false);

function submitRequest() {
    requestForm.post(route('courier.cooperatives.request-to-join'), {
        onSuccess: () => {
            requestForm.reset();
            requesting.value = false;
        },
    });
}

function accept(membership) {
    router.post(route('courier.cooperatives.accept', membership.id));
}

async function reject(membership) {
    if (! (await confirmDialog('¿Rechazar esta invitación?', { danger: true }))) return;
    router.post(route('courier.cooperatives.reject', membership.id));
}

async function leave(membership) {
    if (! (await confirmDialog(`¿Salir de ${membership.delivery_cooperative?.name}?`, { danger: true }))) return;
    router.post(route('courier.cooperatives.leave', membership.id));
}

// Pausar/reanudar ofertas de ESTA cooperativa puntual sin salir de ella —
// pedido explícito del usuario: "un motorizado puede pertenecer a varias
// cooperativas... si pone las de una, le va a llegar solo las de una".
function toggleRequests(membership) {
    router.post(route('courier.cooperatives.toggle-requests', membership.id));
}
</script>

<template>
    <Head title="Mis cooperativas" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('courier.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi perfil de motorizado
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Mis cooperativas</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div v-if="pendingInvitations.length" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Invitaciones pendientes</h3>
                    <div v-for="membership in pendingInvitations" :key="membership.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <p class="text-arka-text font-medium">{{ membership.delivery_cooperative?.name }}</p>
                        <div class="flex gap-2">
                            <PrimaryButton @click="accept(membership)">Aceptar</PrimaryButton>
                            <DangerButton @click="reject(membership)">Rechazar</DangerButton>
                        </div>
                    </div>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Cooperativas activas</h3>
                    <div v-for="membership in activeMemberships" :key="membership.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <div>
                            <p class="text-arka-text font-medium">{{ membership.delivery_cooperative?.name }}</p>
                            <p v-if="membership.requests_disabled" class="text-sm text-arka-warning">Solicitudes pausadas</p>
                        </div>
                        <div class="flex gap-2">
                            <SecondaryButton @click="toggleRequests(membership)">{{ membership.requests_disabled ? 'Reanudar' : 'Pausar' }}</SecondaryButton>
                            <DangerButton @click="leave(membership)">Salir</DangerButton>
                        </div>
                    </div>
                    <p v-if="!activeMemberships.length" class="text-sm text-arka-text-muted">Todavía no forma parte de ninguna cooperativa.</p>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-medium text-arka-text">Pedir unirse a una cooperativa</h3>
                        <PrimaryButton v-if="!requesting" @click="requesting = true">Pedir unirme</PrimaryButton>
                    </div>
                    <form v-if="requesting" @submit.prevent="submitRequest" class="space-y-3">
                        <div>
                            <InputLabel value="Cooperativa" />
                            <select v-model="requestForm.delivery_cooperative_id" required class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option value="" disabled>Seleccione una cooperativa</option>
                                <option v-for="cooperative in approvedCooperatives" :key="cooperative.id" :value="cooperative.id">{{ cooperative.name }}</option>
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
