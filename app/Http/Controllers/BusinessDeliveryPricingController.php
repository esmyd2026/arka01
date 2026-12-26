<?php

namespace App\Http\Controllers;

use App\Models\DeliveryPricingSetting;
use App\Services\Delivery\DeliveryPricingResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tarifa de envío propia de un negocio (vertical Delivery) — pedido
 * explícito del usuario: antes el costo por km solo lo configuraba el
 * admin, por país (Admin\DeliveryPricingController), sin tabla de tramos;
 * acá el negocio arma la suya propia, calco recortado de
 * DeliveryCooperativeProfileController::update() (tabla de tramos), pero
 * con una regla distinta a propósito: un tramo que no cubre la distancia
 * NO es un error de validación — simplemente esa entrega cae al cálculo
 * plano `rate_per_km` (ver DeliveryPricingSetting::priceForDistance()), así
 * que la tabla puede ir creciendo de a poco sin tener que cubrir toda
 * distancia posible desde el primer día.
 */
class BusinessDeliveryPricingController extends Controller
{
    public function edit(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();
        $settings = DeliveryPricingResolver::forBusiness($business);
        $hasOwnSettings = $settings->business_id === $business->id;

        return Inertia::render('Business/DeliveryPricing/Edit', [
            'settings' => [
                'rate_per_km' => (float) $settings->rate_per_km,
                'base_fee' => (float) $settings->base_fee,
                'minimum_fare' => (float) $settings->minimum_fare,
                // Pedido explícito del usuario: "rango de cobertura...
                // por default para cualquier local" — se precarga con el
                // valor que ya aplica (propio o heredado del país) para
                // que el negocio pueda angostarlo o ampliarlo.
                'coverage_radius_km' => (float) $settings->coverage_radius_km,
                // Si el negocio nunca armó su propia tarifa, no se le copia
                // la tabla de tramos del país (esa es ajena, armada por el
                // admin para TODOS los negocios sin tarifa propia) — arranca
                // vacía para que decida la suya desde cero.
                'rate_tiers' => $hasOwnSettings ? $settings->rate_tiers : null,
            ],
            'hasOwnPricing' => $hasOwnSettings,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();

        $validated = Validator::make($request->all(), [
            'rate_per_km' => ['required', 'numeric', 'min:0'],
            'base_fee' => ['nullable', 'numeric', 'min:0'],
            'minimum_fare' => ['nullable', 'numeric', 'min:0'],
            'coverage_radius_km' => ['required', 'numeric', 'min:0', 'max:9999'],
            // "Dejar 'hasta' vacío = en adelante" sigue siendo válido acá
            // (mismo formato de tramo), pero no es obligatorio: a
            // diferencia de la cooperativa, un hueco entre tramos (o no
            // tener ningún tramo "en adelante") es una decisión válida —
            // esa distancia simplemente usa `rate_per_km`.
            'rate_tiers' => ['nullable', 'array'],
            'rate_tiers.*.from_km' => ['required', 'numeric', 'min:0'],
            'rate_tiers.*.to_km' => ['nullable', 'numeric', 'gt:rate_tiers.*.from_km'],
            'rate_tiers.*.price' => ['required', 'numeric', 'min:0'],
        ])->after(function (\Illuminate\Validation\Validator $validator) use ($request) {
            $tiers = $request->input('rate_tiers');
            if (empty($tiers)) {
                return;
            }

            // Único chequeo que SÍ importa acá: dos tramos solapados son una
            // ambigüedad real (¿cuál precio manda para esa distancia?),
            // nunca algo deseado. Huecos entre tramos, en cambio, son
            // válidos a propósito (ver comentario de clase).
            $sorted = collect($tiers)->sortBy('from_km')->values();

            foreach ($sorted as $index => $tier) {
                if ($index === $sorted->count() - 1) {
                    continue;
                }

                $to = isset($tier['to_km']) && $tier['to_km'] !== '' && $tier['to_km'] !== null ? (float) $tier['to_km'] : null;
                $nextFrom = (float) ($sorted[$index + 1]['from_km'] ?? 0);

                if ($to === null || $to > $nextFrom) {
                    $validator->errors()->add('rate_tiers', 'Los tramos no pueden solaparse entre sí.');
                    break;
                }
            }
        })->validate();

        DeliveryPricingSetting::query()->updateOrCreate(
            ['business_id' => $business->id],
            [
                'rate_per_km' => $validated['rate_per_km'],
                'base_fee' => $validated['base_fee'] ?? 0,
                'minimum_fare' => $validated['minimum_fare'] ?? 0,
                'coverage_radius_km' => $validated['coverage_radius_km'],
                'rate_tiers' => ! empty($validated['rate_tiers'] ?? null) ? $validated['rate_tiers'] : null,
            ],
        );

        return back()->with('status', 'Tarifa de envío guardada.');
    }
}
