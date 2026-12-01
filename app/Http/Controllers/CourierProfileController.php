<?php

namespace App\Http\Controllers;

use App\Models\CourierProfile;
use App\Models\DriverBankAccount;
use App\Services\Delivery\CourierProfileUpdater;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Activar/editar el perfil de motorizado (vertical Delivery) — calco
 * recortado de DriverProfileController: un solo formulario sirve para
 * crearlo la primera vez o editarlo después (sin ruta "store" separada,
 * mismo criterio que driver.profile.edit/update), sin
 * DriverVerificationRequirementRegistry ni admin_activated_at
 * (simplificación explícita del plan — el admin aprueba moviendo
 * verification_status directo). Lógica extraída a CourierProfileUpdater
 * para que la API móvil Flutter (Api\V1\CourierController) use
 * exactamente la misma regla.
 */
class CourierProfileController extends Controller
{
    public function __construct(private readonly CourierProfileUpdater $profileUpdater) {}

    public function edit(Request $request): Response
    {
        return Inertia::render('Courier/Profile', [
            'courierProfile' => $request->user()->courierProfile,
            'vehicleTypes' => CourierProfile::vehicleTypes(),
            // Cuentas bancarias (pedido explícito del usuario: "si acepta
            // transferencia hay que pedirle el banco, tipo de cuenta,
            // número de cuenta, nombres") — mismo User::bankAccounts() que
            // ya usa el conductor, la cuenta es del usuario, no del rol.
            'bankAccounts' => $request->user()->bankAccounts()->get(),
            'banks' => DriverBankAccount::banks(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $hadProfile = $request->user()->courierProfile !== null;

        $this->profileUpdater->update($request);

        return redirect()->route('courier.profile.edit')->with('status', $hadProfile
            ? 'Perfil de motorizado actualizado.'
            : 'Perfil de motorizado creado — un administrador debe verificarlo antes de que pueda conectarse.');
    }

    /** Mismo criterio que DriverProfileController::deactivate(): pausa sin borrar nada. */
    public function deactivate(Request $request): RedirectResponse
    {
        $this->profileUpdater->deactivate($request->user());

        return back()->with('status', 'Perfil de motorizado pausado.');
    }

    public function reactivate(Request $request): RedirectResponse
    {
        $this->profileUpdater->reactivate($request->user());

        return back()->with('status', 'Perfil de motorizado reactivado.');
    }
}
