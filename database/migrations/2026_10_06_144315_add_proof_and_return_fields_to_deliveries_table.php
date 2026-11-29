<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Evidencia fotográfica de entrega (vertical Delivery, Fase 6) — calco
     * de las columnas `payment_proof_*` de `rides`
     * (2026_09_01_100000_add_payment_verification_to_rides_table.php):
     * disco privado, optimizada por App\Services\PrivateImageOptimizer.
     *
     * Devoluciones: en vez de un sub-sistema paralelo con su propia
     * máquina de estados, una devolución es una Delivery NUEVA con
     * origen/destino invertidos — `is_return`/`original_delivery_id`
     * reusan todo el motor ya construido (DeliveryLifecycle,
     * DeliveryDispatchAdvancer, cotizador, tracking público, eventos) sin
     * duplicarlo.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('proof_photo_path')->nullable()->after('failure_reason');
            $table->string('proof_photo_mime')->nullable()->after('proof_photo_path');
            $table->unsignedInteger('proof_photo_original_size')->nullable()->after('proof_photo_mime');
            $table->unsignedInteger('proof_photo_stored_size')->nullable()->after('proof_photo_original_size');
            $table->timestamp('proof_photo_uploaded_at')->nullable()->after('proof_photo_stored_size');

            $table->boolean('is_return')->default(false)->after('proof_photo_uploaded_at');
            $table->foreignId('original_delivery_id')->nullable()->after('is_return')->constrained('deliveries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('original_delivery_id');
            $table->dropColumn([
                'proof_photo_path', 'proof_photo_mime', 'proof_photo_original_size',
                'proof_photo_stored_size', 'proof_photo_uploaded_at', 'is_return',
            ]);
        });
    }
};
