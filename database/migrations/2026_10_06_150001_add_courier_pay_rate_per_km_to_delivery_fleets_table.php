<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Billetera de pagos Delivery — tarifa que el NEGOCIO fija para pagarle
     * a los motorizados de su flota (nunca CourierProfile.rate_per_km, que
     * es solo lo que el motorizado declara, sin uso en ningún cálculo).
     * Nullable a propósito: mientras no se configure, el modo "la
     * plataforma paga" (ver businesses.delivery_payout_enabled_at) no
     * genera ningún movimiento de billetera — mismo criterio que
     * Cooperative cuando no configura sus dos tarifas.
     */
    public function up(): void
    {
        Schema::table('delivery_fleets', function (Blueprint $table) {
            $table->decimal('courier_pay_rate_per_km', 8, 2)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_fleets', function (Blueprint $table) {
            $table->dropColumn('courier_pay_rate_per_km');
        });
    }
};
