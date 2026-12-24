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
    if (! (await confirmDialog(`¿Eliminar el webhook a "${endpoint.url}"?`, { danger: true }))) return;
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
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Webhooks</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <p class="text-sm text-arka-text-muted">
                    Configure una URL propia para recibir un aviso cada vez que una de sus entregas cambia de estado,
                    sin tener que consultar la API a cada rato. Cada envío llega firmado en el header
                    <code class="text-xs">X-Webhook-Signature</code> (HMAC-SHA256 con su secret) para que pueda
                    verificar que de verdad viene de Arka01.
                </p>
                <p class="text-sm text-arka-text-muted">
                    ¿Cómo saber si la integración con su sistema externo ya está conectada? Use <strong>"Probar"</strong>
                    en cualquiera de sus webhooks de abajo — manda un aviso de prueba al toque, sin esperar un pedido
                    real. Y en <Link :href="route('business.api-keys.index')" class="text-arka-primary hover:text-arka-primary-bright">sus API keys</Link>
                    puede ver si esa plataforma ya llegó a usarla ("último uso") o todavía nunca la llamó.
                </p>

                <div v-if="newSecret" class="p-4 rounded-arka bg-arka-warning/10 border border-arka-warning/40 space-y-2">
                    <p class="text-sm font-medium text-arka-warning">Guarde este secret ahora — no se puede volver a ver.</p>
                    <code class="block p-2 rounded bg-arka-base text-xs text-arka-text break-all">{{ newSecret }}</code>
                    <SecondaryButton type="button" @click="copySecret">{{ copied ? 'Copiado' : 'Copiar' }}</SecondaryButton>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-medium text-arka-text">Mis destinos de webhook</h3>
                        <PrimaryButton v-if="!creating" @click="creating = true">Nuevo webhook</PrimaryButton>
                    </div>

                    <form v-if="creating" @submit.prevent="submit" class="mt-4 space-y-3">
                        <div>
                            <InputLabel value="URL de destino" />
                            <TextInput type="url" class="mt-1 block w-full" v-model="form.url" placeholder="https://su-sistema.com/webhooks/arka01" required />
                            <InputError class="mt-1" :message="form.errors.url" />
                        </div>
                        <div>
                            <InputLabel value="Eventos (deje todo sin marcar para recibirlos todos)" />
                            <div class="mt-2 grid grid-cols-2 gap-1 text-sm text-arka-text">
                                <label v-for="event in availableEvents" :key="event" class="flex items-center gap-2">
                                    <input type="checkbox" :value="event" v-model="form.events" /> {{ event }}
                                </label>
                            </div>
                        </div>
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="form.processing">Crear</PrimaryButton>
                            <SecondaryButton type="button" @click="creating = false">Cancelar</SecondaryButton>
                        </div>
                    </form>

                    <div class="mt-4 divide-y divide-arka-border">
                        <div v-for="endpoint in endpoints" :key="endpoint.id" class="flex items-center justify-between gap-4 py-3">
                            <div>
                                <p class="text-arka-text font-medium break-all">{{ endpoint.url }}</p>
                                <p class="text-sm text-arka-text-muted">
                                    {{ endpoint.events ? endpoint.events.join(', ') : 'todos los eventos' }}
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
                        <p v-if="!endpoints.length" class="py-6 text-center text-sm text-arka-text-muted">Todavía no tiene ningún webhook configurado.</p>
                    </div>
                </div>

                <div v-if="recentDeliveries.length" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <h3 class="text-lg font-medium text-arka-text mb-3">Últimos intentos de envío</h3>
                    <ul class="space-y-2 text-sm">
                        <li v-for="attempt in recentDeliveries" :key="attempt.id" class="flex items-center justify-between gap-4">
                            <span class="text-arka-text">
                                <span v-if="attempt.event === 'test'" class="mr-1 rounded bg-arka-warning/10 px-1.5 py-0.5 text-xs font-medium text-arka-warning">PRUEBA</span>
                                {{ attempt.event === 'test' ? 'Envío de prueba' : attempt.event }} · intento {{ attempt.attempt_number }}
                                <span class="text-arka-text-muted">· {{ formatDate(attempt.created_at) }}</span>
                            </span>
                            <span :class="attempt.delivered_at ? 'text-arka-primary' : 'text-arka-danger'">
                                {{ attempt.delivered_at ? 'Entregado' : `Falló (${attempt.response_status ?? 'sin respuesta'})` }}
                            </span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
