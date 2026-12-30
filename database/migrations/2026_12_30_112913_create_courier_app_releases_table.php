<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * APK de la app de motorizados (Flutter) publicada para descarga desde
     * la web — pedido explícito del usuario: "permíteme subirla en una ruta
     * para cada vez que cambie la versión", nunca pisar el archivo anterior.
     * Cada fila es un archivo propio en disco (ver CourierAppRelease); solo
     * una puede ser `is_current` a la vez (la que de verdad se descarga
     * desde la página pública).
     */
    public function up(): void
    {
        Schema::create('courier_app_releases', function (Blueprint $table) {
            $table->id();
            $table->string('version');
            $table->unsignedInteger('build_number');
            $table->string('file_path');
            $table->unsignedBigInteger('file_size');
            $table->text('release_notes')->nullable();
            $table->boolean('is_current')->default(false);
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_app_releases');
    }
};
