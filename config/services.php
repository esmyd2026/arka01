<?php

return [

    'google_maps' => [
        // Clave de servidor para Routes API. Debe restringirse por IP del
        // servidor; nunca se envía al navegador.
        'server_api_key' => env('GOOGLE_MAPS_SERVER_API_KEY'),
    ],

    // OpenStreetMap Nominatim (gratis, sin clave) — respaldo para resolver
    // sector/barrio cuando Google Places no lo trae, ver
    // App\Jobs\ResolveDeliverySector y App\Jobs\ResolveRegistrationNeighborhood.
    // Apagado en phpunit.xml (mismo criterio que WHATSAPP_TOKEN/GOOGLE_CLIENT_ID
    // vacíos ahí): sin esto, CADA entrega creada en CADA test dispararía una
    // llamada de red real a un servicio externo gratuito, solo por tener
    // lat/lng (a diferencia del registro, acá nunca falta esa coordenada).
    'nominatim' => [
        'enabled' => env('NOMINATIM_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Login con Google (Socialite) — sección "Iniciar sesión con Gmail".
    // Credenciales de un proyecto OAuth en Google Cloud Console, las tiene
    // que completar el usuario en .env (nunca hardcodeadas acá).
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // Verificación de teléfono por WhatsApp (Meta WhatsApp Cloud API) —
    // consideración de seguridad agregada al alcance. Credenciales de Meta
    // Business Manager, las completa el usuario en .env; si quedan vacías,
    // el registro sigue funcionando sin exigir verificación (ver
    // App\Services\WhatsAppVerificationSender).
    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'verification_template' => env('WHATSAPP_VERIFICATION_TEMPLATE', 'arka01_verificacion'),
        // Plantilla para avisarle al destinatario de una entrega (vertical
        // Delivery) su código de confirmación — ver
        // App\Services\WhatsAppDeliveryCodeSender. Plantilla distinta de la
        // de verificación: cada plantilla de Meta tiene un propósito fijo,
        // no se puede reusar la misma para otro mensaje.
        'delivery_code_template' => env('WHATSAPP_DELIVERY_CODE_TEMPLATE', 'arka01_codigo_entrega'),
        // Ventana de 24h de mensajes libres (pedido explícito del usuario):
        // el número tal cual lo marca la gente (ej. "593991234567", sin "+")
        // para armar el link "wa.me/<numero>?text=Hola" — distinto de
        // phone_number_id, que es el ID interno de Meta para mandar por la API.
        'business_number' => env('WHATSAPP_BUSINESS_NUMBER'),
        // Secreto que vos elegís y pegás también en Meta for Developers al
        // configurar el webhook — confirma que las llamadas al webhook son
        // de verdad de Meta.
        'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
        // App Secret de Meta (distinto del token de arriba): firma cada POST
        // entrante con HMAC-SHA256 en el header X-Hub-Signature-256 — sin
        // esto, cualquiera que conozca la URL puede simular un mensaje real
        // (ver App\Http\Middleware\VerifyWhatsAppSignature).
        'app_secret' => env('WHATSAPP_APP_SECRET'),
    ],

    // SMS de respaldo para el login por código (pedido explícito del
    // usuario: "usaremos sms... alguna gratuita para comenzar y probar").
    // Cuenta trial de Twilio: twilio.com, alcanza para probar sin pagar.
    // Ver App\Services\SmsConfig (jerarquía: panel admin primero, esto
    // como respaldo) y App\Services\SmsVerificationSender.
    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'from_number' => env('TWILIO_FROM_NUMBER'),
    ],

];
