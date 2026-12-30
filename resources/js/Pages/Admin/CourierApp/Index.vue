<script setup>
import { useForm, router, Head } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { confirmDialog } from '@/Utils/confirmDialog';

defineProps({
    releases: { type: Array, required: true },
});

// Pedido explícito del usuario: "permíteme subirla en una ruta para cada
// vez que cambie la versión" — cada subida crea una fila/archivo nuevo,
// nunca pisa el anterior (ver CourierAppReleaseController::store()).
const form = useForm({
    version: '',
    build_number: '',
    release_notes: '',
    apk_file: null,
    set_as_current: true,
});

function submit() {
    form.post(route('admin.courier-app.store'), {
        forceFormData: true,
        onSuccess: () => form.reset('version', 'build_number', 'release_notes', 'apk_file'),
    });
}

function makeCurrent(release) {
    router.post(route('admin.courier-app.make-current', release.id), {}, { preserveScroll: true });
}

async function destroyRelease(release) {
    if (!(await confirmDialog(`¿Borrar la versión ${release.version} (build ${release.build_number})?`, { danger: true }))) return;
    router.delete(route('admin.courier-app.destroy', release.id), { preserveScroll: true });
}
</script>

<template>
    <Head title="Admin · App de motorizados" />

    <AdminLayout title="App de motorizados">
        <div class="py-10">
            <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6">
                <p class="text-sm text-arka-text-muted">
                    Subí acá el APK de la app Flutter de motorizados para que se descargue desde
                    <a :href="route('delivery.hub')" target="_blank" class="text-arka-primary underline">la página pública de Arka01 Delivery</a>.
                    Cada subida queda guardada aparte — nunca se pisa un archivo anterior — y solo una versión a la vez es
                    "la actual" (la que de verdad se descarga).
                </p>

                <form @submit.prevent="submit" class="space-y-4 rounded-arka border border-arka-border bg-arka-card p-4 sm:p-6">
                    <h3 class="text-sm font-semibold text-arka-text">Subir una nueva versión</h3>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel for="version" value="Versión (ej. 1.13.2)" />
                            <TextInput id="version" v-model="form.version" class="mt-1 block w-full" required />
                            <InputError class="mt-1" :message="form.errors.version" />
                        </div>
                        <div>
                            <InputLabel for="build_number" value="Build number (ej. 23)" />
                            <TextInput id="build_number" v-model="form.build_number" type="number" min="1" class="mt-1 block w-full" required />
                            <InputError class="mt-1" :message="form.errors.build_number" />
                        </div>
                    </div>

                    <div>
                        <InputLabel for="release_notes" value="Notas de la versión (opcional)" />
                        <textarea
                            id="release_notes"
                            v-model="form.release_notes"
                            rows="3"
                            class="mt-1 block w-full rounded-arka border-arka-border bg-arka-base text-arka-text"
                        ></textarea>
                        <InputError class="mt-1" :message="form.errors.release_notes" />
                    </div>

                    <div>
                        <InputLabel for="apk_file" value="Archivo .apk" />
                        <input
                            id="apk_file"
                            type="file"
                            accept=".apk"
                            class="mt-1 block w-full text-sm text-arka-text-muted file:mr-3 file:rounded-arka file:border-0 file:bg-arka-primary file:px-3 file:py-1.5 file:text-white"
                            @input="form.apk_file = $event.target.files[0]"
                        />
                        <InputError class="mt-1" :message="form.errors.apk_file" />
                    </div>

                    <label class="flex items-center gap-2 text-sm text-arka-text">
                        <input v-model="form.set_as_current" type="checkbox" class="rounded border-arka-border text-arka-primary" />
                        Marcar como la versión actual apenas se suba
                    </label>

                    <PrimaryButton type="submit" :disabled="form.processing">
                        {{ form.processing ? 'Subiendo…' : 'Subir versión' }}
                    </PrimaryButton>
                </form>

                <div class="rounded-arka border border-arka-border bg-arka-card">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-arka-border text-xs uppercase text-arka-text-muted">
                            <tr>
                                <th class="px-4 py-3">Versión</th>
                                <th class="px-4 py-3">Tamaño</th>
                                <th class="px-4 py-3">Subida por</th>
                                <th class="px-4 py-3">Fecha</th>
                                <th class="px-4 py-3"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="release in releases" :key="release.id" class="border-b border-arka-border last:border-0">
                                <td class="px-4 py-3">
                                    <span class="font-medium text-arka-text">{{ release.version }}</span>
                                    <span class="text-arka-text-muted"> · build {{ release.build_number }}</span>
                                    <span
                                        v-if="release.is_current"
                                        class="ml-2 inline-flex items-center rounded-full bg-arka-primary/15 px-2 py-0.5 text-[11px] font-semibold text-arka-primary"
                                    >Actual</span>
                                    <p v-if="release.release_notes" class="mt-0.5 text-xs text-arka-text-muted">{{ release.release_notes }}</p>
                                </td>
                                <td class="px-4 py-3 text-arka-text-muted">{{ release.file_size_mb }} MB</td>
                                <td class="px-4 py-3 text-arka-text-muted">{{ release.uploaded_by ?? '—' }}</td>
                                <td class="px-4 py-3 text-arka-text-muted">{{ new Date(release.created_at).toLocaleDateString('es-EC') }}</td>
                                <td class="px-4 py-3 text-right">
                                    <div class="flex items-center justify-end gap-2">
                                        <a
                                            :href="route('courier-app.download.specific', release.id)"
                                            class="text-xs font-medium text-arka-primary underline"
                                        >Descargar</a>
                                        <SecondaryButton v-if="!release.is_current" class="text-xs" @click="makeCurrent(release)">
                                            Marcar como actual
                                        </SecondaryButton>
                                        <DangerButton v-if="!release.is_current" class="text-xs" @click="destroyRelease(release)">
                                            Borrar
                                        </DangerButton>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="releases.length === 0">
                                <td colspan="5" class="px-4 py-6 text-center text-arka-text-muted">Todavía no subiste ninguna versión.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>
