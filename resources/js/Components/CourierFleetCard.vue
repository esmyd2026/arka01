<script setup>
import UserAvatar from '@/Components/UserAvatar.vue';
import TrustScoreBadge from '@/Components/TrustScoreBadge.vue';

// Identidad + indicadores de un motorizado, reutilizable en cualquier
// lista de flota (pedido explícito del usuario: "colocando la foto del
// conductor y los indicadores también como hacemos en Arka de los
// conductores... quiero igual con los motorizados") — mismo UserAvatar +
// TrustScoreBadge + fila de indicadores que ya usa Components/FleetRoster.vue
// para conductores, factorizado acá porque se repite en 4 pantallas:
// Business/Fleet/Index.vue (buscador y flota activa) y
// Admin/Businesses/Show.vue (buscador y flota activa).
defineProps({
    courier: { type: Object, required: true }, // { name, avatar_url, role, phone? }
    vehicleType: { type: String, default: null },
    vehiclePlate: { type: String, default: null },
    trust: { type: Object, default: null },
    averageRating: { type: Number, default: 0 },
    reviewCount: { type: Number, default: 0 },
    suspended: { type: Boolean, default: false },
    avatarSizeClass: { type: String, default: 'h-12 w-12 text-sm' },
});
</script>

<template>
    <div class="flex min-w-0 flex-1 items-center gap-3">
        <UserAvatar :user="courier" :size-class="avatarSizeClass" />
        <div class="min-w-0 flex-1">
            <p class="truncate font-medium text-arka-text">
                {{ courier.name }}
                <span v-if="suspended" class="text-xs font-normal text-arka-warning">· suspendido</span>
            </p>
            <p class="truncate text-sm text-arka-text-muted">
                {{ vehicleType }}<span v-if="vehiclePlate"> · {{ vehiclePlate }}</span>
                <span v-if="courier.phone"> · {{ courier.phone }}</span>
            </p>
            <div class="mt-1.5 flex flex-wrap items-center gap-2">
                <TrustScoreBadge v-if="trust" :trust="trust" compact />
                <span class="text-xs text-arka-text-muted">
                    <span v-if="reviewCount > 0" class="text-arka-lime">★ {{ averageRating.toFixed(1) }}</span>
                    <span v-else>Sin calificaciones</span>
                    <span v-if="trust"> · {{ trust.delivered_count }} entrega(s)</span>
                    <span v-if="trust?.incident_count"> · {{ trust.incident_count }} incidencia(s)</span>
                </span>
            </div>
        </div>
    </div>
</template>
