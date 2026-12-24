<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pedido explícito del usuario: "asignación automática... pero eso sí,
     * yo lo puedo activar o no" — por defecto apagado (false), para no
     * cambiarle el comportamiento a ningún negocio existente sin que lo
     * decida a propósito (ver DeliveryDispatchAdvancer::offerExhaustedDeliveriesTo()).
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('auto_reassign_courier')->default(false)->after('delivery_cooperative_id');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('auto_reassign_courier');
        });
    }
};
