<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Zonas de riesgo colaborativas (vertical Delivery) — pedido explícito
     * del usuario: "así como hace Waze con los radares o choques", cualquier
     * motorizado reporta un punto (no un polígono) y queda visible para
     * TODOS los motorizados, a diferencia de App\Models\CourierRiskZone
     * (privada, un filtro personal) y App\Models\DeliveryZone (polígono de
     * admin/negocio/cooperativa que afecta precio o bloquea la entrega).
     * Acá nunca cambia el precio ni bloquea nada — es solo una alerta.
     * El consenso vive en courier_hazard_report_votes (ver esa migración);
     * confirmations_count/dismiss_count son contadores desnormalizados para
     * no tener que agregar los votos en cada consulta de "reportes cerca".
     */
    public function up(): void
    {
        Schema::create('courier_hazard_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('category');
            $table->string('severity');
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->unsignedInteger('confirmations_count')->default(1);
            $table->unsignedInteger('dismiss_count')->default(0);
            $table->timestamp('expires_at');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_hazard_reports');
    }
};
