<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({
    pending: { type: Array, required: true },
    approved: { type: Array, required: true },
    rejected: { type: Array, required: true },
});

const reasons = ref({});

function approve(profile) {
    router.post(route('admin.couriers.approve', profile.id), {}, { preserveScroll: true });
}

function reject(profile) {
    router.post(route('admin.couriers.reject', profile.id), { reason: reasons.value[profile.id] || '' }, { preserveScroll: true });
}

function suspend(profile) {
    router.post(route('admin.couriers.suspend', profile.id), {}, { preserveScroll: true });
}

function reactivate(profile) {
    router.post(route('admin.couriers.reactivate', profile.id), {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Admin · Motorizados" />
    <AdminLayout title="Motorizados (Delivery)">
        <div class="py-10"><div class="mx-auto max-w-4xl space-y-8 px-4 sm:px-6">
            <section>
                <h2 class="mb-3 text-lg font-semibold text-arka-text">Pendientes de verificación ({{ pending.length }})</h2>
                <div v-if="!pending.length" class="rounded-arka bg-arka-card p-6 text-center text-arka-text-muted">Nada pendiente.</div>
                <div v-for="profile in pending" :key="profile.id" class="mb-3 rounded-arka bg-arka-card p-4 shadow">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="font-medium text-arka-text">{{ profile.user?.name }}</p>
                            <p class="text-sm text-arka-text-muted">{{ profile.vehicle_type }} · {{ profile.vehicle_plate || 'sin placa' }} · {{ profile.user?.phone }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <TextInput v-model="reasons[profile.id]" placeholder="Motivo si rechaza" class="w-56" />
                            <PrimaryButton @click="approve(profile)">Aprobar</PrimaryButton>
                            <DangerButton :disabled="!reasons[profile.id]" @click="reject(profile)">Rechazar</DangerButton>
                        </div>
                    </div>
                </div>
            </section>

            <section>
                <h2 class="mb-3 text-lg font-semibold text-arka-text">Aprobados ({{ approved.length }})</h2>
                <div v-for="profile in approved" :key="profile.id" class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-arka bg-arka-card p-4 shadow">
                    <div>
                        <p class="font-medium text-arka-text">
                            {{ profile.user?.name }}
                            <span v-if="profile.suspended_at" class="text-xs text-arka-warning">· suspendido</span>
                        </p>
                        <p class="text-sm text-arka-text-muted">{{ profile.vehicle_type }} · {{ profile.user?.phone }}</p>
                        <p v-if="profile.trust_index" class="text-xs text-arka-text-muted">
                            Confianza: {{ profile.trust_index.score }}% ({{ profile.trust_index.level }}) ·
                            {{ profile.trust_index.delivered_count }} entregas ·
                            {{ profile.trust_index.incident_count }} incidencias (90 días)
                        </p>
                    </div>
                    <DangerButton v-if="!profile.suspended_at" @click="suspend(profile)">Suspender</DangerButton>
                    <PrimaryButton v-else @click="reactivate(profile)">Reactivar</PrimaryButton>
                </div>
            </section>

            <section>
                <h2 class="mb-3 text-lg font-semibold text-arka-text">Rechazados ({{ rejected.length }})</h2>
                <div v-for="profile in rejected" :key="profile.id" class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-arka bg-arka-card p-4 shadow">
                    <div>
                        <p class="font-medium text-arka-text">{{ profile.user?.name }}</p>
                        <p class="text-sm text-arka-danger">{{ profile.verification_rejection_reason }}</p>
                    </div>
                    <PrimaryButton @click="approve(profile)">Aprobar igual</PrimaryButton>
                </div>
            </section>
        </div></div>
    </AdminLayout>
</template>
