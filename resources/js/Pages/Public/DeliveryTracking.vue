<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import FleetMap from '@/Components/FleetMap.vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';

// Página pública (vertical Delivery, Fase 9) — calco de Public/RideTracking.vue.
// No usa AuthenticatedLayout a propósito: quien la abre no tiene sesión.
const props = defineProps({
    delivery: { type: Object, required: true },
    statusUrl: { type: String, required: true },
});

const current = ref(props.delivery);
let poller = null;

const STATUS_LABELS = {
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

const LIVE_STATUSES = ['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination'];
const isLive = (status) => LIVE_STATUSES.includes(status);

async function refresh() {
    try {
        const response = await fetch(props.statusUrl, { headers: { Accept: 'application/json' } });
        if (!response.ok) return;
        current.value = await response.json();
    } catch {
        // Si falla un ping puntual (red intermitente), simplemente se reintenta en el próximo tick.
    }
}

onMounted(() => {
    if (isLive(current.value.status)) {
        poller = setInterval(() => {
            refresh();
            if (!isLive(current.value.status) && poller) {
                clearInterval(poller);
            }
        }, 8000);
    }
});

onBeforeUnmount(() => {
    if (poller) clearInterval(poller);
});

const mapMarkers = computed(() => {
    const markers = [
        { id: 'origin', lat: Number(current.value.origin_lat), lng: Number(current.value.origin_lng), label: 'Recogida' },
        { id: 'destination', lat: Number(current.value.destination_lat), lng: Number(current.value.destination_lng), label: 'Destino' },
    ];

    if (current.value.courier_lat != null) {
        markers.push({
            id: 'courier',
            lat: Number(current.value.courier_lat),
            lng: Number(current.value.courier_lng),
            label: current.value.courier_name,
        });
    }

    return markers;
});
</script>

<template>
    <Head title="Seguimiento de entrega" />

    <div class="arka-app-background min-h-screen flex flex-col">
        <header class="bg-arka-card border-b border-arka-border px-4 py-3">
            <a href="/" target="_blank" rel="noopener" class="inline-block mb-1">
                <ApplicationLogo size="h-6" />
            </a>
            <p class="text-arka-text font-semibold">Seguimiento de entrega</p>
            <p v-if="current.courier_name" class="text-sm text-arka-text-muted">
                Motorizado: {{ current.courier_name }}
                <span v-if="current.vehicle_type"> · {{ current.vehicle_type }}</span>
                <span v-if="current.vehicle_plate"> · Placa {{ current.vehicle_plate }}</span>
            </p>
        </header>

        <main class="flex-1 p-4 max-w-2xl w-full mx-auto space-y-4">
            <div class="p-4 bg-arka-card rounded-arka shadow flex items-center justify-between">
                <span class="text-arka-text-muted">Estado</span>
                <span class="text-arka-text font-medium">{{ STATUS_LABELS[current.status] ?? current.status }}</span>
            </div>

            <div class="bg-arka-card rounded-arka shadow overflow-hidden">
                <FleetMap :markers="mapMarkers" height="380px" />
            </div>

            <p v-if="isLive(current.status)" class="text-xs text-arka-text-muted text-center">
                Este mapa se actualiza solo cada pocos segundos.
            </p>
            <p v-else class="text-xs text-arka-text-muted text-center">
                Esta es la última posición registrada.
            </p>
        </main>
    </div>
</template>
