<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Zona de riesgo (vertical Delivery, Fase 8) — polígono simple (array
     * de puntos lat/lng en JSON), sin extensión espacial de la base de
     * datos: el punto-en-polígono se resuelve en PHP puro (ver
     * App\Services\Geo\PointInPolygon), mismo criterio de "nada de
     * infraestructura nueva que pagar" que el resto del proyecto.
     */
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('country_id')->constrained()->cascadeOnDelete();
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('risk_level')->default('medium');
            $table->json('polygon');
            $table->boolean('blocks_delivery')->default(false);
            $table->unsignedSmallInteger('surcharge_percent')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['country_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zones');
    }
};
