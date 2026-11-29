<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Calco de `fleet_members` — quién pertenece (o perteneció) a la flota
     * de un negocio. Nunca se borra una fila al salir un motorizado: se
     * cierra con `left_at` para conservar el historial completo.
     */
    public function up(): void
    {
        Schema::create('delivery_fleet_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_fleet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_user_id')->constrained('users')->cascadeOnDelete();

            $table->foreignId('added_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('joined_at');

            $table->timestamp('left_at')->nullable();
            $table->string('left_reason')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();

            // Mismo criterio que fleet_members.requests_disabled: el
            // motorizado puede pausar sin dar de baja — no entra a este
            // negocio puntual, sigue siendo miembro.
            $table->boolean('requests_disabled')->default(false);

            $table->timestamps();

            $table->index(['delivery_fleet_id', 'left_at']);
            $table->index(['courier_user_id', 'left_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_fleet_members');
    }
};
