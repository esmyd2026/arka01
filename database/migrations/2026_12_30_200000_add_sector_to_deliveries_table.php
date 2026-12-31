<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sector/barrio de origen y destino (pedido explícito del usuario: que
     * la dirección sea más descriptiva para el motorizado — "si va a
     * Mapasingue, que diga Mapasingue" — en vez de solo la dirección cruda,
     * que a veces viene vacía o poco clara). Se completa con lo que Google
     * Places ya devuelve (sublocality/neighborhood) cuando lo tiene
     * mapeado, y si no, de forma automática en segundo plano con OpenStreetMap
     * Nominatim — ver App\Jobs\ResolveDeliverySector, mismo criterio gratis
     * que App\Jobs\ResolveRegistrationNeighborhood. Nullable: null = todavía
     * no se pudo resolver ninguno de los dos, nunca bloquea la entrega.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('origin_sector', 150)->nullable()->after('origin_address');
            $table->string('destination_sector', 150)->nullable()->after('destination_address');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn(['origin_sector', 'destination_sector']);
        });
    }
};
