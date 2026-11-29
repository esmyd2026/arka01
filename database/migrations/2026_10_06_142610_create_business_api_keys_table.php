<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * API-key por negocio (vertical Delivery, API externa) — mismo criterio
     * que `personal_access_tokens` de Sanctum: nunca se guarda la key en
     * texto plano, solo su hash. `key_prefix` es lo único que el negocio
     * vuelve a ver después de crearla, para poder identificar cuál es cuál
     * en su propio panel sin tener que mostrar la key completa de nuevo.
     */
    public function up(): void
    {
        Schema::create('business_api_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('key_prefix', 12);
            $table->string('key_hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_api_keys');
    }
};
