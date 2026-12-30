<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourierAppRelease;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Publicar el APK de la app de motorizados (Flutter) para que se descargue
 * desde la web — pedido explícito del usuario: "permíteme desde el admin
 * colocar la apk... pero me permites subirla en una ruta para cada vez que
 * cambie la versión". Cada subida es un archivo nuevo (nunca se pisa el
 * anterior, ver CourierAppRelease) — "la versión actual" es solo una
 * marca (`is_current`) sobre una de esas filas, así que versiones viejas
 * quedan disponibles para volver atrás si hace falta.
 */
class CourierAppReleaseController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/CourierApp/Index', [
            'releases' => CourierAppRelease::query()
                ->with('uploadedBy:id,name')
                ->latest()
                ->get()
                ->map(fn (CourierAppRelease $release) => [
                    'id' => $release->id,
                    'version' => $release->version,
                    'build_number' => $release->build_number,
                    'file_size_mb' => $release->fileSizeMb(),
                    'release_notes' => $release->release_notes,
                    'is_current' => $release->is_current,
                    'uploaded_by' => $release->uploadedBy?->name,
                    'created_at' => $release->created_at,
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'version' => ['required', 'string', 'max:20'],
            'build_number' => ['required', 'integer', 'min:1'],
            'release_notes' => ['nullable', 'string', 'max:2000'],
            'apk_file' => ['required', 'file', 'max:153600'], // 150 MB de margen
            'set_as_current' => ['nullable', 'boolean'],
        ]);

        $file = $request->file('apk_file');
        if (strtolower($file->getClientOriginalExtension()) !== 'apk') {
            throw ValidationException::withMessages(['apk_file' => 'El archivo tiene que ser un .apk.']);
        }

        // Nombre propio por versión+build — nunca pisa un archivo anterior
        // (pedido explícito del usuario), aunque alguien suba el mismo
        // version/build dos veces (queda con un sufijo distinto por el
        // timestamp del propio Storage).
        $storedPath = $file->storeAs(
            'courier-app-releases',
            "arka01-motorizados-{$validated['version']}+{$validated['build_number']}-".now()->timestamp.'.apk',
            'local'
        );

        $release = DB::transaction(function () use ($validated, $storedPath, $file, $request) {
            $release = CourierAppRelease::query()->create([
                'version' => $validated['version'],
                'build_number' => $validated['build_number'],
                'file_path' => $storedPath,
                'file_size' => $file->getSize(),
                'release_notes' => $validated['release_notes'] ?? null,
                'is_current' => false,
                'uploaded_by_user_id' => $request->user()->id,
            ]);

            if ($request->boolean('set_as_current')) {
                $this->markCurrent($release);
            }

            return $release;
        });

        return back()->with('status', "Versión {$release->version} (build {$release->build_number}) subida.");
    }

    public function makeCurrent(CourierAppRelease $release): RedirectResponse
    {
        DB::transaction(fn () => $this->markCurrent($release));

        return back()->with('status', "Versión {$release->version} marcada como la actual para descargar.");
    }

    public function destroy(CourierAppRelease $release): RedirectResponse
    {
        if ($release->is_current) {
            return back()->with('status', 'No se puede borrar la versión actual — marcá otra como actual primero.');
        }

        Storage::disk('local')->delete($release->file_path);
        $release->delete();

        return back()->with('status', 'Versión borrada.');
    }

    private function markCurrent(CourierAppRelease $release): void
    {
        CourierAppRelease::query()->where('id', '!=', $release->id)->update(['is_current' => false]);
        $release->update(['is_current' => true]);
    }
}
