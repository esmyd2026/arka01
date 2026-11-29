<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Flota de confianza de un Negocio (vertical Delivery, documento de
     * producto del usuario, sección 5.1) — calco exacto de `fleets`, pero
     * el dueño es un Business, no un cliente de pasajeros. Tabla nueva,
     * aparte: no se reusa `fleets` para no mezclar la flota de pasajeros
     * de un cliente con la red de motorizados de un negocio.
     */
    public function up(): void
    {
        Schema::create('delivery_fleets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_fleets');
    }
};
