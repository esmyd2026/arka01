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
        Schema::table('login_code_settings', function (Blueprint $table) {
            // Pedido explícito del usuario: mientras no haya proveedor de
            // WhatsApp/SMS funcionando en producción, dejar entrar/registrar
            // igual, mostrando el código (que sigue siendo aleatorio, nunca
            // fijo) directo en la pantalla de quien lo pidió, en vez de
            // bloquear por completo. Controlable desde
            // /admin/integraciones/login-por-codigo, independiente de
            // APP_DEBUG.
            $table->boolean('bypass_verification_enabled')->default(false)->after('channel_priority');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('login_code_settings', function (Blueprint $table) {
            $table->dropColumn('bypass_verification_enabled');
        });
    }
};
