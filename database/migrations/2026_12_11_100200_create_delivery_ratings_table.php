<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Calificación del motorizado por el destinatario (vertical Delivery) —
     * calco recortado de `reviews` (pasajeros), pero sin ningún user_id:
     * quien califica acá no tiene cuenta, llega por el link público firmado
     * de seguimiento. Una sola calificación por entrega (no bidireccional:
     * el motorizado nunca califica al destinatario).
     */
    public function up(): void
    {
        Schema::create('delivery_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_ratings');
    }
};
