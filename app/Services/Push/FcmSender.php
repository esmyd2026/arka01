<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Envía un push nativo (FCM, HTTP v1) a un solo dispositivo. Groundwork del
 * Hito 6 (roadmap app móvil) — reemplaza el "timbre" de WebPush (solo
 * navegador/PWA abiertos) por uno que llega con la app cerrada.
 *
 * Implementación directa (JWT firmado a mano con OpenSSL + Guzzle vía
 * Illuminate\Http) en vez del SDK oficial kreait/firebase-php: ese paquete
 * todavía no soporta PHP 8.5 (el que corre este proyecto) sin forzar
 * versiones incompatibles de lcobucci/jwt y la extensión sodium, que no
 * está instalada acá. El flujo en sí (JWT Bearer de cuenta de servicio →
 * access_token de OAuth2 → POST a fcm.googleapis.com) es el mismo que usa
 * ese SDK por dentro, documentado por Google — no es una integración
 * "casera" arriesgada.
 *
 * Sin `FIREBASE_PROJECT_ID`/`FIREBASE_CREDENTIALS_PATH` en .env (ver
 * PENDIENTES_USUARIO_APP_MOVIL.md, punto 1) este servicio simplemente no
 * manda nada — nunca bloquea el resto del flujo de notificaciones.
 */
class FcmSender
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function isConfigured(): bool
    {
        $path = config('fcm.credentials_path');

        return config('fcm.project_id')
            && is_string($path)
            && $path !== ''
            && is_readable($path);
    }

    /**
     * @param  array<string, string>  $data  Solo strings — mismo requisito
     *                                       que impone la API de FCM para
     *                                       el payload "data".
     * @param  bool  $dataOnly  Pedido explícito del usuario: "no debería
     *                          dejar de sonar hasta que acepten el pedido",
     *                          incluso con la app cerrada o el teléfono
     *                          bloqueado. Android solo invoca el background
     *                          handler de Flutter (necesario para armar una
     *                          notificación con `fullScreenIntent`, timbre
     *                          en bucle real) cuando el mensaje NO trae la
     *                          clave "notification" — con ella, es Android
     *                          quien la pinta directo sin pasar por Dart
     *                          para nada. $title/$body viajan igual, pero
     *                          DENTRO de "data" (ver push_notifications.dart,
     *                          firebaseMessagingBackgroundHandler()).
     */
    public function send(string $deviceToken, string $title, string $body, array $data = [], bool $dataOnly = false): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        $accessToken = $this->accessToken();

        if (! $accessToken) {
            return false;
        }

        $message = [
            'token' => $deviceToken,
            'data' => $dataOnly ? [...$data, 'title' => $title, 'body' => $body] : $data,
            // Prioridad alta (pedido implícito del usuario: "el timbre de
            // una carrera nueva" tiene que despertar el teléfono, no
            // esperar el próximo barrido de batería de Android/iOS).
            //
            // 'channel_id' es imprescindible: con la app en segundo plano o
            // cerrada, es Android (no Flutter) quien pinta esta
            // notificación directo desde este payload — sin indicarle el
            // canal, cae en uno genérico sin sonido ni vibración, aunque la
            // app haya creado 'arka01_default' con todo eso (ver
            // PushNotificationService en el proyecto Flutter); ese canal
            // solo se usa tal cual cuando la app está abierta en primer
            // plano. Mismo id en los dos lugares a propósito — si uno
            // cambia, el otro también. Sin efecto en $dataOnly: ahí no hay
            // "notification" que Android pinte solo, el canal lo elige
            // Dart al armar la suya a mano.
            'android' => [
                'priority' => 'high',
                'notification' => ['channel_id' => 'arka01_default'],
            ],
            'apns' => ['headers' => ['apns-priority' => '10']],
        ];

        if (! $dataOnly) {
            $message['notification'] = ['title' => $title, 'body' => $body];
        }

        try {
            $response = Http::withToken($accessToken)
                ->timeout(10)
                ->post('https://fcm.googleapis.com/v1/projects/'.config('fcm.project_id').'/messages:send', [
                    'message' => $message,
                ]);

            if ($response->failed()) {
                Log::warning('FCM rechazó el envío de un push.', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar el push nativo.', ['exception' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Access token de OAuth2 para la cuenta de servicio — Google los emite
     * por 1 hora; se cachea 55 minutos para no firmar un JWT nuevo en cada
     * notificación.
     */
    private function accessToken(): ?string
    {
        return Cache::remember('fcm:service-account-access-token', now()->addMinutes(55), function () {
            $credentials = json_decode((string) file_get_contents(config('fcm.credentials_path')), true);

            if (! is_array($credentials) || empty($credentials['client_email']) || empty($credentials['private_key'])) {
                Log::warning('El archivo de credenciales de Firebase no tiene el formato esperado.');

                return null;
            }

            $jwt = $this->signServiceAccountJwt($credentials['client_email'], $credentials['private_key']);

            $response = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            if ($response->failed()) {
                Log::warning('No se pudo obtener el access_token de la cuenta de servicio de Firebase.', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return null;
            }

            return $response->json('access_token');
        });
    }

    /** JWT Bearer de cuenta de servicio (RFC 7523), firmado RS256 con OpenSSL — sin dependencias externas. */
    private function signServiceAccountJwt(string $clientEmail, string $privateKey): string
    {
        $now = time();

        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64UrlEncode(json_encode([
            'iss' => $clientEmail,
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $unsigned = "{$header}.{$claims}";
        openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return "{$unsigned}.".$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
