<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Destino de webhooks salientes de un negocio (vertical Delivery, API
     * externa) — `secret` se usa para firmar cada envío con HMAC-SHA256
     * (mismo algoritmo que App\Http\Middleware\VerifyWhatsAppSignature,
     * pero firmando en vez de verificando), y se muestra en texto plano
     * SOLO al crearlo, igual criterio que `business_api_keys.key_hash`
     * pero acá sí hace falta guardarlo reversible porque hay que firmar
     * con él en cada envío, no solo compararlo — por eso no se hashea.
     */
    public function up(): void
    {
        Schema::create('business_webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('url');
            $table->string('secret', 64);
            $table->json('events')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['business_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_webhook_endpoints');
    }
};
