<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pedido explícito del usuario: "si no estamos cubriendo Quito porque
     * solo tenemos sucursales en Guayaquil, y un cliente de Quito hace una
     * solicitud... que salga sin cobertura" — a diferencia de
     * `max_distance_km` (nullable, sin límite por defecto), este SÍ viene
     * activo desde el día uno (30km a la redonda de la sucursal más
     * cercana), porque el pedido fue justamente "que esté por default".
     */
    public function up(): void
    {
        Schema::table('delivery_pricing_settings', function (Blueprint $table) {
            $table->decimal('coverage_radius_km', 6, 2)->default(30)->after('max_distance_km');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_pricing_settings', function (Blueprint $table) {
            $table->dropColumn('coverage_radius_km');
        });
    }
};
