<script setup>
import { useForm, router, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { confirmDialog } from '@/Utils/confirmDialog';

const props = defineProps({
    cooperative: { type: Object, required: true },
    memberships: { type: Array, required: true },
});

const inviteForm = useForm({ invite_code: '' });

function submitInvite() {
    inviteForm.post(route('delivery-cooperative.couriers.invite'), {
        onSuccess: () => inviteForm.reset(),
    });
}

function acceptJoinRequest(membership) {
    router.post(route('delivery-cooperative.couriers.accept', membership.id));
}

async function rejectJoinRequest(membership) {
    if (! (await confirmDialog('¿Rechazar esta solicitud?', { danger: true }))) return;
    router.post(route('delivery-cooperative.couriers.reject', membership.id));
}

async function cancelInvitation(membership) {
    if (! (await confirmDialog('¿Cancelar esta invitación?', { danger: true }))) return;
    router.delete(route('delivery-cooperative.couriers.cancel', membership.id));
}

function suspend(membership) {
    router.post(route('delivery-cooperative.couriers.suspend', membership.id));
}

function reactivate(membership) {
    router.post(route('delivery-cooperative.couriers.reactivate', membership.id));
}

async function remove(membership) {
    if (! (await confirmDialog(`¿Quitar a ${membership.courier?.full_name ?? 'este motorizado'} de la cooperativa?`, { danger: true }))) return;
    router.delete(route('delivery-cooperative.couriers.remove', membership.id));
}

// Pedido explícito del usuario: resolver "ya tiene una sesión activa en
// otro dispositivo" para sus propios motorizados, sin pedírselo al admin.
async function revokeSessions(membership) {
    if (! (await confirmDialog(`¿Cerrar las sesiones activas de ${membership.courier?.full_name ?? 'este motorizado'}? Va a tener que volver a iniciar sesión.`))) return;
    router.post(route('delivery-cooperative.couriers.revoke-sessions', membership.id));
}

const pending = (m) => m.status === 'pending';
const accepted = (m) => m.status === 'accepted';
const suspended = (m) => m.status === 'suspended';
</script>

<template>
    <Head title="Motorizados de mi cooperativa" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('delivery-cooperative.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi cooperativa
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Motorizados</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-4">Invitar motorizado</h3>
                    <form @submit.prevent="submitInvite" class="space-y-4">
                        <div>
                            <InputLabel value="Código de invitación del motorizado" />
                            <TextInput class="mt-1 block w-full" v-model="inviteForm.invite_code" required />
                            <InputError class="mt-1" :message="inviteForm.errors.invite_code" />
                            <p class="mt-1 text-xs text-arka-text-muted">Pídale al motorizado su código — está en su perfil.</p>
                        </div>
                        <PrimaryButton :disabled="inviteForm.processing">Invitar</PrimaryButton>
                    </form>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Motorizados</h3>
                    <div v-for="membership in memberships" :key="membership.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <div>
                            <p class="text-arka-text font-medium">{{ membership.courier?.full_name }}</p>
                            <p class="text-sm text-arka-text-muted">
                                {{ membership.courier?.courier_profile?.vehicle_type }}
                                <span v-if="pending(membership)">· {{ membership.invited_by_user_id === membership.courier_user_id ? 'pidió unirse' : 'invitado' }}</span>
                                <span v-if="suspended(membership)" class="text-arka-warning">· suspendido</span>
                            </p>
                        </div>
                        <div class="flex gap-2">
                            <template v-if="pending(membership) && membership.invited_by_user_id === membership.courier_user_id">
                                <PrimaryButton @click="acceptJoinRequest(membership)">Aceptar</PrimaryButton>
                                <DangerButton @click="rejectJoinRequest(membership)">Rechazar</DangerButton>
                            </template>
                            <DangerButton v-else-if="pending(membership)" @click="cancelInvitation(membership)">Cancelar</DangerButton>
                            <template v-else-if="accepted(membership)">
                                <SecondaryButton @click="revokeSessions(membership)">Cerrar sesión</SecondaryButton>
                                <SecondaryButton @click="suspend(membership)">Suspender</SecondaryButton>
                                <DangerButton @click="remove(membership)">Quitar</DangerButton>
                            </template>
                            <template v-else-if="suspended(membership)">
                                <PrimaryButton @click="reactivate(membership)">Reactivar</PrimaryButton>
                                <DangerButton @click="remove(membership)">Quitar</DangerButton>
                            </template>
                        </div>
                    </div>
                    <p v-if="!memberships.length" class="text-sm text-arka-text-muted">Todavía no tiene motorizados.</p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
