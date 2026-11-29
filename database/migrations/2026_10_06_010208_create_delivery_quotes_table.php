<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cotización de una entrega (vertical Delivery, Fase 7) — preview de
     * precio ANTES de confirmar la entrega de verdad, calco del desglose de
     * App\Services\PriceCalculator::suggestedPrice() pero con su propia
     * tabla porque acá sí se persiste cada cotización (trazabilidad de qué
     * vio el negocio antes de decidir). `risk_surcharge` queda en 0 hasta la
     * Fase 8 (zonas de riesgo). El vínculo "esta cotización se convirtió en
     * esta entrega" es una migración separada posterior (evita una FK
     * circular con `deliveries`, que todavía no existía cuando se diseñó
     * esto) — por ahora cotizar y crear son dos pasos independientes.
     */
    public function up(): void
    {
        Schema::create('delivery_quotes', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->nullable()->unique();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_branch_id')->nullable()->constrained()->nullOnDelete();

            $table->decimal('origin_lat', 10, 7);
            $table->decimal('origin_lng', 10, 7);
            $table->string('origin_address')->nullable();
            $table->decimal('destination_lat', 10, 7);
            $table->decimal('destination_lng', 10, 7);
            $table->string('destination_address')->nullable();

            $table->decimal('distance_km', 8, 2);
            $table->decimal('base_price', 10, 2);
            $table->decimal('night_surcharge', 10, 2)->default(0);
            $table->decimal('risk_surcharge', 10, 2)->default(0);
            $table->decimal('total_price', 10, 2);
            $table->json('breakdown')->nullable();
            $table->timestamp('expires_at');

            $table->timestamps();

            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_quotes');
    }
};
