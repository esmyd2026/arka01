<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            // Pedido explícito del usuario (integración tipo Piqueo, API
            // externa B2B — ver Api\External\DeliveryController): un
            // negocio externo manda su propio número de pedido para poder
            // correlacionarlo con su sistema, nunca el id interno de Arka01.
            $table->string('external_order_number')->nullable()->after('public_id');
            // Lo que vale el PEDIDO (comida, productos) — distinto de
            // `price`, que siempre fue el costo del ENVÍO. Informativo
            // nomás: Arka01 nunca cobra sobre esto, es solo contexto para
            // el motorizado y el negocio (ej. cuánto cobrar si es contra
            // entrega).
            $table->decimal('order_total', 10, 2)->nullable()->after('price');
            // Detalle de productos con sus notas — [{name, quantity, notes}]
            // — lo que el negocio externo manda, se muestra tal cual al
            // motorizado (Courier/Deliveries/Show.vue).
            $table->json('order_items')->nullable()->after('order_total');
            // Notas generales del pedido (ej. "tocar el timbre dos veces"),
            // separado de `package_description` (qué es el paquete en sí).
            $table->text('notes')->nullable()->after('order_items');

            $table->index('external_order_number');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn(['external_order_number', 'order_total', 'order_items', 'notes']);
        });
    }
};
