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

function statusClass(status) {
    if (['delivered'].includes(status)) return 'bg-arka-primary/10 text-arka-primary';
    if (['cancelled', 'delivery_failed'].includes(status)) return 'bg-red-50 text-red-600';
    if (['created', 'searching_courier'].includes(status)) return 'bg-amber-50 text-amber-700';
    return 'bg-slate-100 text-slate-700';
}
</script>

<template>
    <Head title="Admin · Entregas" />
    <AdminLayout title="Entregas (Delivery)">
        <div class="py-8"><div class="mx-auto max-w-6xl space-y-6 px-4 sm:px-6">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-arka-primary">Centro operativo</p>
                    <h1 class="mt-1 text-2xl font-semibold tracking-tight text-arka-text">Entregas</h1>
                    <p class="mt-1 text-sm text-arka-text-muted">Revisa lo urgente y asigna cada pedido sin salir de esta vista.</p>
                </div>
                <span class="inline-flex items-center rounded-full border border-arka-border bg-arka-card px-3 py-2 text-xs font-medium text-arka-text-muted">
                    Monitoreo en tiempo real
                </span>
            </div>

            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <button v-for="(label, key) in bucketLabels" :key="key" type="button" class="rounded-2xl border p-4 text-left transition hover:-translate-y-0.5 hover:shadow-sm" :class="bucket === key ? 'border-arka-primary bg-arka-primary text-white shadow-sm' : 'border-arka-border bg-arka-card text-arka-text'" @click="goToBucket(key)">
                    <span class="block text-xs font-medium" :class="bucket === key ? 'text-white/75' : 'text-arka-text-muted'">{{ label }}</span>
                    <span class="mt-1 block text-2xl font-semibold">{{ bucketCounts[key] ?? 0 }}</span>
                </button>
            </div>

            <div class="flex gap-2 overflow-x-auto pb-1">
                <button
                    v-for="(label, key) in bucketLabels"
                    :key="key"
                    type="button"
                    class="shrink-0 rounded-full border px-3 py-1.5 text-xs font-medium transition"
                    :class="bucket === key ? 'border-arka-primary bg-arka-primary/10 text-arka-primary' : 'border-arka-border bg-white text-arka-text-muted hover:text-arka-text'"
                    @click="goToBucket(key)"
                >
                    {{ label }}
                </button>
            </div>

            <form class="flex flex-col gap-3 rounded-2xl border border-arka-border bg-arka-card p-4 sm:flex-row" @submit.prevent="search">
                <div class="flex-1">
                    <label for="delivery-search" class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-arka-text-muted">Buscar entrega</label>
                    <TextInput id="delivery-search" v-model="q" class="w-full" placeholder="Destinatario, negocio o motorizado" />
                </div>
                <PrimaryButton class="sm:mt-6">Buscar</PrimaryButton>
            </form>

            <div v-if="deliveries.data.length" class="space-y-3">
                <Link v-for="item in deliveries.data" :key="item.id" :href="route('admin.deliveries.show', item.id)" class="group block rounded-2xl border border-arka-border bg-arka-card p-4 shadow-sm transition hover:-translate-y-0.5 hover:border-arka-primary/40 hover:shadow-md sm:p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="font-semibold text-arka-text">{{ item.recipient_name }}</p>
                                <span class="rounded-full px-2.5 py-1 text-[11px] font-semibold" :class="statusClass(item.status)">{{ STATUS_LABEL[item.status] ?? item.status }}</span>
                            </div>
                            <p class="mt-1 truncate text-sm text-arka-text-muted">{{ item.destination_address }}</p>
                        </div>
                        <span class="shrink-0 text-lg text-arka-text-muted transition group-hover:translate-x-0.5 group-hover:text-arka-primary">→</span>
                    </div>
                    <div class="mt-4 grid grid-cols-2 gap-3 border-t border-arka-border pt-3 text-sm sm:grid-cols-4">
                        <div><p class="text-xs text-arka-text-muted">Negocio</p><p class="mt-0.5 truncate font-medium text-arka-text">{{ item.business?.name ?? 'Sin negocio' }}</p></div>
                        <div><p class="text-xs text-arka-text-muted">Motorizado</p><p class="mt-0.5 truncate font-medium text-arka-text">{{ item.courier?.name ?? 'Sin asignar' }}</p></div>
                        <div><p class="text-xs text-arka-text-muted">Distancia</p><p class="mt-0.5 font-medium text-arka-text">{{ item.distance_km }} km</p></div>
                        <div><p class="text-xs text-arka-text-muted">Precio</p><p class="mt-0.5 font-medium text-arka-text">{{ item.price != null ? formatCurrency(item.price, item.country) : 'Por calcular' }}</p></div>
                    </div>
                </Link>
            </div>
            <div v-else class="rounded-2xl border border-dashed border-arka-border bg-arka-card px-6 py-12 text-center">
                <p class="font-medium text-arka-text">No hay entregas para mostrar</p>
                <p class="mt-1 text-sm text-arka-text-muted">Prueba con otro filtro o crea una nueva entrega.</p>
            </div>
            <div class="flex justify-between text-sm"><Link v-if="deliveries.prev_page_url" :href="deliveries.prev_page_url" class="text-arka-primary">← Anterior</Link><span v-else/><Link v-if="deliveries.next_page_url" :href="deliveries.next_page_url" class="text-arka-primary">Siguiente →</Link></div>
        </div></div>
    </AdminLayout>
</template>
