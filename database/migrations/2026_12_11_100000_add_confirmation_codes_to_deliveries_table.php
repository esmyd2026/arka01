<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Códigos de confirmación (vertical Delivery) — pickup_code lo tiene el
     * negocio (se lo dicta al motorizado al llegar al local), delivery_code
     * lo tiene el destinatario (se lo da al motorizado al recibir el
     * pedido). Se generan en Delivery::booted()::creating(), junto al
     * public_id ya existente.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('pickup_code', 6)->nullable()->after('public_id');
            $table->string('delivery_code', 6)->nullable()->after('pickup_code');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn(['pickup_code', 'delivery_code']);
        });
    }
};
