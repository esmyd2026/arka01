<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Entrega (vertical Delivery, Fase 5) — entidad central del dominio,
     * calco conceptual de `rides`/`ride_requests` pero en una sola tabla
     * (una entrega no necesita el estado previo de "solicitud en
     * negociación" que sí tiene una carrera: el negocio la crea y queda
     * directo disponible para que un motorizado la reclame).
     *
     * `delivery_fleet_id`/`delivery_cooperative_id`/`offer_candidate_ids`/
     * `current_offer_expires_at` quedan listos para el motor de despacho
     * automático (Fase 6) y la cooperativa como pool alternativo — en esta
     * fase la asignación es manual: cualquier motorizado activo de la
     * flota del negocio puede reclamar la entrega desde su panel.
     */
    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->nullable()->unique();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();

            $table->foreignId('delivery_fleet_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('delivery_cooperative_id')->nullable()->constrained()->nullOnDelete();
            $table->string('dispatch_pool')->nullable();

            $table->foreignId('courier_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('offer_candidate_ids')->nullable();
            $table->timestamp('current_offer_expires_at')->nullable();

            $table->decimal('origin_lat', 10, 7);
            $table->decimal('origin_lng', 10, 7);
            $table->string('origin_address')->nullable();
            $table->decimal('destination_lat', 10, 7);
            $table->decimal('destination_lng', 10, 7);
            $table->string('destination_address')->nullable();

            $table->string('recipient_name');
            $table->string('recipient_phone')->nullable();
            $table->string('package_description')->nullable();
            $table->decimal('package_weight_kg', 8, 2)->nullable();

            $table->decimal('distance_km', 8, 2);
            $table->decimal('rate_per_km_snapshot', 8, 2)->nullable();
            $table->decimal('price', 10, 2)->nullable();

            $table->string('status')->default('created');

            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('to_pickup_at')->nullable();
            $table->timestamp('arrived_pickup_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('in_transit_at')->nullable();
            $table->timestamp('arrived_destination_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('failure_reason')->nullable();

            $table->timestamps();

            $table->index(['business_id', 'status']);
            $table->index(['delivery_fleet_id', 'status']);
            $table->index(['courier_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliveries');
    }
};
