<?php

namespace App\Http\Controllers;

use App\Models\BusinessApiKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel del negocio sobre sus propias API-keys (vertical Delivery, API
 * externa) — la key en texto plano se muestra UNA SOLA VEZ, al crearla
 * (`BusinessApiKey::generate()`); después solo queda visible su
 * `key_prefix`, nunca se puede recuperar la key completa de nuevo.
 */
class BusinessApiKeyController extends Controller
{
    public function index(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();

        return Inertia::render('Business/ApiKeys/Index', [
            'apiKeys' => $business->apiKeys()->latest()->get(),
        ]);
    }

    /**
     * Devuelve la vista directamente (no un redirect) para poder incluir
     * la key en texto plano como prop puntual de esta sola respuesta —
     * nunca se vuelve a mostrar después de este render.
     */
    public function store(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($business->isApproved(), 403, 'El negocio debe estar aprobado para generar API keys.');

        $validated = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $result = BusinessApiKey::generate($business->id, $validated['name']);

        return Inertia::render('Business/ApiKeys/Index', [
            'apiKeys' => $business->apiKeys()->latest()->get(),
            'newPlainTextKey' => $result['plainTextKey'],
        ]);
    }

    public function revoke(Request $request, BusinessApiKey $apiKey): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($apiKey->business_id === $business->id, 403);

        $apiKey->forceFill(['revoked_at' => now()])->save();

        return back()->with('status', 'API key revocada.');
    }
}
