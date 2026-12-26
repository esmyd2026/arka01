<script setup>
import { useForm, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';

const props = defineProps({
    settings: { type: Object, required: true },
    hasOwnPricing: { type: Boolean, required: true },
});

const form = useForm({
    rate_per_km: props.settings.rate_per_km ?? '',
    base_fee: props.settings.base_fee ?? '',
    minimum_fare: props.settings.minimum_fare ?? '',
    coverage_radius_km: props.settings.coverage_radius_km ?? '',
    // Pedido explícito del usuario: "la tabla... los rangos por
    // kilómetro... de 0 a 3 se cobra 2,50, de 3 a 5 kilómetros $3". A
    // diferencia de la cooperativa, un hueco entre tramos (o no tener
    // ninguno "en adelante") es válido: esa distancia cae al cálculo
    // plano de "Por km" de arriba.
    rate_tiers: (props.settings.rate_tiers ?? []).map((tier) => ({
        from_km: tier.from_km, to_km: tier.to_km ?? '', price: tier.price,
    })),
});

function addTier() {
    const last = form.rate_tiers[form.rate_tiers.length - 1];
    form.rate_tiers.push({ from_km: last?.to_km ?? '', to_km: '', price: '' });
}

function removeTier(index) {
    form.rate_tiers.splice(index, 1);
}

function submit() {
    form.patch(route('business.delivery-pricing.update'));
}
</script>

<template>
    <Head title="Tarifa de envío" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('business.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi negocio
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Tarifa de envío</h2>
            </div>
        </template>

        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <p v-if="!hasOwnPricing" class="text-sm text-arka-text-muted">
                    Todavía usas la tarifa por defecto de tu país. En cuanto guardes acá, esta pasa a ser la tuya propia —
                    ya no te afecta si el admin cambia la del país más adelante.
                </p>

                <form @submit.prevent="submit" class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <InputLabel value="Por km" />
                            <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.rate_per_km" :disabled="form.rate_tiers.length > 0" />
                            <p v-if="form.rate_tiers.length" class="mt-1 text-xs text-arka-text-muted">Se usa solo cuando una distancia cae fuera de la tabla de tramos de abajo.</p>
                            <InputError class="mt-1" :message="form.errors.rate_per_km" />
                        </div>
                        <div>
                            <InputLabel value="Costo fijo adicional (opcional)" />
                            <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.base_fee" />
                            <InputError class="mt-1" :message="form.errors.base_fee" />
                        </div>
                    </div>
                    <div>
                        <InputLabel value="Tarifa mínima (opcional)" />
                        <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.minimum_fare" />
                        <InputError class="mt-1" :message="form.errors.minimum_fare" />
                    </div>

                    <div>
                        <InputLabel value="Radio de cobertura (km)" />
                        <TextInput type="number" step="0.1" min="0" class="mt-1 block w-full" v-model="form.coverage_radius_km" />
                        <p class="mt-1 text-xs text-arka-text-muted">
                            Si el punto de recogida de un pedido queda más lejos que esto de tu sucursal activa más
                            cercana, se rechaza como "fuera de cobertura" — por ejemplo, si solo tienes sucursales en
                            Guayaquil, un pedido con origen en Quito no entra. Sin efecto si todavía no registraste
                            ninguna sucursal.
                        </p>
                        <InputError class="mt-1" :message="form.errors.coverage_radius_km" />
                    </div>

                    <div class="pt-2 border-t border-arka-border">
                        <InputLabel value="Tabla de tramos por distancia (opcional)" />
                        <p class="mt-1 text-xs text-arka-text-muted">
                            Desde qué km hasta qué km cuesta cuánto. Dejar "hasta" vacío = "en adelante". No hace falta
                            cubrir toda distancia — si un envío cae fuera de la tabla, se cobra por el "Por km" de arriba.
                        </p>
                        <div class="mt-3 space-y-2">
                            <div v-for="(tier, index) in form.rate_tiers" :key="index" class="flex items-center gap-2">
                                <TextInput type="number" step="0.1" min="0" placeholder="Desde (km)" class="block w-full" v-model="tier.from_km" />
                                <TextInput type="number" step="0.1" min="0" placeholder="Hasta (km)" class="block w-full" v-model="tier.to_km" />
                                <TextInput type="number" step="0.01" min="0" placeholder="Precio" class="block w-full" v-model="tier.price" />
                                <DangerButton type="button" @click="removeTier(index)">×</DangerButton>
                            </div>
                        </div>
                        <SecondaryButton type="button" class="mt-2" @click="addTier">+ Agregar tramo</SecondaryButton>
                        <InputError class="mt-1" :message="form.errors.rate_tiers" />
                    </div>

                    <PrimaryButton :disabled="form.processing">Guardar</PrimaryButton>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
