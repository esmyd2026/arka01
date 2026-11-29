<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Billetera de pagos Delivery (motorizado ↔ plataforma) — calco directo
     * de `cooperative_wallet_entries`, pero acá la plataforma SÍ mueve
     * plata real (le paga al motorizado cuando el negocio está en modo
     * "pago periódico"), así que además de las filas por entrega
     * (`delivery_id` presente) puede haber filas de liquidación manual que
     * registra el admin cuando efectivamente le transfiere al motorizado
     * (`delivery_id` null, `note` con el detalle) — ver
     * App\Services\Delivery\DeliveryLifecycle::recordWalletEntries() y
     * Admin\DeliveryWalletController::settleCourier().
     *
     * El saldo nunca se guarda como campo aparte, se calcula sumando estas
     * filas (App\Models\CourierWalletEntry::balanceFor()) — mismo criterio
     * que CooperativeWalletEntry.
     */
    public function up(): void
    {
        Schema::create('courier_wallet_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('courier_user_id')->constrained('users')->cascadeOnDelete();
            // Denormalizado desde la entrega, para poder filtrar/agrupar por
            // negocio sin tener que pasar por un join — mismo motivo que
            // cooperative_id en CooperativeWalletEntry.
            $table->foreignId('business_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained()->cascadeOnDelete();
            $table->enum('direction', ['platform_owes_courier', 'courier_owes_platform']);
            $table->decimal('amount', 8, 2);
            $table->string('note')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('courier_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_wallet_entries');
    }
};
