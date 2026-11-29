<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps({
    settings: { type: Object, required: true },
    channelsReady: { type: Object, required: true },
    envFallback: { type: Object, required: true },
});

const CHANNEL_LABEL = { whatsapp: 'WhatsApp', sms: 'SMS (Twilio)', email: 'Correo' };

// Pedido explícito del usuario: campos sensibles nunca viajan al
// navegador — en blanco significa "no tocar" al guardar (ver
// Admin\LoginCodeSettingController::update()).
const form = useForm({
    whatsapp_enabled: props.settings.whatsapp_enabled,
    sms_enabled: props.settings.sms_enabled,
    email_enabled: props.settings.email_enabled,
    bypass_verification_enabled: props.settings.bypass_verification_enabled,
    channel_priority: [...props.settings.channel_priority],
    twilio_account_sid: '',
    twilio_auth_token: '',
    twilio_from_number: props.settings.twilio_from_number ?? '',
});

function moveUp(index) {
    if (index === 0) return;
    const priority = [...form.channel_priority];
    [priority[index - 1], priority[index]] = [priority[index], priority[index - 1]];
    form.channel_priority = priority;
}

function moveDown(index) {
    if (index === form.channel_priority.length - 1) return;
    const priority = [...form.channel_priority];
    [priority[index], priority[index + 1]] = [priority[index + 1], priority[index]];
    form.channel_priority = priority;
}

function submit() {
    form.patch(route('admin.integrations.login-code.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset('twilio_account_sid', 'twilio_auth_token'),
    });
}

function statusFor(hasInDb, envValue) {
    if (hasInDb) return { label: 'Configurado acá', class: 'text-arka-primary-bright' };
    if (envValue) return { label: 'Usando el .env', class: 'text-arka-text-muted' };
    return { label: 'Sin configurar', class: 'text-arka-warning' };
}
</script>

<template>
    <Head title="Admin · Integraciones · Login por código" />

    <AdminLayout title="Integraciones · Login por código">
        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <p class="text-sm text-arka-text-muted mb-6">
                        Canal por el que se manda el código de un solo uso para iniciar sesión sin contraseña (web y
                        app). Se prueba cada canal habilitado en el orden de abajo, hasta que uno funcione — nunca en
                        paralelo.
                    </p>

                    <form @submit.prevent="submit" class="space-y-6">
                        <div class="space-y-3">
                            <div v-for="(channel, index) in form.channel_priority" :key="channel" class="flex items-center gap-3 rounded-arka border border-arka-border p-3">
                                <div class="flex flex-col gap-1">
                                    <button type="button" class="text-arka-text-muted hover:text-arka-text disabled:opacity-30" :disabled="index === 0" @click="moveUp(index)">▲</button>
                                    <button type="button" class="text-arka-text-muted hover:text-arka-text disabled:opacity-30" :disabled="index === form.channel_priority.length - 1" @click="moveDown(index)">▼</button>
                                </div>
                                <label class="flex flex-1 items-center gap-3">
                                    <input v-model="form[`${channel}_enabled`]" type="checkbox" class="rounded border-arka-text-muted/30 text-arka-primary focus:ring-arka-primary" />
                                    <span class="text-sm font-medium text-arka-text">{{ index + 1 }}. {{ CHANNEL_LABEL[channel] }}</span>
                                </label>
                                <span class="text-xs" :class="channelsReady[channel] ? 'text-arka-primary-bright' : 'text-arka-warning'">
                                    {{ channelsReady[channel] ? 'Listo' : 'Sin credenciales' }}
                                </span>
                            </div>
                        </div>

                        <div class="rounded-arka border border-arka-primary/30 bg-arka-primary/5 p-4 space-y-4">
                            <div>
                                <h3 class="font-medium text-arka-text">Twilio (SMS)</h3>
                                <p class="mt-1 text-xs text-arka-text-muted">
                                    Cuenta trial en <code>twilio.com</code> — alcanza para probar sin pagar. Si deja un
                                    campo en blanco, se usa lo que ya estaba guardado o lo que haya en el
                                    <code>.env</code> del servidor.
                                </p>
                            </div>
                            <div>
                                <InputLabel value="Account SID" />
                                <TextInput v-model="form.twilio_account_sid" class="mt-1 block w-full" :placeholder="statusFor(settings.has_twilio_account_sid, envFallback.has_twilio_account_sid).label" />
                                <p class="mt-1 text-xs" :class="statusFor(settings.has_twilio_account_sid, envFallback.has_twilio_account_sid).class">{{ statusFor(settings.has_twilio_account_sid, envFallback.has_twilio_account_sid).label }}</p>
                                <InputError class="mt-1" :message="form.errors.twilio_account_sid" />
                            </div>
                            <div>
                                <InputLabel value="Auth Token" />
                                <TextInput v-model="form.twilio_auth_token" type="password" class="mt-1 block w-full" :placeholder="statusFor(settings.has_twilio_auth_token, envFallback.has_twilio_auth_token).label" />
                                <p class="mt-1 text-xs" :class="statusFor(settings.has_twilio_auth_token, envFallback.has_twilio_auth_token).class">{{ statusFor(settings.has_twilio_auth_token, envFallback.has_twilio_auth_token).label }}</p>
                                <InputError class="mt-1" :message="form.errors.twilio_auth_token" />
                            </div>
                            <div>
                                <InputLabel value="Número de origen (ej. +15017122661)" />
                                <TextInput v-model="form.twilio_from_number" class="mt-1 block w-full" />
                                <InputError class="mt-1" :message="form.errors.twilio_from_number" />
                            </div>
                        </div>

                        <div class="rounded-arka border p-4" :class="form.bypass_verification_enabled ? 'border-arka-warning/40 bg-arka-warning/5' : 'border-arka-border'">
                            <label class="flex items-start gap-3">
                                <input v-model="form.bypass_verification_enabled" type="checkbox" class="mt-0.5 rounded border-arka-text-muted/30 text-arka-warning focus:ring-arka-warning" />
                                <span>
                                    <span class="block text-sm font-medium text-arka-text">Verificación de respaldo (sin proveedor conectado)</span>
                                    <span class="mt-1 block text-xs text-arka-text-muted">
                                        Mientras ningún canal de arriba esté funcionando, deja igual registrarse e
                                        iniciar sesión: el código (siempre al azar, nunca uno fijo) se muestra
                                        directo en la pantalla de quien lo pidió en vez de llegar por WhatsApp/SMS/correo.
                                        Útil para no bloquear altas de cuentas mientras conseguís un proveedor real —
                                        <strong>desactivalo apenas tengas uno andando</strong>, cualquiera que vea esa
                                        pantalla puede loguearse con el código que ve ahí.
                                    </span>
                                </span>
                            </label>
                        </div>

                        <PrimaryButton :disabled="form.processing">Guardar</PrimaryButton>
                    </form>
                </div>

                <p v-if="settings.updated_at" class="text-xs text-arka-text-muted">
                    Última actualización: {{ new Date(settings.updated_at).toLocaleString('es-EC') }}
                    <span v-if="settings.updated_by_name"> por {{ settings.updated_by_name }}</span>
                </p>
            </div>
        </div>
    </AdminLayout>
</template>
