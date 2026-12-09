<?php

namespace Tests\Feature\Remitos;

use App\Http\Controllers\Helpers\Afip\TransporteDeFacturaHelper;
use App\Models\AfipInformation;
use App\Models\AfipTipoComprobante;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Escenarios y llamadas compartidas de los tests de "Factura de remitos" (mision
 * remitos-factura-agrupada, bloque a3b). Se usa junto con `RemitosEscenarios` (a3a).
 *
 * Todos los nombres propios llevan el prefijo `factura_` / `fr_` para no chocar con los de las bases.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (rutas del plan 2.9, bajo `api/`, grupo con la extension
 * `remitos_entregas`):
 *  - `GET delivery-notes/invoiceable`: `models`, una por cliente con remitos facturables: `client_id`,
 *    `client_name` y `delivery_notes` (cada remito con `id`, `num`, `sale_id`, `sale_num` y `total`, el
 *    importe estimado a facturar).
 *  - `POST delivery-notes/invoice/preview` {client_id, delivery_note_ids}: 200 con `items` (cada renglon
 *    con `article_id`, `amount`, `price`, `subtotal`), `services`, `total` y `avisos` (lista de textos,
 *    como la vista previa de la consolidacion); 422 con `message` si no se puede.
 *  - `POST delivery-notes/invoice` {client_id, delivery_note_ids, afip_information_id,
 *    afip_tipo_comprobante_id, afip_fecha_emision?, forma_de_pago?}: 201 con `model` (la venta
 *    contenedora con `afip_tickets`); 422 con `message` si no se puede (nada se graba).
 *  - Columnas nuevas: `delivery_notes.invoice_sale_id`, `delivery_notes.invoiced_services` y
 *    `delivery_note_items.invoiced_amount`.
 *  - Un remito "facturado" es el que tiene `invoice_sale_id` apuntando a una venta no borrada.
 *  - `GET api/delivery-notes` (listar) trae por remito `invoice` (la contenedora con `id` y `num`) cuando
 *    esta facturado.
 *
 * REGLAS DE ESTA BASE
 *  - El comprobante sale siempre de `MakeAfipTicket` con el transporte local `ArcaLocalParaRemitos`
 *    (corre el emisor real con un doble del SOAP, sin red). Prohibido crear `afip_tickets` a mano.
 *  - Todo se verifica leyendo la BASE o las respuestas de los endpoints, nunca el retorno de un helper.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
trait FacturaDeRemitosEscenarios
{
    /**
     * Transporte fiscal local instalado en el contenedor.
     *
     * @var \Tests\Feature\Remitos\ArcaLocalParaRemitos
     */
    protected $arca;

    /**
     * Punto de venta (emisor RI del dueño) con el que se factura.
     *
     * @var \App\Models\AfipInformation
     */
    protected $emisor_fiscal;

    /**
     * Tipo de comprobante "Factura A" (codigo 1).
     *
     * @var \App\Models\AfipTipoComprobante
     */
    protected $tipo_factura_a;

    // ------------------------------------------------------------------------------------------
    // Preparacion fiscal
    // ------------------------------------------------------------------------------------------

    /**
     * Deja listo el emisor RI del dueño (el del fixture o uno creado), Factura A y el transporte local de
     * ARCA instalado en el contenedor.
     *
     * @return void
     */
    protected function preparar_facturacion_de_remitos()
    {
        $this->arca = new ArcaLocalParaRemitos();

        $this->app->instance(TransporteDeFacturaHelper::class, $this->arca);

        $condicion_id = DB::table('iva_conditions')->where('name', 'Responsable inscripto')->value('id');

        $this->assertNotNull($condicion_id, 'Precondicion: el catalogo tiene la condicion Responsable inscripto.');

        $emisor = AfipInformation::where('user_id', $this->usuario()->id)->where('iva_condition_id', $condicion_id)->orderBy('id')->first();

        if (is_null($emisor)) {
            $emisor = AfipInformation::create([
                'user_id'                => $this->usuario()->id,
                'punto_venta'            => 1,
                'iva_condition_id'       => $condicion_id,
                'razon_social'           => 'ComercioCity Tester',
                'cuit'                   => '20423548984',
                'afip_ticket_production' => 0,
            ]);
        }

        $this->emisor_fiscal = $emisor;

        $this->tipo_factura_a = AfipTipoComprobante::where('codigo', 1)->first();

        $this->assertNotNull($this->tipo_factura_a, 'Precondicion: el catalogo tiene la Factura A (codigo 1).');
    }

    /**
     * Deja a un cliente como Responsable inscripto con CUIT valido (Factura A).
     *
     * @param \App\Models\Client $cliente
     * @param string $cuit
     * @return void
     */
    protected function factura_cliente_ri($cliente, $cuit = '30712345671')
    {
        $condicion_id = DB::table('iva_conditions')->where('name', 'Responsable inscripto')->value('id');

        DB::table('clients')->where('id', $cliente->id)->update(['cuit' => $cuit, 'iva_condition_id' => $condicion_id]);
    }

    // ------------------------------------------------------------------------------------------
    // Escenarios
    // ------------------------------------------------------------------------------------------

    /**
     * Escenario fiscal sin ventas: el de a3a (A $100 costo 60, B $200, C $50, cliente "Heladería Sur")
     * con el cliente como RI con CUIT, el emisor fiscal y el transporte local de ARCA.
     *
     * @return array  ['d1', 'a', 'b', 'c', 'cliente']
     */
    protected function escenario_factura_sin_ventas()
    {
        $this->preparar_facturacion_de_remitos();

        $e = $this->escenario_remitos();

        $this->factura_cliente_ri($e['cliente']);

        return $e;
    }

    /**
     * Escenario base del plan (criterio 6): el anterior mas V1 = venta por remitos de A 12 x $100,
     * V2 = de B 10 x $200, R1 = remito de V1 con A 6 y R2 = remito de V2 con B 5. Stock A 44, B 25;
     * deuda 3.200.
     *
     * @return array  ['d1', 'a', 'b', 'c', 'cliente', 'v1', 'v2', 'r1', 'r2'] (r1 y r2 son los `model` de los remitos).
     */
    protected function escenario_factura_de_remitos()
    {
        $e = $this->escenario_factura_sin_ventas();

        $e['v1'] = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);
        $e['v2'] = $this->venta_por_remitos([[$e['b'], 10, 200]], $e['cliente']);

        $e['r1'] = $this->remito_ok($e['v1'], [[$e['a'], 6]]);
        $e['r2'] = $this->remito_ok($e['v2'], [[$e['b'], 5]]);

        return $e;
    }

    /**
     * Cliente propio nuevo, a cuenta corriente, Responsable inscripto con CUIT.
     *
     * @param string $nombre
     * @param string $cuit
     * @return \App\Models\Client
     */
    protected function factura_cliente_nuevo($nombre, $cuit = '30711111118')
    {
        $cliente = $this->remitos_cliente($nombre);

        $this->factura_cliente_ri($cliente, $cuit);

        return $cliente;
    }

    /**
     * Venta por remitos de varios articulos mas un servicio ("Flete"), por el endpoint real. El total de
     * la venta es la suma de los renglones mas el servicio.
     *
     * @param array $renglones  [[Article, cantidad, precio], ...]
     * @param float $precio_servicio
     * @param \App\Models\Client $cliente
     * @return \App\Models\Sale
     */
    protected function venta_por_remitos_con_servicio($renglones, $precio_servicio, $cliente)
    {
        $servicio = \App\Models\Service::create(['name' => 'Flete zz remitos', 'price' => $precio_servicio, 'user_id' => $this->usuario()->id]);

        $this->remitos_avanzar_reloj();

        $payload = $this->payload_venta($this->remitos_items($renglones), ['client_id' => $cliente->id, 'uses_delivery_notes' => 1]);

        $payload['items'][] = [
            'is_service'   => true,
            'id'           => $servicio->id,
            'name'         => $servicio->name,
            'price_vender' => $precio_servicio,
            'amount'       => 1,
        ];

        $payload['total'] += $precio_servicio;
        $payload['sub_total'] += $precio_servicio;

        $this->postJson('api/sale', $payload)->assertStatus(201);

        $venta = Sale::where('client_id', $cliente->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($venta, 'El POST no dejo la venta con servicio.');

        return $venta;
    }

    // ------------------------------------------------------------------------------------------
    // Llamadas a los endpoints
    // ------------------------------------------------------------------------------------------

    /**
     * Payload de la factura de remitos con los datos fiscales del escenario.
     *
     * @param \App\Models\Client|int $cliente
     * @param array $remito_ids
     * @param array $extra  Claves a pisar.
     * @return array
     */
    protected function factura_payload($cliente, $remito_ids, $extra = [])
    {
        return array_merge([
            'client_id'                => is_object($cliente) ? $cliente->id : $cliente,
            'delivery_note_ids'        => array_values($remito_ids),
            'afip_information_id'      => $this->emisor_fiscal->id,
            'afip_tipo_comprobante_id' => $this->tipo_factura_a->id,
        ], $extra);
    }

    /**
     * Pide la factura de remitos (`POST api/delivery-notes/invoice`) y devuelve la respuesta.
     *
     * @param \App\Models\Client|int $cliente
     * @param array $remito_ids
     * @param array $extra
     * @return \Illuminate\Testing\TestResponse
     */
    protected function facturar_remitos($cliente, $remito_ids, $extra = [])
    {
        return $this->postJson('api/delivery-notes/invoice', $this->factura_payload($cliente, $remito_ids, $extra));
    }

    /**
     * Factura que tiene que salir bien (201) y devuelve su `model` (la contenedora).
     *
     * @param \App\Models\Client|int $cliente
     * @param array $remito_ids
     * @param array $extra
     * @return array
     */
    protected function factura_ok($cliente, $remito_ids, $extra = [])
    {
        $respuesta = $this->facturar_remitos($cliente, $remito_ids, $extra);

        $respuesta->assertStatus(201);

        $this->assertNotNull($respuesta->json('model.id'), 'El POST de la factura no devolvio el model.');

        return $respuesta->json('model');
    }

    /**
     * Vista previa de la factura de remitos (`POST api/delivery-notes/invoice/preview`).
     *
     * @param \App\Models\Client|int $cliente
     * @param array $remito_ids
     * @return \Illuminate\Testing\TestResponse
     */
    protected function vista_previa_de_factura($cliente, $remito_ids)
    {
        return $this->postJson('api/delivery-notes/invoice/preview', [
            'client_id'         => is_object($cliente) ? $cliente->id : $cliente,
            'delivery_note_ids' => array_values($remito_ids),
        ]);
    }

    /**
     * Ids de los remitos que `GET api/delivery-notes/invoiceable` lista como facturables (de todos
     * los clientes).
     *
     * @return array
     */
    protected function ids_de_remitos_facturables()
    {
        $respuesta = $this->getJson('api/delivery-notes/invoiceable');

        $respuesta->assertStatus(200);

        $ids = [];

        foreach ((array) $respuesta->json('models') as $cliente) {

            foreach ((array) $cliente['delivery_notes'] as $remito) {
                $ids[] = (int) $remito['id'];
            }
        }

        return $ids;
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Renglones de una venta contenedora: [article_id => ['amount' => n, 'price' => p]] sumados por
     * articulo.
     *
     * @param int $venta_id
     * @return array
     */
    protected function renglones_de_factura($venta_id)
    {
        $filas = DB::table('article_sale')->where('sale_id', $venta_id)->orderBy('id')->get();

        $renglones = [];

        foreach ($filas as $fila) {
            $renglones[] = [
                'article_id' => (int) $fila->article_id,
                'amount'     => (float) $fila->amount,
                'price'      => (float) $fila->price,
                'discount'   => (float) $fila->discount,
            ];
        }

        return $renglones;
    }

    /**
     * Fila de la venta en la base.
     *
     * @param int $venta_id
     * @return object|null
     */
    protected function venta_en_base($venta_id)
    {
        return DB::table('sales')->where('id', $venta_id)->first();
    }

    /**
     * Cantidad de comprobantes (afip_tickets) del dueño.
     *
     * @return int
     */
    protected function cantidad_de_comprobantes()
    {
        return (int) DB::table('afip_tickets')
            ->join('sales', 'sales.id', '=', 'afip_tickets.sale_id')
            ->where('sales.user_id', $this->usuario()->id)
            ->count();
    }

    /**
     * Cantidad de ventas contenedoras de facturacion del dueño (borradas o no).
     *
     * @return int
     */
    protected function cantidad_de_contenedoras()
    {
        return (int) DB::table('sales')
            ->where('user_id', $this->usuario()->id)
            ->where('is_consolidacion_facturacion', 1)
            ->count();
    }

    /**
     * Cantidad de movimientos de stock del dueño (todos los articulos del escenario).
     *
     * @return int
     */
    protected function cantidad_de_movimientos_de_stock()
    {
        return (int) DB::table('stock_movements')->count();
    }

    /**
     * Cantidad facturada guardada en los renglones de un remito, por articulo.
     *
     * @param int $remito_id
     * @return array  [article_id => invoiced_amount]
     */
    protected function cantidad_facturada_de_remito($remito_id)
    {
        $mapa = [];

        foreach (DB::table('delivery_note_items')->where('delivery_note_id', $remito_id)->get() as $fila) {
            $mapa[(int) $fila->article_id] = is_null($fila->invoiced_amount) ? null : (float) $fila->invoiced_amount;
        }

        return $mapa;
    }

    /**
     * Venta contenedora de un remito (columna nueva), o null si no esta facturado.
     *
     * @param int $remito_id
     * @return int|null
     */
    protected function contenedora_de_remito($remito_id)
    {
        $id = DB::table('delivery_notes')->where('id', $remito_id)->value('invoice_sale_id');

        return is_null($id) ? null : (int) $id;
    }

    /**
     * Si la base tiene las columnas nuevas de la mision (para fallar con un mensaje claro).
     *
     * @return bool
     */
    protected function tiene_columnas_de_factura()
    {
        return Schema::hasColumn('delivery_notes', 'invoice_sale_id')
            && Schema::hasColumn('delivery_notes', 'invoiced_services')
            && Schema::hasColumn('delivery_note_items', 'invoiced_amount');
    }
}
