<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rol de coordinación de Delivery (pedido explícito del usuario: "necesito que
 * crees roles para coordinación de esto de delivery").
 *
 * Es personal de Arka01, no de un negocio: ve y opera las entregas de TODOS los
 * negocios, pero sin el resto del panel administrativo (planes, tarifas de
 * pasajeros, cuentas, contenido público).
 *
 * Por qué una columna booleana propia y no un valor más en `users.role`: en
 * este proyecto `role` es un string de consulta que se recalcula solo cuando
 * cambia `is_admin` (ver App\Models\User::booted()), y los chequeos reales de
 * cada figura se hacen por relación (isBusiness(), isCooperative(),
 * isDriver()). Un coordinador no tiene una relación propia que lo defina, así
 * que sigue el mismo patrón que `is_admin`: un booleano como fuente de verdad,
 * con `role` mantenido al día para que una consulta SQL directa lo siga viendo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_delivery_coordinator')->default(false)->after('is_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_delivery_coordinator');
        });
    }
};
