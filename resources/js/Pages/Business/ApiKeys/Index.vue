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
    apiKeys: { type: Array, required: true },
    newPlainTextKey: { type: String, default: null },
});

const creating = ref(false);
const form = useForm({ name: '' });
const copied = ref(false);

function submit() {
    form.post(route('business.api-keys.store'), {
        onSuccess: () => {
            creating.value = false;
            form.reset();
            copied.value = false;
        },
    });
}

async function copyKey() {
    await navigator.clipboard.writeText(props.newPlainTextKey);
    copied.value = true;
}

async function revoke(apiKey) {
    if (! (await confirmDialog(`¿Revocar la API key "${apiKey.name}"? Cualquier integración que la use dejará de funcionar de inmediato.`, { danger: true }))) return;
    router.delete(route('business.api-keys.revoke', apiKey.id));
}
</script>

<template>
    <Head title="API keys" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('business.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi negocio
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">API keys</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <p class="text-sm text-arka-text-muted">
                    Use una API key para crear y consultar entregas desde su propio sistema (ERP, e-commerce, etc.) sin
                    pasar por este panel. Envíela en el header <code class="text-xs">X-Api-Key</code> de cada pedido.
                </p>

                <div v-if="newPlainTextKey" class="p-4 rounded-arka bg-arka-warning/10 border border-arka-warning/40 space-y-2">
                    <p class="text-sm font-medium text-arka-warning">Guarde esta key ahora — no se puede volver a ver.</p>
                    <code class="block p-2 rounded bg-arka-base text-xs text-arka-text break-all">{{ newPlainTextKey }}</code>
                    <SecondaryButton type="button" @click="copyKey">{{ copied ? 'Copiada' : 'Copiar' }}</SecondaryButton>
                </div>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-medium text-arka-text">Mis API keys</h3>
                        <PrimaryButton v-if="!creating" @click="creating = true">Nueva key</PrimaryButton>
                    </div>

                    <form v-if="creating" @submit.prevent="submit" class="mt-4 space-y-3">
                        <div>
                            <InputLabel value="Nombre (para identificarla, ej. &quot;Integración ERP&quot;)" />
                            <TextInput class="mt-1 block w-full" v-model="form.name" required />
                            <InputError class="mt-1" :message="form.errors.name" />
                        </div>
                        <div class="flex gap-2">
                            <PrimaryButton :disabled="form.processing">Crear</PrimaryButton>
                            <SecondaryButton type="button" @click="creating = false">Cancelar</SecondaryButton>
                        </div>
                    </form>

                    <div class="mt-4 divide-y divide-arka-border">
                        <div v-for="key in apiKeys" :key="key.id" class="flex items-center justify-between gap-4 py-3">
                            <div>
                                <p class="text-arka-text font-medium">{{ key.name }}</p>
                                <p class="text-sm text-arka-text-muted">
                                    {{ key.key_prefix }}… ·
                                    {{ key.last_used_at ? `último uso ${new Date(key.last_used_at).toLocaleDateString('es-EC')}` : 'nunca usada' }}
                                    <span v-if="key.revoked_at" class="text-arka-danger">· revocada</span>
                                </p>
                            </div>
                            <DangerButton v-if="!key.revoked_at" @click="revoke(key)">Revocar</DangerButton>
                        </div>
                        <p v-if="!apiKeys.length" class="py-6 text-center text-sm text-arka-text-muted">Todavía no tiene ninguna API key.</p>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
