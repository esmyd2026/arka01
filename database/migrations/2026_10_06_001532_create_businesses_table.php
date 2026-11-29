<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Base de la vertical Delivery (documento de producto del usuario,
     * Fase 3 "Core Delivery"): un Negocio es una cuenta organizacional
     * exclusiva, calco de App\Models\Cooperative — NO reemplaza ni toca
     * nada del dominio de pasajeros, vive en tablas propias nuevas. El
     * negocio construye su propia red de motorizados de confianza
     * (delivery_fleets) y puede respaldarse en una cooperativa de
     * motorizados o en la red general cuando su flota no alcance.
     */
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->uuid('public_id')->nullable()->unique();
            $table->string('name');
            $table->string('legal_name')->nullable();
            // Identificador tributario genérico (RUC/NIT/CUIT según país) —
            // a diferencia de Cooperative::ruc (13 dígitos fijos, Ecuador
            // nomás), Delivery ya nace pensado para cualquier país, ver
            // App\Models\Country de esta misma sesión.
            $table->string('tax_id', 20)->nullable()->unique();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('status')->default('pending'); // pending|approved|rejected|suspended
            $table->text('rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('businesses');
    }
};
