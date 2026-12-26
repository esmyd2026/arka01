<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const props = defineProps({
    country: { type: Object, required: true },
    settings: { type: Object, required: true },
});

const form = useForm({
    rate_per_km: props.settings.rate_per_km,
    max_distance_km: props.settings.max_distance_km,
    coverage_radius_km: props.settings.coverage_radius_km,
    minimum_fare: props.settings.minimum_fare,
    base_fee: props.settings.base_fee,
    night_surcharge_percent: props.settings.night_surcharge_percent,
    night_starts_at: props.settings.night_starts_at,
    night_ends_at: props.settings.night_ends_at,
});

const submit = () => {
    form.patch(route('admin.delivery-pricing.update', props.country.id));
};
</script>

<template>
    <Head :title="`Admin · Tarifas de delivery · ${country.name}`" />

    <AdminLayout :title="`Tarifas de delivery — ${country.name}`">
        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <Link :href="route('admin.delivery-pricing.index')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    ← Todos los países
                </Link>

                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka">
                    <p class="text-sm text-arka-text-muted mb-6">
                        Precio de una entrega = distancia × tarifa por km, más la tarifa fija, con un recargo cuando
                        se crea dentro del horario nocturno — nunca menos que la tarifa mínima. En {{ country.currency_code }}.
                    </p>

                    <form @submit.prevent="submit" class="space-y-4">
                        <div>
                            <InputLabel :value="`Tarifa por km (${country.currency_code})`" />
                            <TextInput type="number" :step="1 / 10 ** country.decimal_digits" min="0" class="mt-1 block w-full" v-model="form.rate_per_km" />
                            <InputError class="mt-1" :message="form.errors.rate_per_km" />
                        </div>

                        <div>
                            <InputLabel value="Distancia máxima (km, opcional)" />
                            <TextInput type="number" step="0.1" min="0" class="mt-1 block w-full" v-model="form.max_distance_km" />
                            <p class="mt-1 text-xs text-arka-text-muted">
                                Vacío = sin límite. Si se configura, una cotización/entrega que supere esta distancia
                                se rechaza como "fuera de alcance" (pedido de integradores externos como dpikeos).
                            </p>
                            <InputError class="mt-1" :message="form.errors.max_distance_km" />
                        </div>

                        <div>
                            <InputLabel value="Radio de cobertura (km)" />
                            <TextInput type="number" step="0.1" min="0" class="mt-1 block w-full" v-model="form.coverage_radius_km" />
                            <p class="mt-1 text-xs text-arka-text-muted">
                                Si el punto de recogida queda más lejos que esto de la sucursal activa más cercana del
                                negocio, la entrega se rechaza como "fuera de cobertura" — a diferencia de la distancia
                                máxima de arriba, este sí está activo desde el día uno. Sin efecto en un negocio que
                                todavía no registró ninguna sucursal.
                            </p>
                            <InputError class="mt-1" :message="form.errors.coverage_radius_km" />
                        </div>

                        <div>
                            <InputLabel :value="`Tarifa fija por entrega (${country.currency_code})`" />
                            <TextInput type="number" :step="1 / 10 ** country.decimal_digits" min="0" class="mt-1 block w-full" v-model="form.base_fee" />
                            <InputError class="mt-1" :message="form.errors.base_fee" />
                        </div>

                        <div>
                            <InputLabel :value="`Tarifa mínima (${country.currency_code})`" />
                            <TextInput type="number" :step="1 / 10 ** country.decimal_digits" min="0" class="mt-1 block w-full" v-model="form.minimum_fare" />
                            <p class="mt-1 text-xs text-arka-text-muted">Si distancia × tarifa + tarifa fija da menos que esto, se cobra este mínimo.</p>
                            <InputError class="mt-1" :message="form.errors.minimum_fare" />
                        </div>

                        <div class="pt-2 border-t border-arka-border">
                            <InputLabel value="Recargo nocturno (%)" />
                            <TextInput type="number" min="0" max="200" class="mt-1 block w-full" v-model="form.night_surcharge_percent" />
                            <InputError class="mt-1" :message="form.errors.night_surcharge_percent" />
                        </div>

                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <InputLabel value="Empieza (hora, 0-23)" />
                                <TextInput type="number" min="0" max="23" class="mt-1 block w-full" v-model="form.night_starts_at" />
                                <InputError class="mt-1" :message="form.errors.night_starts_at" />
                            </div>
                            <div>
                                <InputLabel value="Termina (hora, 0-23)" />
                                <TextInput type="number" min="0" max="23" class="mt-1 block w-full" v-model="form.night_ends_at" />
                                <InputError class="mt-1" :message="form.errors.night_ends_at" />
                            </div>
                        </div>
                        <p class="text-xs text-arka-text-muted">
                            Puede cruzar la medianoche: por ejemplo, empieza 20 y termina 6 cubre de 8pm a 6am.
                        </p>

                        <div class="flex items-center gap-4">
                            <PrimaryButton :disabled="form.processing">Guardar</PrimaryButton>
                            <Transition
                                enter-active-class="transition ease-in-out"
                                enter-from-class="opacity-0"
                                leave-active-class="transition ease-in-out"
                                leave-to-class="opacity-0"
                            >
                                <p v-if="form.recentlySuccessful" class="text-sm text-arka-text-muted">Guardado.</p>
                            </Transition>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>
