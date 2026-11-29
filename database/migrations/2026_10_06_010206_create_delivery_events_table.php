<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Trazabilidad append-only de una entrega (vertical Delivery, Fase 5) —
     * sin equivalente del lado de pasajeros: `rides`/`ride_requests` solo
     * guardan una columna de timestamp por hito (`started_at`, `arrived_at`,
     * etc.), sin historial de intentos ni de quién/dónde. Esta tabla sí
     * guarda una fila POR evento, nunca se actualiza ni se borra.
     */
    public function up(): void
    {
        Schema::create('delivery_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->string('event');
            $table->foreignId('caused_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['delivery_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_events');
    }
};
