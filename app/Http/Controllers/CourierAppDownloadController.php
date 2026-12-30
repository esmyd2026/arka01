<?php

namespace App\Http\Controllers;

use App\Models\CourierAppRelease;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Descarga pública del APK de la app de motorizados — pedido explícito del
 * usuario: "permíteme... colocar la apk para que la descarguen los
 * motorizados desde la página". Sin sesión, como el resto de los enlaces
 * públicos de Delivery (seguimiento, fotos de evidencia) — el archivo vive
 * en el disco 'local' (privado), nunca una URL directa del disco, mismo
 * criterio que DeliveryController::proofPhoto().
 */
class CourierAppDownloadController extends Controller
{
    public function current(): StreamedResponse
    {
        $release = CourierAppRelease::query()->where('is_current', true)->firstOrFail();

        return $this->stream($release);
    }

    public function show(CourierAppRelease $release): StreamedResponse
    {
        return $this->stream($release);
    }

    private function stream(CourierAppRelease $release): StreamedResponse
    {
        $filename = "Arka01-Motorizados-{$release->version}.apk";

        return Storage::disk('local')->download($release->file_path, $filename);
    }
}
