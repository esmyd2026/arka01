<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Fila única con configuración general del sitio público (pedido explícito
 * del usuario: la imagen de fondo del hero de Welcome.vue, subida desde
 * /admin/sitio en vez de depender de copiarla a mano a `public/img/`) —
 * mismo patrón singleton que PricingSetting/WhatsAppSetting/ChatbotSetting.
 */
class SiteSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'hero_background_path',
        'auth_background_path',
        'updated_by',
        'facebook_url',
        'instagram_url',
        'tiktok_url',
        // Pedido explícito del usuario: accesos rápidos del menú (conductor
        // y cliente) que un admin apagó — ver App\Http\Controllers\Admin\SystemController.
        'disabled_quick_links',
        // Pedido explícito del usuario: "permiteme desde el admin poder
        // activar o no lo obligatorio para que el conductor se le haga mas
        // facil activarse" — ver App\Services\DriverVerificationRequirementRegistry.
        'disabled_driver_requirements',
        // Pedido explícito del usuario: "una lista de sonidos que pueda
        // seleccionar para las notificaciones... desde el panel
        // administrativo. y que tenga todo el volumen" — ver
        // App\Services\NotificationSoundRegistry.
        'notification_sounds',
        'notification_volume',
        // Umbral operativo (pedido explícito del usuario: "ese tiempo de
        // inactividad, ¿lo puedo subir desde el panel de administrador?") —
        // antes vivía en pricing_settings, pero es un dato global (no varía
        // por país) — ver App\Models\DriverProfile::staleAfterMinutes().
        'driver_stale_after_minutes',
        // Tope de distancia entre el origen de una carrera y el conductor
        // (pedido explícito del usuario: "que las personas no puedan ver
        // conductores a mas de 50 km... para evitar solicitudes asi tan
        // extensas") — global, no por país, mismo criterio que el de
        // arriba. Ver App\Models\DriverProfile::isWithinRangeOf().
        'max_ride_request_distance_km',
        // Mismo concepto para la vertical Delivery, columna PROPIA (el
        // usuario pidió explícitamente no compartir el tope con pasajeros)
        // — ver App\Models\CourierProfile::isWithinRangeOf().
        'max_delivery_request_distance_km',
    ];

    protected $casts = [
        'disabled_quick_links' => 'array',
        'disabled_driver_requirements' => 'array',
        'notification_sounds' => 'array',
    ];

    protected $appends = ['hero_background_url', 'auth_background_url'];

    public static function current(): self
    {
        return self::query()->firstOrFail();
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    // Mismo criterio que User::getAvatarUrlAttribute() — el disco 'public'
    // ya está enlazado (`artisan storage:link`), acá solo se arma la URL.
    public function getHeroBackgroundUrlAttribute(): ?string
    {
        return $this->hero_background_path
            ? Storage::disk('public')->url($this->hero_background_path)
            : null;
    }

    // Fondo del panel de marca en login/registro (AuthBrandingPanel.vue) —
    // pedido explícito del usuario, columna independiente de la del hero.
    public function getAuthBackgroundUrlAttribute(): ?string
    {
        return $this->auth_background_path
            ? Storage::disk('public')->url($this->auth_background_path)
            : null;
    }
}
