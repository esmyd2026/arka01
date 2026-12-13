<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Cierra por la fuerza todas las sesiones activas de un usuario (web y app
 * móvil) — pedido explícito del usuario: admin y cooperativa necesitaban
 * poder resolver "ya tiene una sesión activa en otro dispositivo"
 * (App\Listeners\EnforceSingleActiveSession) sin depender de que el usuario
 * espere los 15 minutos de la ventana de concurrencia, ni de borrar filas a
 * mano en la base de datos. Mismo par de tablas que ya cierra
 * SessionTakeoverController::confirm()/lock(), con el agregado de los
 * tokens de Sanctum (la vía real de sesión de la app Flutter de
 * motorizados, que ese controlador no tocaba).
 */
class SessionRevoker
{
    public static function revokeAllFor(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->delete();
    }
}
