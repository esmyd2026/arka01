<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pedido explícito del usuario: que un motorizado pueda marcar sus
     * propias zonas de riesgo — a diferencia de las de negocio/cooperativa
     * (que bloquean o recargan la entrega para TODOS), esta es un filtro
     * personal: el despacho automático simplemente no se la ofrece a ESE
     * motorizado si el origen o destino cae en su zona (confirmado con el
     * usuario) — por eso no tiene risk_level/blocks_delivery/surcharge_percent,
     * ninguno de esos conceptos aplica acá.
     */
    public function up(): void
    {
        Schema::create('courier_risk_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('courier_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->json('polygon');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['courier_user_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_risk_zones');
    }
};
