<?php

namespace App\Http\Controllers;

use App\Models\CourierAppRelease;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sección pública de Arka01 Delivery (pedido explícito del usuario): hub
 * con dos públicos distintos — negocios que quieren integrar su sistema
 * con la API (ver apiDocs()), y motorizados que buscan la app para
 * descargar (ver CourierAppRelease).
 */
class DeliveryHubController extends Controller
{
    public function index(): Response
    {
        $release = CourierAppRelease::query()->where('is_current', true)->first();

        return Inertia::render('Public/Delivery/Index', [
            'currentRelease' => $release ? [
                'version' => $release->version,
                'build_number' => $release->build_number,
                'file_size_mb' => $release->fileSizeMb(),
                'release_notes' => $release->release_notes,
            ] : null,
        ]);
    }

    public function apiDocs(): Response
    {
        return Inertia::render('Public/Delivery/ApiDocs');
    }
}
