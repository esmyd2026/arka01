<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatCurrency } from '@/Utils/currency';

// Billetera de pagos Delivery, lado del negocio (pedido explícito del
// usuario) — cuánto debe a la plataforma por el pago periódico y qué
// entregas generaron esa deuda. Solo lectura: el admin es quien registra
// la liquidación real cuando recibe la transferencia.
const props = defineProps({
    payoutEnabled: { type: Boolean, required: true },
    balance: { type: Number, required: true },
    entries: { type: Object, required: true },
    country: { type: Object, required: true },
});

const money = (value) => formatCurrency(value, props.country);
const date = (value) => value ? new Intl.DateTimeFormat('es-EC', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const DIRECTION_LABEL = { business_owes_platform: 'Entrega facturada', business_paid_platform: 'Pago registrado' };
</script>

<template>
    <Head title="Mi billetera" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('business.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi negocio
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Billetera</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <p v-if="!payoutEnabled" class="p-4 rounded-arka bg-arka-base/40 text-sm text-arka-text-muted">
                    Todavía no tiene el pago periódico activado — pedile a soporte que lo active para que la
                    plataforma le pague a sus motorizados y usted liquide después.
                </p>

                <div class="p-5 rounded-arka" :class="balance <= 0 ? 'bg-arka-card' : 'bg-amber-400/10'">
                    <p class="text-xs uppercase tracking-widest" :class="balance <= 0 ? 'text-arka-primary' : 'text-amber-700'">Saldo con la plataforma</p>
                    <p v-if="balance <= 0" class="mt-2 text-sm text-arka-text-muted">Sin saldo pendiente por ahora.</p>
                    <p v-else class="mt-2 text-2xl font-bold text-amber-200">Le debe {{ money(balance) }} a la plataforma</p>
                </div>

                <div class="bg-arka-card shadow rounded-arka divide-y divide-arka-border">
                    <div v-for="entry in entries.data" :key="entry.id" class="flex items-center justify-between gap-4 p-4">
                        <div>
                            <p class="text-arka-text font-medium">{{ DIRECTION_LABEL[entry.direction] ?? entry.direction }}</p>
                            <p class="text-sm text-arka-text-muted">
                                {{ entry.delivery ? `Entrega a ${entry.delivery.recipient_name} · ${entry.delivery.distance_km} km` : (entry.note ?? '—') }}
                            </p>
                            <p class="text-xs text-arka-text-muted">{{ date(entry.created_at) }}</p>
                        </div>
                        <span class="font-semibold" :class="entry.direction === 'business_owes_platform' ? 'text-amber-700' : 'text-emerald-700'">
                            {{ entry.direction === 'business_owes_platform' ? `+${money(entry.amount)}` : `-${money(entry.amount)}` }}
                        </span>
                    </div>
                    <p v-if="!entries.data.length" class="p-8 text-center text-sm text-arka-text-muted">Todavía no hay movimientos.</p>
                </div>

                <div class="flex justify-between text-sm">
                    <Link v-if="entries.prev_page_url" :href="entries.prev_page_url" class="text-arka-primary">&larr; Anterior</Link>
                    <span v-else />
                    <Link v-if="entries.next_page_url" :href="entries.next_page_url" class="text-arka-primary">Siguiente &rarr;</Link>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
