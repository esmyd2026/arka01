<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pedido explícito del usuario: "permite que el negocio pueda colocar
     * el tiempo de vencimiento de cada solicitud que se le envía a un
     * motorizado" — antes era fijo en 30s
     * (DeliveryDispatchAdvancer::OFFER_SECONDS). `0` es "sin límite" (la
     * oferta nunca vence sola, el negocio la reasigna a mano cuando
     * quiera) — nunca NULL, para no confundirlo con "todavía no se
     * configuró" (acá siempre hay un valor, 30 por defecto, igual que el
     * comportamiento de siempre).
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->unsignedSmallInteger('offer_timeout_seconds')->default(30)->after('auto_reassign_courier');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('offer_timeout_seconds');
        });
    }
};
