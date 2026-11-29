<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    countries: { type: Array, required: true },
});
</script>

<template>
    <Head title="Admin · Tarifas de delivery" />

    <AdminLayout title="Tarifas de delivery">
        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <p class="text-sm text-arka-text-muted">
                    Cada país tiene su propia fila de tarifas de delivery, en su propia moneda. Elegí un país para
                    editar el cálculo de precio de las entregas — un negocio puede tener su propia tarifa negociada
                    aparte, que siempre tiene prioridad sobre esta.
                </p>

                <div class="bg-arka-card shadow rounded-arka divide-y divide-arka-border">
                    <Link
                        v-for="country in countries"
                        :key="country.id"
                        :href="route('admin.delivery-pricing.edit', country.id)"
                        class="flex items-center justify-between gap-4 p-4 sm:p-6 hover:bg-arka-primary/5"
                    >
                        <div>
                            <p class="text-arka-text font-medium">{{ country.name }}</p>
                            <p class="text-sm text-arka-text-muted">{{ country.currency_code }} ({{ country.currency_symbol }})</p>
                        </div>
                        <span class="text-arka-primary text-sm">Editar tarifas →</span>
                    </Link>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>
