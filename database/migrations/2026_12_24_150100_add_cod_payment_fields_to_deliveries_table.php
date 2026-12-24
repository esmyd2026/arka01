<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pedido explícito del usuario (y de un integrador externo, en la
     * misma consulta): hoy `payment_method` ('efectivo'/'facturado', ver
     * add_payment_method_to_deliveries_table) solo lo decide el motorizado
     * AL ENTREGAR, y solo neta la TARIFA DE ENVÍO (price) — nunca el valor
     * del PEDIDO (order_total). Columnas nuevas, conocidas DESDE que se
     * crea la entrega:
     *   - order_payment_method: cómo paga el CLIENTE el pedido —
     *     'transfer' (ya pagado, el motorizado no cobra nada) o 'cash'
     *     (el motorizado cobra `cash_to_collect` al entregar).
     *   - cash_to_collect: cuánto cobrar — si no se manda y es 'cash', se
     *     completa con `order_total` al crear.
     *   - cash_settled_at: cuándo el motorizado confirmó que ya le
     *     entregó ese efectivo al negocio (null = todavía pendiente) — ver
     *     App\Services\Delivery\DeliveryWebhookNotifier, evento nuevo
     *     'cash_settled'.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('order_payment_method')->nullable()->after('order_items');
            $table->decimal('cash_to_collect', 10, 2)->nullable()->after('order_payment_method');
            $table->timestamp('cash_settled_at')->nullable()->after('cash_to_collect');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn(['order_payment_method', 'cash_to_collect', 'cash_settled_at']);
        });
    }
};
