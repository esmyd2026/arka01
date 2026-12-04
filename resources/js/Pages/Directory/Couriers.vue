<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TrustScoreBadge from '@/Components/TrustScoreBadge.vue';

const props = defineProps({
    couriers: { type: Object, required: true },
    sort: { type: String, required: true },
    canInvite: { type: Boolean, required: true },
});

const invitingUserId = ref(null);
// El backend rechaza la invitación con un error de validación (ej. "ya es
// parte de tu flota") en vez de un flash de éxito — sin esto, el botón
// quedaba en silencio y parecía que no hacía nada (reporte real del
// usuario probando en producción).
const inviteErrors = ref({});

function changeSort(sort) {
    router.get(route('courier-directory.index'), { sort }, { preserveState: true, preserveScroll: true });
}

function invite(courier) {
    invitingUserId.value = courier.user_id;
    delete inviteErrors.value[courier.user_id];
    router.post(
        route('business.fleet.invite'),
        { courier_user_id: courier.user_id },
        {
            preserveScroll: true,
            onError: (errors) => {
                inviteErrors.value = { ...inviteErrors.value, [courier.user_id]: errors.courier_user_id || errors.invite_code };
            },
            onFinish: () => (invitingUserId.value = null),
        },
    );
}
</script>

<template>
    <Head title="Motorizados" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-arka-text leading-tight">Motorizados</h2>
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="flex items-center gap-2">
                    <SecondaryButton :class="{ 'opacity-60': sort !== 'trust' }" @click="changeSort('trust')">Mayor confianza</SecondaryButton>
                    <SecondaryButton :class="{ 'opacity-60': sort !== 'deliveries' }" @click="changeSort('deliveries')">Más entregas</SecondaryButton>
                </div>

                <div class="bg-arka-card shadow rounded-arka divide-y divide-arka-border">
                    <div v-for="courier in couriers.data" :key="courier.user_id" class="flex items-center justify-between gap-4 p-4">
                        <div class="min-w-0">
                            <p class="text-arka-text font-medium truncate">{{ courier.name }}</p>
                            <p class="text-sm text-arka-text-muted">
                                {{ courier.vehicle_type }}
                                <span v-if="courier.deliveries_count"> · {{ courier.deliveries_count }} entregas</span>
                            </p>
                            <TrustScoreBadge :trust="courier.trust" compact class="mt-1" />
                            <p v-if="inviteErrors[courier.user_id]" class="mt-1 text-sm text-red-600">{{ inviteErrors[courier.user_id] }}</p>
                        </div>
                        <PrimaryButton
                            v-if="canInvite"
                            size="sm"
                            :disabled="invitingUserId === courier.user_id"
                            @click="invite(courier)"
                        >
                            {{ invitingUserId === courier.user_id ? 'Invitando…' : 'Invitar a mi flota' }}
                        </PrimaryButton>
                    </div>
                    <p v-if="!couriers.data.length" class="p-8 text-center text-sm text-arka-text-muted">
                        Todavía no hay motorizados aprobados en tu país.
                    </p>
                </div>

                <div class="flex justify-between text-sm">
                    <Link v-if="couriers.prev_page_url" :href="couriers.prev_page_url" class="text-arka-primary">&larr; Anterior</Link>
                    <span v-else />
                    <Link v-if="couriers.next_page_url" :href="couriers.next_page_url" class="text-arka-primary">Siguiente &rarr;</Link>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
