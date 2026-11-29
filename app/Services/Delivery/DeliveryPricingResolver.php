<?php

namespace App\Services\Delivery;

use App\Models\Business;
use App\Models\Country;
use App\Models\DeliveryPricingSetting;

/**
 * Jerarquía de tarifa de delivery (vertical Delivery, Fase 7) — negocio
 * (tarifa negociada) > plataforma por país. Sin rama de cooperativa
 * todavía (ver DeliveryPricingSetting::deliveryCooperative() y la columna
 * en su migración): ningún negocio usa una cooperativa como pool aún, así
 * que esa fila nunca tendría de dónde resolverse — se deja la columna
 * lista para cuando exista, en vez de construir una rama muerta.
 */
class DeliveryPricingResolver
{
    public static function forBusiness(Business $business): DeliveryPricingSetting
    {
        $business->loadMissing('user');

        return DeliveryPricingSetting::query()->where('business_id', $business->id)->first()
            ?? self::forCountry($business->user->country() ?? Country::default());
    }

    public static function forCountry(Country $country): DeliveryPricingSetting
    {
        return DeliveryPricingSetting::query()->where('country_id', $country->id)->firstOrFail();
    }
}
