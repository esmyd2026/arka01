<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * API-key de un negocio para la API externa de Delivery — ver migración
 * create_business_api_keys_table. Nunca se guarda la key en texto plano,
 * solo su hash (mismo criterio que `personal_access_tokens` de Sanctum).
 */
class BusinessApiKey extends Model
{
    protected $fillable = [
        'business_id',
        'name',
        'key_prefix',
        'key_hash',
        'last_used_at',
        'revoked_at',
    ];

    protected $casts = [
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Genera una key nueva — el valor en texto plano se devuelve SOLO acá,
     * una vez; nunca vuelve a ser recuperable (ver BusinessApiKeyController).
     *
     * @return array{model: BusinessApiKey, plainTextKey: string}
     */
    public static function generate(int $businessId, string $name): array
    {
        $plainTextKey = 'ak_live_'.Str::random(40);

        $model = self::query()->create([
            'business_id' => $businessId,
            'name' => $name,
            'key_prefix' => substr($plainTextKey, 0, 12),
            'key_hash' => hash('sha256', $plainTextKey),
        ]);

        return ['model' => $model, 'plainTextKey' => $plainTextKey];
    }

    public static function findValidByPlainTextKey(string $plainTextKey): ?self
    {
        return self::query()
            ->where('key_hash', hash('sha256', $plainTextKey))
            ->whereNull('revoked_at')
            ->first();
    }
}
