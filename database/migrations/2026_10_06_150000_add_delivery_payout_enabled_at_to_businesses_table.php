<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Billetera de pagos Delivery — pedido explícito del usuario: la
     * plataforma le paga al motorizado cuando el negocio tiene un acuerdo
     * de pago periódico (semanal/mensual) con ELLA, en vez de pagarle
     * directo al motorizado. Es un fiado real (la plataforma adelanta
     * dinero), así que solo el admin lo activa a mano — mismo truco de
     * "presencia = activado" que ya usa `suspended_at` en esta misma
     * tabla (ver Business::isApproved()).
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->timestamp('delivery_payout_enabled_at')->nullable()->after('suspended_at');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('delivery_payout_enabled_at');
        });
    }
};
