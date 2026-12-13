<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cooperativa elegida por el negocio como proveedor externo de
     * motorizados, alternativa a tener flota propia — mismo nivel
     * conceptual que delivery_fleet_id, nunca un atributo de la flota.
     * Nullable: por defecto un negocio no tiene ninguna elegida (ver
     * App\Services\Delivery\DeliveryCooperativeDirectoryFinder).
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->foreignId('delivery_cooperative_id')->nullable()->after('user_id')->constrained('delivery_cooperatives')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_cooperative_id');
        });
    }
};
