<?php

namespace Tests\Feature\Devoluciones;

use App\Models\Article;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\PermissionEmpresa;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión historial-devoluciones-cliente — historial de devoluciones de mercadería por cliente.
 *
 * Contrato (PLAN §2):
 *  - GET api/devoluciones/clients/{client_id}?count_only=1  -> {cantidad}
 *  - GET api/devoluciones/clients/{client_id}               -> {devoluciones: [{id, num_receipt, created_at,
 *                                                              total, moneda_id, venta: {id, num} | null}]}
 *  - GET api/devoluciones/clients/{client_id}/{return_id}   -> {devolucion} (contrato de la tarjeta + venta)
 *  - GET api/devoluciones/clients/{client_id}/{return_id}/sale -> {model} (venta original, aun eliminada)
 *
 * El cliente de una devolución es el de la nota (`client_id`, con cuenta corriente) y, si no tiene, el de la
 * venta (devoluciones históricas). Las devoluciones nuevas sin venta y sin cuenta corriente guardan el cliente
 * elegido en `devolucion_client_id`. Una devolución es la definición existente: nota de crédito con artículos;
 * la nota de monto libre no entra.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group devoluciones
 */
class HistorialDevolucionesClienteTest extends EmpresaTestCase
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
     * Cliente de un dueño.
     *
     * @param int|null $user_id Por defecto el dueño del fixture.
     * @return \App\Models\Client
     */
    protected function cliente($user_id = null)
    {
        return Client::create([
            'name'    => 'zz Cliente historial devoluciones '.uniqid(),
            'user_id' => is_null($user_id) ? $this->dueno->id : $user_id,
        ]);
    }

    /**
     * Artículo de un dueño.
     *
     * @param int|null $user_id
     * @return \App\Models\Article
     */
    protected function crear_articulo_de($user_id = null)
    {
        return Article::create([
            'name'    => 'zz Artículo historial devoluciones '.uniqid(),
            'user_id' => is_null($user_id) ? $this->dueno->id : $user_id,
        ]);
    }

    /**
     * Venta de 3 unidades a $1.000, con o sin cliente.
     *
     * @param \App\Models\Client|null $cliente
     * @param \App\Models\Article $articulo
     * @param int|null $user_id
     * @param int $num
     * @return \App\Models\Sale
     */
    protected function venta($cliente, $articulo, $user_id = null, $num = 4321)
    {
        $venta = Sale::create([
            'user_id'   => is_null($user_id) ? $this->dueno->id : $user_id,
            'client_id' => is_null($cliente) ? null : $cliente->id,
            'num'       => $num,
            'moneda_id' => 1,
            'total'     => 3000,
            'terminada' => 1,
        ]);

        $venta->articles()->attach($articulo->id, ['amount' => 3, 'price' => 1000]);

        return $venta;
    }

    /**
     * Nota de crédito creada directo (dato histórico), con o sin artículos.
     *
     * @param array $campos Campos de la nota (client_id, credit_account_id, sale_id, haber...).
     * @param \App\Models\Article|null $articulo Si viene, la nota lleva ese renglón (es una devolución).
     * @param int|null $user_id
     * @return \App\Models\CurrentAcount
     */
    protected function nota($campos, $articulo = null, $user_id = null)
    {
        $nota = CurrentAcount::create(array_merge([
            'detalle'     => 'Nota Credito historial devoluciones',
            'haber'       => 1000,
            'status'      => 'nota_credito',
            'num_receipt' => rand(1000, 9999),
            'user_id'     => is_null($user_id) ? $this->dueno->id : $user_id,
            'moneda_id'   => 1,
        ], $campos));

        if (!is_null($articulo)) {
            $nota->articles()->attach($articulo->id, ['amount' => 1, 'price' => 1000]);
        }

        return $nota;
    }

    /**
     * Dueño de otro negocio.
     *
     * @return \App\Models\User
     */
    protected function otro_dueno()
    {
        return User::create([
            'name'         => 'Otro dueño historial devoluciones',
            'company_name' => 'Otro negocio',
            'email'        => 'historial-devoluciones-'.uniqid().'@test.local',
            'password'     => Hash::make('x'),
        ]);
    }

    /**
     * Payload del POST de devolución de mercadería sin venta y sin cuenta corriente.
     *
     * @param \App\Models\Client $cliente
     * @param \App\Models\Article $articulo
     * @return array
     */
    protected function payload_sin_venta($cliente, $articulo)
    {
        return [
            'sale_id'                   => null,
            'client_id'                 => $cliente->id,
            'generar_current_acount'    => false,
            'total_devolucion'          => 1000,
            'observaciones'             => 'zz sin venta',
            'items'                     => [[
                'is_article'         => true,
                'id'                 => $articulo->id,
                'name'               => $articulo->name,
                'unidades_devueltas' => 1,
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
        ];
    }

    /**
     * Venta histórica: la nota no tiene cliente contable pero su venta sí. Entra al historial de ese cliente,
     * con su venta, y la cantidad la cuenta.
     *
     * @test
     */
    public function venta_historica_sin_cliente_contable_entra_por_el_cliente_de_la_venta()
    {
        $cliente = $this->cliente();
        $articulo = $this->crear_articulo_de();
        $venta = $this->venta($cliente, $articulo, null, 4321);

        $nota = $this->nota(['sale_id' => $venta->id, 'client_id' => null, 'credit_account_id' => null], $articulo);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'?count_only=1')
            ->assertStatus(200)
            ->assertJson(['cantidad' => 1]);

        $respuesta = $this->getJson('api/devoluciones/clients/'.$cliente->id);

        $respuesta->assertStatus(200);

        $devoluciones = $respuesta->json('devoluciones');

        $this->assertCount(1, $devoluciones);
        $this->assertEquals($nota->id, $devoluciones[0]['id']);
        $this->assertEquals($nota->num_receipt, $devoluciones[0]['num_receipt']);
        $this->assertEquals(1000, $devoluciones[0]['total']);
        $this->assertEquals(1, $devoluciones[0]['moneda_id']);
        $this->assertNotNull($devoluciones[0]['created_at']);
        $this->assertEquals($venta->id, $devoluciones[0]['venta']['id']);
        $this->assertEquals(4321, $devoluciones[0]['venta']['num']);
    }

    /**
     * Nota con vínculo contable (cliente y cuenta corriente) y sin venta: entra con `venta` nula. Se ordena
     * por id descendente junto con una histórica.
     *
     * @test
     */
    public function nota_con_vinculo_contable_sin_venta_entra_con_venta_nula_y_orden_descendente()
    {
        $cliente = $this->cliente();
        $articulo = $this->crear_articulo_de();

        $cuenta = CreditAccount::create([
            'model_name' => 'client',
            'user_id'    => $this->dueno->id,
            'model_id'   => $cliente->id,
            'moneda_id'  => 1,
            'saldo'      => 0,
        ]);

        $contable = $this->nota(['client_id' => $cliente->id, 'credit_account_id' => $cuenta->id, 'sale_id' => null], $articulo);

        $venta = $this->venta($cliente, $articulo);
        $historica = $this->nota(['sale_id' => $venta->id, 'client_id' => null, 'credit_account_id' => null], $articulo);

        $respuesta = $this->getJson('api/devoluciones/clients/'.$cliente->id);

        $respuesta->assertStatus(200);

        $devoluciones = $respuesta->json('devoluciones');

        $this->assertCount(2, $devoluciones);
        $this->assertEquals($historica->id, $devoluciones[0]['id'], 'Orden descendente por id.');
        $this->assertEquals($contable->id, $devoluciones[1]['id']);
        $this->assertNull($devoluciones[1]['venta']);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'?count_only=1')->assertJson(['cantidad' => 2]);
    }

    /**
     * El POST real sin venta y sin cuenta corriente deja la nota sin client_id ni credit_account_id (flujo de
     * escritura y saldos intactos) y el historial la encuentra por el cliente elegido.
     *
     * @test
     */
    public function post_real_sin_venta_y_sin_cuenta_corriente_aparece_en_el_historial()
    {
        $cliente = $this->cliente();
        $articulo = $this->crear_articulo_de();

        $this->postJson('api/devoluciones', $this->payload_sin_venta($cliente, $articulo))->assertStatus(201);

        // La nota que nació es la única que lleva el artículo recién creado.
        $nota = CurrentAcount::where('status', 'nota_credito')
            ->whereHas('articles', function ($query) use ($articulo) {
                $query->where('articles.id', $articulo->id);
            })
            ->orderBy('id', 'desc')
            ->first();

        $this->assertNotNull($nota, 'El POST no dejó su nota de crédito.');
        $this->assertNull($nota->client_id, 'Sin cuenta corriente la nota no lleva el cliente contable.');
        $this->assertNull($nota->credit_account_id, 'Sin cuenta corriente no hay cuenta.');
        $this->assertNull($nota->sale_id);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'?count_only=1')
            ->assertStatus(200)
            ->assertJson(['cantidad' => 1]);

        $devoluciones = $this->getJson('api/devoluciones/clients/'.$cliente->id)->json('devoluciones');

        $this->assertCount(1, $devoluciones);
        $this->assertEquals($nota->id, $devoluciones[0]['id']);
        $this->assertNull($devoluciones[0]['venta']);
    }

    /**
     * Un cliente ajeno enviado en el POST no se guarda como vínculo: el POST responde igual (201) y la nota no
     * aparece en el historial del cliente ajeno.
     *
     * @test
     */
    public function post_con_cliente_ajeno_responde_igual_y_no_vincula()
    {
        $otro = $this->otro_dueno();
        $ajeno = $this->cliente($otro->id);
        $articulo = $this->crear_articulo_de();

        $this->postJson('api/devoluciones', $this->payload_sin_venta($ajeno, $articulo))->assertStatus(201);

        $this->assertSame(0, CurrentAcount::where('status', 'nota_credito')
            ->where('user_id', $this->dueno->id)
            ->where('client_id', $ajeno->id)
            ->count());

        // Control: el historial de un cliente propio responde (sin esto un 404 por ruta inexistente haría pasar el test).
        $this->getJson('api/devoluciones/clients/'.$this->cliente()->id.'?count_only=1')
            ->assertStatus(200)
            ->assertJson(['cantidad' => 0]);

        // El historial del cliente ajeno es 404 para este comercio: no hay manera de ver el vínculo.
        $this->getJson('api/devoluciones/clients/'.$ajeno->id)->assertStatus(404);
    }

    /**
     * La nota de monto libre (sin artículos) no es una devolución: no entra ni en la lista ni en la cantidad,
     * ni siquiera con cliente contable y venta; y las devoluciones de otro cliente no se mezclan.
     *
     * @test
     */
    public function nota_de_monto_libre_y_notas_de_otro_cliente_quedan_afuera()
    {
        $cliente = $this->cliente();
        $otro_cliente = $this->cliente();
        $articulo = $this->crear_articulo_de();
        $venta = $this->venta($cliente, $articulo);

        $cuenta = CreditAccount::create([
            'model_name' => 'client',
            'user_id'    => $this->dueno->id,
            'model_id'   => $cliente->id,
            'moneda_id'  => 1,
            'saldo'      => 0,
        ]);

        $this->nota(['sale_id' => $venta->id, 'client_id' => $cliente->id, 'credit_account_id' => $cuenta->id, 'haber' => 500]);

        $venta_otro = $this->venta($otro_cliente, $articulo, null, 8765);
        $this->nota(['sale_id' => $venta_otro->id, 'client_id' => null, 'credit_account_id' => null], $articulo);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'?count_only=1')
            ->assertStatus(200)
            ->assertJson(['cantidad' => 0]);

        $this->assertCount(0, $this->getJson('api/devoluciones/clients/'.$cliente->id)->json('devoluciones'));
    }

    /**
     * Cliente, nota y venta ajenos dan 404 en los tres endpoints; un cliente propio con la nota de otro
     * cliente también.
     *
     * @test
     */
    public function cliente_nota_o_venta_ajenos_dan_404()
    {
        $otro = $this->otro_dueno();
        $articulo_ajeno = $this->crear_articulo_de($otro->id);
        $cliente_ajeno = $this->cliente($otro->id);
        $venta_ajena = $this->venta($cliente_ajeno, $articulo_ajeno, $otro->id);
        $nota_ajena = $this->nota(['sale_id' => $venta_ajena->id], $articulo_ajeno, $otro->id);

        $propio = $this->cliente();
        $articulo = $this->crear_articulo_de();
        $venta_propia = $this->venta($propio, $articulo);
        $nota_propia = $this->nota(['sale_id' => $venta_propia->id], $articulo);

        // Control: lo propio responde (sin esto un 404 por ruta inexistente haría pasar el test).
        $this->getJson('api/devoluciones/clients/'.$propio->id.'/'.$nota_propia->id)->assertStatus(200);

        // Cliente ajeno.
        $this->getJson('api/devoluciones/clients/'.$cliente_ajeno->id)->assertStatus(404);
        $this->getJson('api/devoluciones/clients/'.$cliente_ajeno->id.'?count_only=1')->assertStatus(404);
        $this->getJson('api/devoluciones/clients/'.$cliente_ajeno->id.'/'.$nota_ajena->id)->assertStatus(404);
        $this->getJson('api/devoluciones/clients/'.$cliente_ajeno->id.'/'.$nota_ajena->id.'/sale')->assertStatus(404);

        // Nota de otro cliente bajo un cliente propio.
        $this->getJson('api/devoluciones/clients/'.$propio->id.'/'.$nota_ajena->id)->assertStatus(404);
        $this->getJson('api/devoluciones/clients/'.$propio->id.'/'.$nota_ajena->id.'/sale')->assertStatus(404);

        // Nota propia con la venta ajena vinculada: no se abre ni se muestra (el vínculo verificado falla).
        $nota_con_venta_ajena = $this->nota(['sale_id' => $venta_ajena->id, 'client_id' => $propio->id], $articulo);
        $this->getJson('api/devoluciones/clients/'.$propio->id.'/'.$nota_con_venta_ajena->id.'/sale')->assertStatus(404);
    }

    /**
     * Sin el permiso del módulo de Devoluciones, un empleado recibe 403 en el historial y su detalle.
     *
     * @test
     */
    public function empleado_sin_permiso_de_devoluciones_recibe_403()
    {
        $cliente = $this->cliente();
        $articulo = $this->crear_articulo_de();
        $venta = $this->venta($cliente, $articulo);
        $nota = $this->nota(['sale_id' => $venta->id], $articulo);

        $empleado = User::create([
            'name'         => 'Empleado historial devoluciones',
            'company_name' => 'Ferreteria historial devoluciones',
            'email'        => 'historial-devoluciones-emp-'.uniqid().'@test.local',
            'password'     => Hash::make('x'),
            'owner_id'     => $this->dueno->id,
        ]);

        // Sin permisos de ningún tipo.
        $empleado->permissions()->sync([]);

        $this->actingAs($empleado->fresh(), 'web');

        $this->getJson('api/devoluciones/clients/'.$cliente->id)->assertStatus(403);
        $this->getJson('api/devoluciones/clients/'.$cliente->id.'?count_only=1')->assertStatus(403);
        $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$nota->id)->assertStatus(403);
        $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$nota->id.'/sale')->assertStatus(403);
    }

    /**
     * Detalle de una devolución: contrato de la tarjeta existente (artículos, total, ARCA) más la venta.
     *
     * @test
     */
    public function el_detalle_trae_la_tarjeta_y_la_venta()
    {
        $cliente = $this->cliente();
        $articulo = $this->crear_articulo_de();
        $venta = $this->venta($cliente, $articulo, null, 4321);
        $nota = $this->nota(['sale_id' => $venta->id, 'client_id' => null, 'credit_account_id' => null], $articulo);

        $respuesta = $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$nota->id);

        $respuesta->assertStatus(200);

        $devolucion = $respuesta->json('devolucion');

        $this->assertEquals($nota->id, $devolucion['id']);
        $this->assertEquals(1000, $devolucion['total']);
        $this->assertFalse($devolucion['facturada_en_arca']);
        $this->assertNull($devolucion['comprobante_arca']);
        $this->assertCount(1, $devolucion['articulos']);
        $this->assertEquals($articulo->id, $devolucion['articulos'][0]['article_id']);
        $this->assertEquals(1, $devolucion['articulos'][0]['cantidad']);
        $this->assertEquals(1000, $devolucion['articulos'][0]['subtotal']);
        $this->assertEquals($venta->id, $devolucion['venta']['id']);
        $this->assertEquals(4321, $devolucion['venta']['num']);

        // Una nota de monto libre no se abre como devolución.
        $libre = $this->nota(['sale_id' => $venta->id, 'haber' => 500]);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$libre->id)->assertStatus(404);
    }

    /**
     * Venta original: se obtiene para el modal aunque haya sido eliminada mientras siga vinculada; una
     * devolución sin venta da 404.
     *
     * @test
     */
    public function la_venta_original_eliminada_sigue_consultable_y_sin_venta_da_404()
    {
        $cliente = $this->cliente();
        $articulo = $this->crear_articulo_de();
        $venta = $this->venta($cliente, $articulo);
        $nota = $this->nota(['sale_id' => $venta->id, 'client_id' => null, 'credit_account_id' => null], $articulo);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$nota->id.'/sale')
            ->assertStatus(200)
            ->assertJsonPath('model.id', $venta->id);

        $venta->delete();

        $this->assertNull(Sale::find($venta->id), 'Precondición: la venta quedó eliminada.');

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$nota->id.'/sale')
            ->assertStatus(200)
            ->assertJsonPath('model.id', $venta->id);

        // La devolución sigue en el historial con su venta.
        $devoluciones = $this->getJson('api/devoluciones/clients/'.$cliente->id)->json('devoluciones');

        $this->assertCount(1, $devoluciones);
        $this->assertEquals($venta->id, $devoluciones[0]['venta']['id']);

        // Una devolución sin venta no tiene nada que abrir.
        $cuenta = CreditAccount::create([
            'model_name' => 'client',
            'user_id'    => $this->dueno->id,
            'model_id'   => $cliente->id,
            'moneda_id'  => 1,
            'saldo'      => 0,
        ]);

        $sin_venta = $this->nota(['client_id' => $cliente->id, 'credit_account_id' => $cuenta->id, 'sale_id' => null], $articulo);

        $this->getJson('api/devoluciones/clients/'.$cliente->id.'/'.$sin_venta->id.'/sale')->assertStatus(404);
    }
}
