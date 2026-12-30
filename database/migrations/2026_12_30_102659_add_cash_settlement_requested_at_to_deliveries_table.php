<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pedido explícito del usuario: "no es limitante que el motorizado sea
     * quien solicite [la confirmación de pago]... lo puede hacer de una vez
     * el local" — separa el AVISO del motorizado (este campo nuevo, ver
     * DeliveryLifecycle::requestCashSettlement()) de la CONFIRMACIÓN real
     * del negocio (cash_settled_at, que ahora solo la pone
     * DeliveryLifecycle::confirmCashSettlement(), nunca el motorizado
     * directo).
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->timestamp('cash_settlement_requested_at')->nullable()->after('cash_settled_at');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn('cash_settlement_requested_at');
        });
    }
};
