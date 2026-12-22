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
        Schema::table('deliveries', function (Blueprint $table) {
            // Pedido de un integrador externo (dpikeos, bot de pedidos por
            // WhatsApp): cuando el pedido es "para otra persona", quien
            // escribe y paga por WhatsApp no siempre es quien recibe en la
            // puerta — `recipient_name`/`recipient_phone` deben seguir
            // siendo SIEMPRE de quien recibe (es a quien el motorizado
            // encuentra y puede coordinar en el lugar), y este contacto
            // secundario (quien hizo/pagó el pedido) queda como respaldo
            // para que el motorizado tenga a quién llamar si el
            // destinatario no responde.
            $table->string('secondary_contact_name')->nullable()->after('recipient_phone');
            $table->string('secondary_contact_phone')->nullable()->after('secondary_contact_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn(['secondary_contact_name', 'secondary_contact_phone']);
        });
    }
};
