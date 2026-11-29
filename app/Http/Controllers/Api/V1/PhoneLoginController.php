<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ActiveSessionExistsException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Services\Auth\LoginCodeDispatcher;
use App\Services\Auth\MobileTokenIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Login Y registro por teléfono + código para la app móvil (pedido
 * explícito del usuario: "que el inicio de sesión sea con solo el número
 * de teléfono" y luego "es para registrarme o iniciar sesion porque debe
 * ser uno") — un solo flujo: si el teléfono no tiene cuenta todavía, se
 * crea una mínima acá mismo (ver User::firstOrCreatePendingPhoneAccount())
 * antes de mandar el código; si ya existe, es un login normal. Reusa los
 * mismos métodos de User (issueLoginCode()/verifyLoginCode()) y el mismo
 * despachador de canales (App\Services\Auth\LoginCodeDispatcher) que el
 * lado web (App\Http\Controllers\Auth\PhoneLoginController), para que
 * nunca diverjan. Respuesta de sendCode() siempre genérica — no delata si
 * la cuenta ya existía o se acaba de crear.
 */
class PhoneLoginController extends Controller
{
    /** Mismo patrón que User::findByLoginIdentifier() para distinguir un teléfono de un correo/usuario. */
    private const PHONE_PATTERN = '/^\+?\d{7,15}$/';

    public function sendCode(Request $request): JsonResponse
    {
        $validated = $request->validate(['login' => ['required', 'string']]);
        $login = trim($validated['login']);

        $user = User::findByLoginIdentifier($login);

        if (! $user && preg_match(self::PHONE_PATTERN, preg_replace('/[\s-]/', '', $login))) {
            $user = User::firstOrCreatePendingPhoneAccount($login);
        }

        $debugCode = null;

        if ($user && ! $user->isLocked()) {
            $result = LoginCodeDispatcher::dispatch($user);
            $debugCode = $result['reveal'] ? $result['code'] : null;
        }

        return response()->json([
            'message' => 'Si ese teléfono está registrado, le enviamos un código por WhatsApp o, si no pudimos, por otro canal.',
            // Se revela en modo debug, o si el admin activó la
            // "verificación de respaldo" en /admin/integraciones/login-por-codigo
            // (mientras no haya proveedor real conectado) — ver
            // App\Services\Auth\LoginCodeDispatcher.
            'debug_code' => $debugCode,
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string'],
            'code' => ['required', 'string', 'size:6'],
            'device_id' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:255'],
            'platform' => ['required', 'string', 'in:android,ios'],
            'app_version' => ['nullable', 'string', 'max:32'],
        ]);

        $user = User::findByLoginIdentifier($data['login']);

        if (! $user || $user->isLocked() || ! $user->verifyLoginCode($data['code'])) {
            throw ValidationException::withMessages([
                'code' => 'Ese código no es válido o ya venció.',
            ]);
        }

        if (! $user->phone_verified_at) {
            $user->forceFill(['phone_verified_at' => now()])->save();
        }

        try {
            Auth::login($user);
        } catch (ActiveSessionExistsException $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }

        $token = MobileTokenIssuer::issue($user, $data);

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->accessToken->expires_at,
            'user' => new UserResource($user),
        ]);
    }

    /**
     * Último paso para una cuenta creada por este mismo flujo (ver
     * sendCode()) — calco de Auth\CompleteProfileController::store() (la
     * web): solo nombre y apellido, nada más. Protegido por auth:sanctum —
     * ya hay un token válido para esta altura, emitido en login().
     */
    public function completeProfile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
        ]);

        $request->user()->forceFill([
            'name' => Str::squish($validated['first_name']),
            'last_name' => filled($validated['last_name'] ?? null) ? Str::squish($validated['last_name']) : null,
            'profile_name_completed_at' => now(),
        ])->save();

        return response()->json(['user' => new UserResource($request->user()->fresh())]);
    }
}
