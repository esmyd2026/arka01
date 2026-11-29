<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reporte de un problema en una entrega (vertical Delivery, Fase 6) —
     * calco directo de App\Models\ExpressIncident: texto ligado a un
     * recurso, visible para el admin ante una disputa, sin foto adjunta
     * (la foto de evidencia va en `deliveries.proof_photo_*`, es un
     * concepto aparte — ver create_add_proof_and_return_fields migración).
     */
    public function up(): void
    {
        Schema::create('delivery_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reported_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type');
            $table->text('description');
            $table->timestamps();

            $table->index('delivery_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_incidents');
    }
};
