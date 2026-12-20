<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { Head, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { formatCurrency } from '@/Utils/currency';

// Billetera de pagos Delivery, overview de toda la plataforma (pedido
// explícito del usuario) — cuánto le debe la plataforma a los motorizados
// en total y cuánto le deben los negocios, con la acción de registrar una
// liquidación real (transferencia que ya ocurrió fuera del sistema).
const props = defineProps({
    totalOwedToCouriers: { type: Number, required: true },
    totalOwedByBusinesses: { type: Number, required: true },
    businesses: { type: Array, required: true },
    couriers: { type: Array, required: true },
});

const amounts = reactive({});
const notes = reactive({});

function settleCourier(courier) {
    const amount = amounts[`courier-${courier.id}`];
    if (!amount) return;
    router.post(route('admin.delivery-wallets.settle-courier', courier.id), { amount, note: notes[`courier-${courier.id}`] }, { preserveScroll: true });
}

function settleBusiness(business) {
    const amount = amounts[`business-${business.id}`];
    if (!amount) return;
    router.post(route('admin.delivery-wallets.settle-business', business.id), { amount, note: notes[`business-${business.id}`] }, { preserveScroll: true });
}
</script>

<template>
    <Head title="Admin · Billeteras de pago Delivery" />
    <AdminLayout title="Billeteras de pago (Delivery)">
        <div class="py-10"><div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6">
            <section class="grid gap-3 sm:grid-cols-2">
                <article class="rounded-arka bg-arka-card p-5">
                    <p class="text-xs uppercase tracking-wider text-arka-text-muted">La plataforma debe pagar en total a motorizados</p>
                    <p class="mt-2 text-2xl font-bold text-amber-500">{{ formatCurrency(totalOwedToCouriers, null) }}</p>
                </article>
                <article class="rounded-arka bg-arka-card p-5">
                    <p class="text-xs uppercase tracking-wider text-arka-text-muted">Los negocios deben en total a la plataforma</p>
                    <p class="mt-2 text-2xl font-bold text-amber-500">{{ formatCurrency(totalOwedByBusinesses, null) }}</p>
                </article>
            </section>

            <section class="rounded-arka bg-arka-card">
                <div class="border-b border-arka-border p-5">
                    <h2 class="font-semibold text-arka-text">Motorizados</h2>
                    <p class="text-xs text-arka-text-muted">Positivo = el motorizado le debe a la plataforma. Negativo = la plataforma le debe a él.</p>
                </div>
                <div v-if="!couriers.length" class="p-6 text-sm text-arka-text-muted">Sin movimientos de billetera todavía.</div>
                <div v-else class="divide-y divide-arka-border">
                    <div v-for="courier in couriers" :key="courier.id" class="flex flex-wrap items-center justify-between gap-3 p-4">
                        <div>
                            <p class="font-medium text-arka-text">{{ courier.name }}</p>
                            <p class="text-sm font-semibold" :class="courier.balance > 0 ? 'text-amber-600' : courier.balance < 0 ? 'text-emerald-600' : 'text-arka-text-muted'">
                                {{ courier.balance === 0 ? 'Sin saldo' : courier.balance > 0 ? `Debe ${formatCurrency(courier.balance, courier.country)}` : `Le deben ${formatCurrency(Math.abs(courier.balance), courier.country)}` }}
                            </p>
                        </div>
                        <div class="flex items-center gap-2">
                            <input v-model="amounts[`courier-${courier.id}`]" type="number" step="0.01" min="0" placeholder="Monto" class="w-24 rounded-arka border-arka-border bg-arka-base text-sm text-arka-text" />
                            <input v-model="notes[`courier-${courier.id}`]" type="text" placeholder="Nota (opcional)" class="w-40 rounded-arka border-arka-border bg-arka-base text-sm text-arka-text" />
                            <PrimaryButton type="button" @click="settleCourier(courier)">Registrar pago</PrimaryButton>
                        </div>
                    </div>
                </div>
            </section>

            <section class="rounded-arka bg-arka-card">
                <div class="border-b border-arka-border p-5">
                    <h2 class="font-semibold text-arka-text">Negocios</h2>
                    <p class="text-xs text-arka-text-muted">Positivo = el negocio le debe a la plataforma.</p>
                </div>
                <div v-if="!businesses.length" class="p-6 text-sm text-arka-text-muted">Ningún negocio tiene el pago periódico activado todavía.</div>
                <div v-else class="divide-y divide-arka-border">
                    <div v-for="business in businesses" :key="business.id" class="flex flex-wrap items-center justify-between gap-3 p-4">
                        <div>
                            <p class="font-medium text-arka-text">{{ business.name }}</p>
                            <!-- Bug real reportado por el usuario ("no deja guardar" al
                                 registrar un cobro): SÍ se guardaba, pero un negocio sin
                                 deuda previa pasaba a saldo negativo (a favor del negocio)
                                 y esta etiqueta lo mostraba igual que "Sin saldo" — sin
                                 ningún cambio visible, parecía que la acción no había
                                 hecho nada. Mismo criterio de 3 estados que ya usa el
                                 bloque de Motorizados de abajo. -->
                            <p class="text-sm font-semibold" :class="business.balance > 0 ? 'text-amber-600' : business.balance < 0 ? 'text-emerald-600' : 'text-arka-text-muted'">
                                {{ business.balance === 0 ? 'Sin saldo' : business.balance > 0 ? `Debe ${formatCurrency(business.balance, business.country)}` : `Tiene ${formatCurrency(Math.abs(business.balance), business.country)} a favor` }}
                            </p>
                        </div>
                        <div class="flex items-center gap-2">
                            <input v-model="amounts[`business-${business.id}`]" type="number" step="0.01" min="0" placeholder="Monto" class="w-24 rounded-arka border-arka-border bg-arka-base text-sm text-arka-text" />
                            <input v-model="notes[`business-${business.id}`]" type="text" placeholder="Nota (opcional)" class="w-40 rounded-arka border-arka-border bg-arka-base text-sm text-arka-text" />
                            <PrimaryButton type="button" @click="settleBusiness(business)">Registrar cobro</PrimaryButton>
                        </div>
                    </div>
                </div>
            </section>
        </div></div>
    </AdminLayout>
</template>
