<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useForm, Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import { formatCurrency } from '@/Utils/currency';
import { deliveryEventLabel } from '@/Utils/deliveryEventLabel';

const props = defineProps({
    delivery: { type: Object, required: true },
    country: { type: Object, required: true },
});

const INCIDENT_TYPE_LABEL = {
    paquete_danado: 'Paquete dañado',
    direccion_incorrecta: 'Dirección incorrecta',
    destinatario_no_responde: 'Destinatario no responde',
    otro: 'Otro',
};

const STATUS_LABEL = {
    created: 'Creada',
    searching_courier: 'Buscando motorizado',
    courier_assigned: 'Asignada',
    to_pickup: 'En camino a recoger',
    arrived_pickup: 'Llegó a recoger',
    picked_up: 'Paquete recogido',
    in_transit: 'En camino al destino',
    arrived_destination: 'Llegó al destino',
    delivered: 'Entregada',
    cancelled: 'Cancelada',
    delivery_failed: 'Entrega fallida',
};

// Siguiente paso simple desde cada estado — calco del mapa
// Delivery::TRANSITIONS, pero solo la rama "todo bien" (cancelar/fallar
// tienen su propio botón aparte, porque piden motivo).
const NEXT_STEP = {
    courier_assigned: { status: 'to_pickup', label: 'Salir a recoger' },
    to_pickup: { status: 'arrived_pickup', label: 'Llegué al punto de recogida' },
    arrived_pickup: { status: 'picked_up', label: 'Recogí el paquete' },
    picked_up: { status: 'in_transit', label: 'Salir hacia el destino' },
    in_transit: { status: 'arrived_destination', label: 'Llegué al destino' },
    arrived_destination: { status: 'delivered', label: 'Entregado' },
};

const nextStep = NEXT_STEP[props.delivery.status] ?? null;
const canFail = ['picked_up', 'in_transit', 'arrived_destination'].includes(props.delivery.status);

const failing = ref(false);
const failForm = useForm({ reason: '', proof_photo: null });

// Foto de evidencia opcional (vertical Delivery, Fase 6) — solo aplica al
// marcar "Entregado", nunca obligatoria. "¿Cómo se cobró?" (billetera de
// pagos Delivery) solo se exige cuando el negocio tiene el pago periódico
// activado (delivery.business_payout_enabled, ver CourierDeliveryController::show()).
const advanceForm = useForm({ proof_photo: null, payment_method: '', code: '' });

// Código de confirmación (vertical Delivery) — pickup_code lo tiene la
// cajera del negocio, delivery_code lo tiene el destinatario; nunca se
// muestran de antemano acá, el motorizado los pide de palabra.
const CODE_LABEL = {
    picked_up: 'Pedile el código de recogida a la cajera del local',
    delivered: 'Pedile el código de entrega al destinatario',
};
const requiresCode = computed(() => nextStep && CODE_LABEL[nextStep.status] !== undefined);

function advance() {
    advanceForm.post(route('courier.deliveries.advance', [props.delivery.id, nextStep.status]), { forceFormData: true });
}

function submitFail() {
    failForm.post(route('courier.deliveries.fail', props.delivery.id), {
        forceFormData: true,
        onSuccess: () => (failing.value = false),
    });
}

// Incidencias (vertical Delivery, Fase 6) — reportar un problema.
const reportingIncident = ref(false);
const incidentForm = useForm({ type: 'otro', description: '' });

function submitIncident() {
    incidentForm.post(route('courier.deliveries.incidents.store', props.delivery.id), {
        onSuccess: () => {
            reportingIncident.value = false;
            incidentForm.reset();
        },
    });
}

// Tiempo real (vertical Delivery) — canal privado de esta entrega puntual.
onMounted(() => {
    window.Echo.private(`delivery.${props.delivery.id}`)
        .listen('.delivery.status.updated', () => router.reload({ only: ['delivery'] }));
});

onBeforeUnmount(() => {
    window.Echo.leave(`delivery.${props.delivery.id}`);
});
</script>

<template>
    <Head :title="`Entrega a ${delivery.recipient_name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('courier.deliveries.index')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Entregas
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">{{ delivery.recipient_name }}</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-4 rounded-arka bg-arka-primary/10">
                    <p class="text-sm font-medium text-arka-primary">Estado: {{ STATUS_LABEL[delivery.status] ?? delivery.status }}</p>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-2 text-sm">
                    <p><span class="text-arka-text-muted">Negocio:</span> <span class="text-arka-text">{{ delivery.business?.name }}</span></p>
                    <p><span class="text-arka-text-muted">Recoger en:</span> <span class="text-arka-text">{{ delivery.origin_address || `${delivery.origin_lat}, ${delivery.origin_lng}` }}</span></p>
                    <p><span class="text-arka-text-muted">Entregar en:</span> <span class="text-arka-text">{{ delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}` }}</span></p>
                    <p><span class="text-arka-text-muted">Destinatario:</span> <span class="text-arka-text">{{ delivery.recipient_name }} · {{ delivery.recipient_phone }}</span></p>
                    <p v-if="delivery.secondary_contact_phone">
                        <span class="text-arka-text-muted">Si no contesta, llamar a:</span>
                        <span class="text-arka-text">{{ delivery.secondary_contact_name || 'Quien hizo el pedido' }} · {{ delivery.secondary_contact_phone }}</span>
                    </p>
                    <p v-if="delivery.package_description"><span class="text-arka-text-muted">Paquete:</span> <span class="text-arka-text">{{ delivery.package_description }}</span></p>
                    <div v-if="delivery.order_items?.length">
                        <span class="text-arka-text-muted">Pedido:</span>
                        <ul class="mt-1 ms-4 list-disc text-arka-text">
                            <li v-for="(item, index) in delivery.order_items" :key="index">
                                {{ item.quantity ? `${item.quantity}x ` : '' }}{{ item.name }}
                                <span v-if="item.notes" class="text-arka-text-muted"> — {{ item.notes }}</span>
                            </li>
                        </ul>
                    </div>
                    <p v-if="delivery.notes"><span class="text-arka-text-muted">Notas:</span> <span class="text-arka-text">{{ delivery.notes }}</span></p>
                    <p><span class="text-arka-text-muted">Distancia:</span> <span class="text-arka-text">{{ delivery.distance_km }} km</span></p>
                    <p v-if="delivery.courier_wallet_entry">
                        <span class="text-arka-text-muted">{{ delivery.courier_wallet_entry.direction === 'platform_owes_courier' ? 'La plataforma le debe:' : 'Le debe a la plataforma:' }}</span>
                        <span class="text-arka-text">{{ formatCurrency(delivery.courier_wallet_entry.amount, country) }}</span>
                    </p>
                </div>

                <div v-if="nextStep || canFail" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-3">
                    <template v-if="nextStep">
                        <div v-if="nextStep.status === 'delivered'" class="space-y-3">
                            <div v-if="delivery.business_payout_enabled">
                                <InputLabel value="¿Cómo se cobró esta entrega?" />
                                <select v-model="advanceForm.payment_method" required class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                    <option value="" disabled>Elegí una opción</option>
                                    <option value="efectivo">El cliente me pagó en efectivo</option>
                                    <option value="facturado">Nadie me pagó — queda facturado al negocio</option>
                                </select>
                            </div>
                            <div>
                                <InputLabel value="Foto de evidencia (opcional)" />
                                <input type="file" accept="image/*" class="mt-1 block w-full text-sm text-arka-text-muted" @input="advanceForm.proof_photo = $event.target.files[0]" />
                            </div>
                        </div>
                        <div v-if="requiresCode">
                            <InputLabel :value="CODE_LABEL[nextStep.status]" />
                            <TextInput v-model="advanceForm.code" class="mt-1 block w-full text-center text-xl tracking-widest" inputmode="numeric" maxlength="4" placeholder="0000" />
                        </div>
                        <PrimaryButton :disabled="advanceForm.processing || (requiresCode && advanceForm.code.length !== 4)" @click="advance">{{ nextStep.label }}</PrimaryButton>
                    </template>

                    <div v-if="canFail">
                        <DangerButton v-if="!failing" type="button" @click="failing = true">No se pudo entregar</DangerButton>
                        <form v-else @submit.prevent="submitFail" class="space-y-2">
                            <TextInput v-model="failForm.reason" class="block w-full" placeholder="Motivo (requerido)" required />
                            <div>
                                <InputLabel value="Foto de evidencia (opcional)" />
                                <input type="file" accept="image/*" class="mt-1 block w-full text-sm text-arka-text-muted" @input="failForm.proof_photo = $event.target.files[0]" />
                            </div>
                            <DangerButton :disabled="failForm.processing">Confirmar fallo de entrega</DangerButton>
                        </form>
                    </div>
                </div>

                <!-- Calificación del destinatario (pedido explícito del usuario: "las
                     entregas no me muestras la calificación y el comentario del
                     cliente") — solo tiene sentido una vez entregada. -->
                <div v-if="delivery.status === 'delivered'" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Calificación del destinatario</h3>
                    <template v-if="delivery.rating">
                        <p class="text-arka-text">
                            <span class="text-arka-warning">{{ '★'.repeat(delivery.rating.rating) }}{{ '☆'.repeat(5 - delivery.rating.rating) }}</span>
                            <span class="ml-2 text-sm text-arka-text-muted">({{ delivery.rating.rating }}/5)</span>
                        </p>
                        <p v-if="delivery.rating.comment" class="mt-2 text-sm text-arka-text-muted">"{{ delivery.rating.comment }}"</p>
                    </template>
                    <p v-else class="text-sm text-arka-text-muted">El destinatario todavía no calificó esta entrega.</p>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Historial</h3>
                    <ul class="space-y-2 text-sm">
                        <li v-for="event in delivery.events" :key="event.id" class="flex justify-between">
                            <span class="text-arka-text">{{ deliveryEventLabel(event, STATUS_LABEL) }}</span>
                            <span class="text-arka-text-muted">{{ new Date(event.created_at).toLocaleString('es-EC') }}</span>
                        </li>
                    </ul>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-medium text-arka-text">Problemas reportados</h3>
                        <SecondaryButton v-if="!reportingIncident" type="button" @click="reportingIncident = true">Reportar un problema</SecondaryButton>
                    </div>

                    <form v-if="reportingIncident" @submit.prevent="submitIncident" class="mt-4 space-y-3">
                        <div>
                            <InputLabel value="Tipo de problema" />
                            <select v-model="incidentForm.type" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option v-for="(label, key) in INCIDENT_TYPE_LABEL" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel value="Descripción" />
                            <TextInput class="mt-1 block w-full" v-model="incidentForm.description" required />
                        </div>
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="incidentForm.processing">Reportar</PrimaryButton>
                            <SecondaryButton type="button" @click="reportingIncident = false">Cancelar</SecondaryButton>
                        </div>
                    </form>

                    <ul class="mt-4 space-y-2 text-sm">
                        <li v-for="incident in delivery.incidents" :key="incident.id">
                            <p class="text-arka-text">{{ INCIDENT_TYPE_LABEL[incident.type] ?? incident.type }} — {{ incident.description }}</p>
                            <p class="text-xs text-arka-text-muted">{{ new Date(incident.created_at).toLocaleString('es-EC') }}</p>
                        </li>
                    </ul>
                    <p v-if="!delivery.incidents?.length" class="mt-2 text-sm text-arka-text-muted">Sin problemas reportados.</p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
