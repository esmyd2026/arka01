<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatCurrency } from '@/Utils/currency';

// Billetera de pagos Delivery, lado del motorizado (pedido explícito del
// usuario) — cuánto le debe la plataforma (o cuánto debe él) y el detalle
// por entrega. Solo lectura: el admin registra la liquidación real cuando
// efectivamente le transfiere.
const props = defineProps({
    balance: { type: Number, required: true },
    entries: { type: Object, required: true },
    country: { type: Object, required: true },
});

const money = (value) => formatCurrency(value, props.country);
const date = (value) => value ? new Intl.DateTimeFormat('es-EC', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const DIRECTION_LABEL = { platform_owes_courier: 'Pago pendiente', courier_owes_platform: 'A favor de la plataforma' };
</script>

<template>
    <Head title="Mi billetera" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('courier.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi perfil
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Billetera</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-5 rounded-arka" :class="balance === 0 ? 'bg-arka-card' : balance > 0 ? 'bg-amber-400/10' : 'bg-emerald-400/10'">
                    <p class="text-xs uppercase tracking-widest" :class="balance === 0 ? 'text-arka-primary' : balance > 0 ? 'text-amber-700' : 'text-emerald-700'">Saldo con la plataforma</p>
                    <p v-if="balance === 0" class="mt-2 text-sm text-arka-text-muted">Sin saldo pendiente por ahora.</p>
                    <p v-else-if="balance > 0" class="mt-2 text-2xl font-bold text-amber-200">Le debe {{ money(balance) }} a la plataforma</p>
                    <p v-else class="mt-2 text-2xl font-bold text-emerald-200">La plataforma le debe {{ money(Math.abs(balance)) }}</p>
                </div>

                <div class="bg-arka-card shadow rounded-arka divide-y divide-arka-border">
                    <div v-for="entry in entries.data" :key="entry.id" class="flex items-center justify-between gap-4 p-4">
                        <div>
                            <p class="text-arka-text font-medium">{{ DIRECTION_LABEL[entry.direction] ?? entry.direction }}</p>
                            <p class="text-sm text-arka-text-muted">
                                {{ entry.delivery ? `Entrega a ${entry.delivery.recipient_name} · ${entry.delivery.distance_km} km (${entry.business?.name})` : (entry.note ?? '—') }}
                            </p>
                            <p class="text-xs text-arka-text-muted">{{ date(entry.created_at) }}</p>
                        </div>
                        <span class="font-semibold" :class="entry.direction === 'platform_owes_courier' ? 'text-emerald-700' : 'text-amber-700'">
                            {{ entry.direction === 'platform_owes_courier' ? `+${money(entry.amount)}` : `-${money(entry.amount)}` }}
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
