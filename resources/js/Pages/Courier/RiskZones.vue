<script setup>
import { computed, ref } from 'vue';
import { useForm, router, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import PolygonMapEditor from '@/Components/PolygonMapEditor.vue';
import FleetMap from '@/Components/FleetMap.vue';
import { confirmDialog } from '@/Utils/confirmDialog';

// Pedido explícito del usuario: "así mismo... los motorizados creen sus
// propias zonas de riesgo" — a diferencia de las de negocio/cooperativa,
// esto es un filtro PERSONAL: nunca bloquea la entrega ni le cambia el
// precio a nadie — el despacho automático simplemente no le ofrece a
// usted una entrega cuyo origen o destino caiga acá (confirmado con el
// usuario), y sigue ofreciéndosela normal a los demás motorizados.
const props = defineProps({
    zones: { type: Array, required: true },
});

const ZONE_COLOR = '#ef4444';

const zoneOverlays = computed(() => props.zones
    .filter((zone) => zone.is_active && zone.polygon.length >= 3)
    .map((zone) => ({ id: `zone-${zone.id}`, polygon: zone.polygon, color: ZONE_COLOR })));

function emptyForm() {
    return { name: '', polygon: [], is_active: true };
}

const creating = ref(false);
const createForm = useForm(emptyForm());

function submitCreate() {
    createForm.post(route('courier.risk-zones.store'), {
        onSuccess: () => {
            creating.value = false;
            createForm.reset();
            createForm.polygon = [];
        },
    });
}

const editingId = ref(null);
const editForm = useForm(emptyForm());

function startEdit(zone) {
    editingId.value = zone.id;
    editForm.clearErrors();
    editForm.name = zone.name;
    editForm.polygon = zone.polygon.map((p) => ({ lat: p.lat, lng: p.lng }));
    editForm.is_active = zone.is_active;
}

function submitEdit(zoneId) {
    editForm.patch(route('courier.risk-zones.update', zoneId), {
        onSuccess: () => (editingId.value = null),
    });
}

async function destroyZone(zone) {
    if (! (await confirmDialog(`¿Eliminar la zona "${zone.name}"?`, { danger: true }))) return;
    router.delete(route('courier.risk-zones.destroy', zone.id));
}

function addPoint(form) {
    form.polygon.push({ lat: '', lng: '' });
}

function removePoint(form, index) {
    if (form.polygon.length <= 3) return;
    form.polygon.splice(index, 1);
}
</script>

<template>
    <Head title="Mis zonas de riesgo" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('courier.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi perfil de motorizado
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Mis zonas de riesgo</h2>
            </div>
        </template>

        <div class="py-10">
            <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6">
                <p class="text-sm text-arka-text-muted">
                    Marque acá los barrios o zonas a donde usted personalmente no quiere ir. Esto NO bloquea la
                    entrega ni le cambia el precio a nadie — simplemente, el sistema deja de ofrecerle a USTED las
                    entregas cuyo origen o destino caiga en alguna de estas zonas; a los demás motorizados les sigue
                    llegando normal. El polígono es una lista de puntos lat/lng en orden (mínimo 3).
                </p>

                <div v-if="zoneOverlays.length" class="overflow-hidden rounded-arka bg-arka-card shadow">
                    <FleetMap :markers="[]" :zones="zoneOverlays" :dark="false" :auto-fit="false" height="320px" />
                </div>

                <div class="rounded-arka bg-arka-card p-4 shadow sm:p-6">
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-medium text-arka-text">Mis zonas</h3>
                        <PrimaryButton v-if="!creating" @click="creating = true">Nueva zona</PrimaryButton>
                    </div>

                    <form v-if="creating" @submit.prevent="submitCreate" class="mt-4 space-y-3 rounded-arka bg-arka-base/50 p-4">
                        <div>
                            <InputLabel value="Nombre (ej. el barrio)" />
                            <TextInput class="mt-1 block w-full" v-model="createForm.name" required />
                            <InputError class="mt-1" :message="createForm.errors.name" />
                        </div>
                        <label class="flex items-center gap-2 text-sm text-arka-text">
                            <input type="checkbox" v-model="createForm.is_active" /> Activa
                        </label>

                        <div>
                            <InputLabel value="Polígono de la zona" />
                            <PolygonMapEditor v-model="createForm.polygon" class="mt-1" />
                            <InputError class="mt-1" :message="createForm.errors.polygon" />

                            <details class="mt-3">
                                <summary class="cursor-pointer text-xs text-arka-text-muted">Ajustar puntos a mano (opcional)</summary>
                                <div v-for="(point, index) in createForm.polygon" :key="index" class="mt-2 flex items-center gap-2">
                                    <TextInput type="number" step="any" placeholder="Latitud" class="block w-full" v-model="point.lat" />
                                    <TextInput type="number" step="any" placeholder="Longitud" class="block w-full" v-model="point.lng" />
                                    <DangerButton type="button" :disabled="createForm.polygon.length <= 3" @click="removePoint(createForm, index)">×</DangerButton>
                                </div>
                                <SecondaryButton type="button" class="mt-2" @click="addPoint(createForm)">Agregar punto</SecondaryButton>
                            </details>
                        </div>

                        <div class="flex gap-2">
                            <PrimaryButton :disabled="createForm.processing">Crear zona</PrimaryButton>
                            <SecondaryButton type="button" @click="creating = false">Cancelar</SecondaryButton>
                        </div>
                    </form>
                </div>

                <div class="space-y-3">
                    <div v-for="zone in zones" :key="zone.id" class="rounded-arka bg-arka-card p-4 shadow sm:p-6">
                        <div v-if="editingId !== zone.id" class="flex items-start justify-between gap-4">
                            <div>
                                <p class="font-medium text-arka-text">{{ zone.name }}</p>
                                <p class="text-sm text-arka-text-muted">
                                    {{ zone.polygon.length }} puntos ·
                                    <span :class="zone.is_active ? 'text-arka-primary' : 'text-arka-warning'">{{ zone.is_active ? 'Activa' : 'Inactiva' }}</span>
                                </p>
                            </div>
                            <div class="flex shrink-0 gap-2">
                                <SecondaryButton @click="startEdit(zone)">Editar</SecondaryButton>
                                <DangerButton @click="destroyZone(zone)">Eliminar</DangerButton>
                            </div>
                        </div>

                        <form v-else @submit.prevent="submitEdit(zone.id)" class="space-y-3">
                            <div>
                                <InputLabel value="Nombre" />
                                <TextInput class="mt-1 block w-full" v-model="editForm.name" required />
                            </div>
                            <label class="flex items-center gap-2 text-sm text-arka-text">
                                <input type="checkbox" v-model="editForm.is_active" /> Activa
                            </label>

                            <div>
                                <InputLabel value="Polígono de la zona" />
                                <PolygonMapEditor v-model="editForm.polygon" class="mt-1" />
                                <InputError class="mt-1" :message="editForm.errors.polygon" />

                                <details class="mt-3">
                                    <summary class="cursor-pointer text-xs text-arka-text-muted">Ajustar puntos a mano (opcional)</summary>
                                    <div v-for="(point, index) in editForm.polygon" :key="index" class="mt-2 flex items-center gap-2">
                                        <TextInput type="number" step="any" placeholder="Latitud" class="block w-full" v-model="point.lat" />
                                        <TextInput type="number" step="any" placeholder="Longitud" class="block w-full" v-model="point.lng" />
                                        <DangerButton type="button" :disabled="editForm.polygon.length <= 3" @click="removePoint(editForm, index)">×</DangerButton>
                                    </div>
                                    <SecondaryButton type="button" class="mt-2" @click="addPoint(editForm)">Agregar punto</SecondaryButton>
                                </details>
                            </div>

                            <div class="flex gap-2">
                                <PrimaryButton :disabled="editForm.processing">Guardar</PrimaryButton>
                                <SecondaryButton type="button" @click="editingId = null">Cancelar</SecondaryButton>
                            </div>
                        </form>
                    </div>
                    <p v-if="!zones.length" class="p-8 text-center text-sm text-arka-text-muted">No marcó ninguna zona personal todavía.</p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
