<?php

namespace Tests\Feature\VistaFiscalFacturaA;

use App\Http\Controllers\Helpers\puntos\PuntosConfigHelper;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\MovimientoPunto;
use App\Models\Sale;
use App\Models\SistemaDePuntos;
use Carbon\Carbon;

/**
 * Ronda 2 de la misión soporte-t205-m75 (hallazgo MAYOR de la revisión 1): el canje de puntos.
 *
 * Vender manda `puntos_canjeados` y `descuento_puntos` en el borrador, igual que en el POST real de la venta.
 * La previsualización tiene que comportarse como el guardado:
 *
 *  - canje correcto: los importes coinciden con `AfipHelper::getImportes()` de la venta guardada y con
 *    `sales.total_a_facturar` (el canje baja el importe que se factura);
 *  - `descuento_puntos` ausente o que no coincide con el valor del punto: `faltan_datos` / `canje_de_puntos`
 *    con el MISMO mensaje con el que `POST api/sale` rechaza (422), sin importes;
 *  - un `afip_tipo_comprobante_id` o un `afip_information_id` que no es un escalar (arreglo) no da 500.
 *
 * PHP 7.4 estricto.
 */
class Canje_de_puntos_Test extends VistaFiscalFacturaATestCase
{
    /** Valor en pesos de cada punto en este escenario. */
    const VALOR_PUNTO = 10;

    /** Puntos que se canjean en los casos felices (200 pesos de descuento sobre 4.104). */
    const PUNTOS = 20;

    /** @var \App\Models\Client Cliente con saldo de puntos. */
    protected $cliente_con_puntos;

    /**
     * Arma el programa de puntos activo, la extensión del módulo y un cliente RI con saldo.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(null);

        /** @var \App\Models\ExtencionEmpresa $extencion Extensión que gatea el módulo (se crea si no está). */
        $extencion = ExtencionEmpresa::where('slug', 'puntos_clientes')->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'puntos_clientes', 'name' => 'Sistema de puntos para clientes']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        $sistema = SistemaDePuntos::create([
            'user_id'           => $this->dueno->id,
            'nombre'            => 'Programa de prueba',
            'activo'            => 1,
            'puntos_cada'       => 1000,
            'puntos_por_tramo'  => 1,
            'valor_punto'       => self::VALOR_PUNTO,
            'vencimiento_meses' => 12,
            'minimo_canje'      => 10,
            'tope_porcentaje'   => 20,
        ]);

        $this->cliente_con_puntos = $this->crear_cliente_ri($this->dueno->id, 'Cliente RI con puntos');

        MovimientoPunto::create([
            'user_id'              => $this->dueno->id,
            'client_id'            => $this->cliente_con_puntos->id,
            'sistema_de_puntos_id' => $sistema->id,
            'tipo'                 => 'ganados',
            'puntos'               => 100,
            'sale_id'              => null,
            'price_type_id'        => 0,
            'monto_base'           => null,
            'detalle'              => 'Lote sembrado por el test',
            'vence_at'             => Carbon::now()->addMonths(12),
            'consumido'            => 0,
            'employee_id'          => null,
        ]);

        PuntosConfigHelper::limpiar_memo();
    }

    /**
     * Libera la memoria estática del módulo de puntos para no pisar a otros tests.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        PuntosConfigHelper::limpiar_memo();

        parent::tearDown();
    }

    /**
     * Borrador con canje para el cliente con saldo.
     *
     * @param  array  $overrides  Claves que pisan (`descuento_puntos`, `puntos_canjeados`...).
     * @return array
     */
    protected function payload_con_canje($overrides = [])
    {
        /** @var float $descuento Pesos que descuenta el canje correcto. */
        $descuento = self::PUNTOS * self::VALOR_PUNTO;

        $items = $this->items_e1();

        return $this->payload($items, array_merge([
            'client_id'          => $this->cliente_con_puntos->id,
            'puntos_canjeados'   => self::PUNTOS,
            'descuento_puntos'   => $descuento,
            'total'              => $this->total_de_pantalla($items) - $descuento,
        ], $overrides));
    }

    /**
     * Con canje correcto la previsualización coincide con la emisión y el canje baja el total facturado.
     *
     * @return void
     */
    public function test_con_canje_correcto_coincide_con_la_emision()
    {
        $importes = $this->cotejar_con_la_emision($this->payload_con_canje());

        $this->assertEqualsWithDelta(4104.00 - 200.00, (float) $importes['total'], self::DELTA, 'El canje baja el importe facturado.');

        $venta = Sale::where('client_id', $this->cliente_con_puntos->id)->orderBy('id', 'desc')->first();

        $this->assertEqualsWithDelta(200.00, (float) $venta->descuento_puntos, self::DELTA, 'El POST real guardó el canje.');
    }

    /**
     * Sin `descuento_puntos` el guardado rechaza (422) y la previsualización avisa lo mismo, sin importes.
     *
     * @return void
     */
    public function test_sin_descuento_de_puntos_se_comporta_como_el_guardado()
    {
        $payload = $this->payload_con_canje();
        unset($payload['descuento_puntos']);

        $this->assert_igual_que_el_guardado($payload);
    }

    /**
     * Con un `descuento_puntos` que no coincide con el valor del punto, igual que el guardado.
     *
     * @return void
     */
    public function test_con_descuento_de_puntos_que_no_coincide_se_comporta_como_el_guardado()
    {
        $this->assert_igual_que_el_guardado($this->payload_con_canje(['descuento_puntos' => 1]));
    }

    /**
     * Afirma que la previsualización da `faltan_datos` / `canje_de_puntos` con el mensaje del validador y que
     * `POST api/sale` rechaza el mismo payload con 422 y ese mismo mensaje, sin guardar la venta.
     *
     * @param  array  $payload
     * @return void
     */
    protected function assert_igual_que_el_guardado($payload)
    {
        $cuerpo = $this->previsualizar_ok($payload);

        $this->assertSame('faltan_datos', $cuerpo['estado'], json_encode($cuerpo));
        $this->assertNull($cuerpo['importes']);
        $this->assertSame('canje_de_puntos', $cuerpo['motivos'][0]['codigo']);

        $ventas_antes = Sale::where('client_id', $this->cliente_con_puntos->id)->count();

        Carbon::setTestNow(Carbon::now()->addSeconds(10));

        $guardado = $this->postJson('api/sale', $payload);

        $guardado->assertStatus(422);

        $cuerpo_guardado = json_decode($guardado->getContent(), true);

        $this->assertSame($cuerpo_guardado['message'], $cuerpo['motivos'][0]['mensaje'], 'Mismo mensaje que el guardado.');
        $this->assertSame($ventas_antes, Sale::where('client_id', $this->cliente_con_puntos->id)->count(), 'No se guardó nada.');
    }

    /**
     * Un tipo de comprobante que llega como arreglo no da 500: se responde como un tipo inexistente.
     *
     * @return void
     */
    public function test_tipo_de_comprobante_como_arreglo_no_da_500()
    {
        $response = $this->previsualizar($this->payload($this->items_e1(), ['afip_tipo_comprobante_id' => [1, 2]]));

        $response->assertStatus(200);

        $cuerpo = json_decode($response->getContent(), true);

        $this->assertSame('no_disponible', $cuerpo['estado'], json_encode($cuerpo));
        $this->assertNull($cuerpo['importes']);
    }

    /**
     * Un punto de venta que llega como arreglo no da 500: se responde como un punto de venta inexistente (422).
     *
     * @return void
     */
    public function test_punto_de_venta_como_arreglo_no_da_500()
    {
        $response = $this->previsualizar($this->payload($this->items_e1(), ['afip_information_id' => [1, 2]]));

        $response->assertStatus(422);

        $cuerpo = json_decode($response->getContent(), true);

        $this->assertSame('datos_invalidos', $cuerpo['estado'], json_encode($cuerpo));
    }
}
