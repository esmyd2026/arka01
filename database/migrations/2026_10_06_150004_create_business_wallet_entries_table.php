<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Billetera de pagos Delivery (negocio ↔ plataforma) — lo que el
     * negocio le debe a la plataforma por lo que ella ya le adelantó al
     * motorizado (pass-through, sin comisión: se factura exactamente lo
     * que se pagó). Se liquida semanal/mensual según el acuerdo de cada
     * negocio, nunca por entrega — ver
     * App\Services\Delivery\DeliveryLifecycle::recordWalletEntries() y
     * Admin\DeliveryWalletController::settleBusiness().
     */
    public function up(): void
    {
        Schema::create('business_wallet_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained()->cascadeOnDelete();
            $table->enum('direction', ['business_owes_platform', 'business_paid_platform']);
            $table->decimal('amount', 8, 2);
            $table->string('note')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('business_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_wallet_entries');
    }
};
