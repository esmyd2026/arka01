<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Calco recortado de `cooperative_driver_memberships` — vínculo entre
     * una cooperativa de motorizados y un courier, en cualquiera de las dos
     * direcciones (la cooperativa invita al motorizado, o el motorizado le
     * pide unirse), igual criterio que `delivery_fleet_invitations` pero en
     * una sola tabla (acá el estado de la invitación ES el estado del
     * vínculo, sin una tabla de miembros aparte).
     */
    public function up(): void
    {
        Schema::create('delivery_cooperative_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_cooperative_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('invited_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status')->default('pending');
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['delivery_cooperative_id', 'courier_user_id'], 'delivery_cooperative_courier_unique');
            $table->index(['courier_user_id', 'status']);
            $table->index(['delivery_cooperative_id', 'status'], 'delivery_cooperative_memberships_coop_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_cooperative_memberships');
    }
};
