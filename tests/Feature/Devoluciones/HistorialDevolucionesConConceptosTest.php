<?php

namespace Tests\Feature\Devoluciones;

use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\NotaCreditoDescription;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Tests\EmpresaTestCase;

/**
 * Misión historial-devoluciones-cliente — cobertura de devoluciones de servicios y de conceptos ingresados a
 * mano (`nota_credito_descriptions`) en el historial por cliente, aun si la nota no tiene artículos.
 *
 * El detalle suma los arrays aditivos `servicios` y `conceptos` con la forma de renglón de los artículos
 * (nombre, cantidad, precio, subtotal). La nota de monto libre (sin ningún renglón) sigue afuera.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group devoluciones
 */
class HistorialDevolucionesConConceptosTest extends EmpresaTestCase
{
    /** @var User Dueño del fixture. */
    protected $dueno;

    /**
     * Carga el dueño del fixture.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
    }

    /**
     * @return \App\Models\Client
     */
    protected function cliente()
    {
        return Client::create(['name' => 'zz Cliente conceptos '.uniqid(), 'user_id' => $this->dueno->id]);
    }

    /**
     * Nota de crédito histórica del cliente, sin renglones.
     *
     * @param \App\Models\Client $cliente
     * @param array $campos
     * @return \App\Models\CurrentAcount
     */
    protected function nota($cliente, $campos = [])
    {
        return CurrentAcount::create(array_merge([
            'detalle'     => 'Nota Credito conceptos',
            'haber'       => 1500,
            'status'      => 'nota_credito',
            'num_receipt' => rand(1000, 9999),
            'user_id'     => $this->dueno->id,
            'client_id'   => $cliente->id,
            'moneda_id'   => 1,
        ], $campos));
    }

    /**
     * Devolución sólo de un servicio: entra a la lista y a la cantidad, y el detalle muestra su renglón.
     *
     * @test
     */
    public function devolucion_de_servicio_sin_articulos_entra_y_muestra_su_renglon()
    {
        $cliente = $this->cliente();
        $servicio = Service::create(['name' => 'zz Servicio devuelto', 'price' => 500, 'user_id' => $this->dueno->id]);
        $nota = $this->nota($cliente, ['haber' => 1000]);
        $nota->services()->attach($servicio->id, ['amount' => 2, 'price' => 500, 'discount' => null]);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'?count_only=1')
            ->assertStatus(200)
            ->assertJson(['cantidad' => 1]);

        $lista = $this->getJson('api/devoluciones/clients/'.$cliente->id)->json('devoluciones');
        $this->assertCount(1, $lista);
        $this->assertEquals($nota->id, $lista[0]['id']);

        $respuesta = $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$nota->id);
        $respuesta->assertStatus(200);

        $devolucion = $respuesta->json('devolucion');
        $this->assertCount(0, $devolucion['articulos']);
        $this->assertCount(1, $devolucion['servicios']);
        $this->assertEquals('zz Servicio devuelto', $devolucion['servicios'][0]['nombre']);
        $this->assertEquals(2, $devolucion['servicios'][0]['cantidad']);
        $this->assertEquals(500, $devolucion['servicios'][0]['precio']);
        $this->assertEquals(1000, $devolucion['servicios'][0]['subtotal']);
        $this->assertCount(0, $devolucion['conceptos']);
    }

    /**
     * Devolución sólo de un concepto manual: nombre = notes, precio = price, cantidad 1.
     *
     * @test
     */
    public function devolucion_de_concepto_manual_sin_articulos_entra_y_muestra_su_renglon()
    {
        $cliente = $this->cliente();
        $nota = $this->nota($cliente);
        NotaCreditoDescription::create(['notes' => 'zz Concepto manual', 'price' => 1500, 'current_acount_id' => $nota->id]);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'?count_only=1')
            ->assertStatus(200)
            ->assertJson(['cantidad' => 1]);

        $this->assertCount(1, $this->getJson('api/devoluciones/clients/'.$cliente->id)->json('devoluciones'));

        $respuesta = $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$nota->id);
        $respuesta->assertStatus(200);

        $devolucion = $respuesta->json('devolucion');
        $this->assertCount(0, $devolucion['articulos']);
        $this->assertCount(0, $devolucion['servicios']);
        $this->assertCount(1, $devolucion['conceptos']);
        $this->assertEquals('zz Concepto manual', $devolucion['conceptos'][0]['nombre']);
        $this->assertEquals(1, $devolucion['conceptos'][0]['cantidad']);
        $this->assertEquals(1500, $devolucion['conceptos'][0]['precio']);
        $this->assertEquals(1500, $devolucion['conceptos'][0]['subtotal']);
    }

    /**
     * El monto libre (sin ningún renglón) queda afuera, y una nota de proveedor con renglones también.
     *
     * @test
     */
    public function monto_libre_y_nota_de_proveedor_quedan_afuera()
    {
        $cliente = $this->cliente();

        $libre = $this->nota($cliente);

        $de_proveedor = $this->nota($cliente, ['provider_id' => 999999]);
        NotaCreditoDescription::create(['notes' => 'zz Concepto proveedor', 'price' => 1500, 'current_acount_id' => $de_proveedor->id]);

        // Control positivo: una devolución real del cliente sí cuenta (evita pasar por ruta inexistente).
        $real = $this->nota($cliente);
        NotaCreditoDescription::create(['notes' => 'zz Concepto real', 'price' => 1500, 'current_acount_id' => $real->id]);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'?count_only=1')
            ->assertStatus(200)
            ->assertJson(['cantidad' => 1]);

        $lista = $this->getJson('api/devoluciones/clients/'.$cliente->id)->json('devoluciones');
        $this->assertCount(1, $lista);
        $this->assertEquals($real->id, $lista[0]['id']);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$libre->id)->assertStatus(404);
        $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$de_proveedor->id)->assertStatus(404);
    }
}
