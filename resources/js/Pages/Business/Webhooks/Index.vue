<script setup>
import { ref } from 'vue';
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
    endpoints: { type: Array, required: true },
    recentDeliveries: { type: Array, required: true },
    availableEvents: { type: Array, required: true },
    newSecret: { type: String, default: null },
});

// Pedido explícito del usuario: "hazlo más entendible no tan técnico" — los
// 11 nombres de estado que maneja el sistema por dentro (ej. "to_pickup")
// no significan nada para quien no programó esto. Mismo texto que ya usa
// Business/Deliveries/Show.vue, para que diga lo mismo en todas partes.
const STATUS_LABEL = {
    created: 'Se creó la entrega',
    searching_courier: 'Buscando motorizado',
    courier_assigned: 'Se asignó un motorizado',
    to_pickup: 'El motorizado va en camino a recoger',
    arrived_pickup: 'El motorizado llegó a recoger',
    picked_up: 'El motorizado recogió el paquete',
    in_transit: 'En camino al destino',
    arrived_destination: 'El motorizado llegó al destino',
    delivered: 'Se entregó',
    cancelled: 'Se canceló',
    delivery_failed: 'No se pudo entregar',
};

function eventLabel(event) {
    return event === 'test' ? 'Aviso de prueba' : (STATUS_LABEL[event] ?? event);
}

const creating = ref(false);
const form = useForm({ url: '', events: [] });
const copied = ref(false);

function submit() {
    form.post(route('business.webhooks.store'), {
        onSuccess: () => {
            creating.value = false;
            form.reset();
            copied.value = false;
        },
    });
}

async function copySecret() {
    await navigator.clipboard.writeText(props.newSecret);
    copied.value = true;
}

function toggle(endpoint) {
    router.patch(route('business.webhooks.toggle', endpoint.id));
}

// Pedido explícito del usuario: "algo que me diga que si está funcionando"
// — manda un aviso sintético AL TIRO a esta URL, sin esperar un pedido
// real, para confirmar la conexión de punta a punta.
const testing = ref(null);
function test(endpoint) {
    testing.value = endpoint.id;
    router.post(route('business.webhooks.test', endpoint.id), {}, {
        preserveScroll: true,
        onFinish: () => (testing.value = null),
    });
}

function formatDate(value) {
    if (!value) return '';
    return new Date(value).toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' });
}

async function destroy(endpoint) {
    if (! (await confirmDialog(`¿Dejar de avisarle a "${endpoint.url}"? Ya no le va a llegar ningún aviso más.`, { danger: true }))) return;
    router.delete(route('business.webhooks.destroy', endpoint.id));
}
</script>

<template>
    <Head title="Webhooks" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('business.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi negocio
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Avisos automáticos a su sistema (webhooks)</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-3 text-sm text-arka-text-muted">
                    <p>
                        Esto es para que <strong class="text-arka-text">su propio sistema</strong> (su página, su bot
                        de WhatsApp, o lo que use para tomar pedidos) se entere solo, al instante, cada vez que una de
                        sus entregas cambia — por ejemplo, cuando un motorizado la recoge o cuando llega al cliente —
                        sin que usted tenga que estar revisando a cada rato.
                    </p>
                    <p>
                        Para eso, pegue acá abajo la dirección web ("URL") que le haya dado la persona que programó su
                        sistema — es a esa dirección a donde Arka01 manda cada aviso. Cada aviso llega acompañado de
                        una firma secreta, para que su sistema pueda confirmar que de verdad viene de Arka01 y no de
                        otra parte.
                    </p>
                    <p>
                        <strong class="text-arka-text">¿Cómo sé si ya quedó bien conectado?</strong> Toque
                        <strong>"Probar"</strong> en cualquiera de sus webhooks de abajo: le mandamos un aviso de
                        prueba al instante (sin esperar a que llegue un pedido real) y le decimos ahí mismo si su
                        sistema lo recibió bien o no. También puede revisar
                        <Link :href="route('business.api-keys.index')" class="text-arka-primary hover:text-arka-primary-bright">sus API keys</Link>
                        para ver si su sistema ya llegó a usarla alguna vez, o si todavía nunca la llamó.
                    </p>
                </div>

                <div v-if="newSecret" class="p-4 rounded-arka bg-arka-warning/10 border border-arka-warning/40 space-y-2">
                    <p class="text-sm font-medium text-arka-warning">Guarde este secret ahora — no se puede volver a ver.</p>
                    <code class="block p-2 rounded bg-arka-base text-xs text-arka-text break-all">{{ newSecret }}</code>
                    <SecondaryButton type="button" @click="copySecret">{{ copied ? 'Copiado' : 'Copiar' }}</SecondaryButton>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-medium text-arka-text">A dónde avisar</h3>
                        <PrimaryButton v-if="!creating" @click="creating = true">Agregar dirección</PrimaryButton>
                    </div>

                    <form v-if="creating" @submit.prevent="submit" class="mt-4 space-y-3">
                        <div>
                            <InputLabel value="Dirección web (URL) de su sistema" />
                            <TextInput type="url" class="mt-1 block w-full" v-model="form.url" placeholder="https://su-sistema.com/webhooks/arka01" required />
                            <InputError class="mt-1" :message="form.errors.url" />
                        </div>
                        <div>
                            <InputLabel value="¿De qué le avisamos? (deje todo sin marcar para avisarle de todo)" />
                            <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-1 text-sm text-arka-text">
                                <label v-for="event in availableEvents" :key="event" class="flex items-center gap-2">
                                    <input type="checkbox" :value="event" v-model="form.events" /> {{ eventLabel(event) }}
                                </label>
                            </div>
                        </div>
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="form.processing">Guardar</PrimaryButton>
                            <SecondaryButton type="button" @click="creating = false">Cancelar</SecondaryButton>
                        </div>
                    </form>

                    <div class="mt-4 divide-y divide-arka-border">
                        <div v-for="endpoint in endpoints" :key="endpoint.id" class="flex items-center justify-between gap-4 py-3">
                            <div>
                                <p class="text-arka-text font-medium break-all">{{ endpoint.url }}</p>
                                <p class="text-sm text-arka-text-muted">
                                    Avisa de:
                                    {{ endpoint.events ? endpoint.events.map(eventLabel).join(', ') : 'todo' }}
                                    <span :class="endpoint.is_active ? 'text-arka-primary' : 'text-arka-warning'">
                                        · {{ endpoint.is_active ? 'Activo' : 'Pausado' }}
                                    </span>
                                </p>
                            </div>
                            <div class="flex gap-2 shrink-0">
                                <SecondaryButton :disabled="testing === endpoint.id" @click="test(endpoint)">
                                    {{ testing === endpoint.id ? 'Probando…' : 'Probar' }}
                                </SecondaryButton>
                                <SecondaryButton @click="toggle(endpoint)">{{ endpoint.is_active ? 'Pausar' : 'Activar' }}</SecondaryButton>
                                <DangerButton @click="destroy(endpoint)">Eliminar</DangerButton>
                            </div>
                        </div>
                        <p v-if="!endpoints.length" class="py-6 text-center text-sm text-arka-text-muted">Todavía no agregó ninguna dirección propia.</p>
                    </div>
                </div>

                <div v-if="recentDeliveries.length" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text">Avisos que le mandamos</h3>
                    <p class="mt-1 text-xs text-arka-text-muted">
                        Esta es la historia de cada aviso que le mandamos a su sistema — no es el estado de la
                        entrega en sí, es si el AVISO llegó bien a su dirección web.
                    </p>
                    <ul class="mt-3 space-y-2 text-sm">
                        <li v-for="attempt in recentDeliveries" :key="attempt.id" class="flex items-center justify-between gap-4">
                            <span class="text-arka-text">
                                <span v-if="attempt.event === 'test'" class="mr-1 rounded bg-arka-warning/10 px-1.5 py-0.5 text-xs font-medium text-arka-warning">PRUEBA</span>
                                {{ eventLabel(attempt.event) }}
                                <span v-if="attempt.attempt_number > 1" class="text-arka-text-muted">(reintento {{ attempt.attempt_number }})</span>
                                <span class="text-arka-text-muted">· {{ formatDate(attempt.created_at) }}</span>
                            </span>
                            <span :class="attempt.delivered_at ? 'text-arka-primary' : 'text-arka-danger'">
                                {{ attempt.delivered_at
                                    ? 'Su sistema lo recibió bien'
                                    : `Su sistema no respondió (código ${attempt.response_status ?? 'sin respuesta'})` }}
                            </span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
