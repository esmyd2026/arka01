<script setup>
import { Head, Link } from '@inertiajs/vue3';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';

// Documentación pública de la API de Delivery (pedido explícito del
// usuario: "con los pasos por bloque de la integración... indicando hasta
// la cuenta que debe crear para tomar la apikey y el secret"). Contenido
// fiel a Arka01_Delivery_Integracion_Piqueos.md y docs/openapi/delivery-api.yaml
// — esta página es la versión presentable al público, esos archivos siguen
// siendo la referencia técnica completa del repo.
const STATUS_ROWS = [
    ['searching_courier', 'Se creó, buscando motorizado', '—'],
    ['courier_assigned', 'Un motorizado aceptó la oferta', 'Mostrarle al cliente "ya tenés repartidor"'],
    ['to_pickup', 'El motorizado va en camino al local', '—'],
    ['arrived_pickup', 'El motorizado llegó al local', 'Avisale a tu cajero que dicte el pickup_code'],
    ['picked_up', 'El motorizado recogió el pedido (código correcto)', '—'],
    ['in_transit', 'En camino al cliente', 'Mostrale al cliente el tracking_url si no se lo mandaste antes'],
    ['arrived_destination', 'Llegó a la dirección del cliente', '—'],
    ['delivered', 'Entregado (el cliente dio su código)', 'Cerrar el pedido en tu sistema'],
    ['cancelled', 'Se canceló', 'cancellation_reason trae el motivo'],
    ['delivery_failed', 'No se pudo entregar', 'failure_reason trae el motivo — decidí si reintentar'],
];

const EXTRA_EVENTS = [
    ['cash_settlement_requested', 'El motorizado avisó que ya le entregó el efectivo al negocio', 'Aviso previo, opcional — útil para avisarle a tu equipo que hay que confirmar'],
    ['cash_settled', 'El NEGOCIO confirmó que recibió el efectivo', 'Usalo para marcar la liquidación como cerrada en tu sistema'],
];
</script>

<template>
    <Head title="Documentación de la API de Delivery — Arka01" />

    <div class="min-h-dvh bg-arka-base">
        <header class="flex items-center justify-between gap-4 border-b border-arka-border px-4 py-4 sm:px-8">
            <Link href="/" aria-label="Ir al inicio">
                <ApplicationLogo size="h-9" />
            </Link>
            <Link :href="route('delivery.hub')" class="text-sm font-semibold text-arka-text-muted transition hover:text-arka-primary">&larr; Arka01 Delivery</Link>
        </header>

        <main class="mx-auto max-w-3xl px-4 py-12 sm:px-8">
            <p class="text-xs font-bold uppercase tracking-[0.2em] text-arka-primary">Para negocios y desarrolladores</p>
            <h1 class="mt-2 text-3xl font-bold text-arka-text">Documentación de la API de Delivery</h1>
            <p class="mt-3 text-arka-text-muted">
                Conectá tu propio sistema de pedidos (tienda, e-commerce, punto de venta) para crear entregas, recibir el
                link de seguimiento de tus clientes y enterarte de cada cambio de estado por webhook.
            </p>

            <div class="mt-10 space-y-8">
                <!-- Paso 0 -->
                <section class="rounded-2xl border border-arka-border bg-arka-card p-6 sm:p-8">
                    <div class="flex items-center gap-3">
                        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-arka-primary text-sm font-bold text-white">0</span>
                        <h2 class="text-lg font-semibold text-arka-text">Creá tu cuenta de negocio en Arka01</h2>
                    </div>
                    <p class="mt-3 text-sm text-arka-text-muted">
                        Todo lo que sigue cuelga de <strong>una cuenta de negocio en Arka01</strong> — ahí vive la trazabilidad completa (flota, billetera, historial).
                    </p>
                    <ol class="mt-3 list-decimal space-y-1.5 pl-5 text-sm text-arka-text-muted">
                        <li>En <Link :href="route('register', { tipo: 'negocio' })" class="text-arka-primary underline">arka01.com/register</Link>, elegí el tipo de cuenta <strong>"Negocio"</strong>.</li>
                        <li>Completá los datos del negocio en <code class="rounded bg-arka-base px-1.5 py-0.5 text-xs">/negocio/perfil</code>.</li>
                        <li>Esperá a que un administrador de Arka01 <strong>apruebe</strong> la cuenta — hasta entonces no se puede crear ninguna entrega, ni por panel ni por API.</li>
                    </ol>
                </section>

                <!-- Paso 1 -->
                <section class="rounded-2xl border border-arka-border bg-arka-card p-6 sm:p-8">
                    <div class="flex items-center gap-3">
                        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-arka-primary text-sm font-bold text-white">1</span>
                        <h2 class="text-lg font-semibold text-arka-text">Generá tu API key y tu secret</h2>
                    </div>
                    <p class="mt-3 text-sm text-arka-text-muted">
                        Ya con la cuenta aprobada, entrá a <code class="rounded bg-arka-base px-1.5 py-0.5 text-xs">/negocio/api-keys</code> y creá una API key. Se muestra en texto plano
                        <strong>una sola vez</strong> — guardala en ese momento, no se puede volver a ver después.
                    </p>
                    <p class="mt-2 text-sm text-arka-text-muted">Esa key va en cada request, en el header:</p>
                    <pre class="mt-2 overflow-x-auto rounded-arka bg-arka-base p-3 text-xs text-arka-text">X-Api-Key: &lt;la key generada&gt;</pre>
                </section>

                <!-- Paso 2 -->
                <section class="rounded-2xl border border-arka-border bg-arka-card p-6 sm:p-8">
                    <div class="flex items-center gap-3">
                        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-arka-primary text-sm font-bold text-white">2</span>
                        <h2 class="text-lg font-semibold text-arka-text">(Opcional) Flota propia o cooperativa de respaldo</h2>
                    </div>
                    <p class="mt-3 text-sm text-arka-text-muted">
                        Si tenés motorizados de confianza, invitalos a tu flota desde <code class="rounded bg-arka-base px-1.5 py-0.5 text-xs">/negocio/flota</code>. Para que Arka01
                        busque en una cooperativa externa cuando tu flota no dé abasto, elegila desde <code class="rounded bg-arka-base px-1.5 py-0.5 text-xs">/negocio/cooperativa-delivery</code>.
                        Antes de crear un pedido podés consultar quién está disponible:
                    </p>
                    <pre class="mt-2 overflow-x-auto rounded-arka bg-arka-base p-3 text-xs text-arka-text">GET /api/external/v1/fleet</pre>
                    <pre class="mt-2 overflow-x-auto rounded-arka bg-arka-base p-3 text-xs text-arka-text">{
  "fleet_couriers": [
    { "courier_user_id": 12, "name": "Carlos Andrade", "phone": "0991234567", "is_available": true, "active_deliveries_count": 0 }
  ],
  "cooperative": { "id": 3, "name": "Cooperativa Norte" }
}</pre>
                    <p class="mt-2 text-xs text-arka-text-muted">
                        <code class="rounded bg-arka-base px-1 py-0.5">active_deliveries_count</code> dice cuántos pedidos lleva ahora mismo ese motorizado (0 = libre) — <code class="rounded bg-arka-base px-1 py-0.5">is_available</code> solo dice si está conectado, no si ya va cargando algo.
                    </p>
                </section>

                <!-- Paso 3 -->
                <section class="rounded-2xl border border-arka-border bg-arka-card p-6 sm:p-8">
                    <div class="flex items-center gap-3">
                        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-arka-primary text-sm font-bold text-white">3</span>
                        <h2 class="text-lg font-semibold text-arka-text">Creá una entrega cuando te llega un pedido</h2>
                    </div>
                    <pre class="mt-3 overflow-x-auto rounded-arka bg-arka-base p-3 text-xs text-arka-text">POST https://arka01.com/api/external/v1/deliveries</pre>

                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="text-arka-text-muted">
                                <tr class="border-b border-arka-border">
                                    <th class="py-2 pr-3">Tu dato</th>
                                    <th class="py-2 pr-3">Campo Arka01</th>
                                    <th class="py-2">Notas</th>
                                </tr>
                            </thead>
                            <tbody class="text-arka-text-muted">
                                <tr class="border-b border-arka-border"><td class="py-2 pr-3">Número de tu pedido</td><td class="py-2 pr-3 font-mono">external_order_number</td><td class="py-2">Clave para correlacionar — viaja de vuelta en la respuesta y en cada webhook</td></tr>
                                <tr class="border-b border-arka-border"><td class="py-2 pr-3">Dirección del local</td><td class="py-2 pr-3 font-mono">business_branch_id</td><td class="py-2">O <span class="font-mono">origin_lat/origin_lng/origin_address</span> si no registraste la sucursal</td></tr>
                                <tr class="border-b border-arka-border"><td class="py-2 pr-3">Dirección del cliente</td><td class="py-2 pr-3 font-mono">destination_lat/lng/address</td><td class="py-2"></td></tr>
                                <tr class="border-b border-arka-border"><td class="py-2 pr-3">Nombre / teléfono del cliente</td><td class="py-2 pr-3 font-mono">recipient_name/phone</td><td class="py-2">Siempre quien recibe en la puerta</td></tr>
                                <tr class="border-b border-arka-border"><td class="py-2 pr-3">Detalle del pedido</td><td class="py-2 pr-3 font-mono">package_description, order_items</td><td class="py-2">order_items: hasta 50 {name, quantity, notes}</td></tr>
                                <tr class="border-b border-arka-border"><td class="py-2 pr-3">Cómo paga el cliente</td><td class="py-2 pr-3 font-mono">order_payment_method</td><td class="py-2"><span class="font-mono">transfer</span> (ya pagado) o <span class="font-mono">cash</span> (cobra el motorizado)</td></tr>
                                <tr><td class="py-2 pr-3">Monto a cobrar en la puerta</td><td class="py-2 pr-3 font-mono">cash_to_collect</td><td class="py-2">Si no lo mandás, usa <span class="font-mono">order_total</span> por defecto</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <p class="mt-4 text-sm text-arka-text-muted">La respuesta (201) trae lo más importante para tu cliente final:</p>
                    <pre class="mt-2 overflow-x-auto rounded-arka bg-arka-base p-3 text-xs text-arka-text">{
  "public_id": "uuid",
  "pickup_code": "4821",
  "tracking_url": "https://arka01.com/entregas/seguir/&lt;uuid&gt;?signature=..."
}</pre>
                    <p class="mt-2 text-sm text-arka-text-muted">
                        <code class="rounded bg-arka-base px-1.5 py-0.5 text-xs">tracking_url</code> es el link público (válido 24h, sin cuenta) que muestra en vivo el estado de la entrega con mapa y calificación al final —
                        mandáselo a tu cliente apenas lo recibas.
                    </p>
                </section>

                <!-- Paso 4 -->
                <section class="rounded-2xl border border-arka-border bg-arka-card p-6 sm:p-8">
                    <div class="flex items-center gap-3">
                        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-arka-primary text-sm font-bold text-white">4</span>
                        <h2 class="text-lg font-semibold text-arka-text">Guardá el registro en tu lado</h2>
                    </div>
                    <p class="mt-3 text-sm text-arka-text-muted">Guardá <span class="font-mono">public_id</span> + <span class="font-mono">tracking_url</span> junto a tu propio pedido. Con eso podés:</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-arka-text-muted">
                        <li>Consultar el estado: <span class="font-mono">GET /api/external/v1/deliveries/{public_id}</span></li>
                        <li>Listar todas tus entregas: <span class="font-mono">GET /api/external/v1/deliveries</span></li>
                        <li>Cancelarla (solo antes de que el motorizado la recoja): <span class="font-mono">POST /api/external/v1/deliveries/{public_id}/cancel</span></li>
                    </ul>
                </section>

                <!-- Paso 5 -->
                <section class="rounded-2xl border border-arka-border bg-arka-card p-6 sm:p-8">
                    <div class="flex items-center gap-3">
                        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-arka-primary text-sm font-bold text-white">5</span>
                        <h2 class="text-lg font-semibold text-arka-text">Registrá tu webhook</h2>
                    </div>
                    <p class="mt-3 text-sm text-arka-text-muted">
                        Desde <code class="rounded bg-arka-base px-1.5 py-0.5 text-xs">/negocio/webhooks</code>, registrá la URL de tu backend. Arka01 manda un <span class="font-mono">POST</span> cada vez que la entrega cambia de estado:
                    </p>
                    <pre class="mt-2 overflow-x-auto rounded-arka bg-arka-base p-3 text-xs text-arka-text">X-Webhook-Signature: sha256=&lt;firma&gt;
X-Webhook-Event: &lt;uno de los 11 estados, o cash_settlement_requested/cash_settled&gt;</pre>
                    <p class="mt-3 text-sm text-arka-text-muted">Verificá la firma antes de confiar en el webhook:</p>
                    <pre class="mt-2 overflow-x-auto rounded-arka bg-arka-base p-3 text-xs text-arka-text">$esperado = hash_hmac('sha256', $rawBodyRecibido, $tuSecretGuardado);
$recibido = str_replace('sha256=', '', $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']);
if (! hash_equals($esperado, $recibido)) {
    // rechazar, no es de Arka01
}</pre>
                    <p class="mt-2 text-xs text-arka-text-muted">
                        Usá siempre una comparación de tiempo constante (<span class="font-mono">hash_equals</span> o el equivalente de tu lenguaje) — nunca <span class="font-mono">===</span> directo.
                        Si tu endpoint no responde 2xx, Arka01 reintenta 3 veces (10s, 60s, 5min) y después lo deja registrado en tu panel de webhooks.
                    </p>
                </section>

                <!-- Paso 6 -->
                <section class="rounded-2xl border border-arka-border bg-arka-card p-6 sm:p-8">
                    <div class="flex items-center gap-3">
                        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-arka-primary text-sm font-bold text-white">6</span>
                        <h2 class="text-lg font-semibold text-arka-text">Qué hacer con cada evento</h2>
                    </div>
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="text-arka-text-muted">
                                <tr class="border-b border-arka-border"><th class="py-2 pr-3">status</th><th class="py-2 pr-3">Qué pasó</th><th class="py-2">Acción típica</th></tr>
                            </thead>
                            <tbody class="text-arka-text-muted">
                                <tr v-for="row in STATUS_ROWS" :key="row[0]" class="border-b border-arka-border">
                                    <td class="py-2 pr-3 font-mono">{{ row[0] }}</td>
                                    <td class="py-2 pr-3">{{ row[1] }}</td>
                                    <td class="py-2">{{ row[2] }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="mt-4 text-sm text-arka-text-muted">Aparte de esos 11 estados, dos eventos más — el cobro contra entrega en dos pasos:</p>
                    <div class="mt-2 overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <tbody class="text-arka-text-muted">
                                <tr v-for="row in EXTRA_EVENTS" :key="row[0]" class="border-b border-arka-border last:border-0">
                                    <td class="py-2 pr-3 font-mono">{{ row[0] }}</td>
                                    <td class="py-2 pr-3">{{ row[1] }}</td>
                                    <td class="py-2">{{ row[2] }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Contacto -->
                <section class="rounded-2xl border border-arka-primary/30 bg-arka-primary/5 p-6 text-center sm:p-8">
                    <h2 class="text-lg font-semibold text-arka-text">¿Dudas sobre la integración?</h2>
                    <p class="mt-2 text-sm text-arka-text-muted">Escribinos a <a href="mailto:soporte@arka01.com" class="text-arka-primary underline">soporte@arka01.com</a> y te ayudamos a cablearla.</p>
                </section>
            </div>
        </main>
    </div>
</template>
