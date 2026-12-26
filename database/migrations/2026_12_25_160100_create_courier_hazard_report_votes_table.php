<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Un voto por motorizado por reporte (puede cambiarlo de confirm a
     * dismiss o viceversa, por eso el único es la pareja completa) — ver
     * App\Services\Delivery\CourierHazardReportRegistrar, que es quien
     * decide cuándo sube confirmations_count/dismiss_count en
     * courier_hazard_reports a partir de estos votos.
     */
    public function up(): void
    {
        Schema::create('courier_hazard_report_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('courier_hazard_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('vote');
            $table->timestamps();

            // Nombre explícito y corto — el autogenerado por Laravel para
            // esta pareja de columnas supera el límite de 64 caracteres de
            // MySQL para nombres de índice (bug real, migración nunca
            // había corrido con éxito).
            $table->unique(['courier_hazard_report_id', 'courier_user_id'], 'hazard_report_votes_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_hazard_report_votes');
    }
};
