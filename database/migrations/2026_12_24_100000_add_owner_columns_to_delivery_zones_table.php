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
        Schema::table('delivery_zones', function (Blueprint $table) {
            // Pedido explícito del usuario: "así mismo como el admin hace
            // las zonas de riesgo, también las empresas... y las
            // cooperativas... creen sus propias zonas de riesgo" — una
            // zona sin dueño (ambas columnas null) es la de admin, global,
            // de siempre. Con dueño, es SOLO de ese negocio/cooperativa —
            // ver App\Services\Delivery\DeliveryZoneResolver, que resuelve
            // en cascada: negocio > cooperativa > admin (la primera lista
            // no vacía gana, nunca se combinan).
            $table->foreignId('business_id')->nullable()->after('city_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_cooperative_id')->nullable()->after('business_id')->constrained()->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('delivery_zones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_id');
            $table->dropConstrainedForeignId('delivery_cooperative_id');
        });
    }
};
