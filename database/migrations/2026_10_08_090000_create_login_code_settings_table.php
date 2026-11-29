<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Configuración de canales del login por código (pedido explícito del
     * usuario: que el canal de envío del código de login — WhatsApp, SMS,
     * email — sea configurable desde el admin en vez de estar hardcodeado,
     * ver App\Services\Auth\LoginCodeDispatcher). Tabla singleton, mismo
     * patrón que `whatsapp_settings`: siempre existe una sola fila,
     * sembrada acá mismo.
     *
     * Las credenciales de Twilio (SMS) se guardan cifradas, mismo criterio
     * que los campos sensibles de WhatsApp — y caen a `.env` como respaldo
     * si están vacías (ver App\Services\SmsConfig).
     */
    public function up(): void
    {
        Schema::create('login_code_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('whatsapp_enabled')->default(true);
            $table->boolean('sms_enabled')->default(false);
            $table->boolean('email_enabled')->default(true);
            // Orden en el que se intenta cada canal — el admin lo reordena
            // desde el panel. Default: WhatsApp primero (ya configurado en
            // este proyecto), SMS segundo, email como último recurso.
            // MySQL no permite DEFAULT en columnas JSON — se siembra el
            // valor en el INSERT de abajo, igual que el resto de la fila.
            $table->json('channel_priority');
            $table->text('twilio_account_sid')->nullable();
            $table->text('twilio_auth_token')->nullable();
            $table->string('twilio_from_number')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::table('login_code_settings')->insert([
            'channel_priority' => json_encode(['whatsapp', 'sms', 'email']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('login_code_settings');
    }
};
