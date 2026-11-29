<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Perfil de motorizado de la vertical Delivery (documento de producto
     * del usuario, Fase 3 "Core Delivery") — tabla 1:1 con `users`, PROPIA
     * (no se reusa `driver_profiles`: ese tiene demasiados campos atados a
     * llevar un pasajero — passenger_capacity, has_trunk, etc. — que no
     * aplican a un motorizado de reparto). Decisión ya confirmada por el
     * usuario: ser courier es una CAPACIDAD compatible con cualquier rol
     * (cliente o conductor), no una cuenta organizacional exclusiva — por
     * eso esta tabla nunca toca `users.role` (comparar con `businesses`).
     */
    public function up(): void
    {
        Schema::create('courier_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('vehicle_type')->default('moto'); // moto|bici|auto|a_pie
            $table->string('vehicle_plate')->nullable();
            $table->decimal('cargo_capacity_kg', 6, 2)->nullable();
            $table->string('identity_document_path')->nullable();
            $table->string('license_photo_path')->nullable();
            $table->string('vehicle_registration_path')->nullable();
            $table->string('verification_status')->default('pending'); // pending|approved|rejected
            $table->text('verification_rejection_reason')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('rate_per_km', 8, 2)->default(0);
            $table->decimal('minimum_fare', 8, 2)->nullable();
            $table->boolean('accepts_cash')->default(true);
            $table->boolean('accepts_transfer')->default(false);
            $table->boolean('is_available')->default(false);
            // Mismo criterio que DriverProfile.is_public: si aparece en la
            // red general de couriers cuando ningún negocio lo tiene en su
            // flota propia ni en una cooperativa de motorizados.
            $table->boolean('is_public')->default(false);
            $table->decimal('current_lat', 10, 7)->nullable();
            $table->decimal('current_lng', 10, 7)->nullable();
            $table->timestamp('location_updated_at')->nullable();
            // Radio propio opcional — el tope real nunca puede superar
            // site_settings.max_delivery_request_distance_km (ver
            // CourierProfile::isWithinRangeOf(), calco de DriverProfile).
            $table->unsignedInteger('max_request_distance_km')->nullable();
            $table->timestamp('suspended_at')->nullable();   // moderación admin
            $table->timestamp('deactivated_at')->nullable(); // pausa propia, calco DriverProfile
            $table->string('invite_code', 12)->unique();
            $table->timestamps();

            $table->index(['verification_status', 'is_available']);
        });

        // No hay backfill: tabla nueva, sin filas previas.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('courier_profiles');
    }
};
