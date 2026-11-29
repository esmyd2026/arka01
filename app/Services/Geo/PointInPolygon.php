<?php

namespace App\Services\Geo;

/**
 * Punto-en-polígono (vertical Delivery, Fase 8) — ray casting puro, sin
 * extensión espacial de la base de datos (pedido explícito del plan: "sin
 * extensión espacial, point-in-polygon en PHP puro"). Suficiente para
 * zonas de riesgo del tamaño de un barrio — no pretende ser exacto a nivel
 * geodésico (usa lat/lng como si fueran coordenadas planas, el error es
 * despreciable en distancias de este orden).
 */
class PointInPolygon
{
    /**
     * @param  array<int, array{lat: float, lng: float}>  $polygon  al menos 3 puntos, en orden (no hace falta cerrarlo repitiendo el primero)
     */
    public static function contains(float $lat, float $lng, array $polygon): bool
    {
        $count = count($polygon);

        if ($count < 3) {
            return false;
        }

        $inside = false;

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $latI = (float) $polygon[$i]['lat'];
            $lngI = (float) $polygon[$i]['lng'];
            $latJ = (float) $polygon[$j]['lat'];
            $lngJ = (float) $polygon[$j]['lng'];

            $crosses = ($latI > $lat) !== ($latJ > $lat);

            if ($crosses) {
                $intersectsLng = $lngI + ($lat - $latI) / ($latJ - $latI) * ($lngJ - $lngI);

                if ($lng < $intersectsLng) {
                    $inside = ! $inside;
                }
            }
        }

        return $inside;
    }
}
