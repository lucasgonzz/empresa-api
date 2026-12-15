<?php

namespace Tests\Feature\Alertas;

use App\Http\Controllers\Helpers\sale\VentasSinCobrarHelper;
use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Mision alertas-cobros-clientes-borrados (caso Servian, 15/12/2026).
 *
 * Un cliente BORRADO (soft delete) seguia apareciendo en Alertas de cobros porque su venta
 * conserva una `current_acount` sin_pagar. `Sale::client()` usa `withTrashed()`, asi que la
 * tarjeta lo mostraba con nombre y saldo. Lo correcto: las ventas de clientes borrados no
 * cuentan como deuda viva en ningun lado (pantalla, recordatorios, asistente).
 *
 * Criterios clavados aca:
 *  - CA1: la pantalla (`GET api/sales-ventas-sin-cobrar`) NO trae la venta del cliente borrado.
 *  - CA2: la venta de un cliente ACTIVO sigue apareciendo (no regresion).
 *  - CA3: la venta SIN cliente (`client_id` null) sigue apareciendo (no regresion).
 *  - CA4: `VentasSinCobrarHelper::query_de_ventas()` directo tampoco la devuelve.
 *
 * 🔴 Todas las aserciones filtran por los ids que crea este test: la base arrastra datos de
 * otras suites.
 *
 * PHP 7.4 (nada de `?->`, `match` ni `str_contains`).
 */
class Ventas_sin_cobrar_clientes_borrados_Test extends EmpresaTestCase
{
    /** La ruta bajo prueba. */
    const RUTA = 'api/sales-ventas-sin-cobrar';

    /** @var \App\Models\User Dueño de la empresa. */
    protected $owner;

    /** @var \App\Models\Client Cliente activo con deuda. */
    protected $cliente_activo;

    /** @var \App\Models\Client Cliente borrado (soft delete) con deuda viva. */
    protected $cliente_borrado;

    /** @var \App\Models\Sale Venta impaga del cliente activo. */
    protected $venta_activo;

    /** @var \App\Models\Sale Venta impaga del cliente borrado. */
    protected $venta_borrado;

    /** @var \App\Models\Sale Venta impaga sin cliente asignado. */
    protected $venta_sin_cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $sufijo = uniqid();

        $this->owner = User::create([
            'name'         => 'Dueño alertas borrados',
            'company_name' => 'Ferreteria alertas borrados',
            'email'        => 'alertas-borrados-owner-'.$sufijo.'@test.local',
            'password'     => Hash::make('secret'),
            'dias_alertar_administradores_ventas_no_cobradas' => 5,
        ]);

        $this->cliente_activo = Client::create([
            'name'    => 'Cliente activo con deuda',
            'user_id' => $this->owner->id,
            'phone'   => '5493416001123',
        ]);

        $this->cliente_borrado = Client::create([
            'name'    => 'Cliente borrado con deuda',
            'user_id' => $this->owner->id,
            'phone'   => '5493416001124',
        ]);

        // Tres ventas impagas de 10 dias: activo, borrado y sin cliente.
        $this->venta_activo      = $this->venta_sin_cobrar($this->cliente_activo->id);
        $this->venta_borrado     = $this->venta_sin_cobrar($this->cliente_borrado->id);
        $this->venta_sin_cliente = $this->venta_sin_cobrar(null);

        // Soft delete DESPUES de crear la deuda: es el caso real (la venta conserva su cuenta).
        $this->cliente_borrado->delete();

        Auth::forgetGuards();
        $this->actingAs($this->owner, 'web');
    }

    /**
     * Crea una venta impaga de 10 dias con su `current_acount` sin_pagar.
     *
     * @param int|null $client_id Cliente de la venta (null = venta sin cliente asignado).
     * @return \App\Models\Sale
     */
    protected function venta_sin_cobrar($client_id)
    {
        $creada_at = now()->subDays(10);

        $sale = Sale::create([
            'user_id'     => $this->owner->id,
            'client_id'   => $client_id,
            'moneda_id'   => 1,
            'total'       => 1000,
            'terminada'   => 1,
            'created_at'  => $creada_at,
            'updated_at'  => $creada_at,
        ]);

        CurrentAcount::create([
            'user_id'    => $this->owner->id,
            'client_id'  => $client_id,
            'sale_id'    => $sale->id,
            'moneda_id'  => 1,
            'debe'       => 1000,
            'haber'      => 0,
            'saldo'      => 1000,
            'status'     => 'sin_pagar',
            'created_at' => $creada_at,
            'updated_at' => $creada_at,
        ]);

        return $sale;
    }

    /**
     * Pega a la pantalla y devuelve los ids de venta de las tres ventas del test, ordenados.
     *
     * @return array<int, int>
     */
    protected function ids_de_la_pantalla()
    {
        $respuesta = $this->getJson(self::RUTA);

        $respuesta->assertStatus(200);

        $json = $respuesta->json();

        $this->assertArrayHasKey('models', $json, 'La respuesta perdio la clave "models".');

        // Ids de las ventas del fixture, para ignorar lo que arrastra la base.
        $propios = [
            (int) $this->venta_activo->id,
            (int) $this->venta_borrado->id,
            (int) $this->venta_sin_cliente->id,
        ];

        $ids = [];

        foreach ($json['models'] as $fila) {
            foreach ($fila['ventas_sin_cobrar'] as $venta) {
                if (in_array((int) $venta['id'], $propios, true)) {
                    $ids[] = (int) $venta['id'];
                }
            }
        }

        sort($ids);

        return $ids;
    }

    /**
     * CA1 — la venta del cliente borrado no aparece en la pantalla de Alertas de cobros.
     *
     * @test
     * @return void
     */
    public function la_pantalla_no_muestra_ventas_de_clientes_borrados()
    {
        $this->assertNotContains(
            (int) $this->venta_borrado->id,
            $this->ids_de_la_pantalla(),
            'La venta del cliente BORRADO aparece en Alertas de cobros.'
        );
    }

    /**
     * CA2 — la venta del cliente activo sigue apareciendo (no regresion).
     *
     * @test
     * @return void
     */
    public function la_pantalla_sigue_mostrando_ventas_de_clientes_activos()
    {
        $this->assertContains(
            (int) $this->venta_activo->id,
            $this->ids_de_la_pantalla(),
            'La venta del cliente ACTIVO dejo de aparecer en Alertas de cobros.'
        );
    }

    /**
     * CA3 — la venta sin cliente sigue apareciendo, en una fila sin `client` (no regresion).
     *
     * @test
     * @return void
     */
    public function la_pantalla_sigue_mostrando_ventas_sin_cliente()
    {
        $respuesta = $this->getJson(self::RUTA);

        $respuesta->assertStatus(200);

        $fila_sin_cliente = null;

        foreach ($respuesta->json()['models'] as $fila) {
            if (is_null($fila['client'])) {
                $fila_sin_cliente = $fila;
            }
        }

        $this->assertNotNull($fila_sin_cliente, 'Desaparecio la fila de ventas sin cliente asignado.');

        $ids = [];

        foreach ($fila_sin_cliente['ventas_sin_cobrar'] as $venta) {
            $ids[] = (int) $venta['id'];
        }

        $this->assertContains(
            (int) $this->venta_sin_cliente->id,
            $ids,
            'La venta sin cliente dejo de aparecer en la fila sin cliente.'
        );
    }

    /**
     * CA4 — `query_de_ventas()` directo (recordatorios y asistente) devuelve el mismo conjunto
     * que la pantalla: sin la venta del borrado, con la del activo y la del sin cliente.
     *
     * @test
     * @return void
     */
    public function el_helper_directo_tampoco_devuelve_ventas_de_clientes_borrados()
    {
        $ids = VentasSinCobrarHelper::query_de_ventas($this->owner->id, null, 5)
            ->pluck('id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();

        $this->assertNotContains(
            (int) $this->venta_borrado->id,
            $ids,
            'query_de_ventas() devuelve la venta de un cliente BORRADO.'
        );
        $this->assertContains((int) $this->venta_activo->id, $ids, 'Falta la venta del cliente activo.');
        $this->assertContains((int) $this->venta_sin_cliente->id, $ids, 'Falta la venta sin cliente.');
    }
}
