<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pedido explícito del usuario: "que el motorizado pueda tomar una
     * foto cuando vaya a retirar el pedido al local" — hasta ahora
     * `proof_photo_*` (ver create_proof_and_return_fields migración) solo
     * se guardaba en la ENTREGA ('delivered'). Columnas paralelas para la
     * RECOGIDA ('picked_up'), mismo criterio que las ya existentes.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('pickup_photo_path')->nullable()->after('package_weight_kg');
            $table->string('pickup_photo_mime')->nullable()->after('pickup_photo_path');
            $table->unsignedInteger('pickup_photo_original_size')->nullable()->after('pickup_photo_mime');
            $table->unsignedInteger('pickup_photo_stored_size')->nullable()->after('pickup_photo_original_size');
            $table->timestamp('pickup_photo_uploaded_at')->nullable()->after('pickup_photo_stored_size');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn([
                'pickup_photo_path', 'pickup_photo_mime',
                'pickup_photo_original_size', 'pickup_photo_stored_size', 'pickup_photo_uploaded_at',
            ]);
        });
    }
};
