<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({ cooperative: { type: Object, required: true } });
const reason = ref('');

function action(name, needsReason = false) {
    router.post(route(`admin.delivery-cooperatives.${name}`, props.cooperative.id), needsReason ? { reason: reason.value } : {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="`Admin · ${cooperative.name || 'Cooperativa de motorizados'}`" />
    <AdminLayout title="Revisión de cooperativa de motorizados">
        <div class="py-10"><div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6">
            <section class="overflow-hidden rounded-arka bg-arka-card shadow-xl">
                <div class="flex flex-col gap-4 bg-gradient-to-r from-arka-primary/20 to-transparent p-6 sm:flex-row sm:items-center">
                    <img v-if="cooperative.logo_url" :src="cooperative.logo_url" class="h-20 w-20 rounded-xl bg-white object-contain p-1" alt="Logo" />
                    <div class="flex-1">
                        <p class="text-xs uppercase text-arka-primary">{{ cooperative.status }}</p>
                        <h1 class="mt-1 text-2xl font-bold text-arka-text">{{ cooperative.name || 'Registro incompleto' }}</h1>
                        <p class="mt-1 text-sm text-arka-text-muted">{{ cooperative.legal_name }} · {{ cooperative.tax_id || 'Sin identificador' }}</p>
                    </div>
                </div>
                <div class="grid gap-4 p-6 text-sm sm:grid-cols-2">
                    <p><span class="text-arka-text-muted">Dueño:</span> <span class="text-arka-text">{{ cooperative.user?.name }} ({{ cooperative.user?.phone }})</span></p>
                    <p><span class="text-arka-text-muted">Contacto:</span> <span class="text-arka-text">{{ cooperative.phone }} · {{ cooperative.email }}</span></p>
                </div>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Motorizados vinculados</h2>
                <p v-if="!cooperative.memberships.length" class="mt-3 text-sm text-arka-text-muted">Sin motorizados todavía.</p>
                <div v-else class="mt-3 divide-y divide-arka-border">
                    <div v-for="membership in cooperative.memberships" :key="membership.id" class="flex justify-between py-3 text-sm">
                        <span class="text-arka-text">{{ membership.courier?.full_name }}</span>
                        <span class="text-arka-text-muted">{{ membership.status }}</span>
                    </div>
                </div>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Decisión administrativa</h2>
                <p v-if="cooperative.rejection_reason" class="mt-2 rounded-arka bg-arka-danger/10 p-3 text-sm text-arka-danger">{{ cooperative.rejection_reason }}</p>
                <TextInput v-model="reason" class="mt-4 w-full" placeholder="Motivo obligatorio para rechazar o suspender" />
                <div class="mt-4 flex flex-wrap gap-2">
                    <PrimaryButton v-if="['pending', 'rejected'].includes(cooperative.status)" @click="action('approve')">Aprobar cooperativa</PrimaryButton>
                    <DangerButton v-if="cooperative.status === 'pending'" :disabled="!reason" @click="action('reject', true)">Rechazar</DangerButton>
                    <DangerButton v-if="cooperative.status === 'approved'" :disabled="!reason" @click="action('suspend', true)">Suspender</DangerButton>
                    <PrimaryButton v-if="cooperative.status === 'suspended'" @click="action('reactivate')">Reactivar</PrimaryButton>
                </div>
            </section>
        </div></div>
    </AdminLayout>
</template>
