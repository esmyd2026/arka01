<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Pedido explícito del usuario: "tiene que ser un text area... que
        // tenga bastante longitud, porque puede ir toda la descripción del
        // pedido" — `string()` es VARCHAR(255) en MySQL, insuficiente para
        // un pedido con varios ítems. `text` permite hasta 64KB.
        Schema::table('deliveries', function (Blueprint $table) {
            $table->text('package_description')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('package_description')->nullable()->change();
        });
    }
};
