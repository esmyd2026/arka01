<script setup>
import { Head, Link } from '@inertiajs/vue3';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';

// Arka01 Delivery (pedido explícito del usuario): sección pública propia,
// separada de la portada de pasajeros (Welcome.vue) — acá conviven los dos
// públicos de esta vertical: negocios que quieren integrar su sistema (ver
// Public/Delivery/ApiDocs.vue) y motorizados que buscan la app.
defineProps({
    currentRelease: { type: Object, default: null },
});
</script>

<template>
    <Head title="Arka01 Delivery — API para negocios y app para motorizados" />

    <div class="min-h-dvh bg-arka-base">
        <header class="flex items-center justify-between gap-4 border-b border-arka-border px-4 py-4 sm:px-8">
            <Link href="/" aria-label="Ir al inicio">
                <ApplicationLogo size="h-9" />
            </Link>
            <nav class="flex items-center gap-4 text-sm font-semibold text-arka-text-muted">
                <Link href="/" class="transition hover:text-arka-primary">Arka01</Link>
                <Link :href="route('register')" class="rounded-lg bg-arka-primary px-3.5 py-2 text-xs text-white transition hover:bg-arka-primary-bright">Crear cuenta</Link>
            </nav>
        </header>

        <main class="mx-auto max-w-5xl px-4 py-12 sm:px-8">
            <div class="text-center">
                <p class="text-xs font-bold uppercase tracking-[0.2em] text-arka-primary">Arka01 Delivery</p>
                <h1 class="mt-2 text-3xl font-bold text-arka-text sm:text-4xl">La red que mueve tus pedidos en vivo</h1>
                <p class="mx-auto mt-3 max-w-2xl text-arka-text-muted">
                    Negocios que despachan por su cuenta, motorizados que entregan, y una API para conectar todo con tu propio sistema.
                </p>
            </div>

            <div class="mt-10 grid grid-cols-1 gap-6 sm:grid-cols-2">
                <!-- Negocios / desarrolladores -->
                <div class="flex flex-col rounded-2xl border border-arka-border bg-arka-card p-6 sm:p-8">
                    <span class="grid h-11 w-11 place-items-center rounded-xl bg-arka-primary/12 text-arka-primary">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m8 16-4-4 4-4m8 0 4 4-4 4m-2-10-4 16" /></svg>
                    </span>
                    <h2 class="mt-4 text-xl font-semibold text-arka-text">¿Sos un negocio o un desarrollador?</h2>
                    <p class="mt-2 flex-1 text-sm text-arka-text-muted">
                        Conectá tu sistema de pedidos (tienda, app, punto de venta) con nuestra API: creá entregas, recibí el
                        link de seguimiento para tu cliente, y enterate de cada cambio de estado por webhook.
                    </p>
                    <Link
                        :href="route('delivery.api-docs')"
                        class="mt-6 inline-flex items-center justify-center rounded-xl bg-arka-primary px-5 py-3 text-sm font-semibold text-white transition hover:bg-arka-primary-bright"
                    >
                        Ver documentación de la API &rarr;
                    </Link>
                </div>

                <!-- Motorizados -->
                <div class="flex flex-col rounded-2xl border border-arka-border bg-arka-card p-6 sm:p-8">
                    <span class="grid h-11 w-11 place-items-center rounded-xl bg-arka-primary/12 text-arka-primary">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="6" cy="18" r="2.5" /><circle cx="17" cy="18" r="2.5" /><path stroke-linecap="round" stroke-linejoin="round" d="M6 18h8l-2-9H9m8 9h-2M6 9h4l2 4" /></svg>
                    </span>
                    <h2 class="mt-4 text-xl font-semibold text-arka-text">¿Sos motorizado?</h2>
                    <p class="mt-2 flex-1 text-sm text-arka-text-muted">
                        Conectate a pedidos de negocios cerca tuyo, llevá el control de tus entregas y tu billetera, todo
                        desde la app — directo en tu teléfono, sin pasar por la tienda de aplicaciones.
                    </p>
                    <template v-if="currentRelease">
                        <a
                            :href="route('courier-app.download')"
                            class="mt-6 inline-flex items-center justify-center rounded-xl bg-arka-primary px-5 py-3 text-sm font-semibold text-white transition hover:bg-arka-primary-bright"
                        >
                            Descargar la app (v{{ currentRelease.version }}) &darr;
                        </a>
                        <p class="mt-2 text-xs text-arka-text-muted">{{ currentRelease.file_size_mb }} MB · Android</p>
                        <p v-if="currentRelease.release_notes" class="mt-1 text-xs text-arka-text-muted">{{ currentRelease.release_notes }}</p>
                    </template>
                    <p v-else class="mt-6 text-sm text-arka-text-muted">
                        La app todavía no está disponible para descargar acá — escribinos por
                        <a href="#" class="text-arka-primary underline">WhatsApp</a> y te la pasamos directo.
                    </p>
                </div>
            </div>
        </main>
    </div>
</template>
