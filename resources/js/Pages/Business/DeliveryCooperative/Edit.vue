<script setup>
import { ref } from 'vue';
import { useForm, router, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import { confirmDialog } from '@/Utils/confirmDialog';

// Cooperativa de motorizados como proveedor externo, alternativa a tener
// flota propia (vertical Delivery) — reemplaza cualquier elección previa,
// nunca se acumulan varias (a diferencia de una flota, que sí admite
// muchos miembros).
const props = defineProps({
    cooperatives: { type: Array, required: true },
    current: { type: Object, default: null },
});

const selected = ref(props.current?.id ?? null);
const form = useForm({ delivery_cooperative_id: null });

function save() {
    form.delivery_cooperative_id = selected.value;
    form.post(route('business.delivery-cooperative.update'), { preserveScroll: true });
}

async function remove() {
    if (! (await confirmDialog('¿Dejar de usar esta cooperativa como respaldo?'))) return;
    router.delete(route('business.delivery-cooperative.destroy'), { preserveScroll: true });
}
</script>

<template>
    <Head title="Cooperativa de respaldo" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-arka-text leading-tight">Cooperativa de respaldo</h2>
        </template>

        <div class="py-12">
            <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="p-4 sm:p-6 bg-arka-card shadow rounded-arka space-y-4">
                    <p class="text-sm text-arka-text-muted">
                        Cuando tu flota propia se agota sin encontrar un motorizado disponible, puedes ampliar la búsqueda a una
                        cooperativa específica. Elige cuál — reemplaza a la que tuvieras antes.
                    </p>

                    <div v-if="current" class="p-3 rounded-arka bg-arka-primary/10 text-sm text-arka-text">
                        Cooperativa actual: <span class="font-medium">{{ current.name }}</span>
                    </div>

                    <div v-if="cooperatives.length" class="space-y-2">
                        <label
                            v-for="cooperative in cooperatives"
                            :key="cooperative.id"
                            class="flex items-center gap-3 p-3 rounded-arka border cursor-pointer"
                            :class="selected === cooperative.id ? 'border-arka-primary bg-arka-primary/5' : 'border-arka-border'"
                        >
                            <input type="radio" :value="cooperative.id" v-model="selected" class="text-arka-primary" />
                            <span class="text-arka-text">{{ cooperative.name }}</span>
                        </label>
                    </div>
                    <p v-else class="text-sm text-arka-text-muted">Todavía no hay ninguna cooperativa de motorizados aprobada en la plataforma.</p>

                    <div class="flex flex-wrap gap-2 pt-2">
                        <PrimaryButton :disabled="!selected || form.processing" @click="save">Guardar</PrimaryButton>
                        <DangerButton v-if="current" type="button" @click="remove">Quitar cooperativa de respaldo</DangerButton>
                        <Link :href="route('business.fleet.index')" class="self-center text-sm text-arka-text-muted hover:text-arka-text">
                            &larr; Volver a mi flota
                        </Link>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
