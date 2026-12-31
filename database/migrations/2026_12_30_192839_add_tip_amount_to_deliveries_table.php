<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Propina del destinatario al motorizado (pedido explícito del
     * usuario: botones de $0.50/$1/$1.50/$2/$3 en el seguimiento público)
     * — se suma al efectivo que el motorizado ya cobra en la puerta, nunca
     * pasa por la billetera del negocio/plataforma (es plata directo para
     * el motorizado, no hay nada que reconciliar). Nullable: null = todavía
     * no eligió, nunca se confunde con "0 a propósito".
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->decimal('tip_amount', 8, 2)->nullable()->after('cash_to_collect');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn('tip_amount');
        });
    }
};
