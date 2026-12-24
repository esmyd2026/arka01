<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Desglose del precio (pedido explícito del usuario: "el cliente, la
     * cooperativa, el motorizado y las empresas" deben poder ver cuánto es
     * el envío normal, cuánto el recargo nocturno y cuánto el recargo por
     * zona de riesgo, cada uno con su concepto en texto — hoy
     * DeliveryQuoteCalculator::calculate() ya CALCULA estos valores pero
     * se descartan al crear la entrega, solo queda el total en `price`).
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->decimal('base_price', 10, 2)->nullable()->after('price');
            $table->decimal('night_surcharge', 10, 2)->nullable()->default(0)->after('base_price');
            $table->unsignedTinyInteger('night_surcharge_percent')->nullable()->after('night_surcharge');
            $table->boolean('is_night')->default(false)->after('night_surcharge_percent');
            $table->decimal('risk_surcharge', 10, 2)->nullable()->default(0)->after('is_night');
            $table->unsignedTinyInteger('risk_surcharge_percent')->nullable()->after('risk_surcharge');
            // Nombre de la zona que aplicó el recargo (el que el admin/negocio/
            // cooperativa le puso a SU zona, ej. "Zona roja - El Guasmo") — es
            // el "motivo en texto" que pidió un integrador externo, no hace
            // falta un campo de texto libre aparte.
            $table->string('risk_zone_name')->nullable()->after('risk_surcharge_percent');
            // Snapshot (no referencia viva) de las zonas que matchearon al
            // crearse, para poder dibujar el trazado en el mapa de
            // seguimiento tal como era en ese momento — si el negocio edita
            // o borra la zona después, la entrega ya creada no debe cambiar
            // de versión bajo los pies.
            $table->json('risk_zones_snapshot')->nullable()->after('risk_zone_name');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn([
                'base_price', 'night_surcharge', 'night_surcharge_percent', 'is_night',
                'risk_surcharge', 'risk_surcharge_percent', 'risk_zone_name', 'risk_zones_snapshot',
            ]);
        });
    }
};
