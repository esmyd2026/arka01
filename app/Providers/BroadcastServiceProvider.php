<?php

namespace App\Providers;

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Dos guards en orden, no uno: 'web' primero (como ya estaba, sesión
        // de cookie — la web Vue/Inertia sigue autenticando exactamente
        // igual que antes), 'sanctum' como respaldo para la app Flutter de
        // motorizados (vertical Delivery), que manda Bearer token y nunca
        // tiene cookie de sesión. Laravel prueba los guards en el orden
        // dado y se queda con el primero que autentique — si 'web' ya
        // resuelve al usuario, 'sanctum' ni se evalúa, cero cambio de
        // comportamiento para la web.
        Broadcast::routes(['middleware' => ['web', 'auth:web,sanctum']]);

        require base_path('routes/channels.php');
    }
}
