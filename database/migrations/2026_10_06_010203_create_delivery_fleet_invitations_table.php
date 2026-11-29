<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Calco de `fleet_invitations` — nadie entra a la flota de un negocio
     * sin invitación aceptada, en cualquiera de las dos direcciones: el
     * negocio invita a un motorizado, o el motorizado le pide unirse al
     * negocio (`initiated_by`). Sin la dirección 'referral' de pasajeros
     * (simplificación explícita del plan — no se pidió para Delivery).
     */
    public function up(): void
    {
        Schema::create('delivery_fleet_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_fleet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('invited_by')->constrained('users')->cascadeOnDelete();
            $table->enum('initiated_by', ['business', 'courier'])->default('business');

            $table->enum('status', ['pending', 'accepted', 'rejected', 'cancelled'])->default('pending');
            $table->string('message')->nullable();
            $table->timestamp('responded_at')->nullable();

            $table->timestamps();

            $table->index(['delivery_fleet_id', 'courier_user_id', 'status'], 'delivery_fleet_invitations_fleet_courier_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_fleet_invitations');
    }
};
