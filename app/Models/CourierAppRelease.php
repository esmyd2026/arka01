<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una versión publicada del APK de la app de motorizados (Flutter) — pedido
 * explícito del usuario: subirla desde /admin para que los motorizados la
 * descarguen desde la web, "en una ruta para cada vez que cambie la
 * versión" (nunca pisar el archivo anterior, ver CourierAppReleaseController).
 * El archivo vive en el disco 'local' (privado, igual que las fotos de
 * evidencia de una entrega) — se sirve siempre a través de una ruta propia
 * (CourierAppDownloadController), nunca una URL directa del disco.
 */
class CourierAppRelease extends Model
{
    use HasFactory;

    protected $fillable = [
        'version',
        'build_number',
        'file_path',
        'file_size',
        'release_notes',
        'is_current',
        'uploaded_by_user_id',
    ];

    protected $casts = [
        'build_number' => 'integer',
        'file_size' => 'integer',
        'is_current' => 'boolean',
    ];

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function fileSizeMb(): float
    {
        return round($this->file_size / 1024 / 1024, 1);
    }
}
