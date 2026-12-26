<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Country;
use App\Services\Delivery\DeliveryPricingResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Mantenimiento admin de tarifas de delivery por país (vertical Delivery,
 * Fase 7) — calco recortado de Admin\PricingSettingController, sin hora
 * pico (simplificación explícita del plan). Sin pantalla para tarifas
 * negociadas por negocio todavía (DeliveryPricingSetting.business_id) —
 * nadie pidió eso en esta ronda; la columna ya existe para cuando haga
 * falta, se asignaría a mano desde la base por ahora.
 */
class DeliveryPricingController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/DeliveryPricing/Index', [
            'countries' => Country::active()->values(),
        ]);
    }

    public function edit(Country $country): Response
    {
        return Inertia::render('Admin/DeliveryPricing/Edit', [
            'country' => $country,
            'settings' => DeliveryPricingResolver::forCountry($country),
        ]);
    }

    public function update(Request $request, Country $country): RedirectResponse
    {
        $validated = $request->validate([
            'rate_per_km' => ['required', 'numeric', 'min:0'],
            // Pedido de un integrador externo (dpikeos): que la cotización
            // pueda responder "fuera de alcance" — vacío/null = sin límite.
            'max_distance_km' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            // Pedido explícito del usuario: "que tenga un rango de
            // cobertura... por default 30 kilómetros a la redonda. Por
            // default para cualquier local" — a diferencia de
            // max_distance_km, este SÍ es obligatorio (siempre activo).
            'coverage_radius_km' => ['required', 'numeric', 'min:0', 'max:9999'],
            'minimum_fare' => ['required', 'numeric', 'min:0'],
            'base_fee' => ['required', 'numeric', 'min:0'],
            'night_surcharge_percent' => ['required', 'integer', 'min:0', 'max:200'],
            'night_starts_at' => ['required', 'integer', 'min:0', 'max:23'],
            'night_ends_at' => ['required', 'integer', 'min:0', 'max:23'],
        ]);

        DeliveryPricingResolver::forCountry($country)->update($validated);

        return back()->with('status', 'Tarifas de delivery actualizadas.');
    }
}
