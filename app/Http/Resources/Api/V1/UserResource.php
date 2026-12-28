<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Country;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recorte del modelo User para la API móvil (roadmap Hito 2: "no exponer
 * modelos Eloquent directamente") — solo lo que la app necesita mostrar,
 * nunca columnas internas nuevas por accidente cada vez que el modelo crece.
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'name' => $this->name,
            'last_name' => $this->last_name,
            'full_name' => $this->full_name,
            'email' => $this->email,
            // La app móvil de motorizados lo usa para saber si vale la pena
            // mostrar el correo como editable de entrada o como "agregar
            // correo" (pedido explícito del usuario: "que le llegue al
            // correo los códigos" — el respaldo por email del código de
            // login, `LoginCodeDispatcher::sendByEmail()`, ya existe pero
            // nunca se dispara para una cuenta creada solo con teléfono
            // porque queda con un correo de relleno, no uno real).
            'has_real_email' => $this->hasRealEmail(),
            'phone' => $this->phone,
            'birth_date' => $this->birth_date?->toDateString(),
            'city_id' => $this->city_id,
            'city_name' => $this->whenLoaded('city', fn () => $this->city?->name),
            'role' => $this->role,
            'avatar_url' => $this->avatar_url,
            'public_profile_url' => $this->public_profile_url,
            // País del usuario (pedido explícito del usuario: "arka01 debe
            // funcionar en cualquier país") — moneda, tope de tarifa y
            // región de búsqueda de direcciones en la app móvil salen de
            // acá (ver App\Models\User::country()).
            'country' => ($this->country() ?? Country::default())->publicPayload(),
            // Ser motorizado es una capacidad, no un rol excluyente (vertical
            // Delivery) — el Flutter necesita saber de entrada, justo
            // después del login, si ya hay un perfil activado y en qué
            // estado, sin tener que pedir otro endpoint aparte.
            'is_courier' => $this->courierProfile !== null,
            'courier_status' => $this->courierProfile?->verification_status,
            // Cuenta recién creada por el login unificado por teléfono (ver
            // Api\V1\PhoneLoginController::sendCode()) — todavía le falta el
            // único dato que ese flujo no pide de entrada: nombre/apellido
            // (mismo paso que Auth\CompleteProfileController en la web).
            'needs_profile_completion' => $this->profile_name_completed_at === null,
        ];
    }
}
