<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Billetera de pagos Delivery — cómo se cobró esta entrega al momento
     * de entregarla. Hoy en la calle (confirmado por el usuario): en
     * 'efectivo' es el CLIENTE/destinatario quien le paga el valor
     * completo al motorizado directo, no el negocio. 'facturado' significa
     * que nadie cobró nada en el momento (queda pendiente según el acuerdo
     * del negocio). Nullable y solo relevante cuando el negocio tiene el
     * pago periódico activado — ver CourierDeliveryController::advance().
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('payment_method')->nullable()->after('original_delivery_id');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn('payment_method');
        });
    }
};
