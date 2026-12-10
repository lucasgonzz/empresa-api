<?php

namespace Tests\Feature\VentasEliminadas;

use App\Models\AfipTicket;
use App\Models\Article;
use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión ventas-eliminadas-y-devoluciones — CA6 de PLAN.md §6 (lado API).
 *
 * `GET api/sale/{id}/devoluciones` devuelve las devoluciones (notas de crédito con artículos) de la venta,
 * en orden de creación, cada una con su total, si se facturó en ARCA (y con qué comprobante) y la tablita
 * de artículos devueltos. Una nota de monto libre (sin artículos) no es una devolución. Una venta de otro
 * negocio da 404.
 *
 * Las devoluciones nacen por el endpoint real (`POST api/devoluciones`); el comprobante de ARCA se crea
 * directo, como en `Devoluciones/9_Aviso_de_nota_existente_y_notas_sin_cliente_Test`: facturar sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group devoluciones
 */
class Devoluciones_de_la_venta_Test extends EmpresaTestCase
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
     * Venta de 3 unidades a $1.000 de un artículo propio, con cliente.
     *
     * @param int|null $user_id Dueño de la venta (por defecto el del fixture).
     * @return array ['venta', 'cliente', 'articulo']
     */
    protected function venta_de_tres($user_id = null)
    {
        $user_id = is_null($user_id) ? $this->dueno->id : $user_id;

        $cliente = Client::create(['name' => 'Cliente devoluciones', 'user_id' => $user_id]);
        $articulo = Article::create(['name' => 'Artículo devoluciones', 'user_id' => $user_id]);

        $venta = Sale::create([
            'user_id'   => $user_id,
            'client_id' => $cliente->id,
            'moneda_id' => 1,
            'total'     => 3000,
            'terminada' => 1,
        ]);

        $venta->articles()->attach($articulo->id, ['amount' => 3, 'price' => 1000]);

        return ['venta' => $venta, 'cliente' => $cliente, 'articulo' => $articulo];
    }

    /**
     * Crea una devolución de solo plata por el endpoint real y devuelve la nota de crédito que nace.
     *
     * @param array $e Escenario de venta_de_tres().
     * @param int $unidades
     * @return \App\Models\CurrentAcount
     */
    protected function devolver($e, $unidades)
    {
        $antes = CurrentAcount::where('sale_id', $e['venta']->id)->where('status', 'nota_credito')->max('id');

        $this->post('api/devoluciones/', [
            'sale_id'                   => $e['venta']->id,
            'client_id'                 => $e['cliente']->id,
            'generar_current_acount'    => false,
            'total_devolucion'          => 1000 * $unidades,
            'observaciones'             => 'test',
            'items'                     => [[
                'is_article'         => true,
                'id'                 => $e['articulo']->id,
                'name'               => 'Artículo devoluciones',
                'unidades_devueltas' => $unidades,
                'price_vender'       => 1000,
                'costo_real'         => 0,
                'discount'           => 0,
            ]],
            'descriptions'              => [],
            'discounts'                 => [],
            'surchages'                 => [],
            'regresar_stock'            => false,
            'update_unidades_devueltas' => false,
            'facturar_nota_credito'     => null,
        ])->assertStatus(201);

        $nota = CurrentAcount::where('sale_id', $e['venta']->id)
            ->where('status', 'nota_credito')
            ->where('id', '>', (int) $antes)
            ->orderBy('id')
            ->first();

        $this->assertNotNull($nota, 'La devolución no dejó su nota de crédito.');

        return $nota;
    }

    /**
     * CA6: lista las dos devoluciones en orden, con su total, ARCA y artículos; la nota de monto libre no entra.
     *
     * @test
     */
    public function lista_las_dos_con_sus_articulos_y_arca()
    {
        $e = $this->venta_de_tres();

        $nota_uno = $this->devolver($e, 1);
        $nota_dos = $this->devolver($e, 2);

        // Comprobante de ARCA de la segunda devolución (creado directo: facturar sale a la red).
        AfipTicket::forceCreate([
            'nota_credito_id' => $nota_dos->id,
            'resultado'       => 'A',
            'cbte_tipo'       => 8,
            'cbte_letra'      => 'B',
            'punto_venta'     => TestingFerreteriaSeeder::PUNTO_VENTA,
            'cbte_numero'     => 12,
            'importe_total'   => 2000,
            'cae'             => '86395456418990',
        ]);

        // Una nota de monto libre, sin artículos: no es una devolución de mercadería.
        CurrentAcount::create([
            'detalle'   => 'Nota Credito monto libre',
            'haber'     => 500,
            'status'    => 'nota_credito',
            'sale_id'   => $e['venta']->id,
            'client_id' => $e['cliente']->id,
            'user_id'   => $this->dueno->id,
            'moneda_id' => 1,
        ]);

        $respuesta = $this->getJson('api/sale/'.$e['venta']->id.'/devoluciones');

        $respuesta->assertStatus(200);

        $devoluciones = $respuesta->json('devoluciones');

        $this->assertCount(2, $devoluciones, 'Sólo las notas con artículos son devoluciones.');

        $this->assertEquals($nota_uno->id, $devoluciones[0]['id']);
        $this->assertEquals(1000, $devoluciones[0]['total']);
        $this->assertFalse($devoluciones[0]['facturada_en_arca']);
        $this->assertNull($devoluciones[0]['comprobante_arca']);
        $this->assertCount(1, $devoluciones[0]['articulos']);
        $this->assertEquals($e['articulo']->id, $devoluciones[0]['articulos'][0]['article_id']);
        $this->assertSame('Artículo devoluciones', $devoluciones[0]['articulos'][0]['nombre']);
        $this->assertEquals(1, $devoluciones[0]['articulos'][0]['cantidad']);
        $this->assertEquals(1000, $devoluciones[0]['articulos'][0]['precio']);
        $this->assertEquals(1000, $devoluciones[0]['articulos'][0]['subtotal']);

        $this->assertEquals($nota_dos->id, $devoluciones[1]['id']);
        $this->assertEquals(2000, $devoluciones[1]['total']);
        $this->assertTrue($devoluciones[1]['facturada_en_arca']);
        $this->assertEquals(12, $devoluciones[1]['comprobante_arca']['cbte_numero']);
        $this->assertEquals(8, $devoluciones[1]['comprobante_arca']['cbte_tipo']);
        $this->assertCount(1, $devoluciones[1]['articulos']);
        $this->assertEquals(2, $devoluciones[1]['articulos'][0]['cantidad']);
        $this->assertEquals(1000, $devoluciones[1]['articulos'][0]['precio']);
        $this->assertEquals(2000, $devoluciones[1]['articulos'][0]['subtotal']);
    }

    /**
     * CA6: una venta de otro negocio da 404 (no se filtran devoluciones ajenas).
     *
     * @test
     */
    public function venta_ajena_404()
    {
        $otro_dueno = User::create([
            'name'         => 'Otro dueño devoluciones',
            'company_name' => 'Otro negocio',
            'email'        => 'devoluciones-otro-'.uniqid().'@test.local',
            'password'     => Hash::make('x'),
        ]);

        $ajena = $this->venta_de_tres($otro_dueno->id);
        $propia = $this->venta_de_tres();

        // Control: la venta propia sí responde (sin esto un 404 por ruta inexistente haría pasar el test).
        $this->getJson('api/sale/'.$propia['venta']->id.'/devoluciones')->assertStatus(200);

        $this->getJson('api/sale/'.$ajena['venta']->id.'/devoluciones')->assertStatus(404);
        $this->getJson('api/sale/99999999/devoluciones')->assertStatus(404);
    }
}
