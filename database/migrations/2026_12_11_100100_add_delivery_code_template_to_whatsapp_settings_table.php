<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Plantilla de WhatsApp para mandarle al destinatario su código de
     * entrega (vertical Delivery) — calco de verification_template, misma
     * jerarquía admin → .env (ver App\Services\WhatsAppConfig).
     */
    public function up(): void
    {
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->string('delivery_code_template')->nullable()->after('verification_template');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->dropColumn('delivery_code_template');
        });
    }
};
