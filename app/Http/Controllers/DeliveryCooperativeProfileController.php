<?php

namespace App\Http\Controllers;

use App\Models\City;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Perfil de una Cooperativa de motorizados (vertical Delivery, Fase 4) —
 * calco recortado de BusinessProfileController.
 */
class DeliveryCooperativeProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();

        return Inertia::render('DeliveryCooperative/Profile', [
            'cooperative' => $cooperative,
            'cities' => City::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();

        if ($cooperative->status === 'suspended') {
            throw ValidationException::withMessages([
                'cooperative' => 'Esta cuenta está suspendida. Contacte a soporte.',
            ]);
        }

        $validated = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'tax_id' => ['nullable', 'string', 'max:20', Rule::unique('delivery_cooperatives', 'tax_id')->ignore($cooperative->id)],
            'main_address' => ['nullable', 'string', 'max:255'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'stand_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'stand_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'max_request_distance_km' => ['nullable', 'integer', 'min:1', 'max:500'],
            'rate_per_km' => ['nullable', 'numeric', 'min:0'],
            // Tabla de tramos (pedido explícito del usuario: "las
            // cooperativas [puedan] construir su tabla de costos...
            // parametrizados, no directamente el costo por cada km") —
            // alternativa a `rate_per_km`: si se manda, reemplaza esa
            // tarifa plana al cotizar (ver DeliveryCooperative::priceForDistance()).
            // "Dejar 'hasta' vacío = en adelante" (último tramo abierto).
            'rate_tiers' => ['nullable', 'array'],
            'rate_tiers.*.from_km' => ['required', 'numeric', 'min:0'],
            'rate_tiers.*.to_km' => ['nullable', 'numeric', 'gt:rate_tiers.*.from_km'],
            'rate_tiers.*.price' => ['required', 'numeric', 'min:0'],
            'courier_pay_rate_per_km' => ['nullable', 'numeric', 'min:0'],
            'logo' => ['nullable', 'image', 'max:4096'],
        ])->after(function (\Illuminate\Validation\Validator $validator) use ($request) {
            $tiers = $request->input('rate_tiers');
            if (empty($tiers)) {
                return;
            }

            // Ordenados por "desde", sin huecos ni solapes, el primero
            // arrancando en 0 y el último siempre abierto ("en adelante")
            // — si no, una distancia fuera de la tabla quedaría sin precio
            // (ver DeliveryCooperative::priceForDistance(), que no inventa
            // un precio cuando ningún tramo cubre la distancia).
            $sorted = collect($tiers)->sortBy('from_km')->values();

            foreach ($sorted as $index => $tier) {
                $from = (float) ($tier['from_km'] ?? 0);
                $to = isset($tier['to_km']) && $tier['to_km'] !== '' && $tier['to_km'] !== null ? (float) $tier['to_km'] : null;
                $isLast = $index === $sorted->count() - 1;

                if ($index === 0 && $from != 0) {
                    $validator->errors()->add('rate_tiers', 'El primer tramo debe empezar en 0 km.');
                }

                if ($isLast && $to !== null) {
                    $validator->errors()->add('rate_tiers', 'El último tramo debe dejar "hasta" vacío (en adelante), para cubrir cualquier distancia mayor.');
                }

                if (! $isLast) {
                    $next = $sorted[$index + 1];
                    $nextFrom = (float) ($next['from_km'] ?? 0);

                    if ($to === null || $to != $nextFrom) {
                        $validator->errors()->add('rate_tiers', 'Los tramos no pueden tener huecos ni solaparse — el "hasta" de uno debe ser igual al "desde" del siguiente.');
                    }
                }
            }
        })->validate();

        $data = collect($validated)->except(['logo', 'rate_tiers'])->all();
        // Vacío (sin tramos) significa "seguir usando rate_per_km" — nunca
        // un array vacío guardado, que `priceForDistance()` interpretaría
        // distinto de null (empty([]) también es true, pero más claro
        // guardar null directamente para la UI).
        $data['rate_tiers'] = ! empty($validated['rate_tiers'] ?? null) ? $validated['rate_tiers'] : null;

        if ($request->hasFile('logo')) {
            if ($cooperative->logo_path) {
                Storage::disk('public')->delete($cooperative->logo_path);
            }
            $data['logo_path'] = $request->file('logo')->store('delivery-cooperatives/logos', 'public');
        }

        $cooperative->forceFill($data)->save();

        if ($cooperative->status === 'pending' && $cooperative->submitted_at === null) {
            $cooperative->forceFill(['submitted_at' => now()])->save();
        }

        return back()->with('status', 'Datos de la cooperativa guardados.');
    }
}
