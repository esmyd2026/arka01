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
            // `dispatch_pool` ya existía (groundwork de la Fase 6, nullable,
            // nunca escrito hasta ahora) — DeliveryDispatchAdvancer la
            // empieza a usar de verdad recién ahora: 'fleet' al crear la
            // entrega; 'cooperative'/'public' solo si el negocio decide
            // ampliar a mano tras agotarse la flota (pedido explícito del
            // usuario: "que no deje de buscar... debería buscar también en
            // cooperativa o público" — nunca automático, es su decisión).
            //
            // Esto sí es nuevo: cuándo se agotó el pool actual sin
            // encontrar a nadie — null mientras sigue buscando o ya tiene
            // motorizado. Es lo que la pantalla del negocio usa para
            // mostrar "no encontramos en tu flota" en vez de quedarse en
            // silencio.
            $table->timestamp('pool_exhausted_at')->nullable()->after('dispatch_pool');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn('pool_exhausted_at');
        });
    }
};
