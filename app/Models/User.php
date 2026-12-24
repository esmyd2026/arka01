<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\MemberCodeSequence;
use App\Services\UsernameGenerator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasPushSubscriptions, Notifiable;

    // Se agrega a la serialización para que el frontend tenga la URL lista
    // (login con Google guarda ahí la foto de perfil de la cuenta de Google).
    protected $appends = ['avatar_url', 'full_name', 'public_profile_url'];

    // Mismo default que la columna en la migración — sin esto, un modelo
    // recién creado en memoria (sin releerlo de la BD con fresh()) muestra
    // 'role' vacío hasta el próximo query, aunque la fila ya haya quedado
    // bien en la base de datos.
    protected $attributes = [
        'role' => 'cliente',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'last_name',
        'birth_date',
        'email',
        'password',
        'password_set_at',
        'phone',
        'user_type',
        'google_id',
        'avatar_path',
        'city_id',
        'registration_lat',
        'registration_lng',
        'registration_neighborhood',
        'role',
        // Bug reportado por el usuario: "se estan registrando como
        // conductor y el sistema termina creandole como [cliente]" —
        // señal de "eligió ser conductor al registrarse pero todavía no
        // completó su perfil" (ver EnsureDriverOnboardingIsComplete). No
        // es la fuente de verdad del rol, esa sigue siendo isDriver().
        'intends_to_drive',
        'whatsapp_privacy_accepted_at',
        // Trazabilidad de referidos (pedido explícito del usuario): siempre
        // se pasa por RegisteredUserController::store() ya validado
        // (exists:users,public_id), nunca directo desde un formulario del propio
        // usuario, así que mass-assignment acá no es un riesgo real.
        'referred_by_user_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * Auditoría de seguridad (pedido explícito del usuario): antes solo
     * tapaba password/remember_token — los códigos de verificación (aunque
     * están hasheados), locked_at y google_id se quedaron afuera cuando se
     * agregaron sus migraciones, y HandleInertiaRequests manda el modelo
     * completo de auth.user al frontend. is_admin NO va acá a propósito: el
     * propio usuario lo necesita para su nav (AuthenticatedLayout.vue). Donde
     * un contexto de confianza sí necesite alguno de estos (ej. el admin
     * viendo si una cuenta ajena está bloqueada), se usa ->makeVisible() en
     * ese controlador puntual en vez de destaparlo acá para todo el mundo.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'session_takeover_code',
        'session_takeover_expires_at',
        'phone_verification_code',
        'phone_verification_expires_at',
        'locked_at',
        'google_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    /**
     * Valor de `users.role` para el personal de coordinación de Delivery (ver
     * la migración add_is_delivery_coordinator_to_users_table). La fuente de
     * verdad es el booleano `is_delivery_coordinator`; esta constante existe
     * para que las consultas SQL y los filtros del panel no escriban el string
     * suelto en cada lugar.
     */
    public const ROLE_DELIVERY_COORDINATOR = 'coordinador_delivery';

    protected $casts = [
        'birth_date' => 'date',
        'email_verified_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'phone_verification_expires_at' => 'datetime',
        'session_takeover_expires_at' => 'datetime',
        'login_code_expires_at' => 'datetime',
        'locked_at' => 'datetime',
        'whatsapp_privacy_accepted_at' => 'datetime',
        'onboarding_completed_at' => 'datetime',
        'profile_name_completed_at' => 'datetime',
        'ride_request_tour_seen_at' => 'datetime',
        'fleet_tour_seen_at' => 'datetime',
        'driver_profile_tour_seen_at' => 'datetime',
        'password' => 'hashed',
        'password_set_at' => 'datetime',
        'is_admin' => 'boolean',
        'is_delivery_coordinator' => 'boolean',
        'intends_to_drive' => 'boolean',
        // Auditoría de seguridad: bajado de 7 a 4 decimales (~11 metros en
        // vez de ~1 metro) — ver la migración
        // reduce_registration_location_precision_on_users_table. Alcanza de
        // sobra para el respaldo de "conductores cerca" (nivel de barrio/
        // ciudad), sin poder ubicar la vivienda exacta de nadie.
        'registration_lat' => 'decimal:4',
        'registration_lng' => 'decimal:4',
    ];

    protected static function booted(): void
    {
        // "Usuario" y código de socio (consideración agregada al alcance):
        // se generan solos apenas se crea la cuenta, sea por el formulario
        // de registro o por Google — nunca hay que pedírselos al usuario.
        static::creating(function (User $user) {
            $user->public_id ??= (string) Str::uuid();

            if (empty($user->username)) {
                $user->username = UsernameGenerator::generate($user->name);
            }

            if (empty($user->member_code)) {
                $user->member_code = MemberCodeSequence::next();
            }
        });

        // Mantiene la columna `role` (consultable por SQL directo) al día
        // sola cuando cambia `is_admin` — el otro disparador (pasar a
        // conductor) vive en App\Models\DriverProfile::booted(), porque ese
        // es el momento real en que cambia, no acá. Si en algún momento se
        // agrega una forma de degradar a un admin, este mismo hook ya lo
        // cubre (recalcula 'conductor'/'cliente' según corresponda).
        static::saving(function (User $user) {
            if ($user->isDirty('is_admin') || $user->isDirty('is_delivery_coordinator')) {
                $user->role = match (true) {
                    (bool) $user->is_admin => 'admin',
                    // Antes que cliente/conductor: una cuenta de coordinación es
                    // personal de Arka01, no opera como pasajero.
                    (bool) $user->is_delivery_coordinator => self::ROLE_DELIVERY_COORDINATOR,
                    $user->isCooperative() => 'cooperativa',
                    $user->isDriver() => 'conductor',
                    default => 'cliente',
                };
            }
        });
    }

    public function getPublicProfileUrlAttribute(): ?string
    {
        return $this->public_id ? route('profiles.show', $this->public_id) : null;
    }

    /**
     * Genera y guarda un código de verificación de teléfono nuevo (6
     * dígitos, vence en 10 minutos) — se usa tanto al registrarse como al
     * pedir que se reenvíe. Se guarda hasheado, igual que la contraseña, por
     * si la base de datos se llega a filtrar.
     */
    public function issuePhoneVerificationCode(): string
    {
        $code = (string) random_int(100000, 999999);

        $this->forceFill([
            'phone_verification_code' => Hash::make($code),
            'phone_verification_expires_at' => now()->addMinutes(10),
        ])->save();

        return $code;
    }

    /**
     * true si el código coincide y todavía no venció — en ese caso, ya deja
     * el teléfono marcado como verificado y limpia el código usado.
     */
    public function verifyPhoneCode(string $code): bool
    {
        if (! $this->phone_verification_code || ! $this->phone_verification_expires_at?->isFuture()) {
            return false;
        }

        if (! Hash::check($code, $this->phone_verification_code)) {
            return false;
        }

        $this->forceFill([
            'phone_verified_at' => now(),
            'phone_verification_code' => null,
            'phone_verification_expires_at' => null,
        ])->save();

        return true;
    }

    /**
     * Sesión única por cuenta (pedido explícito del usuario, caso real: no
     * sabía en qué navegador había quedado logueado y no lo dejaba entrar
     * desde otro) — mismo patrón que issuePhoneVerificationCode(), pero en
     * columnas separadas: no tiene nada que ver con verificar el teléfono,
     * no debería pisar ni depender de ese estado.
     */
    public function issueSessionTakeoverCode(): string
    {
        $code = (string) random_int(100000, 999999);

        $this->forceFill([
            'session_takeover_code' => Hash::make($code),
            'session_takeover_expires_at' => now()->addMinutes(10),
        ])->save();

        return $code;
    }

    /**
     * true si el código coincide y todavía no venció — limpia el código
     * usado, pero a propósito NO toca las sesiones acá: quien llama decide
     * qué hacer con esa confirmación (ver SessionTakeoverController).
     */
    public function verifySessionTakeoverCode(string $code): bool
    {
        if (! $this->session_takeover_code || ! $this->session_takeover_expires_at?->isFuture()) {
            return false;
        }

        if (! Hash::check($code, $this->session_takeover_code)) {
            return false;
        }

        $this->forceFill([
            'session_takeover_code' => null,
            'session_takeover_expires_at' => null,
        ])->save();

        return true;
    }

    /**
     * Login sin contraseña por WhatsApp (pedido explícito del usuario:
     * "que simplemente sea con el numero de telefono y que eso le mande un
     * token por whatsapp") — mismo patrón que issueSessionTakeoverCode(),
     * en columnas propias: no tiene nada que ver con verificar el teléfono
     * ni con liberar una sesión ajena, no debería pisar ni depender de esos
     * estados. Solo tiene sentido para una cuenta con `phone_verified_at`
     * — eso lo valida quien llama (App\Http\Controllers\Auth\PhoneLoginController),
     * no este método.
     */
    public function issueLoginCode(): string
    {
        $code = (string) random_int(100000, 999999);

        $this->forceFill([
            'login_code' => Hash::make($code),
            'login_code_expires_at' => now()->addMinutes(10),
        ])->save();

        return $code;
    }

    /**
     * true si el código coincide y todavía no venció — limpia el código
     * usado. A propósito NO loguea acá: quien llama decide cuándo hacer
     * Auth::login() (mismo criterio que verifySessionTakeoverCode()).
     */
    public function verifyLoginCode(string $code): bool
    {
        if (! $this->login_code || ! $this->login_code_expires_at?->isFuture()) {
            return false;
        }

        if (! Hash::check($code, $this->login_code)) {
            return false;
        }

        $this->forceFill([
            'login_code' => null,
            'login_code_expires_at' => null,
        ])->save();

        return true;
    }

    /**
     * Bloqueo de cuenta (pedido explícito del usuario): la salida real para
     * "si no fue usted" en el aviso de intento de sesión concurrente — a
     * diferencia de "ignore este mensaje", esto corta el acceso a la cuenta
     * de inmediato, sin depender de que el dueño real haga nada más. Un
     * admin la reactiva desde /admin/usuarios.
     */
    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /**
     * Resuelve a qué cuenta se refiere un campo de login: correo (si trae
     * "@"), teléfono (si son solo dígitos, con o sin el "+" del código de
     * país — también sin el 0 inicial, como se lo dice de memoria la gente)
     * o, si no es ninguna de las dos cosas, el usuario autogenerado (ej.
     * "jperez", ver App\Services\UsernameGenerator). Única fuente de verdad
     * para esta resolución — la usan tanto el login normal
     * (App\Http\Requests\Auth\LoginRequest) como pedir el código para cerrar
     * la otra sesión (App\Http\Controllers\Auth\SessionTakeoverController),
     * que necesitan identificar la cuenta de la misma forma exacta.
     */
    public static function findByLoginIdentifier(string $input): ?self
    {
        $input = trim($input);

        if ($input === '') {
            return null;
        }

        if (str_contains($input, '@')) {
            return static::where('email', Str::lower($input))->first();
        }

        $normalized = preg_replace('/[\s-]/', '', $input);

        if (preg_match('/^\+?\d{7,15}$/', $normalized)) {
            $digits = ltrim($normalized, '+');
            $digitsWithoutTrunk = preg_replace('/^0/', '', $digits);

            return static::where('phone', $normalized)
                ->orWhere('phone', 'like', '%'.$digits)
                ->orWhere('phone', 'like', '%'.$digitsWithoutTrunk)
                ->first();
        }

        return static::where('username', Str::lower($input))->first();
    }

    /**
     * Pedido explícito del usuario ("es para registrarme o iniciar sesion
     * porque debe ser uno"): login y registro de la app móvil son el mismo
     * paso — si el teléfono no tiene todavía una cuenta real, se crea (o
     * reusa, si quedó a medias) una mínima acá mismo, antes de mandar el
     * código. Mismo criterio exacto de creación/reuso que
     * App\Http\Controllers\Auth\QuickRegistrationController::sendCode()
     * (el "registro rápido" de la web), pero sin tocar esa clase — es un
     * punto de entrada nuevo e independiente, por eso no pide email.
     */
    public static function firstOrCreatePendingPhoneAccount(string $phone): self
    {
        $existing = static::where('phone', $phone)->first();

        if ($existing && ($existing->phone_verified_at || $existing->profile_name_completed_at)) {
            return $existing;
        }

        return $existing ?? static::create([
            'name' => 'Nuevo usuario',
            'email' => 'tel-'.ltrim($phone, '+').'@sinemail.arka01.local',
            'password' => Str::random(48),
            'phone' => $phone,
            'role' => 'cliente',
        ]);
    }

    /**
     * false para los correos "de relleno" que arma la propia app cuando
     * todavía no hay uno real (registro rápido por teléfono, cuentas creadas
     * por WhatsApp/como invitado — ver QuickRegistrationController,
     * WhatsAppRideBookingHandler, GuestRideController): mandar un código ahí
     * no le llegaría a nadie. Único punto que conoce esos dos dominios, para
     * no repetirlos sueltos en cada lugar que necesite este chequeo.
     */
    public function hasRealEmail(): bool
    {
        return filled($this->email)
            && ! str_ends_with($this->email, '@guest.arka01.local')
            && ! str_ends_with($this->email, '@sinemail.arka01.local');
    }

    /**
     * Ciudad donde vive (consideración de seguridad/UX agregada al alcance):
     * la solicitud de carrera arranca con esta ciudad por defecto.
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * Perfil de conductor de este usuario, si decidió activarlo (sección 3.1: un
     * usuario puede ser cliente y/o conductor a la vez).
     */
    public function driverProfile(): HasOne
    {
        return $this->hasOne(DriverProfile::class);
    }

    /**
     * Cuentas bancarias declaradas (pedido explícito del usuario) — la
     * favorita primero, para que quien la muestre (perfil, o el cliente
     * durante una carrera por transferencia) no tenga que reordenar.
     */
    public function bankAccounts(): HasMany
    {
        return $this->hasMany(DriverBankAccount::class)->orderByDesc('is_favorite')->orderByDesc('id');
    }

    /** Perfil organizacional cuando la cuenta pertenece a una cooperativa. */
    public function cooperative(): HasOne
    {
        return $this->hasOne(Cooperative::class);
    }

    /**
     * Perfil organizacional cuando la cuenta es un Negocio de la vertical
     * Delivery (documento de producto del usuario, Fase 3 "Core Delivery")
     * — misma relación 1:1 que `cooperative()`, cuenta exclusiva aparte.
     */
    public function business(): HasOne
    {
        return $this->hasOne(Business::class);
    }

    public function isBusiness(): bool
    {
        return $this->business()->exists();
    }

    /**
     * Perfil de motorizado de delivery — decisión ya confirmada por el
     * usuario: es una CAPACIDAD compatible con cliente o conductor, no una
     * cuenta organizacional exclusiva (comparar con isBusiness()/isCooperative(),
     * que SÍ lo son). Por eso no participa de isClient()/isDriver().
     */
    public function courierProfile(): HasOne
    {
        return $this->hasOne(CourierProfile::class);
    }

    /**
     * Pedido explícito del usuario: que un motorizado pueda marcar sus
     * propias zonas de riesgo — ver App\Services\Delivery\DeliveryDispatchCandidates,
     * filtro personal al ofrecer (no bloquea ni recarga para nadie más).
     */
    public function courierRiskZones(): HasMany
    {
        return $this->hasMany(CourierRiskZone::class, 'courier_user_id');
    }

    public function isCourier(): bool
    {
        return $this->courierProfile()->whereNull('deactivated_at')->exists();
    }

    /** Flotas de negocios a las que este motorizado pertenece (vigentes o no). */
    public function deliveryFleetMemberships(): HasMany
    {
        return $this->hasMany(DeliveryFleetMember::class, 'courier_user_id');
    }

    /**
     * Perfil organizacional cuando la cuenta es una Cooperativa de
     * motorizados (vertical Delivery, Fase 4) — misma relación 1:1 exclusiva
     * que business()/cooperative().
     */
    public function deliveryCooperative(): HasOne
    {
        return $this->hasOne(DeliveryCooperative::class);
    }

    public function isDeliveryCooperativeOwner(): bool
    {
        return $this->deliveryCooperative()->exists();
    }

    /** Invitaciones y vínculos de esta cuenta courier con cooperativas de motorizados. */
    public function deliveryCooperativeMemberships(): HasMany
    {
        return $this->hasMany(DeliveryCooperativeMembership::class, 'courier_user_id');
    }

    /** Entregas que este motorizado tiene (o tuvo) asignadas. */
    public function courierDeliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'courier_user_id');
    }

    /** Invitaciones y vínculos de esta cuenta conductora con cooperativas. */
    public function cooperativeDriverMemberships(): HasMany
    {
        return $this->hasMany(CooperativeDriverMembership::class, 'driver_user_id');
    }

    /** Cooperativas guardadas por esta cuenta cliente. */
    public function clientCooperativeLinks(): HasMany
    {
        return $this->hasMany(ClientCooperative::class, 'client_user_id');
    }

    /**
     * Flotas de las que este usuario es dueño (rol de cliente).
     */
    public function fleets(): HasMany
    {
        return $this->hasMany(Fleet::class, 'owner_user_id');
    }

    /**
     * Trazabilidad de referidos (pedido explícito del usuario): quién
     * compartió el enlace (invitación de flota de un conductor, o el perfil
     * público de cualquiera) que hizo que esta cuenta se registrara — null
     * si llegó por su cuenta, sin invitación de nadie.
     */
    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by_user_id');
    }

    /**
     * Cuentas que se registraron a través de un enlace compartido por este
     * usuario — la tabla de "Mis referidos" en Profile/Edit.vue y el panel
     * admin (Admin\ReferralController) muestran esto.
     */
    public function referrals(): HasMany
    {
        return $this->hasMany(User::class, 'referred_by_user_id');
    }

    /**
     * Reseñas que otros dejaron sobre este usuario (como cliente o como
     * conductor, sección 3.6): forman su historial público de confianza.
     */
    public function reviewsReceived(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewee_user_id');
    }

    /**
     * Reseñas que este usuario dejó sobre otros.
     */
    public function reviewsGiven(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewer_user_id');
    }

    /**
     * Historial de suscripciones contratadas (planes pasados y el actual).
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Auditoría de cambios de plan de este usuario (sección 9.6).
     */
    public function subscriptionChanges(): HasMany
    {
        return $this->hasMany(SubscriptionChange::class);
    }

    /**
     * La suscripción vigente de un tipo dado ('driver' o 'client'), si tiene
     * una. Si no hay ninguna, se asume el plan Gratis correspondiente — ver
     * app/Services/PlanLimits.php, que es quien realmente resuelve los límites.
     */
    public function activeSubscription(string $ownerType): ?Subscription
    {
        return $this->subscriptions()
            ->whereIn('status', ['active', 'grace'])
            ->whereHas('plan', fn ($query) => $query->where('owner_type', $ownerType))
            ->latest('started_at')
            ->first();
    }

    /**
     * A quién avisar si algo sale mal durante un viaje (sección 8: botón SOS
     * y seguimiento en vivo compartible).
     */
    public function trustedContacts(): HasMany
    {
        return $this->hasMany(TrustedContact::class);
    }

    /** Solicitudes que esta cuenta envió para formar su círculo privado. */
    public function trustCircleRequestsSent(): HasMany
    {
        return $this->hasMany(TrustCircleConnection::class, 'requester_user_id');
    }

    /** Solicitudes de círculo que esta cuenta recibió. */
    public function trustCircleRequestsReceived(): HasMany
    {
        return $this->hasMany(TrustCircleConnection::class, 'addressee_user_id');
    }

    /**
     * Historial de aperturas de la ventana de 24h de WhatsApp (pedido
     * explícito del usuario) — cada vez que este usuario le escribe al
     * número oficial, se abre una fila nueva.
     */
    public function whatsappSessions(): HasMany
    {
        return $this->hasMany(WhatsAppSession::class);
    }

    /**
     * La ventana vigente (o la última que tuvo, ya vencida) — null si nunca
     * le escribió al número oficial.
     */
    public function currentWhatsAppSession(): ?WhatsAppSession
    {
        return $this->whatsappSessions()->latest('expires_at')->first();
    }

    public function hasActiveWhatsAppSession(): bool
    {
        return $this->currentWhatsAppSession()?->isActive() ?? false;
    }

    /**
     * Expresos que este usuario publicó como cliente (sección 4).
     */
    public function expressRoutes(): HasMany
    {
        return $this->hasMany(ExpressRoute::class, 'client_user_id');
    }

    /**
     * "Mis rutas" (pedido explícito del usuario): origen+destino guardados a
     * propósito, con alias opcional, para pedir la próxima carrera sin
     * volver a escribir ni marcar nada — ver App\Models\SavedRoute.
     */
    public function savedRoutes(): HasMany
    {
        return $this->hasMany(SavedRoute::class, 'client_user_id');
    }

    /**
     * Postulaciones que este usuario hizo como conductor a rutas Expreso.
     */
    public function expressApplications(): HasMany
    {
        return $this->hasMany(ExpressApplication::class, 'driver_user_id');
    }

    /**
     * true si el usuario ya tiene perfil de conductor creado Y activo.
     *
     * Pedido explícito del usuario ("pasarme a conductor / pasarme a
     * cliente, fácil"): un conductor puede pausar su perfil sin borrarlo
     * (App\Models\DriverProfile::isDeactivated(), ver
     * DriverProfileController::deactivate()) — mientras esté pausado, acá da
     * false y la cuenta vuelve a operar como cliente, aunque el
     * `driver_profiles` siga existiendo con todos sus datos.
     */
    public function isDriver(): bool
    {
        return $this->driverProfile()->whereNull('deactivated_at')->exists();
    }

    /**
     * true si el usuario es del lado cliente — el rol por defecto de
     * cualquier cuenta que no sea admin ni tenga un perfil de conductor
     * activo en este momento. Cada cuenta opera como cliente O conductor
     * (nunca las dos al mismo tiempo), pero sí puede cambiar de uno a otro
     * — ver los chequeos en FleetController y DriverProfileController.
     */
    public function isClient(): bool
    {
        return ! $this->is_admin && ! $this->isDeliveryCoordinator() && ! $this->isCooperative() && ! $this->isDriver() && ! $this->isBusiness() && ! $this->isDeliveryCooperativeOwner();
    }

    public function isCooperative(): bool
    {
        return $this->cooperative()->exists();
    }

    /**
     * País del usuario (pedido explícito del usuario: "arka01 debe
     * funcionar en cualquier país") — NO es una columna propia: se deduce
     * emparejando `phone` (country_code+phone_local concatenado) contra el
     * catálogo de App\Models\Country. Es la única fuente de verdad para
     * saber en qué moneda cobra, qué tope de tarifa le aplica y en qué
     * región restringir la búsqueda de direcciones (ver PriceCalculator,
     * DriverProfileUpdater, AddressAutocomplete). Null solo si el teléfono
     * no matchea ningún prefijo activo (dato viejo o país desactivado) —
     * quien la llame debe caer a Country::default() en ese caso.
     */
    public function country(): ?Country
    {
        return Country::forPhone($this->phone);
    }

    /**
     * Pedido explícito del usuario: "que las personas no puedan ver
     * conductores... de otros países" — un cliente nunca debe ver ni poder
     * pedirle una carrera a un conductor de otro país, sin importar la
     * distancia (ver RideDispatchCandidates::gatherPoolDrivers() y
     * DriverDirectoryFinder). Si cualquiera de los dos teléfonos no matchea
     * ningún país activo (dato viejo), se trata como "mismo país" para no
     * ocultar de más por un caso raro de catálogo — el filtro de distancia
     * sigue aplicando igual.
     */
    public function isInSameCountryAs(User $other): bool
    {
        $thisCountry = $this->country();
        $otherCountry = $other->country();

        if ($thisCountry === null || $otherCountry === null) {
            return true;
        }

        return $thisCountry->id === $otherCountry->id;
    }

    /**
     * Personal de coordinación de Delivery: ve y opera las entregas de todos
     * los negocios, sin el resto del panel administrativo.
     *
     * Un admin siempre puede hacer lo que hace un coordinador (es un
     * superconjunto), así que esto NO se usa solo para autorizar — para eso
     * está isDeliveryStaff(), que es lo que mira el middleware.
     */
    public function isDeliveryCoordinator(): bool
    {
        return (bool) $this->is_delivery_coordinator;
    }

    /** Quién puede entrar a la operación de Delivery del panel: admin o coordinación. */
    public function isDeliveryStaff(): bool
    {
        return $this->isAdmin() || $this->isDeliveryCoordinator();
    }

    public function isAdmin(): bool
    {
        // Cast explícito: un modelo recién creado (ej. actingAs() en tests
        // con un User::factory()->create() que no vuelve a leerse de la
        // base) trae `is_admin` ausente de $attributes, y el acceso mágico
        // devuelve null — sin este cast, eso rompía con un TypeError acá en
        // vez de tratarse simplemente como "no es admin".
        return (bool) $this->is_admin;
    }

    /**
     * URL lista para mostrar en el `<img>` del avatar. Google manda una URL
     * externa completa (queda tal cual); si en algún momento se sube un
     * avatar propio como archivo, `avatar_path` sería una ruta relativa del
     * disco 'public' y acá se resuelve con Storage::url().
     */
    public function getAvatarUrlAttribute(): ?string
    {
        if (! $this->avatar_path) {
            return null;
        }

        return str_starts_with($this->avatar_path, 'http')
            ? $this->avatar_path
            : Storage::disk('public')->url($this->avatar_path);
    }

    /**
     * Nombre completo (pedido explícito del usuario: "una en el nombre,
     * nombre y apellido"). `name` sigue guardando solo el nombre de pila
     * (así se registró históricamente, y de ahí depende el login por
     * usuario/`Str::squish()` de RegisteredUserController) — `last_name`
     * es un campo nuevo, opcional, que se completa después desde el perfil
     * (Profile\Edit.vue, tarjeta "Complete su perfil"). Se combinan acá en
     * vez de fusionarlos en `name` para no tocar esa columna; `trim()`
     * evita un espacio colgando cuando todavía no hay apellido cargado.
     */
    public function getFullNameAttribute(): string
    {
        return trim("{$this->name} {$this->last_name}");
    }
}
