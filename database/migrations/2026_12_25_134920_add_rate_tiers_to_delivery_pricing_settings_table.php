<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pedido explícito del usuario: "necesito que me ayudes con la tabla...
     * los rangos por kilómetro" — mismo patrón que
     * add_rate_tiers_to_delivery_cooperatives_table, pero para que el
     * NEGOCIO arme su propia tabla de tramos para lo que le cobra Arka01
     * por el envío (antes solo el admin podía tocar `rate_per_km`, por
     * país, sin tramos — ver DeliveryPricingSetting::priceForDistance()).
     * A diferencia de la cooperativa, acá un tramo que no cubre la
     * distancia NO es un error: cae al cálculo plano `rate_per_km` (pedido
     * explícito del usuario: "si el tramo no existe toma el cálculo por
     * costo por km") — por eso no hace falta validar continuidad/huecos.
     */
    public function up(): void
    {
        Schema::table('delivery_pricing_settings', function (Blueprint $table) {
            $table->json('rate_tiers')->nullable()->after('rate_per_km');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_pricing_settings', function (Blueprint $table) {
            $table->dropColumn('rate_tiers');
        });
    }
};
