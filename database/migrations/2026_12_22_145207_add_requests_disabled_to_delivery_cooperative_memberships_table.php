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
        // Pedido explícito del usuario: "un motorizado puede pertenecer a
        // varias cooperativas... si pone todo, le van a llegar las de
        // todas, si pone las de una, le va a llegar solo las de una" —
        // mismo campo y mismo criterio que ya existe para flotas
        // (delivery_fleet_members.requests_disabled, ver
        // add_requests_disabled_to_fleet_members_table): el motorizado
        // pausa/reanuda ofertas de ESTA cooperativa puntual sin tener que
        // salir de ella.
        Schema::table('delivery_cooperative_memberships', function (Blueprint $table) {
            $table->boolean('requests_disabled')->default(false)->after('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('delivery_cooperative_memberships', function (Blueprint $table) {
            $table->dropColumn('requests_disabled');
        });
    }
};
