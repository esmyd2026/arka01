<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import FleetMap from '@/Components/FleetMap.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { confirmDialog } from '@/Utils/confirmDialog';

const props = defineProps({
    pending: { type: Array, required: true },
    approved: { type: Array, required: true },
    rejected: { type: Array, required: true },
    mapMarkers: { type: Array, required: true },
});

const reasons = ref({});

function approve(profile) {
    router.post(route('admin.couriers.approve', profile.id), {}, { preserveScroll: true });
}

function reject(profile) {
    router.post(route('admin.couriers.reject', profile.id), { reason: reasons.value[profile.id] || '' }, { preserveScroll: true });
}

function suspend(profile) {
    router.post(route('admin.couriers.suspend', profile.id), {}, { preserveScroll: true });
}

function reactivate(profile) {
    router.post(route('admin.couriers.reactivate', profile.id), {}, { preserveScroll: true });
}

// Pedido explícito del usuario: "colócame en el admin poder cerrar las
// sesiones de los conductores, así también con los de delivery" — mismo
// botón/acción que ya existe para cliente/conductor en Admin/UserProfile.vue
// (admin.users.revoke-sessions ya sirve para cualquier User, acá solo
// faltaba poder llegar a él sin salir de esta pantalla). Resuelve "ya tiene
// una sesión activa en otro dispositivo" sin esperar la ventana de 15
// minutos — ver App\Services\Auth\SessionRevoker.
const revokingSessionsFor = ref(null);
async function revokeSessions(profile) {
    if (!profile.user) return;
    if (!(await confirmDialog(`¿Cerrar todas las sesiones activas de ${profile.user.name}? Va a tener que volver a iniciar sesión en cualquier dispositivo o app.`))) return;

    revokingSessionsFor.value = profile.id;
    router.post(route('admin.users.revoke-sessions', profile.user.id), {}, {
        preserveScroll: true,
        onFinish: () => (revokingSessionsFor.value = null),
    });
}

// Mapa en vivo (pedido explícito del usuario, fase 3: "quiero ver dónde
// están sus motorizados... y tiene algunos colores") — mismo criterio de
// color que CooperativeDashboardController: celeste en entrega, verde
// disponible, gris inactivo.
const statusCount = (status) => props.mapMarkers.filter((marker) => marker.operational_status === status).length;

// Bug real reportado por el usuario: "esto no se refleja activo si no hasta
// que recargo la página" — antes nada avisaba a esta pantalla cuando un
// motorizado se conectaba/desconectaba o movía, así que el mapa y la
// "Confianza"/estado de cada fila quedaban desactualizados hasta el próximo
// F5. Mismo canal `admins` que ya usan los avisos de soporte/WhatsApp (ver
// AuthenticatedLayout.vue) — CourierLocationUpdated ahora también avisa ahí
// (antes solo al negocio/cooperativa dueños de ese motorizado puntual).
// Recarga solo `mapMarkers`/`approved` (Inertia partial reload), no toda la
// página — ni pierde el scroll ni los modales abiertos.
let adminCourierChannel = null;
onMounted(() => {
    adminCourierChannel = window.Echo.private('admins');
    adminCourierChannel.listen('.courier.location.updated', () => {
        router.reload({ only: ['mapMarkers', 'approved'], preserveScroll: true });
    });
});
onBeforeUnmount(() => window.Echo.leave('admins'));

// Gestión de flota/cooperativa (pedido explícito del usuario: "quitar un
// motorizado y agregarlo a una cooperativa o a un negocio") — se carga bajo
// demanda al abrir la hoja de ESTE motorizado puntual, no en el index.
const managingProfile = ref(null);
const memberships = ref(null);
const loadingMemberships = ref(false);
const addFleetBusinessId = ref('');
const addCooperativeId = ref('');

async function openManage(profile) {
    managingProfile.value = profile;
    memberships.value = null;
    loadingMemberships.value = true;
    addFleetBusinessId.value = '';
    addCooperativeId.value = '';
    try {
        const { data } = await window.axios.get(route('admin.couriers.memberships', profile.id));
        memberships.value = data;
    } finally {
        loadingMemberships.value = false;
    }
}

function closeManage() {
    managingProfile.value = null;
    memberships.value = null;
}

function reloadMemberships() {
    if (managingProfile.value) openManage(managingProfile.value);
}

function addToFleet() {
    if (!addFleetBusinessId.value) return;
    router.post(
        route('admin.couriers.fleets.add', managingProfile.value.id),
        { business_id: addFleetBusinessId.value },
        { preserveScroll: true, onSuccess: reloadMemberships }
    );
}

function removeFromFleet(member) {
    router.delete(route('admin.couriers.fleets.remove', member.id), { preserveScroll: true, onSuccess: reloadMemberships });
}

function addToCooperative() {
    if (!addCooperativeId.value) return;
    router.post(
        route('admin.couriers.cooperatives.add', managingProfile.value.id),
        { delivery_cooperative_id: addCooperativeId.value },
        { preserveScroll: true, onSuccess: reloadMemberships }
    );
}

function removeFromCooperative(membership) {
    router.delete(route('admin.couriers.cooperatives.remove', membership.id), { preserveScroll: true, onSuccess: reloadMemberships });
}

// Borrar cuenta de motorizado (pedido explícito del admin: "hay muchos de
// prueba que se crearon") — mismo mecanismo irreversible que usa
// Admin/UserProfile.vue para clientes/conductores, pero acá se confirma con
// el teléfono en vez del correo, porque es el dato que esta pantalla ya
// muestra de cada motorizado.
const deletingProfile = ref(null);
const deleteForm = useForm({ confirm_phone: '' });
const canDelete = computed(() => {
    if (!deletingProfile.value) return false;
    const normalize = (value) => (value || '').replace(/\D/g, '');
    return normalize(deleteForm.confirm_phone) === normalize(deletingProfile.value.user?.phone);
});

function openDelete(profile) {
    deletingProfile.value = profile;
    deleteForm.reset();
    deleteForm.clearErrors();
}

function closeDelete() {
    deletingProfile.value = null;
}

function destroyCourier() {
    if (!canDelete.value) return;
    deleteForm.delete(route('admin.couriers.destroy', deletingProfile.value.id), {
        preserveScroll: true,
        onSuccess: closeDelete,
    });
}
</script>

<template>
    <Head title="Admin · Motorizados" />
    <AdminLayout title="Motorizados (Delivery)">
        <div class="py-10"><div class="mx-auto max-w-4xl space-y-8 px-4 sm:px-6">
            <section>
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="text-lg font-semibold text-arka-text">Mapa en vivo</h2>
                    <div class="flex flex-wrap gap-1.5 text-[11px] font-semibold">
                        <span class="rounded-full bg-arka-primary/10 px-2.5 py-1 text-arka-primary">{{ statusCount('active') }} disponibles</span>
                        <span class="rounded-full bg-sky-400/10 px-2.5 py-1 text-sky-700">{{ statusCount('in_delivery') }} en entrega</span>
                        <span class="rounded-full bg-arka-text-muted/10 px-2.5 py-1 text-arka-text-muted">{{ statusCount('inactive') }} inactivos</span>
                    </div>
                </div>
                <div class="overflow-hidden rounded-arka bg-arka-card shadow">
                    <FleetMap :markers="mapMarkers" :dark="false" height="320px" />
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 border-t border-arka-border px-4 py-2.5 text-[11px] text-arka-text-muted">
                        <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full" style="background:#34d399"></span>Disponible</span>
                        <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full" style="background:#38bdf8"></span>En entrega</span>
                        <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full" style="background:#94a3b8"></span>Inactivo</span>
                    </div>
                </div>
            </section>

            <section>
                <h2 class="mb-3 text-lg font-semibold text-arka-text">Pendientes de verificación ({{ pending.length }})</h2>
                <div v-if="!pending.length" class="rounded-arka bg-arka-card p-6 text-center text-arka-text-muted">Nada pendiente.</div>
                <div v-for="profile in pending" :key="profile.id" class="mb-3 rounded-arka bg-arka-card p-4 shadow">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="font-medium text-arka-text">{{ profile.user?.name }}</p>
                            <p class="text-sm text-arka-text-muted">{{ profile.vehicle_type }} · {{ profile.vehicle_plate || 'sin placa' }} · {{ profile.user?.phone }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <TextInput v-model="reasons[profile.id]" placeholder="Motivo si rechaza" class="w-56" />
                            <PrimaryButton @click="approve(profile)">Aprobar</PrimaryButton>
                            <DangerButton :disabled="!reasons[profile.id]" @click="reject(profile)">Rechazar</DangerButton>
                            <SecondaryButton @click="openDelete(profile)">Eliminar</SecondaryButton>
                        </div>
                    </div>
                </div>
            </section>

            <section>
                <h2 class="mb-3 text-lg font-semibold text-arka-text">Aprobados ({{ approved.length }})</h2>
                <div v-for="profile in approved" :key="profile.id" class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-arka bg-arka-card p-4 shadow">
                    <div>
                        <p class="font-medium text-arka-text">
                            {{ profile.user?.name }}
                            <span v-if="profile.suspended_at" class="text-xs text-arka-warning">· suspendido</span>
                        </p>
                        <p class="text-sm text-arka-text-muted">{{ profile.vehicle_type }} · {{ profile.user?.phone }}</p>
                        <p v-if="profile.trust_index" class="text-xs text-arka-text-muted">
                            Confianza: {{ profile.trust_index.score }}% ({{ profile.trust_index.level }}) ·
                            {{ profile.trust_index.delivered_count }} entregas ·
                            {{ profile.trust_index.incident_count }} incidencias (90 días)
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <SecondaryButton @click="openManage(profile)">Flota y cooperativa</SecondaryButton>
                        <SecondaryButton :disabled="revokingSessionsFor === profile.id" @click="revokeSessions(profile)">
                            {{ revokingSessionsFor === profile.id ? 'Cerrando…' : 'Cerrar sesiones' }}
                        </SecondaryButton>
                        <DangerButton v-if="!profile.suspended_at" @click="suspend(profile)">Suspender</DangerButton>
                        <PrimaryButton v-else @click="reactivate(profile)">Reactivar</PrimaryButton>
                        <SecondaryButton @click="openDelete(profile)">Eliminar</SecondaryButton>
                    </div>
                </div>
            </section>

            <section>
                <h2 class="mb-3 text-lg font-semibold text-arka-text">Rechazados ({{ rejected.length }})</h2>
                <div v-for="profile in rejected" :key="profile.id" class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-arka bg-arka-card p-4 shadow">
                    <div>
                        <p class="font-medium text-arka-text">{{ profile.user?.name }}</p>
                        <p class="text-sm text-arka-danger">{{ profile.verification_rejection_reason }}</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <PrimaryButton @click="approve(profile)">Aprobar igual</PrimaryButton>
                        <SecondaryButton @click="openDelete(profile)">Eliminar</SecondaryButton>
                    </div>
                </div>
            </section>
        </div></div>

        <!-- Reasignar entre flota/cooperativa (pedido explícito del usuario:
             "quitar un motorizado y agregarlo a una cooperativa o a un
             negocio") — directo, sin pasar por invitación/aceptación. -->
        <Modal :show="managingProfile !== null" @close="closeManage">
            <div class="p-6" v-if="managingProfile">
                <h3 class="text-lg font-semibold text-arka-text">{{ managingProfile.user?.name }} — flota y cooperativa</h3>

                <div v-if="loadingMemberships" class="mt-6 text-sm text-arka-text-muted">Cargando…</div>
                <div v-else-if="memberships" class="mt-6 space-y-6">
                    <div>
                        <h4 class="text-sm font-semibold uppercase tracking-wide text-arka-text-muted">Flotas (negocios)</h4>
                        <p v-if="!memberships.fleet_memberships.length" class="mt-2 text-sm text-arka-text-muted">No es parte de ninguna flota.</p>
                        <div v-for="member in memberships.fleet_memberships" :key="member.id" class="mt-2 flex items-center justify-between gap-3 rounded-arka bg-arka-base/50 p-3">
                            <span class="text-sm text-arka-text">{{ member.business_name }}</span>
                            <DangerButton @click="removeFromFleet(member)">Quitar</DangerButton>
                        </div>
                        <div class="mt-3 flex gap-2">
                            <select v-model="addFleetBusinessId" class="block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option value="" disabled>Agregar a un negocio…</option>
                                <option v-for="business in memberships.approved_businesses" :key="business.id" :value="business.id">{{ business.name }}</option>
                            </select>
                            <PrimaryButton :disabled="!addFleetBusinessId" @click="addToFleet">Agregar</PrimaryButton>
                        </div>
                    </div>

                    <div>
                        <h4 class="text-sm font-semibold uppercase tracking-wide text-arka-text-muted">Cooperativas</h4>
                        <p v-if="!memberships.cooperative_memberships.length" class="mt-2 text-sm text-arka-text-muted">No es parte de ninguna cooperativa.</p>
                        <div v-for="membership in memberships.cooperative_memberships" :key="membership.id" class="mt-2 flex items-center justify-between gap-3 rounded-arka bg-arka-base/50 p-3">
                            <span class="text-sm text-arka-text">{{ membership.cooperative_name }}</span>
                            <DangerButton @click="removeFromCooperative(membership)">Quitar</DangerButton>
                        </div>
                        <div class="mt-3 flex gap-2">
                            <select v-model="addCooperativeId" class="block w-full rounded-arka border-arka-border bg-arka-base text-arka-text">
                                <option value="" disabled>Agregar a una cooperativa…</option>
                                <option v-for="cooperative in memberships.approved_cooperatives" :key="cooperative.id" :value="cooperative.id">{{ cooperative.name }}</option>
                            </select>
                            <PrimaryButton :disabled="!addCooperativeId" @click="addToCooperative">Agregar</PrimaryButton>
                        </div>
                    </div>
                </div>

                <div class="mt-6 flex justify-end">
                    <SecondaryButton @click="closeManage">Cerrar</SecondaryButton>
                </div>
            </div>
        </Modal>

        <!-- Eliminar cuenta de motorizado (pedido explícito del admin: limpiar
             cuentas de prueba) — irreversible, por eso se exige escribir el
             teléfono exacto antes de habilitar el botón, igual que
             Admin/UserProfile.vue con el correo. -->
        <Modal :show="deletingProfile !== null" @close="closeDelete">
            <div class="p-6" v-if="deletingProfile">
                <h3 class="text-lg font-semibold text-arka-danger">Eliminar a {{ deletingProfile.user?.name }}</h3>
                <p class="mt-2 text-sm text-arka-text-muted">
                    Se borra la cuenta para siempre: su perfil, documentos subidos, historial de entregas, membresías
                    de flota/cooperativa y calificaciones. No se puede deshacer.
                </p>

                <div class="mt-4">
                    <label class="text-xs text-arka-text-muted">
                        Escriba <span class="font-mono text-arka-text">{{ deletingProfile.user?.phone }}</span> para confirmar
                    </label>
                    <TextInput type="text" class="mt-1 block w-full" v-model="deleteForm.confirm_phone" autocomplete="off" />
                    <InputError class="mt-1" :message="deleteForm.errors.confirm_phone" />
                </div>

                <div class="mt-6 flex justify-end gap-2">
                    <SecondaryButton @click="closeDelete">Cancelar</SecondaryButton>
                    <DangerButton :disabled="!canDelete || deleteForm.processing" @click="destroyCourier">
                        Eliminar definitivamente
                    </DangerButton>
                </div>
            </div>
        </Modal>
    </AdminLayout>
</template>
