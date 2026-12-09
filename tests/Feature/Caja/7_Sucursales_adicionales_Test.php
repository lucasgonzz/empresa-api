<?php

namespace Tests\Feature\Caja;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\OpcionesDeCargaIaHelper;
use App\Http\Controllers\Helpers\caja\CajaAperturaHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Models\Address;
use App\Models\AperturaCaja;
use App\Models\Article;
use App\Models\Caja;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\Expense;
use App\Models\MovimientoCaja;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t193-m57 (ticket 193 de Ananda): una caja se puede usar desde varias sucursales.
 *
 * Hasta hoy una caja tenía `address_id` (una sucursal) o null (todas). Ananda tiene «Oficina» y
 * «Oficina gofrado» y necesita cobrar desde ambas en las mismas cajas. La capacidad es aditiva: la
 * caja suma sucursales ADICIONALES (tabla `address_caja`) y, si no se configura ninguna, se comporta
 * exactamente como antes.
 *
 * Regla: alcance de una caja = si `address_id` está vacío, todas; si no, `address_id` más las
 * sucursales adicionales. El servidor sólo rechaza por sucursal las cajas que TIENEN adicionales
 * (una caja de una sola sucursal o de todas no se valida, igual que hoy).
 *
 * Escenario base: sucursales A «Oficina», B «Oficina gofrado» y C «Casa Marcos» (dueño 500);
 * caja «Compartida» (address_id = A, adicionales [B], moneda 1, abierta, saldo 1000), caja
 * «Exclusiva» (address_id = C, sin adicionales) y caja «De todas» (address_id null).
 *
 * @group caja
 */
class Sucursales_adicionales_Test extends EmpresaTestCase
{
    /** @var \App\Models\Address Sucursal A «Oficina». */
    protected $sucursal_a;

    /** @var \App\Models\Address Sucursal B «Oficina gofrado». */
    protected $sucursal_b;

    /** @var \App\Models\Address Sucursal C «Casa Marcos». */
    protected $sucursal_c;

    /** @var \App\Models\Caja Caja de A con B como sucursal adicional. */
    protected $compartida;

    /** @var \App\Models\Caja Caja sólo de C, sin adicionales. */
    protected $exclusiva;

    /** @var \App\Models\Caja Caja de todas las sucursales (address_id null). */
    protected $de_todas;

    /**
     * Arma el escenario base. La caja Compartida se configura por la API real (PUT api/caja) para
     * probar el contrato y no depender de cómo se guarda el pivote por dentro.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $sufijo = substr(uniqid(), -6);

        $this->sucursal_a = Address::create(['street' => 'Oficina ' . $sufijo, 'user_id' => 500]);
        $this->sucursal_b = Address::create(['street' => 'Oficina gofrado ' . $sufijo, 'user_id' => 500]);
        $this->sucursal_c = Address::create(['street' => 'Casa Marcos ' . $sufijo, 'user_id' => 500]);

        $this->compartida = $this->crear_caja('zz Compartida ' . $sufijo, $this->sucursal_a->id);
        $this->exclusiva = $this->crear_caja('zz Exclusiva ' . $sufijo, $this->sucursal_c->id);
        $this->de_todas = $this->crear_caja('zz De todas ' . $sufijo, null);

        // Sumar B a la Compartida como lo haría la pantalla de Tesorería.
        $this->guardar_caja_por_api($this->compartida, [
            'address_id' => $this->sucursal_a->id,
            'addresses' => [['id' => $this->sucursal_b->id]],
        ])->assertStatus(200);
    }

    /**
     * Crea una caja del dueño 500, en pesos, con saldo 1000 y abierta.
     *
     * @param string $nombre Nombre de la caja.
     * @param int|null $address_id Sucursal propia (null = todas).
     * @return \App\Models\Caja
     */
    protected function crear_caja($nombre, $address_id)
    {
        $caja = Caja::create(['name' => $nombre, 'num' => 990020, 'user_id' => 500, 'saldo' => 1000,
            'moneda_id' => 1, 'address_id' => $address_id]);
        (new CajaAperturaHelper($caja->id))->abrir_caja();

        return $caja->fresh();
    }

    /**
     * PUT api/caja/{id} con los campos mínimos que manda la SPA, más los que se pasen.
     *
     * @param \App\Models\Caja $caja Caja a editar.
     * @param array $extra Campos que pisan o suman al pedido base.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function guardar_caja_por_api($caja, $extra)
    {
        return $this->putJson('api/caja/' . $caja->id, array_merge([
            'name' => $caja->name,
            'moneda_id' => 1,
            'current_acount_payment_methods' => [],
            'users' => [],
        ], $extra));
    }

    /**
     * Ids de las sucursales adicionales guardadas en el pivote de una caja (lectura directa).
     *
     * @param int $caja_id
     * @return array Ids ordenados.
     */
    protected function adicionales_en_base($caja_id)
    {
        $ids = DB::table('address_caja')->where('caja_id', $caja_id)->pluck('address_id')->map(function ($id) {
            return (int) $id;
        })->all();
        sort($ids);

        return $ids;
    }

    /**
     * Fila de método de pago que cobra en una caja.
     *
     * @param \App\Models\Caja $caja
     * @param float $monto
     * @return array
     */
    protected function fila($caja, $monto = 100)
    {
        return ['current_acount_payment_method_id' => 3, 'amount' => $monto, 'caja_id' => $caja->id,
            'moneda_id' => 1, 'cotizacion' => null, 'amount_cotizado' => null];
    }

    /**
     * Pedido de venta de contado, descontando stock, desde la sucursal indicada.
     *
     * @param array $filas Filas de cobro.
     * @param int|null $address_id Sucursal desde la que se vende.
     * @param float $total
     * @return array
     */
    protected function venta($filas, $address_id, $total = 100)
    {
        $articulo = Article::create(['name' => 'zz Sucursales adicionales', 'user_id' => 500, 'final_price' => $total,
            'status' => 'active', 'stock' => 10]);

        return ['client_id' => null, 'omitir_en_cuenta_corriente' => 0, 'save_current_acount' => 0,
            'to_check' => 0, 'moneda_id' => 1, 'total' => $total, 'sub_total' => $total, 'terminada' => 1,
            'discount_stock' => 1, 'discounts' => [], 'surchages' => [], 'discounts_in_services' => 1,
            'surchages_in_services' => 1, 'selected_payment_methods' => $filas,
            'current_acount_payment_method_id' => null, 'cuota_descuento' => 0, 'cuota_recargo' => 0,
            'address_id' => $address_id,
            'items' => [['id' => $articulo->id, 'is_article' => true, 'name' => $articulo->name, 'amount' => 1,
                'price_vender' => $total]]];
    }

    /**
     * Foto de todo lo que una venta rechazada no puede tocar.
     *
     * @return array
     */
    protected function foto()
    {
        $ids = [$this->compartida->id, $this->exclusiva->id, $this->de_todas->id];

        return [Sale::count(), CurrentAcount::count(), Expense::count(), MovimientoCaja::count(),
            Caja::whereIn('id', $ids)->orderBy('id')->pluck('saldo')->all(),
            AperturaCaja::whereIn('caja_id', $ids)->orderBy('id')->get()->toArray(),
            DB::table('article_sale')->count(), DB::table('current_acount_payment_method_sale')->count(),
            DB::table('stock_movements')->count()];
    }

    /** @test */
    public function guarda_solo_sucursales_validas_y_respeta_clientes_viejos()
    {
        $ajena = Address::create(['street' => 'zz Sucursal de otro dueño', 'user_id' => 999999]);
        $caja = $this->crear_caja('zz Caja a configurar', $this->sucursal_a->id);

        // PUT con la propia, B y una sucursal de otro dueño: sólo queda B.
        $respuesta = $this->guardar_caja_por_api($caja, [
            'address_id' => $this->sucursal_a->id,
            'addresses' => [['id' => $this->sucursal_b->id], ['id' => $this->sucursal_a->id], ['id' => $ajena->id]],
        ]);
        $respuesta->assertStatus(200);
        $this->assertEquals([$this->sucursal_b->id], collect($respuesta->json('model.addresses'))->pluck('id')->all(),
            'La respuesta de la caja trae sus sucursales adicionales (sólo B).');
        $this->assertEquals([$this->sucursal_b->id], $this->adicionales_en_base($caja->id));

        // PUT sin la clave `addresses` (SPA vieja): no toca el pivote.
        $this->guardar_caja_por_api($caja, ['address_id' => $this->sucursal_a->id, 'name' => 'zz Renombrada'])->assertStatus(200);
        $this->assertEquals([$this->sucursal_b->id], $this->adicionales_en_base($caja->id));

        // PUT con la lista vacía: lo vacía.
        $this->guardar_caja_por_api($caja, ['address_id' => $this->sucursal_a->id, 'addresses' => []])->assertStatus(200);
        $this->assertEquals([], $this->adicionales_en_base($caja->id));

        // PUT con adicionales y después con address_id null ("todas"): el pivote queda vacío.
        $this->guardar_caja_por_api($caja, ['address_id' => $this->sucursal_a->id, 'addresses' => [['id' => $this->sucursal_b->id]]])
            ->assertStatus(200);
        $this->assertEquals([$this->sucursal_b->id], $this->adicionales_en_base($caja->id));
        $this->guardar_caja_por_api($caja, ['address_id' => null, 'addresses' => [['id' => $this->sucursal_b->id]]])->assertStatus(200);
        $this->assertEquals([], $this->adicionales_en_base($caja->id));

        // POST (alta) con propia, B y ajena: sólo B.
        $alta = $this->postJson('api/caja', ['name' => 'zz Caja nueva', 'moneda_id' => 1,
            'address_id' => $this->sucursal_a->id, 'users' => [],
            'addresses' => [['id' => $this->sucursal_b->id], ['id' => $this->sucursal_a->id], ['id' => $ajena->id]]]);
        $alta->assertStatus(201);
        $this->assertEquals([$this->sucursal_b->id], collect($alta->json('model.addresses'))->pluck('id')->all());
        $this->assertEquals([$this->sucursal_b->id], $this->adicionales_en_base($alta->json('model.id')));
    }

    /** @test */
    public function borrar_la_caja_limpia_sus_sucursales()
    {
        $this->assertEquals([$this->sucursal_b->id], $this->adicionales_en_base($this->compartida->id),
            'Precondición: la Compartida tiene a B como sucursal adicional.');

        $this->deleteJson('api/caja/' . $this->compartida->id)->assertStatus(200);

        $this->assertEquals([], $this->adicionales_en_base($this->compartida->id));
    }

    /** @test */
    public function venta_desde_la_sucursal_propia_entra_en_la_caja()
    {
        Queue::fake();
        $antes = MovimientoCaja::where('caja_id', $this->compartida->id)->count();

        $respuesta = $this->postJson('api/sale', $this->venta([$this->fila($this->compartida)], $this->sucursal_a->id));

        $respuesta->assertStatus(201);
        $this->assertEquals(1100, $this->compartida->fresh()->saldo);
        $this->assertEquals($antes + 1, MovimientoCaja::where('caja_id', $this->compartida->id)->count());
        $this->assertEquals(100, MovimientoCaja::where('caja_id', $this->compartida->id)->orderBy('id', 'DESC')->first()->ingreso);
        $this->assertEquals($this->sucursal_a->id, Sale::findOrFail($respuesta->json('model.id'))->address_id);
    }

    /** @test */
    public function venta_desde_la_sucursal_adicional_entra_en_la_misma_caja_y_conserva_su_sucursal()
    {
        Queue::fake();
        $apertura = $this->compartida->current_apertura_caja_id;

        // La caja Compartida declara a B entre sus sucursales (contrato nuevo de lectura).
        $caja_json = $this->getJson('api/caja/' . $this->compartida->id);
        $caja_json->assertStatus(200);
        $this->assertEquals([$this->sucursal_b->id], collect($caja_json->json('model.addresses'))->pluck('id')->all());

        $respuesta = $this->postJson('api/sale', $this->venta([$this->fila($this->compartida)], $this->sucursal_b->id));

        $respuesta->assertStatus(201);
        $compartida = $this->compartida->fresh();
        $this->assertEquals(1100, $compartida->saldo);
        $this->assertEquals($apertura, $compartida->current_apertura_caja_id, 'Misma caja, misma apertura.');
        $this->assertEquals($this->sucursal_b->id, Sale::findOrFail($respuesta->json('model.id'))->address_id,
            'La venta conserva la sucursal desde la que se vendió.');
    }

    /** @test */
    public function venta_desde_una_tercera_sucursal_se_rechaza_sin_efectos()
    {
        Queue::fake();
        $payload = $this->venta([$this->fila($this->compartida)], $this->sucursal_c->id);
        $articulo = Article::findOrFail($payload['items'][0]['id']);
        $depositos = DB::table('address_article')->where('article_id', $articulo->id)->get()->toArray();
        $antes = $this->foto();

        $respuesta = $this->postJson('api/sale', $payload);

        $respuesta->assertStatus(422);
        $this->assertEquals('La caja ' . $this->compartida->name . ' no se usa en la sucursal ' . $this->sucursal_c->street
            . '. Elegí otra caja o sumá esa sucursal en la caja, en «Sucursales adicionales donde se usa».',
            $respuesta->json('message'));
        $this->assertNotEmpty($respuesta->json('errors.caja_id'));
        $this->assertEquals($antes, $this->foto());
        $this->assertEquals(1000, $this->compartida->fresh()->saldo);
        $this->assertEquals(10, $articulo->fresh()->stock);
        $this->assertEquals($depositos, DB::table('address_article')->where('article_id', $articulo->id)->get()->toArray());
        Queue::assertNothingPushed();
    }

    /** @test */
    public function reparto_con_una_fila_fuera_de_alcance_se_rechaza_entero()
    {
        Queue::fake();
        $payload = $this->venta([$this->fila($this->compartida, 50), $this->fila($this->de_todas, 50)], $this->sucursal_c->id);
        $articulo = Article::findOrFail($payload['items'][0]['id']);
        $antes = $this->foto();

        $respuesta = $this->postJson('api/sale', $payload);

        $respuesta->assertStatus(422);
        $this->assertStringContainsString($this->compartida->name, $respuesta->json('message'));
        $this->assertStringContainsString('no se usa en la sucursal', $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto());
        $this->assertEquals(1000, $this->de_todas->fresh()->saldo, 'La fila válida tampoco cobra.');
        $this->assertEquals(10, $articulo->fresh()->stock);
        Queue::assertNothingPushed();
    }

    /** @test */
    public function caja_cerrada_se_rechaza_por_cerrada_antes_que_por_sucursal()
    {
        Queue::fake();
        $this->putJson('api/cerrar-caja/' . $this->compartida->id)->assertStatus(200);

        // Desde B (sirve) y desde C (no sirve): en los dos casos manda el motivo «cerrada».
        foreach ([$this->sucursal_b->id, $this->sucursal_c->id] as $address_id) {
            $respuesta = $this->postJson('api/sale', $this->venta([$this->fila($this->compartida)], $address_id));

            $respuesta->assertStatus(422);
            $this->assertStringContainsString('está cerrada o no tiene una apertura vigente', $respuesta->json('message'));
            $this->assertStringNotContainsString('no se usa en la sucursal', $respuesta->json('message'));
        }
    }

    /** @test */
    public function pago_de_cuenta_corriente_no_mira_sucursal()
    {
        $cliente = Client::where('user_id', 500)->firstOrFail();
        CreditAccountHelper::crear_credit_accounts('client', $cliente->id);
        $cuenta = CreditAccount::where('model_name', 'client')->where('model_id', $cliente->id)->where('moneda_id', 1)->firstOrFail();
        $antes = MovimientoCaja::where('caja_id', $this->compartida->id)->count();

        $respuesta = $this->postJson('api/current-acount/pago', ['model_name' => 'client', 'model_id' => $cliente->id,
            'credit_account_id' => $cuenta->id, 'haber' => 100, 'current_date' => 1, 'is_provisorio' => 0,
            'current_acount_payment_methods' => [$this->fila($this->compartida)]]);

        $respuesta->assertStatus(201);
        $this->assertEquals($antes + 1, MovimientoCaja::where('caja_id', $this->compartida->id)->count());
    }

    /** @test */
    public function el_asistente_ofrece_la_caja_en_la_sucursal_adicional()
    {
        $persona_b = $this->crear_empleado('b', $this->sucursal_b->id);
        $persona_c = $this->crear_empleado('c', $this->sucursal_c->id);

        $ofrecidas_b = $this->ids_ofrecidos_a($persona_b);
        $this->assertContains($this->compartida->id, $ofrecidas_b, 'Una persona de B ve la Compartida.');
        $this->assertContains($this->de_todas->id, $ofrecidas_b);
        $this->assertNotContains($this->exclusiva->id, $ofrecidas_b);

        $ofrecidas_c = $this->ids_ofrecidos_a($persona_c);
        $this->assertNotContains($this->compartida->id, $ofrecidas_c, 'Una persona de C no ve la Compartida.');
        $this->assertContains($this->exclusiva->id, $ofrecidas_c);
        $this->assertContains($this->de_todas->id, $ofrecidas_c);
    }

    /** @test */
    public function caja_de_una_sucursal_y_caja_de_todas_se_comportan_como_antes()
    {
        Queue::fake();

        // Exclusiva (sólo C, sin adicionales) usada desde A: el servidor no la valida, igual que hoy.
        $this->postJson('api/sale', $this->venta([$this->fila($this->exclusiva)], $this->sucursal_a->id))->assertStatus(201);
        $this->assertEquals(1100, $this->exclusiva->fresh()->saldo);

        // De todas desde cualquier sucursal. El total cambia en cada venta para no tropezar con la
        // guarda anti doble clic de 5 segundos (dos ventas iguales seguidas = una sola).
        $totales = [110, 120, 130];
        $indice = 0;
        foreach ([$this->sucursal_a->id, $this->sucursal_b->id, $this->sucursal_c->id] as $address_id) {
            $total = $totales[$indice++];
            $this->postJson('api/sale', $this->venta([$this->fila($this->de_todas, $total)], $address_id, $total))->assertStatus(201);
        }
        $this->assertEquals(1360, $this->de_todas->fresh()->saldo);
    }

    /**
     * Crea un empleado del dueño 500 asignado a una sucursal.
     *
     * @param string $clave Letra para distinguir el mail.
     * @param int $address_id Sucursal del empleado.
     * @return \App\Models\User
     */
    protected function crear_empleado($clave, $address_id)
    {
        return User::create([
            'name' => 'Empleado ' . $clave,
            'company_name' => 'Sucursales adicionales',
            'email' => 'sa-' . $clave . '-' . substr(uniqid(), -7) . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => 500,
            'address_id' => $address_id,
            'admin_access' => 0,
        ]);
    }

    /**
     * Ids de las cajas que el desplegable del asistente ofrece a una persona (moneda sin filtro).
     *
     * @param \App\Models\User $persona
     * @return array
     */
    protected function ids_ofrecidos_a($persona)
    {
        $contexto = new ContextoDeCargaIa();
        $contexto->owner = User::find(500);
        $contexto->owner_id = 500;
        $contexto->persona = $persona;
        $contexto->usa_dolares = false;

        $ids = [];
        foreach (OpcionesDeCargaIaHelper::cajas_ofrecibles($contexto, null) as $caja) {
            $ids[] = (int) $caja->id;
        }

        return $ids;
    }
}
