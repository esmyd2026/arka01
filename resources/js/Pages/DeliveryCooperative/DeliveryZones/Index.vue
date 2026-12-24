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

// Pedido explícito del usuario: "así mismo como el admin hace las zonas de
// riesgo, también... las cooperativas... creen sus propias zonas de
// riesgo" — solo aplican a entregas despachadas por ESTA cooperativa, y
// solo si el negocio no definió sus propias zonas (el negocio prevalece
// primero, ver App\Services\Delivery\DeliveryZoneResolver).
const props = defineProps({
    zones: { type: Array, required: true },
    cities: { type: Array, required: true },
});

const RISK_LABEL = { low: 'Bajo', medium: 'Medio', high: 'Alto' };
const RISK_COLOR = { low: '#fbbf24', medium: '#f97316', high: '#ef4444' };

const zoneOverlays = computed(() => props.zones
    .filter((zone) => zone.is_active && zone.polygon.length >= 3)
    .map((zone) => ({ id: `zone-${zone.id}`, polygon: zone.polygon, color: RISK_COLOR[zone.risk_level] ?? '#ef4444' })));

const DEFAULT_CENTER = { lat: -0.1807, lng: -78.4678 };

function centerForCity(cityId) {
    const city = props.cities.find((c) => c.id === cityId);
    if (city?.lat != null && city?.lng != null) {
        return { lat: Number(city.lat), lng: Number(city.lng) };
    }
    return DEFAULT_CENTER;
}

const createCenter = computed(() => centerForCity(createForm.city_id));
const editCenter = computed(() => centerForCity(editForm.city_id));

function emptyForm() {
    return {
        city_id: '',
        name: '',
        risk_level: 'medium',
        polygon: [],
        blocks_delivery: false,
        surcharge_percent: 0,
        is_active: true,
    };
}

const creating = ref(false);
const createForm = useForm(emptyForm());

function submitCreate() {
    createForm.post(route('delivery-cooperative.delivery-zones.store'), {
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
    editForm.city_id = zone.city_id ?? '';
    editForm.name = zone.name;
    editForm.risk_level = zone.risk_level;
    editForm.polygon = zone.polygon.map((p) => ({ lat: p.lat, lng: p.lng }));
    editForm.blocks_delivery = zone.blocks_delivery;
    editForm.surcharge_percent = zone.surcharge_percent;
    editForm.is_active = zone.is_active;
}

function submitEdit(zoneId) {
    editForm.patch(route('delivery-cooperative.delivery-zones.update', zoneId), {
        onSuccess: () => (editingId.value = null),
    });
}

async function destroyZone(zone) {
    if (! (await confirmDialog(`¿Eliminar la zona "${zone.name}"?`, { danger: true }))) return;
    router.delete(route('delivery-cooperative.delivery-zones.destroy', zone.id));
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
    <Head title="Zonas de riesgo propias" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('delivery-cooperative.profile.edit')" class="text-sm text-arka-primary hover:text-arka-primary-bright">
                    &larr; Mi cooperativa
                </Link>
                <h2 class="font-semibold text-xl text-arka-text leading-tight">Mis zonas de riesgo</h2>
            </div>
        </template>

        <div class="py-10">
            <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6">
                <p class="text-sm text-arka-text-muted">
                    Marque acá las zonas donde su cooperativa no quiere entregar, o donde quiere recargar el envío —
                    aplican a las entregas que se despachen por su cooperativa y
                    <strong class="text-arka-text">reemplazan</strong> a las zonas generales de Arka01 (nunca a las
                    que haya definido el negocio dueño de la entrega, esas van primero). El polígono es una lista de
                    puntos lat/lng en orden (mínimo 3).
                </p>

                <div v-if="zoneOverlays.length" class="overflow-hidden rounded-arka bg-arka-card shadow">
                    <FleetMap :markers="[]" :zones="zoneOverlays" :dark="false" :auto-fit="false" height="320px" />
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 border-t border-arka-border px-4 py-2.5 text-[11px] text-arka-text-muted">
                        <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full" style="background:#fbbf24"></span>Riesgo bajo</span>
                        <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full" style="background:#f97316"></span>Riesgo medio</span>
                        <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full" style="background:#ef4444"></span>Riesgo alto</span>
                    </div>
                </div>

                <div class="rounded-arka bg-arka-card p-4 shadow sm:p-6">
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-medium text-arka-text">Zonas configuradas</h3>
                        <PrimaryButton v-if="!creating" @click="creating = true">Nueva zona</PrimaryButton>
                    </div>

                    <form v-if="creating" @submit.prevent="submitCreate" class="mt-4 space-y-3 rounded-arka bg-arka-base/50 p-4">
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Nombre" />
                                <TextInput class="mt-1 block w-full" v-model="createForm.name" required />
                                <InputError class="mt-1" :message="createForm.errors.name" />
                            </div>
                            <div>
                                <InputLabel value="Ciudad (opcional)" />
                                <select v-model="createForm.city_id" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                    <option value="">Sin ciudad</option>
                                    <option v-for="city in cities" :key="city.id" :value="city.id">{{ city.name }}</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel value="Nivel de riesgo" />
                                <select v-model="createForm.risk_level" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                    <option value="low">Bajo</option>
                                    <option value="medium">Medio</option>
                                    <option value="high">Alto</option>
                                </select>
                            </div>
                            <div>
                                <InputLabel value="Recargo (%)" />
                                <TextInput type="number" min="0" max="200" class="mt-1 block w-full" v-model="createForm.surcharge_percent" :disabled="createForm.blocks_delivery" />
                            </div>
                        </div>
                        <label class="flex items-center gap-2 text-sm text-arka-text">
                            <input type="checkbox" v-model="createForm.blocks_delivery" /> Bloquea entregas por completo (ignora el recargo)
                        </label>
                        <label class="flex items-center gap-2 text-sm text-arka-text">
                            <input type="checkbox" v-model="createForm.is_active" /> Activa
                        </label>

                        <div>
                            <InputLabel value="Polígono de la zona" />
                            <PolygonMapEditor v-model="createForm.polygon" :center="createCenter" class="mt-1" />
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
                                <p class="font-medium text-arka-text">{{ zone.name }} <span class="text-xs text-arka-text-muted">{{ zone.city ? '(' + zone.city.name + ')' : '' }}</span></p>
                                <p class="text-sm text-arka-text-muted">
                                    Riesgo {{ RISK_LABEL[zone.risk_level] }} ·
                                    {{ zone.blocks_delivery ? 'Bloquea entregas' : `Recargo ${zone.surcharge_percent}%` }} ·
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
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <InputLabel value="Nombre" />
                                    <TextInput class="mt-1 block w-full" v-model="editForm.name" required />
                                </div>
                                <div>
                                    <InputLabel value="Ciudad (opcional)" />
                                    <select v-model="editForm.city_id" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                        <option value="">Sin ciudad</option>
                                        <option v-for="city in cities" :key="city.id" :value="city.id">{{ city.name }}</option>
                                    </select>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <InputLabel value="Nivel de riesgo" />
                                    <select v-model="editForm.risk_level" class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                        <option value="low">Bajo</option>
                                        <option value="medium">Medio</option>
                                        <option value="high">Alto</option>
                                    </select>
                                </div>
                                <div>
                                    <InputLabel value="Recargo (%)" />
                                    <TextInput type="number" min="0" max="200" class="mt-1 block w-full" v-model="editForm.surcharge_percent" :disabled="editForm.blocks_delivery" />
                                </div>
                            </div>
                            <label class="flex items-center gap-2 text-sm text-arka-text">
                                <input type="checkbox" v-model="editForm.blocks_delivery" /> Bloquea entregas por completo
                            </label>
                            <label class="flex items-center gap-2 text-sm text-arka-text">
                                <input type="checkbox" v-model="editForm.is_active" /> Activa
                            </label>

                            <div>
                                <InputLabel value="Polígono de la zona" />
                                <PolygonMapEditor v-model="editForm.polygon" :center="editCenter" class="mt-1" />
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
                    <p v-if="!zones.length" class="p-8 text-center text-sm text-arka-text-muted">No configuró ninguna zona propia todavía — se usan las generales de Arka01.</p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
