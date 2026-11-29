<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head } from '@inertiajs/vue3';
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({ business: { type: Object, required: true } });
const reason = ref('');

function action(name, needsReason = false) {
    router.post(route(`admin.businesses.${name}`, props.business.id), needsReason ? { reason: reason.value } : {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="`Admin · ${business.name || 'Negocio'}`" />
    <AdminLayout title="Revisión de negocio">
        <div class="py-10"><div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6">
            <section class="overflow-hidden rounded-arka bg-arka-card shadow-xl">
                <div class="flex flex-col gap-4 bg-gradient-to-r from-arka-primary/20 to-transparent p-6 sm:flex-row sm:items-center">
                    <img v-if="business.logo_url" :src="business.logo_url" class="h-20 w-20 rounded-xl bg-white object-contain p-1" alt="Logo" />
                    <div class="flex-1">
                        <p class="text-xs uppercase text-arka-primary">{{ business.status }}</p>
                        <h1 class="mt-1 text-2xl font-bold text-arka-text">{{ business.name || 'Registro incompleto' }}</h1>
                        <p class="mt-1 text-sm text-arka-text-muted">{{ business.legal_name }} · {{ business.tax_id || 'Sin RUC' }}</p>
                    </div>
                </div>
                <div class="grid gap-4 p-6 text-sm sm:grid-cols-2">
                    <p><span class="text-arka-text-muted">Dueño:</span> <span class="text-arka-text">{{ business.user?.name }} ({{ business.user?.phone }})</span></p>
                    <p><span class="text-arka-text-muted">Contacto:</span> <span class="text-arka-text">{{ business.phone }} · {{ business.email }}</span></p>
                </div>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Sucursales</h2>
                <p v-if="!business.branches.length" class="mt-3 text-sm text-arka-text-muted">Sin sucursales todavía.</p>
                <div v-else class="mt-3 divide-y divide-arka-border">
                    <div v-for="branch in business.branches" :key="branch.id" class="flex justify-between py-3 text-sm">
                        <span class="text-arka-text">{{ branch.name }}</span>
                        <span class="text-arka-text-muted">{{ branch.address }}</span>
                    </div>
                </div>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Billetera de pagos Delivery</h2>
                <p class="mt-2 text-sm text-arka-text-muted">
                    Si está activo, la plataforma le paga al motorizado en cada entrega y este negocio le queda
                    debiendo a ELLA (liquidación periódica) en vez de pagarle directo. Es un fiado real.
                </p>
                <p class="mt-3 text-sm">
                    <span class="text-arka-text-muted">Estado:</span>
                    <span class="font-semibold" :class="business.delivery_payout_enabled_at ? 'text-arka-primary' : 'text-arka-text-muted'">
                        {{ business.delivery_payout_enabled_at ? 'Activado' : 'Desactivado' }}
                    </span>
                </p>
                <div class="mt-3 flex gap-2">
                    <PrimaryButton v-if="!business.delivery_payout_enabled_at" @click="action('payout.enable')">Activar pago periódico</PrimaryButton>
                    <DangerButton v-else @click="action('payout.disable')">Desactivar pago periódico</DangerButton>
                </div>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Decisión administrativa</h2>
                <p v-if="business.rejection_reason" class="mt-2 rounded-arka bg-arka-danger/10 p-3 text-sm text-arka-danger">{{ business.rejection_reason }}</p>
                <TextInput v-model="reason" class="mt-4 w-full" placeholder="Motivo obligatorio para rechazar o suspender" />
                <div class="mt-4 flex flex-wrap gap-2">
                    <PrimaryButton v-if="['pending', 'rejected'].includes(business.status)" @click="action('approve')">Aprobar negocio</PrimaryButton>
                    <DangerButton v-if="business.status === 'pending'" :disabled="!reason" @click="action('reject', true)">Rechazar</DangerButton>
                    <DangerButton v-if="business.status === 'approved'" :disabled="!reason" @click="action('suspend', true)">Suspender</DangerButton>
                    <PrimaryButton v-if="business.status === 'suspended'" @click="action('reactivate')">Reactivar</PrimaryButton>
                </div>
            </section>
        </div></div>
    </AdminLayout>
</template>
