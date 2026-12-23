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
        Schema::table('delivery_pricing_settings', function (Blueprint $table) {
            // Pedido de un integrador externo (dpikeos): la cotización debe
            // poder responder "está fuera de alcance" con un mensaje claro,
            // no solo calcular un precio para cualquier distancia por
            // disparatada que sea. Nulo = sin límite (comportamiento actual,
            // nadie lo pierde hasta que un admin lo configure a propósito).
            $table->decimal('max_distance_km', 6, 2)->nullable()->after('rate_per_km');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('delivery_pricing_settings', function (Blueprint $table) {
            $table->dropColumn('max_distance_km');
        });
    }
};
