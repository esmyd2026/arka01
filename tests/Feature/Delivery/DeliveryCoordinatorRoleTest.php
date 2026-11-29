<?php

namespace Tests\Feature\Delivery;

use App\Models\User;
use App\Services\Delivery\DeliveryStaffAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rol de coordinación de Delivery (pedido explícito del usuario: "necesito que
 * crees roles para coordinación de esto de delivery").
 *
 * Es personal de Arka01 que entra al MISMO panel administrativo, pero solo a la
 * vertical de Delivery. La frontera vive en
 * App\Services\Delivery\DeliveryStaffAccess y la aplican dos lugares que tienen
 * que coincidir: el middleware (acá) y el menú del front
 * (resources/js/Utils/adminNav.js). Estas pruebas existen para que esa frontera
 * no se corra sin que nadie se entere: si alguien agrega una ruta de Delivery
 * al panel y se olvida de la lista, o si la lista se abre de más, acá falla.
 */
class DeliveryCoordinatorRoleTest extends TestCase
{
    use RefreshDatabase;

    private function coordinator(): User
    {
        return User::factory()->create([
            'is_admin' => false,
            'is_delivery_coordinator' => true,
        ]);
    }

    public function test_el_rol_queda_reflejado_en_la_columna_role(): void
    {
        $coordinator = $this->coordinator();

        // `users.role` es la columna de consulta directa por SQL; la fuente de
        // verdad es el booleano. El hook de User::booted() las mantiene juntas.
        $this->assertSame(User::ROLE_DELIVERY_COORDINATOR, $coordinator->role);
        $this->assertTrue($coordinator->isDeliveryCoordinator());
        $this->assertTrue($coordinator->isDeliveryStaff());
    }

    public function test_una_cuenta_de_coordinacion_no_es_un_pasajero(): void
    {
        // Si cayera en isClient(), la navegación de cliente y el Dashboard de
        // carreras se le mostrarían como si fuera a pedir viajes.
        $this->assertFalse($this->coordinator()->isClient());
    }

    public function test_entra_a_las_pantallas_de_delivery_del_panel(): void
    {
        $coordinator = $this->coordinator();

        foreach ([
            'admin.deliveries.index',
            'admin.couriers.index',
            'admin.businesses.index',
            'admin.delivery-cooperatives.index',
            'admin.delivery-pricing.index',
            'admin.delivery-zones.index',
            'admin.delivery-wallets.index',
        ] as $routeName) {
            $this->actingAs($coordinator)
                ->get(route($routeName))
                ->assertSuccessful();
        }
    }

    public function test_no_entra_al_resto_del_panel(): void
    {
        $coordinator = $this->coordinator();

        // Una muestra de cada área ajena a Delivery: cuentas, dinero,
        // configuración y contenido.
        foreach ([
            'admin.clients.index',
            'admin.drivers.index',
            'admin.plans.index',
            'admin.system.index',
            'admin.metrics.index',
        ] as $routeName) {
            $this->actingAs($coordinator)
                ->get(route($routeName))
                ->assertForbidden();
        }
    }

    public function test_un_usuario_comun_sigue_sin_entrar_a_delivery(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $this->actingAs($user)->get(route('admin.deliveries.index'))->assertForbidden();
    }

    public function test_el_admin_conserva_el_acceso_completo(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->get(route('admin.deliveries.index'))->assertSuccessful();
        $this->actingAs($admin)->get(route('admin.system.index'))->assertSuccessful();
    }

    public function test_al_entrar_aterriza_en_el_tablero_de_entregas(): void
    {
        // Para esta cuenta el Dashboard de carreras estaría vacío: no es
        // pasajero ni conductor.
        $this->actingAs($this->coordinator())
            ->get(route('dashboard'))
            ->assertRedirect(route('admin.deliveries.index'));
    }

    public function test_el_admin_no_es_desviado_del_dashboard(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_delivery_coordinator' => true]);

        $this->actingAs($admin)->get(route('dashboard'))->assertSuccessful();
    }

    public function test_la_lista_blanca_cubre_solo_rutas_de_delivery(): void
    {
        $this->assertTrue(DeliveryStaffAccess::allows('admin.deliveries.show'));
        $this->assertTrue(DeliveryStaffAccess::allows('admin.delivery-wallets.settle-courier'));

        $this->assertFalse(DeliveryStaffAccess::allows('admin.users.show'));
        $this->assertFalse(DeliveryStaffAccess::allows('admin.plans.index'));
        $this->assertFalse(DeliveryStaffAccess::allows(null));
    }

    public function test_el_frontend_recibe_el_rol_para_recortar_el_menu(): void
    {
        $this->actingAs($this->coordinator())
            ->get(route('admin.deliveries.index'))
            ->assertInertia(fn ($page) => $page
                ->where('auth.isDeliveryCoordinator', true)
                ->where('auth.deliveryStaffNavGroups', DeliveryStaffAccess::NAV_GROUPS));
    }
}
