<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cooperativa de motorizados (vertical Delivery, Fase 4) — calco
     * recortado de `cooperatives`: sin documentos de verificación, sin
     * billetera/cuentas bancarias, sin anti-captura ni despacho automático
     * propio (simplificaciones explícitas del plan, ninguna de esas reglas
     * de pasajeros entra en esta ronda). `tax_id` en vez de `ruc` — mismo
     * criterio que `businesses`, para que funcione en cualquier país.
     */
    public function up(): void
    {
        Schema::create('delivery_cooperatives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->uuid('public_id')->nullable()->unique();
            $table->string('name')->nullable();
            $table->string('legal_name')->nullable();
            $table->string('tax_id', 20)->nullable()->unique();
            $table->string('main_address')->nullable();
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('logo_path')->nullable();

            // Cobertura propia — mismo concepto que Cooperative::isWithinRangeOf(),
            // medido desde el "stand" de la cooperativa.
            $table->decimal('stand_lat', 10, 7)->nullable();
            $table->decimal('stand_lng', 10, 7)->nullable();
            $table->unsignedSmallInteger('max_request_distance_km')->nullable();

            // Tarifa y reparto con motorizados (pedido explícito del
            // usuario en el documento de producto): 'rate_per_km' es lo que
            // la cooperativa le cobra al negocio, 'courier_pay_rate_per_km'
            // lo que le paga a sus motorizados — la diferencia es su margen.
            $table->decimal('rate_per_km', 8, 2)->nullable();
            $table->decimal('courier_pay_rate_per_km', 8, 2)->nullable();

            $table->string('status')->default('pending');
            $table->text('rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_cooperatives');
    }
};
