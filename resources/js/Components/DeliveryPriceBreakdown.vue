<script setup>
import { formatCurrency } from '@/Utils/currency';

// Pedido explícito del usuario: "una variable de recargo y abajo el
// concepto de ese recargo... cuánto saldría el envío normal y abajo el
// recargo y el total" — mismo componente para negocio, admin, cooperativa,
// motorizado (web) y el link público de seguimiento, para no repetir este
// armado en 5 pantallas. `breakdown` es la forma que arma
// Delivery::priceBreakdown() en el backend (y su espejo en
// DeliveryQuoteCalculator::calculate() para la cotización previa).
const props = defineProps({
    breakdown: { type: Object, required: true },
    country: { type: String, default: null },
    title: { type: String, default: 'Desglose del envío' },
});
</script>

<template>
    <div v-if="breakdown.base_price != null" class="rounded-arka border border-arka-border bg-arka-card p-4 text-sm">
        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-arka-text-muted">{{ title }}</p>
        <div class="flex items-center justify-between">
            <span class="text-arka-text-muted">Envío normal</span>
            <span class="text-arka-text">{{ formatCurrency(breakdown.base_price, country) }}</span>
        </div>
        <div v-for="(row, index) in breakdown.surcharges" :key="index" class="mt-1 flex items-center justify-between">
            <span class="text-arka-text-muted">{{ row.concept }} (+{{ row.percent }}%)</span>
            <span class="text-arka-warning">+{{ formatCurrency(row.amount, country) }}</span>
        </div>
        <div class="mt-2 flex items-center justify-between border-t border-arka-border pt-2 font-semibold">
            <span class="text-arka-text">Total</span>
            <span class="text-arka-text">{{ formatCurrency(breakdown.total_price, country) }}</span>
        </div>
    </div>
</template>
