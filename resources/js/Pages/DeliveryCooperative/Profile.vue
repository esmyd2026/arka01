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
    cooperative: { type: Object, required: true },
    cities: { type: Array, required: true },
});

const STATUS_LABEL = {
    pending: 'Pendiente de aprobación',
    approved: 'Aprobado',
    rejected: 'Rechazado',
    suspended: 'Suspendido',
};

const form = useForm({
    name: props.cooperative.name ?? '',
    legal_name: props.cooperative.legal_name ?? '',
    tax_id: props.cooperative.tax_id ?? '',
    main_address: props.cooperative.main_address ?? '',
    city_id: props.cooperative.city_id ?? '',
    phone: props.cooperative.phone ?? '',
    email: props.cooperative.email ?? '',
    stand_lat: props.cooperative.stand_lat ?? '',
    stand_lng: props.cooperative.stand_lng ?? '',
    max_request_distance_km: props.cooperative.max_request_distance_km ?? '',
    rate_per_km: props.cooperative.rate_per_km ?? '',
    // Pedido explícito del usuario: "las cooperativas [puedan] construir
    // su tabla de costos... parametrizados, no directamente el costo por
    // cada km" — alternativa a la tarifa plana de arriba.
    rate_tiers: (props.cooperative.rate_tiers ?? []).map((tier) => ({
        from_km: tier.from_km, to_km: tier.to_km ?? '', price: tier.price,
    })),
    courier_pay_rate_per_km: props.cooperative.courier_pay_rate_per_km ?? '',
    logo: null,
});

function addTier() {
    const last = form.rate_tiers[form.rate_tiers.length - 1];
    form.rate_tiers.push({ from_km: last?.to_km ?? '', to_km: '', price: '' });
}

function removeTier(index) {
    form.rate_tiers.splice(index, 1);
}

function submit() {
    form.post(route('delivery-cooperative.profile.update'), { forceFormData: true });
}
</script>

<template>
    <Head title="Mi cooperativa de motorizados" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-arka-primary">Centro de operaciones</p>
                    <h2 class="mt-1 font-semibold text-xl text-arka-text leading-tight">{{ cooperative.name || 'Mi cooperativa' }}</h2>
                </div>
                <span class="rounded-full px-3 py-1 text-xs font-semibold" :class="cooperative.status === 'approved' ? 'bg-arka-primary/15 text-arka-primary' : 'bg-arka-warning/15 text-arka-warning'">
                    {{ STATUS_LABEL[cooperative.status] ?? cooperative.status }}
                </span>
            </div>
        </template>

        <div class="py-8 sm:py-12">
            <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <div class="rounded-arka bg-arka-primary p-5 text-white shadow lg:col-span-2">
                        <p class="text-sm font-medium text-white/75">Panel principal</p>
                        <h1 class="mt-2 text-2xl font-semibold">Coordina tus entregas con claridad.</h1>
                        <p class="mt-2 max-w-xl text-sm leading-6 text-white/80">
                            Administra tu flota, asigna pedidos y mantén la operación bajo control desde un solo lugar.
                        </p>
                        <div class="mt-5 flex flex-wrap gap-3">
                            <Link :href="route('delivery-cooperative.deliveries.index')" class="rounded-full bg-white px-4 py-2 text-sm font-semibold text-arka-primary transition hover:bg-white/90">
                                Ver panel de entregas &rarr;
                            </Link>
                            <Link :href="route('delivery-cooperative.couriers.index')" class="rounded-full border border-white/40 px-4 py-2 text-sm font-semibold text-white transition hover:bg-white/10">
                                Gestionar motorizados
                            </Link>
                        </div>
                    </div>
                    <div class="rounded-arka border border-arka-border bg-arka-card p-5 shadow-sm">
                        <p class="text-xs font-semibold uppercase tracking-wider text-arka-text-muted">Estado de cuenta</p>
                        <div class="mt-4 flex items-center gap-3">
                            <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-arka-primary/15 text-xl text-arka-primary">✓</span>
                            <div>
                                <p class="font-semibold text-arka-text">{{ STATUS_LABEL[cooperative.status] ?? cooperative.status }}</p>
                                <p class="mt-1 text-xs text-arka-text-muted">
                                    {{ cooperative.status === 'approved' ? 'Puedes operar y recibir entregas.' : 'Completa tu información para continuar.' }}
                                </p>
                            </div>
                        </div>
                        <Link :href="route('delivery-cooperative.delivery-zones.index')" class="mt-5 block text-sm font-medium text-arka-primary hover:text-arka-primary-bright">
                            Configurar zonas de riesgo &rarr;
                        </Link>
                    </div>
                </div>

                <div v-if="cooperative.status !== 'approved'" class="rounded-arka border border-arka-warning/30 bg-arka-warning/10 p-4">
                    <p class="text-sm font-medium text-arka-warning">Tu cooperativa aún no está lista para operar</p>
                    <p class="mt-1 text-xs text-arka-text-muted">
                        {{ cooperative.status === 'rejected' || cooperative.status === 'suspended'
                            ? cooperative.rejection_reason
                            : 'Completa los datos y un administrador revisará tu solicitud.' }}
                    </p>
                </div>

                <div class="overflow-hidden rounded-arka bg-arka-card shadow">
                    <div class="border-b border-arka-border bg-arka-base/30 px-5 py-5 sm:px-7">
                        <p class="text-xs font-semibold uppercase tracking-wider text-arka-primary">Configuración</p>
                        <h2 class="mt-1 text-xl font-semibold text-arka-text">Información de la cooperativa</h2>
                        <p class="mt-1 text-sm text-arka-text-muted">Estos datos se usan para identificarte y calcular tus entregas.</p>
                    </div>
                    <form @submit.prevent="submit" class="space-y-8 p-5 sm:p-7">
                        <section class="space-y-4">
                            <div>
                                <h3 class="font-semibold text-arka-text">Datos generales</h3>
                                <p class="mt-1 text-xs text-arka-text-muted">La información que verán tus negocios clientes.</p>
                            </div>
                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <InputLabel value="Nombre comercial" />
                            <TextInput class="mt-1 block w-full" v-model="form.name" required />
                            <InputError class="mt-1" :message="form.errors.name" />
                        </div>
                        <div>
                            <InputLabel value="Razón social (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="form.legal_name" />
                        </div>
                        <div>
                            <InputLabel value="RUC / identificador tributario (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="form.tax_id" />
                            <InputError class="mt-1" :message="form.errors.tax_id" />
                        </div>
                        <div>
                            <InputLabel value="Dirección principal (opcional)" />
                            <TextInput class="mt-1 block w-full" v-model="form.main_address" />
                        </div>
                        <div>
                            <InputLabel value="Ciudad (opcional)" />
                            <select v-model="form.city_id" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option value="">Sin ciudad</option>
                                <option v-for="city in cities" :key="city.id" :value="city.id">{{ city.name }}</option>
                            </select>
                        </div>
                            </div>
                        </section>

                        <section class="space-y-4 border-t border-arka-border pt-7">
                            <div>
                                <h3 class="font-semibold text-arka-text">Contacto y cobertura</h3>
                                <p class="mt-1 text-xs text-arka-text-muted">Define cómo contactarte y desde dónde recibes solicitudes.</p>
                            </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Teléfono" />
                                <TextInput class="mt-1 block w-full" v-model="form.phone" />
                            </div>
                            <div>
                                <InputLabel value="Correo" />
                                <TextInput type="email" class="mt-1 block w-full" v-model="form.email" />
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Latitud del stand (opcional)" />
                                <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="form.stand_lat" />
                            </div>
                            <div>
                                <InputLabel value="Longitud del stand (opcional)" />
                                <TextInput type="number" step="0.0000001" class="mt-1 block w-full" v-model="form.stand_lng" />
                            </div>
                        </div>
                        <div>
                            <InputLabel value="Radio máximo de cobertura en km (opcional)" />
                            <TextInput type="number" min="1" max="500" class="mt-1 block w-full" v-model="form.max_request_distance_km" />
                        </div>
                        </section>

                        <section class="space-y-4 border-t border-arka-border pt-7">
                            <div>
                                <h3 class="font-semibold text-arka-text">Tarifas y pagos</h3>
                                <p class="mt-1 text-xs text-arka-text-muted">Configura lo que paga el negocio y lo que recibe el motorizado.</p>
                            </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Tarifa al negocio por km (opcional)" />
                                <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.rate_per_km" :disabled="form.rate_tiers.length > 0" />
                                <p v-if="form.rate_tiers.length" class="mt-1 text-xs text-arka-text-muted">Reemplazada por la tabla de tramos de abajo.</p>
                            </div>
                            <div>
                                <InputLabel value="Pago al motorizado por km (opcional)" />
                                <TextInput type="number" step="0.01" min="0" class="mt-1 block w-full" v-model="form.courier_pay_rate_per_km" />
                            </div>
                        </div>

                        <div class="pt-2 border-t border-arka-border">
                            <InputLabel value="Tabla de tramos por distancia (opcional)" />
                            <p class="mt-1 text-xs text-arka-text-muted">
                                Desde qué km hasta qué km cuesta cuánto. Dejar "hasta" vacío = "en adelante". Si arma
                                esta tabla, reemplaza la tarifa plana por km de arriba al cotizar una entrega que se
                                despache directo a su cooperativa.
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

                        </section>

                        <section class="space-y-4 border-t border-arka-border pt-7">
                            <div>
                                <h3 class="font-semibold text-arka-text">Imagen de marca</h3>
                                <p class="mt-1 text-xs text-arka-text-muted">Agrega un logo para reconocer tu cooperativa.</p>
                            </div>
                            <div>
                                <InputLabel value="Logo (opcional)" />
                                <input type="file" accept="image/*" class="mt-1 block w-full text-sm text-arka-text-muted" @input="form.logo = $event.target.files[0]" />
                            </div>
                        </section>

                        <div class="flex flex-col-reverse gap-3 border-t border-arka-border pt-5 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-xs text-arka-text-muted">Puedes actualizar esta información cuando quieras.</p>
                            <PrimaryButton :disabled="form.processing">{{ form.processing ? 'Guardando…' : 'Guardar cambios' }}</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
