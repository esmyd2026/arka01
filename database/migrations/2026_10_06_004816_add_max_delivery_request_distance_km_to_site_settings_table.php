<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tope global de distancia para una entrega (vertical Delivery) — calco
     * exacto de max_ride_request_distance_km, pero en una columna PROPIA:
     * el usuario pidió explícitamente que delivery no comparta el tope con
     * pasajeros (son escalas de negocio distintas). 30 km de fábrica: un
     * motorizado típicamente cubre un radio más chico que un conductor de
     * pasajeros.
     */
    public function up(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->unsignedInteger('max_delivery_request_distance_km')->default(30)->after('max_ride_request_distance_km');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->dropColumn('max_delivery_request_distance_km');
        });
    }
};
