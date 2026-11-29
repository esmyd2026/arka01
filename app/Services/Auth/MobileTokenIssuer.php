<?php

namespace App\Services\Auth;

use App\Models\User;
use Laravel\Sanctum\NewAccessToken;

/**
 * Emisión del token Sanctum de la app móvil — extraído de
 * Api\V1\AuthController::issueToken() (antes privado ahí, duplicado
 * habría hecho falta para el login por código, ver
 * Api\V1\PhoneLoginController) para que login con contraseña, registro,
 * Google y login por código usen exactamente la misma regla.
 *
 * Pedido explícito del usuario ("que el inicio de sesión nunca se cierre
 * solo si el cliente así lo quiere"): sin fecha de vencimiento —
 * `config('sanctum.expiration')` ya es `null` globalmente, así que un
 * token sin `expires_at` no vence nunca por su cuenta. Antes vivía
 * `MOBILE_TOKEN_TTL_DAYS` (90 días) — se deja la config sin usar en vez
 * de borrarla, por si el día de mañana se quiere volver a un vencimiento.
 */
class MobileTokenIssuer
{
    /**
     * @param  array{device_id: string, device_name?: ?string, platform: string, app_version?: ?string}  $data
     */
    public static function issue(User $user, array $data): NewAccessToken
    {
        $token = $user->createToken(
            ($data['device_name'] ?? null) ?: $data['platform'],
            ['*'],
        );

        $token->accessToken->forceFill([
            'device_id' => $data['device_id'],
            'platform' => $data['platform'],
            'app_version' => $data['app_version'] ?? null,
        ])->save();

        return $token;
    }
}
