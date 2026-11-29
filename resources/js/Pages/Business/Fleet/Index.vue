<script setup>
import { useForm, router, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { confirmDialog } from '@/Utils/confirmDialog';

const props = defineProps({
    fleet: { type: Object, required: true },
    payoutEnabled: { type: Boolean, required: true },
});

const inviteForm = useForm({ invite_code: '', message: '' });

// Billetera de pagos Delivery — cuánto le paga este negocio a los
// motorizados de su flota por km (nunca CourierProfile.rate_per_km, que es
// solo lo que el motorizado declara). Solo tiene efecto real si el admin
// activó el pago periódico para este negocio.
const payRateForm = useForm({ courier_pay_rate_per_km: props.fleet.courier_pay_rate_per_km ?? '' });

function submitPayRate() {
    payRateForm.patch(route('business.fleet.pay-rate'));
}

function submitInvite() {
    inviteForm.post(route('business.fleet.invite'), {
        onSuccess: () => inviteForm.reset(),
    });
}

async function removeMember(member) {
    if (! (await confirmDialog(`¿Quitar a ${member.courier?.full_name ?? 'este motorizado'} de la flota?`, { danger: true }))) return;
    router.delete(route('business.fleet.members.remove', member.id));
}

async function cancelInvitation(invitation) {
    if (! (await confirmDialog('¿Cancelar esta invitación?', { danger: true }))) return;
    router.delete(route('business.fleet.invitations.cancel', invitation.id));
}

function acceptJoinRequest(invitation) {
    router.post(route('business.fleet.requests.accept', invitation.id));
}

async function rejectJoinRequest(invitation) {
    if (! (await confirmDialog('¿Rechazar esta solicitud?', { danger: true }))) return;
    router.post(route('business.fleet.requests.reject', invitation.id));
}
</script>

<template>
    <Head title="Mi flota de motorizados" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('business.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi negocio
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">{{ fleet.name }}</h2>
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
                        <div>
                            <InputLabel value="Mensaje (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="inviteForm.message" />
                        </div>
                        <PrimaryButton :disabled="inviteForm.processing">Invitar</PrimaryButton>
                    </form>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-3">
                    <h3 class="text-lg font-medium text-arka-text">Tarifa de pago al motorizado</h3>
                    <p v-if="!payoutEnabled" class="text-sm text-arka-text-muted">
                        Todavía no tiene el pago periódico activado — pedile a soporte que lo active para que la
                        plataforma le pague a sus motorizados y usted liquide después, en vez de pagarle directo.
                    </p>
                    <form @submit.prevent="submitPayRate" class="flex items-end gap-3">
                        <div class="flex-1">
                            <InputLabel value="Por km (lo que gana el motorizado en cada entrega)" />
                            <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="payRateForm.courier_pay_rate_per_km" />
                            <InputError class="mt-1" :message="payRateForm.errors.courier_pay_rate_per_km" />
                        </div>
                        <PrimaryButton :disabled="payRateForm.processing">Guardar</PrimaryButton>
                    </form>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Motorizados activos</h3>
                    <div v-for="member in fleet.active_members" :key="member.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <div>
                            <p class="text-arka-text font-medium">{{ member.courier?.full_name }}</p>
                            <p class="text-sm text-arka-text-muted">
                                {{ member.courier?.courier_profile?.vehicle_type }}
                                <span v-if="member.requests_disabled" class="text-arka-warning">· pausado</span>
                            </p>
                        </div>
                        <DangerButton @click="removeMember(member)">Quitar</DangerButton>
                    </div>
                    <p v-if="!fleet.active_members?.length" class="text-sm text-arka-text-muted">Todavía no tiene motorizados en su flota.</p>
                </div>

                <div v-if="fleet.invitations?.length" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <h3 class="text-lg font-medium text-arka-text">Invitaciones pendientes</h3>
                    <div v-for="invitation in fleet.invitations" :key="invitation.id" class="flex items-center justify-between gap-4 p-3 bg-arka-base/30 rounded-arka">
                        <div>
                            <p class="text-arka-text font-medium">{{ invitation.courier?.full_name }}</p>
                            <p class="text-sm text-arka-text-muted">
                                {{ invitation.initiated_by === 'courier' ? 'Pidió unirse' : 'Invitado por el negocio' }}
                            </p>
                        </div>
                        <div v-if="invitation.initiated_by === 'courier'" class="flex gap-2">
                            <PrimaryButton @click="acceptJoinRequest(invitation)">Aceptar</PrimaryButton>
                            <DangerButton @click="rejectJoinRequest(invitation)">Rechazar</DangerButton>
                        </div>
                        <DangerButton v-else @click="cancelInvitation(invitation)">Cancelar</DangerButton>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
