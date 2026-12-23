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
        Schema::table('delivery_cooperatives', function (Blueprint $table) {
            // Pedido explícito del usuario: que la cooperativa pueda armar
            // su propia tabla de costos POR TRAMO de distancia (ej. "de 0 a
            // 3 km cuesta 2.50"), en vez de una tarifa plana por cada km
            // (`rate_per_km`, ya existente). Array de
            // {from_km, to_km (null = "en adelante"), price} — null/vacío =
            // sigue usando `rate_per_km` (o, si tampoco está, la tarifa del
            // negocio/país) — nunca rompe lo que ya funcionaba.
            $table->json('rate_tiers')->nullable()->after('rate_per_km');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('delivery_cooperatives', function (Blueprint $table) {
            $table->dropColumn('rate_tiers');
        });
    }
};
