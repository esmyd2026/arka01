<?php

use App\Models\Country;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tarifa de delivery (vertical Delivery, Fase 7) — calco de
     * App\Models\PricingSetting, pero con jerarquía de tres niveles en vez
     * de una fila por país nomás: `business_id` (tarifa negociada con un
     * negocio puntual) > `delivery_cooperative_id` (todavía sin ningún
     * negocio usándola como pool — ver DeliveryDispatchCandidates, columna
     * lista para cuando eso exista) > `country_id` (default de la
     * plataforma). Exactamente un scope por fila — resuelto en la capa de
     * servicio (DeliveryPricingResolver), no con polimorfismo, mismo
     * criterio que el resto del proyecto.
     */
    public function up(): void
    {
        Schema::create('delivery_pricing_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('country_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('business_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_cooperative_id')->nullable()->unique()->constrained()->cascadeOnDelete();

            $table->decimal('rate_per_km', 8, 2);
            $table->decimal('minimum_fare', 8, 2)->default(0);
            $table->decimal('base_fee', 8, 2)->default(0);
            $table->unsignedSmallInteger('night_surcharge_percent')->default(20);
            $table->unsignedTinyInteger('night_starts_at')->default(20);
            $table->unsignedTinyInteger('night_ends_at')->default(6);

            $table->timestamps();
        });

        // Un país nuevo nunca debe quedar sin fila de tarifas de delivery —
        // mismo criterio que Admin\CountriesController::store() con
        // pricing_settings. Esto solo rellena los países que YA existían
        // antes de esta migración; los nuevos se siembran desde ahí.
        $now = now();
        $rows = Country::query()->get(['id'])->map(fn (Country $country) => [
            'country_id' => $country->id,
            'rate_per_km' => 0.50,
            'minimum_fare' => 0,
            'base_fee' => 0,
            'night_surcharge_percent' => 20,
            'night_starts_at' => 20,
            'night_ends_at' => 6,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        if ($rows) {
            DB::table('delivery_pricing_settings')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_pricing_settings');
    }
};
