<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { Head } from '@inertiajs/vue3';
import { formatCurrency } from '@/Utils/currency';

const props = defineProps({ delivery: { type: Object, required: true } });

const INCIDENT_TYPE_LABEL = {
    paquete_danado: 'Paquete dañado',
    direccion_incorrecta: 'Dirección incorrecta',
    destinatario_no_responde: 'Destinatario no responde',
    otro: 'Otro',
};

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
</script>

<template>
    <Head :title="`Admin · Entrega a ${delivery.recipient_name}`" />
    <AdminLayout title="Detalle de entrega">
        <div class="py-10"><div class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6">
            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <p class="text-xs uppercase text-arka-primary">{{ STATUS_LABEL[delivery.status] ?? delivery.status }}</p>
                <h1 class="mt-1 text-2xl font-bold text-arka-text">{{ delivery.recipient_name }}</h1>
                <div class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                    <p><span class="text-arka-text-muted">Negocio:</span> <span class="text-arka-text">{{ delivery.business?.name }}</span></p>
                    <p><span class="text-arka-text-muted">Sucursal:</span> <span class="text-arka-text">{{ delivery.branch?.name ?? '—' }}</span></p>
                    <p><span class="text-arka-text-muted">Motorizado:</span> <span class="text-arka-text">{{ delivery.courier?.name ?? '—' }} {{ delivery.courier?.phone ? `(${delivery.courier.phone})` : '' }}</span></p>
                    <p><span class="text-arka-text-muted">Distancia:</span> <span class="text-arka-text">{{ delivery.distance_km }} km</span></p>
                    <p><span class="text-arka-text-muted">Precio:</span> <span class="text-arka-text">{{ delivery.price != null ? formatCurrency(delivery.price, delivery.country) : '—' }}</span></p>
                    <p><span class="text-arka-text-muted">Destinatario:</span> <span class="text-arka-text">{{ delivery.recipient_name }} · {{ delivery.recipient_phone }}</span></p>
                    <p v-if="delivery.payment_method"><span class="text-arka-text-muted">Cómo se cobró:</span> <span class="text-arka-text">{{ delivery.payment_method === 'efectivo' ? 'Efectivo (al motorizado, directo)' : 'Facturado al negocio' }}</span></p>
                </div>
                <div class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                    <p><span class="text-arka-text-muted">Origen:</span> <span class="text-arka-text">{{ delivery.origin_address || `${delivery.origin_lat}, ${delivery.origin_lng}` }}</span></p>
                    <p><span class="text-arka-text-muted">Destino:</span> <span class="text-arka-text">{{ delivery.destination_address || `${delivery.destination_lat}, ${delivery.destination_lng}` }}</span></p>
                </div>
                <p v-if="delivery.cancellation_reason" class="mt-3 rounded-arka bg-arka-danger/10 p-3 text-sm text-arka-danger">Cancelada: {{ delivery.cancellation_reason }}</p>
                <p v-if="delivery.failure_reason" class="mt-3 rounded-arka bg-arka-danger/10 p-3 text-sm text-arka-danger">Fallida: {{ delivery.failure_reason }}</p>
                <p v-if="delivery.is_return" class="mt-3 text-sm text-arka-warning">
                    Es una devolución{{ delivery.original_delivery ? ` de ${delivery.original_delivery.public_id}` : '' }}.
                </p>
                <p v-if="delivery.return_delivery" class="mt-3 text-sm text-arka-text-muted">
                    Tiene una devolución asociada: {{ delivery.return_delivery.public_id }}.
                </p>
            </section>

            <section v-if="delivery.courier_wallet_entry || delivery.business_wallet_entry || delivery.payment_method === 'efectivo'" class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Billetera de pagos</h2>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-if="delivery.courier_wallet_entry" class="flex justify-between">
                        <span class="text-arka-text">
                            {{ delivery.courier_wallet_entry.direction === 'platform_owes_courier' ? 'La plataforma le debe al motorizado' : 'El motorizado le debe a la plataforma' }}
                        </span>
                        <span class="font-semibold text-arka-text">{{ formatCurrency(delivery.courier_wallet_entry.amount, delivery.country) }}</span>
                    </li>
                    <li v-if="delivery.business_wallet_entry" class="flex justify-between">
                        <span class="text-arka-text">El negocio le debe a la plataforma</span>
                        <span class="font-semibold text-arka-text">{{ formatCurrency(delivery.business_wallet_entry.amount, delivery.country) }}</span>
                    </li>
                    <li v-if="!delivery.courier_wallet_entry && delivery.payment_method === 'efectivo'" class="text-arka-text-muted">
                        El motorizado cobró exactamente lo que le correspondía — sin saldo pendiente por esta entrega.
                    </li>
                </ul>
            </section>

            <section v-if="delivery.incidents?.length" class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Problemas reportados</h2>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-for="incident in delivery.incidents" :key="incident.id">
                        <p class="text-arka-text">{{ INCIDENT_TYPE_LABEL[incident.type] ?? incident.type }} — {{ incident.description }}</p>
                        <p class="text-xs text-arka-text-muted">{{ incident.reported_by?.name }} · {{ new Date(incident.created_at).toLocaleString('es-EC') }}</p>
                    </li>
                </ul>
            </section>

            <section class="rounded-arka bg-arka-card p-6 shadow-xl">
                <h2 class="text-lg font-semibold text-arka-text">Historial</h2>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-for="event in delivery.events" :key="event.id" class="flex justify-between">
                        <span class="text-arka-text">{{ STATUS_LABEL[event.event] ?? event.event }} <span v-if="event.caused_by" class="text-arka-text-muted">— {{ event.caused_by.name }}</span></span>
                        <span class="text-arka-text-muted">{{ new Date(event.created_at).toLocaleString('es-EC') }}</span>
                    </li>
                </ul>
            </section>
        </div></div>
    </AdminLayout>
</template>
