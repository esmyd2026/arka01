<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { formatCurrency } from '@/Utils/currency';

const props = defineProps({
    deliveries: { type: Object, required: true },
    filters: { type: Object, required: true },
    bucket: { type: String, required: true },
    bucketCounts: { type: Object, required: true },
    bucketLabels: { type: Object, required: true },
});
const q = ref(props.filters.q ?? '');

const STATUS_LABEL = {
    created: 'Creada',
    searching_courier: 'Buscando motorizado',
    courier_assigned: 'Motorizado asignado',
    to_pickup: 'En camino a recoger',
    arrived_pickup: 'Llegó a recoger',
    picked_up: 'Paquete recogido',
    in_transit: 'En camino al destino',
    arrived_destination: 'Llegó al destino',
    delivered: 'Entregada',
    cancelled: 'Cancelada',
    delivery_failed: 'Entrega fallida',
};

function goToBucket(bucket) {
    router.get(route('admin.deliveries.index'), { bucket, q: q.value || undefined }, { preserveState: true, replace: true });
}

function search() {
    router.get(route('admin.deliveries.index'), { bucket: props.bucket, q: q.value || undefined }, { preserveState: true, replace: true });
}
</script>

<template>
    <Head title="Admin · Entregas" />
    <AdminLayout title="Entregas (Delivery)">
        <div class="py-10"><div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6">
            <!-- Reporte dividido (pedido explícito del usuario: "las entregas
                 debería existir un reporte dividido por lo entregado, lo que está en
                 gestión y las nuevas solicitudes"). -->
            <div class="flex flex-wrap gap-2">
                <button
                    v-for="(label, key) in bucketLabels"
                    :key="key"
                    type="button"
                    class="rounded-full px-4 py-2 text-sm font-medium transition"
                    :class="bucket === key ? 'bg-arka-primary text-white' : 'bg-arka-card text-arka-text-muted hover:text-arka-text'"
                    @click="goToBucket(key)"
                >
                    {{ label }} <span class="ml-1 opacity-80">({{ bucketCounts[key] ?? 0 }})</span>
                </button>
            </div>

            <form class="flex gap-3 rounded-arka bg-arka-card p-4" @submit.prevent="search">
                <TextInput v-model="q" class="flex-1" placeholder="Destinatario, negocio o motorizado" />
                <PrimaryButton>Buscar</PrimaryButton>
            </form>
            <div class="overflow-x-auto rounded-arka bg-arka-card shadow-lg">
                <table class="min-w-full text-sm"><thead class="bg-arka-base/60 text-left text-xs uppercase text-arka-text-muted"><tr><th class="p-4">Destinatario</th><th class="p-4">Negocio</th><th class="p-4">Motorizado</th><th class="p-4">Km / Precio</th><th class="p-4">Estado</th><th class="p-4"></th></tr></thead>
                    <tbody class="divide-y divide-arka-border"><tr v-for="item in deliveries.data" :key="item.id">
                        <td class="p-4"><p class="font-medium text-arka-text">{{ item.recipient_name }}</p><p class="text-xs text-arka-text-muted">{{ item.destination_address }}</p></td>
                        <td class="p-4 text-arka-text-muted">{{ item.business?.name }}</td>
                        <td class="p-4 text-arka-text-muted">{{ item.courier?.name ?? '—' }}</td>
                        <td class="p-4 text-arka-text-muted">{{ item.distance_km }} km{{ item.price != null ? ' · ' + formatCurrency(item.price, item.country) : '' }}</td>
                        <td class="p-4 text-arka-text-muted">{{ STATUS_LABEL[item.status] ?? item.status }}</td>
                        <td class="p-4 text-right"><Link :href="route('admin.deliveries.show', item.id)" class="font-medium text-arka-primary">Ver →</Link></td>
                    </tr></tbody>
                </table>
                <p v-if="!deliveries.data.length" class="p-8 text-center text-arka-text-muted">No hay resultados.</p>
            </div>
            <div class="flex justify-between text-sm"><Link v-if="deliveries.prev_page_url" :href="deliveries.prev_page_url" class="text-arka-primary">← Anterior</Link><span v-else/><Link v-if="deliveries.next_page_url" :href="deliveries.next_page_url" class="text-arka-primary">Siguiente →</Link></div>
        </div></div>
    </AdminLayout>
</template>
