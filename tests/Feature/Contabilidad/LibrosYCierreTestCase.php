<?php

namespace Tests\Feature\Contabilidad;

use App\Http\Controllers\Helpers\Afip\AfipImportesResolver;
use App\Models\AfipTicket;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ProviderOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Base de los tests de "Contabilidad - libros de IVA, estados contables y cierre de ejercicio"
 * (mision contabilidad-libros-cierre, bloque b2). Extiende `ContabilidadTestCase` (b1): de ahi salen la
 * fecha fija (HOY = 01/06/2030), `activar_contabilidad`, `procesar`, `delta`, `cuenta_id`, los armadores de
 * ventas, compras y gastos por el endpoint real, los empleados y las lecturas de la base.
 *
 * REGLAS DE ESTA BASE
 *  - Los comprobantes de venta se siembran como los deja ARCA (`facturar_con_detalle`): con el snapshot
 *    `imp_*_enviado` + `iva_detalle_enviado_json`, el punto de venta, el CUIT del cliente y la fecha de
 *    emision. Los importes de `importe_iva` estan en PESOS (WSFE emite MonId PES).
 *  - Las compras con factura se arman por los endpoints reales (compra, factura, alicuotas); el total de la
 *    factura lo calcula el servidor (neto + IVA de cada fila + percepciones).
 *  - Todo cliente que compra tiene su `CreditAccount` (`crear_cliente_cc`).
 *  - Las precondiciones del tipo "no hay comprobantes en el rango" se arman o se miden DENTRO del test
 *    (`assert_sin_comprobantes_en_el_rango`): ningun test supone que la base no tiene algo que un seeder
 *    general podria sembrar.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan no define las claves JSON de las respuestas). Todas las
 * rutas cuelgan de `api/contabilidad/`, los importes son numeros (no strings con formato) y las fechas
 * 'Y-m-d' (los tests miran los primeros 10 caracteres). Errores: 422 con `message`; 403 con `message`.
 *
 *  GET libro-iva/ventas?mes=AAAA-MM
 *    - `models`: un renglon por comprobante autorizado del mes, ordenado por fecha, cbte_tipo, punto_venta,
 *      cbte_numero. Cada renglon: `source_type` ('afip_tickets'), `source_id`, `fecha`, `cbte_tipo` (int),
 *      `punto_venta` (int), `cbte_numero` (int), `doc_tipo` (80, 96 o 99), `doc_numero` (string),
 *      `denominacion`, `alicuotas` (lista de {codigo '0005', neto, iva}), `exento`, `no_gravado`, `total`,
 *      `iva`, `incompleto` (bool) y `motivo_incompleto`. Las notas de credito (tipos 3, 8, 13, 53, 203, 208,
 *      213) van con TODOS los importes en NEGATIVO.
 *    - `totals`: `alicuotas` (lista de {codigo, neto, iva} sumada por codigo), `exento`, `no_gravado`,
 *      `total`, `iva`.
 *    - `iva_libro` (suma del IVA con signo), `iva_mayor` (haber - debe de la cuenta del rol vat_output del
 *      mes, sin cierre ni apertura), `diferencia` (= iva_mayor - iva_libro), `cuadra` (bool) y `detalle`:
 *      lista de {motivo, importe?, source_type?, source_id?, libro?, mayor?}. Motivos: 'asientos_manuales'
 *      (importe = suma de las lineas manuales), 'sin_asiento', 'importe_distinto', 'excluido'.
 *
 *  GET libro-iva/compras?mes=AAAA-MM
 *    - `models`: igual que ventas mas `letra`, `percepcion_iva`, `percepcion_iibb`, `otros_tributos`,
 *      `credito_fiscal` y `excluded`. `source_type` es 'provider_order_afip_tickets' o 'expenses'. Los
 *      excluidos NO estan en `models`. `iva` es el IVA cargado y `credito_fiscal` el computable (0 en B y C).
 *    - `totals`: como ventas mas `credito_fiscal`, `percepcion_iva`, `percepcion_iibb`.
 *    - `iva_libro` (suma del credito fiscal computable), `iva_mayor` (debe - haber de vat_input del mes),
 *      `percepcion_iva_libro` / `percepcion_iva_mayor`, `percepcion_iibb_libro` / `percepcion_iibb_mayor`,
 *      `diferencia` (= iva_mayor - iva_libro), `cuadra` y `detalle` (mismos motivos que ventas).
 *
 *  GET libro-iva/{ventas|compras}/txt?mes=AAAA-MM&archivo=comprobantes|alicuotas
 *    - 200 text/plain con Content-Disposition attachment y nombre
 *      `LIBRO_IVA_DIGITAL_{VENTAS|COMPRAS}_{CBTE|ALICUOTAS}_AAAAMM.txt`; registros separados por CRLF y CRLF
 *      al final. Un archivo sin registros es 200 con cuerpo vacio.
 *    - 422 `{message: "Completá los datos de N comprobantes antes de bajar el TXT", incompletos: [{source_type,
 *      source_id, motivo}]}` si algun comprobante del mes esta incompleto. NO se bloquea por descuadre.
 *
 *  PUT libro-iva/compras/documento (permiso editar)
 *    - body: source_type, source_id, cbte_tipo, punto_venta, cbte_numero, doc_tipo, doc_numero, denominacion
 *      y opcionales net_amount, vat_rate_code y excluded (0|1). 200 con `model`.
 *
 *  GET posicion-iva?mes=AAAA-MM
 *    - `models`: un renglon por mes desde el de la activacion hasta `mes`, con `mes` ('AAAA-MM'),
 *      `debito_fiscal`, `notas_credito`, `credito_fiscal`, `tecnico_anterior`, `tecnico_a_favor`,
 *      `determinado`, `percepciones`, `retenciones`, `libre_anterior`, `libre_a_favor`, `a_pagar`; y
 *      `retenciones_origen` = 'certificados'.
 *
 *  GET estado-de-resultados?desde&hasta&comparar=1
 *    - `ingresos` y `egresos`: {total, cuentas: [nodo]}; nodo = {code, name, balance, children: [nodo]} con
 *      saldo NATURAL (ingresos haber - debe, egresos debe - haber; los rubros suman a sus hijos).
 *      `resultado_bruto`, `resultado` y `comparativo` (null sin `comparar`; con `comparar` el mismo
 *      cuerpo del mismo rango un año antes mas `desde` y `hasta`).
 *
 *  GET balance?fecha&comparar=1
 *    - `activo`, `pasivo`, `patrimonio_neto`: {total, cuentas: [nodo]} (activo debe - haber; pasivo y
 *      patrimonio haber - debe); `resultado_sin_cerrar` (suma de las lineas income/expense hasta la fecha,
 *      ya incluida en `patrimonio_neto.total`), `cuadra` (bool), `diferencia` y `comparativo` (null sin
 *      `comparar`; con `comparar` el mismo cuerpo a la misma fecha un año antes mas `fecha`).
 *
 *  GET ejercicios
 *    - `models`: ejercicios ordenados por inicio, con `id`, `start_date`, `end_date`, `status`
 *      ('open'|'closed'), `closed_at`, `result_amount`; `logs`: ultimos movimientos con `action`
 *      ('lock'|'unlock'|'close'|'reopen'), `detail`, `locked_until_before`, `locked_until_after`.
 *  GET ejercicios/{id}/vista-previa: `puede_cerrar` (bool), `checks` [{key, ok, message}], `resultado`.
 *  POST ejercicios/{id}/cerrar: 200 `model` (el ejercicio cerrado, con `result_amount`).
 *  POST ejercicios/{id}/reabrir (body `motivo`): 200 `model`.
 *
 *  Asientos del cierre (se leen de la base): `journal_entries.source_type` = 'fx_revaluation',
 *  'fiscal_year_result', 'fiscal_year_closing', 'fiscal_year_opening' y 'fiscal_year_result_assignment',
 *  con `source_id` = id del ejercicio. Roles nuevos: 'fiscal_year_result' (3.3) y 'retained_earnings' (3.2).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class LibrosYCierreTestCase extends ContabilidadTestCase
{
    /** CUIT (valido) del cliente de los escenarios de venta. */
    const CUIT_CLIENTE = '30712345671';

    /** Tipos de comprobante que son notas de credito. */
    const TIPOS_NOTA_DE_CREDITO = [3, 8, 13, 53, 203, 208, 213];

    // ------------------------------------------------------------------------------------------
    // Reloj y precondiciones
    // ------------------------------------------------------------------------------------------

    /**
     * Mueve el reloj de la prueba a las 10 de la mañana de una fecha.
     *
     * @param string $fecha  'Y-m-d'.
     * @return void
     */
    protected function mover_reloj($fecha)
    {
        Carbon::setTestNow(Carbon::parse($fecha.' 10:00:00'));
    }

    /**
     * Precondicion armada adentro del test: el dueño no tiene comprobantes de venta, facturas de compra ni
     * gastos en el rango. Se mide en la base, no se supone.
     *
     * @param string $desde  'Y-m-d'.
     * @param string $hasta  'Y-m-d'.
     * @return void
     */
    protected function assert_sin_comprobantes_en_el_rango($desde, $hasta)
    {
        $duenio = $this->usuario()->id;

        $ventas = DB::table('afip_tickets')
            ->leftJoin('sales', 'sales.id', '=', 'afip_tickets.sale_id')
            ->leftJoin('current_acounts', 'current_acounts.id', '=', 'afip_tickets.nota_credito_id')
            ->where(function ($query) use ($duenio) {
                $query->where('sales.user_id', $duenio)->orWhere('current_acounts.user_id', $duenio);
            })
            ->whereDate('afip_tickets.afip_fecha_emision', '>=', $desde)
            ->whereDate('afip_tickets.afip_fecha_emision', '<=', $hasta)
            ->count();

        $this->assertSame(0, $ventas, 'Precondicion: el dueño no tiene comprobantes de venta entre '.$desde.' y '.$hasta.'.');

        $compras = DB::table('provider_order_afip_tickets')
            ->join('provider_orders', 'provider_orders.id', '=', 'provider_order_afip_tickets.provider_order_id')
            ->where('provider_orders.user_id', $duenio)
            ->whereDate('provider_order_afip_tickets.issued_at', '>=', $desde)
            ->whereDate('provider_order_afip_tickets.issued_at', '<=', $hasta)
            ->count();

        $this->assertSame(0, $compras, 'Precondicion: el dueño no tiene facturas de compra entre '.$desde.' y '.$hasta.'.');

        $gastos = DB::table('expenses')
            ->where('user_id', $duenio)
            ->whereDate('created_at', '>=', $desde)
            ->whereDate('created_at', '<=', $hasta)
            ->count();

        $this->assertSame(0, $gastos, 'Precondicion: el dueño no tiene gastos entre '.$desde.' y '.$hasta.'.');
    }

    // ------------------------------------------------------------------------------------------
    // Comprobantes de venta con detalle de alicuotas
    // ------------------------------------------------------------------------------------------

    /**
     * Columnas del comprobante autorizado con el snapshot que ARCA aprobo (lo que lee el libro).
     *
     * @param int $tipo  Tipo de comprobante ARCA (1, 3, 6, 8...).
     * @param string $letra
     * @param int $punto_venta
     * @param int $numero
     * @param array $alicuotas  [[clave interna ('21', '10', '5', '2', '0', '27'), neto, iva], ...]
     * @param float $exento
     * @param float $no_gravado
     * @param string|null $cuit  CUIT/DNI del comprador (null = consumidor final).
     * @param string $fecha  'Y-m-d' de emision.
     * @return array
     */
    protected function columnas_de_comprobante($tipo, $letra, $punto_venta, $numero, $alicuotas, $exento, $no_gravado, $cuit, $fecha)
    {
        $neto = 0;
        $iva = 0;
        $detalle = [];
        $claves = AfipImportesResolver::alicuotas();

        foreach ($alicuotas as $alicuota) {

            $this->assertArrayHasKey($alicuota[0], $claves, 'Alicuota desconocida en el escenario: '.$alicuota[0]);

            $neto += $alicuota[1];
            $iva += $alicuota[2];

            $detalle[] = ['Id' => $claves[$alicuota[0]]['id'], 'BaseImp' => $alicuota[1], 'Importe' => $alicuota[2]];
        }

        $total = $neto + $iva + $exento + $no_gravado;

        return [
            'resultado'                => 'A',
            'importe_iva'              => $iva,
            'importe_total'            => $total,
            'afip_fecha_emision'       => $fecha,
            'cbte_numero'              => (string) $numero,
            'cbte_letra'               => $letra,
            'cbte_tipo'                => $tipo,
            'punto_venta'              => (string) $punto_venta,
            'cuit_negocio'             => '20000000000',
            'cuit_cliente'             => $cuit,
            'cae'                      => '70000000000001',
            'imp_total_enviado'        => $total,
            'imp_tot_conc_enviado'     => $no_gravado,
            'imp_neto_enviado'         => $neto,
            'imp_op_ex_enviado'        => $exento,
            'imp_iva_enviado'          => $iva,
            'iva_detalle_enviado_json' => $detalle,
        ];
    }

    /**
     * "Factura" una venta con el detalle completo que el libro necesita.
     *
     * @param \App\Models\Sale $venta
     * @param int $tipo
     * @param string $letra
     * @param int $punto_venta
     * @param int $numero
     * @param array $alicuotas  [[clave, neto, iva], ...]
     * @param float $exento
     * @param float $no_gravado
     * @param string|null $cuit
     * @param string $fecha  'Y-m-d'
     * @return \App\Models\AfipTicket
     */
    protected function facturar_con_detalle($venta, $tipo, $letra, $punto_venta, $numero, $alicuotas, $exento, $no_gravado, $cuit, $fecha)
    {
        return AfipTicket::create(array_merge(
            ['sale_id' => $venta->id],
            $this->columnas_de_comprobante($tipo, $letra, $punto_venta, $numero, $alicuotas, $exento, $no_gravado, $cuit, $fecha)
        ));
    }

    /**
     * "Factura" una nota de credito con el detalle completo (como la deja `AfipNotaCreditoHelper`:
     * `nota_credito_id` + `sale_nota_credito_id`, sin `sale_id`).
     *
     * @param \App\Models\CurrentAcount $nota
     * @param \App\Models\Sale $venta
     * @param int $tipo
     * @param string $letra
     * @param int $punto_venta
     * @param int $numero
     * @param array $alicuotas
     * @param float $exento
     * @param float $no_gravado
     * @param string|null $cuit
     * @param string $fecha
     * @return \App\Models\AfipTicket
     */
    protected function nc_con_detalle($nota, $venta, $tipo, $letra, $punto_venta, $numero, $alicuotas, $exento, $no_gravado, $cuit, $fecha)
    {
        return AfipTicket::create(array_merge(
            ['sale_id' => null, 'nota_credito_id' => $nota->id, 'sale_nota_credito_id' => $venta->id],
            $this->columnas_de_comprobante($tipo, $letra, $punto_venta, $numero, $alicuotas, $exento, $no_gravado, $cuit, $fecha)
        ));
    }

    /**
     * Escenario base de ventas de junio de 2030 (CA1 a CA4): activa la contabilidad y siembra el cliente
     * "Heladeria Sur SRL" (CUIT 30712345671) con cuatro comprobantes autorizados.
     *   FA A 0001-00000001 (tipo 1, 10/06): 21% neto 10.000 IVA 2.100; 10,5% neto 2.000 IVA 210; total 14.310.
     *   FB 0001-00000002 (tipo 6, 12/06, consumidor final): 21% neto 1.000 IVA 210; total 1.210.
     *   NC A 0001-00000001 (tipo 3, 15/06, sobre la FA): 21% neto 1.000 IVA 210; total 1.210.
     *   FA A 0001-00000003 (tipo 1, 20/06): 21% neto 500 IVA 105; exento 300; total 905.
     *
     * @param bool $activar  false si el test ya activo la contabilidad antes de armar el escenario.
     * @return array  ['cliente', 'fa1', 'fb', 'nc', 'fa3' (tickets), 'venta_fa1', 'venta_fb', 'venta_fa3']
     */
    protected function escenario_de_ventas_de_junio($activar = true)
    {
        if ($activar) {
            $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2030-06-30');
            $this->activar_contabilidad();
        }

        $caja = $this->crear_caja_abierta('Mostrador');
        $cliente = $this->crear_cliente_cc('Heladeria Sur SRL');

        DB::table('clients')->where('id', $cliente->id)->update(['cuit' => self::CUIT_CLIENTE]);

        $uno = $this->articulo_con_costo('zz Articulo libro uno', 0);
        $dos = $this->articulo_con_costo('zz Articulo libro dos', 0);
        $tres = $this->articulo_con_costo('zz Articulo libro tres', 0);
        $cuatro = $this->articulo_con_costo('zz Articulo libro cuatro', 0);

        /* FA 1: dos renglones (1.210 + 13.100 = 14.310); la nota de credito devuelve el de 1.210. */
        $this->avanzar_reloj();
        $venta_fa1 = $this->crear_venta(
            [$this->renglon($uno, 1, 1210), $this->renglon($dos, 1, 13100)],
            ['client_id' => $cliente->id]
        );
        $fa1 = $this->facturar_con_detalle($venta_fa1, 1, 'A', 1, 1, [['21', 10000, 2100], ['10', 2000, 210]], 0, 0, self::CUIT_CLIENTE, '2030-06-10');

        $venta_fb = $this->venta_de_contado($tres, 1, 1210, $caja);
        $fb = $this->facturar_con_detalle($venta_fb, 6, 'B', 1, 2, [['21', 1000, 210]], 0, 0, null, '2030-06-12');

        $nota = $this->devolver_unidades($venta_fa1, $uno, 1, 1, 1210);
        $this->assertEqualsWithDelta(1210, (float) $nota->haber, self::DELTA, 'Precondicion: la nota de credito es de 1.210.');
        $nc = $this->nc_con_detalle($nota, $venta_fa1, 3, 'A', 1, 1, [['21', 1000, 210]], 0, 0, self::CUIT_CLIENTE, '2030-06-15');

        $venta_fa3 = $this->venta_a_cuenta_corriente($cuatro, 1, 905, $cliente);
        $fa3 = $this->facturar_con_detalle($venta_fa3, 1, 'A', 1, 3, [['21', 500, 105]], 300, 0, self::CUIT_CLIENTE, '2030-06-20');

        $this->procesar();

        return [
            'cliente' => $cliente, 'fa1' => $fa1, 'fb' => $fb, 'nc' => $nc, 'fa3' => $fa3,
            'venta_fa1' => $venta_fa1, 'venta_fb' => $venta_fb, 'venta_fa3' => $venta_fa3,
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Compras y gastos
    // ------------------------------------------------------------------------------------------

    /**
     * Proveedor propio con CUIT y condicion frente al IVA.
     *
     * @param string $nombre
     * @param string $cuit
     * @param string $condicion  'Responsable inscripto' | 'Monotributista' | 'Exento'.
     * @return \App\Models\Provider
     */
    protected function proveedor_con_cuit($nombre, $cuit, $condicion)
    {
        $proveedor = $this->crear_proveedor_cc($nombre);

        $condicion_id = DB::table('iva_conditions')->where('name', $condicion)->value('id');

        $this->assertNotNull($condicion_id, 'El catalogo no tiene la condicion de IVA "'.$condicion.'".');

        DB::table('providers')->where('id', $proveedor->id)->update(['cuit' => $cuit, 'iva_condition_id' => $condicion_id]);

        return $proveedor->fresh();
    }

    /**
     * Compra con una factura de varias alicuotas, por los endpoints reales (compra, factura y una fila de
     * alicuota por renglon). El total de la factura lo calcula el servidor.
     *
     * @param \App\Models\Provider $proveedor
     * @param string $code  Numero de comprobante tal como lo escribe el usuario ("A 0003-00001234").
     * @param array $alicuotas  [[porcentaje de la tabla ivas ('21', '10.5', 'No Gravado'...), neto, iva], ...]
     * @param float $percepcion_iva
     * @param float $percepcion_iibb
     * @param string $fecha  'Y-m-d' de emision de la factura.
     * @return array  ['compra' => ProviderOrder, 'ticket_id' => int]
     */
    protected function compra_con_alicuotas($proveedor, $code, $alicuotas, $percepcion_iva, $percepcion_iibb, $fecha)
    {
        $articulo = $this->articulo_con_costo('zz Articulo de compra libro '.uniqid(), 100, 0);

        $respuesta = $this->postJson('api/provider-order', [
            'provider_id'                            => $proveedor->id,
            'address_id'                             => $this->sucursal()->id,
            'modo_facturacion'                       => 'manual',
            'update_prices'                          => 0,
            'update_stock'                           => 0,
            'total_with_iva'                         => 0,
            'precios_incluyen_iva'                   => 0,
            'moneda_id'                              => 1,
            'generate_current_acount'                => 1,
            'total_from_provider_order_afip_tickets' => 1,
            'provider_order_status_id'               => 1,
            'days_to_advise'                         => null,
            'numero_comprobante'                     => null,
            'articles'                               => [[
                'id'            => $articulo->id,
                'bar_code'      => $articulo->bar_code,
                'provider_code' => $articulo->provider_code,
                'pivot'         => [
                    'cost'            => 100,
                    'amount'          => 1,
                    'received'        => 1,
                    'price'           => null,
                    'discount'        => null,
                    'iva_id'          => $articulo->iva_id,
                    'cost_in_dollars' => 0,
                    'update_provider' => 0,
                ],
            ]],
        ]);

        $respuesta->assertStatus(201);

        $compra = ProviderOrder::find($respuesta->json('model.id'));

        $this->assertNotNull($compra, 'El POST no dejo la compra.');

        $factura = $this->postJson('api/provider-order-afip-ticket', [
            'model_id'        => $compra->id,
            'code'            => $code,
            'issued_at'       => $fecha,
            'percepcion_iibb' => $percepcion_iibb,
            'percepcion_iva'  => $percepcion_iva,
            'total'           => 0,
        ]);

        $factura->assertStatus(201);

        foreach ($alicuotas as $alicuota) {

            $iva_id = DB::table('ivas')->where('percentage', $alicuota[0])->value('id');

            $this->assertNotNull($iva_id, 'La base de testing tiene que tener la alicuota "'.$alicuota[0].'".');

            $this->postJson('api/provider-order-afip-ticket-iva', [
                'model_id'    => $factura->json('model.id'),
                'iva_id'      => $iva_id,
                'neto'        => $alicuota[1],
                'iva_importe' => $alicuota[2],
            ])->assertStatus(201);
        }

        return ['compra' => $compra->fresh(), 'ticket_id' => (int) $factura->json('model.id')];
    }

    /**
     * Gasto en efectivo fechado en un dia (deja el reloj en esa fecha).
     *
     * @param \App\Models\ExpenseConcept $concepto
     * @param float $monto  Total pagado (IVA incluido).
     * @param float $iva
     * @param \App\Models\Caja $caja
     * @param string $fecha  'Y-m-d'
     * @return \App\Models\Expense
     */
    protected function gasto_con_iva($concepto, $monto, $iva, $caja, $fecha)
    {
        $this->mover_reloj($fecha);

        return $this->crear_gasto_en_efectivo($concepto, $monto, $iva, $caja);
    }

    /**
     * Escenario de compras de junio de 2030 (CA5): proveedor "Lacteos del Oeste SA" (CUIT 30700000008, RI)
     * con dos compras y un gasto sin datos de comprobante.
     *   C1 "A 0003-00001234" 05/06: 21% neto 20.000 IVA 4.200; 10,5% neto 4.000 IVA 420; perc IVA 600; perc IIBB 500;
     *      total 29.720.
     *   C2 "0002-00000077" 20/06: 21% neto 5.000 IVA 1.050; No Gravado 200; total 6.250.
     *   G1 12/06: importe 1.210, IVA 210.
     *
     * @param bool $activar  false si el test ya activo la contabilidad antes de armar el escenario.
     * @return array  ['proveedor', 'c1' => ticket id, 'c2' => ticket id, 'g1' => Expense]
     */
    protected function escenario_de_compras_de_junio($activar = true)
    {
        if ($activar) {
            $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2030-06-30');
            $this->activar_contabilidad();
        }

        $caja = $this->crear_caja_abierta('Caja de gastos');
        $proveedor = $this->proveedor_con_cuit('Lacteos del Oeste SA', '30700000008', 'Responsable inscripto');

        $this->mover_reloj('2030-06-05');
        $c1 = $this->compra_con_alicuotas($proveedor, 'A 0003-00001234', [['21', 20000, 4200], ['10.5', 4000, 420]], 600, 500, '2030-06-05');

        $concepto = $this->crear_concepto_de_gasto('zz Servicio sin comprobante');
        $g1 = $this->gasto_con_iva($concepto, 1210, 210, $caja, '2030-06-12');

        $this->mover_reloj('2030-06-20');
        $c2 = $this->compra_con_alicuotas($proveedor, '0002-00000077', [['21', 5000, 1050], ['No Gravado', 200, 0]], 0, 0, '2030-06-20');

        $this->procesar();

        $this->assertEqualsWithDelta(29720, (float) DB::table('provider_order_afip_tickets')->where('id', $c1['ticket_id'])->value('total'), self::DELTA, 'Precondicion: total de C1.');
        $this->assertEqualsWithDelta(4620, (float) DB::table('provider_order_afip_tickets')->where('id', $c1['ticket_id'])->value('total_iva'), self::DELTA, 'Precondicion: IVA de C1.');
        $this->assertEqualsWithDelta(6250, (float) DB::table('provider_order_afip_tickets')->where('id', $c2['ticket_id'])->value('total'), self::DELTA, 'Precondicion: total de C2.');

        return ['proveedor' => $proveedor, 'c1' => $c1['ticket_id'], 'c2' => $c2['ticket_id'], 'g1' => $g1];
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de los endpoints nuevos
    // ------------------------------------------------------------------------------------------

    /**
     * Cuerpo de una respuesta de descarga: respuesta comun, `streamDownload` o `download` de un archivo.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @return string
     */
    protected function cuerpo_de_descarga($respuesta)
    {
        if ($respuesta->baseResponse instanceof StreamedResponse) {
            return $respuesta->streamedContent();
        }

        /* `response()->download()` (como el TXT viejo del regimen de informacion): el contenido esta en el archivo. */
        if ($respuesta->baseResponse instanceof BinaryFileResponse) {
            return file_get_contents($respuesta->baseResponse->getFile()->getPathname());
        }

        return $respuesta->getContent();
    }

    /**
     * Baja un TXT del Libro IVA Digital y lo parte en registros (verifica que cada uno termine en CRLF).
     *
     * @param string $libro  'ventas' | 'compras'
     * @param string $mes  'AAAA-MM'
     * @param string $archivo  'comprobantes' | 'alicuotas'
     * @return array  Registros sin el CRLF final.
     */
    protected function registros_del_txt($libro, $mes, $archivo)
    {
        $respuesta = $this->get('api/contabilidad/libro-iva/'.$libro.'/txt?mes='.$mes.'&archivo='.$archivo);

        $respuesta->assertStatus(200);

        $cuerpo = $this->cuerpo_de_descarga($respuesta);

        if ($cuerpo === '') {
            return [];
        }

        $this->assertSame("\r\n", substr($cuerpo, -2), 'Cada registro termina en CRLF, tambien el ultimo.');

        $registros = explode("\r\n", $cuerpo);

        $this->assertSame('', array_pop($registros), 'Despues del ultimo CRLF no hay nada mas.');

        return $registros;
    }

    /**
     * Verifica un registro del TXT campo por campo y por largo: los campos tienen que cubrir TODAS las
     * posiciones del registro sin huecos ni solapes, cada uno con su valor exacto.
     *
     * @param string $registro
     * @param int $largo  266, 62, 325 u 84.
     * @param array $campos  [[desde, hasta, valor esperado, nombre], ...] (posiciones desde 1, inclusive).
     * @param string $contexto
     * @return void
     */
    protected function assert_registro($registro, $largo, $campos, $contexto)
    {
        $this->assertSame($largo, strlen($registro), $contexto.': largo del registro.');

        $siguiente = 1;
        $esperado = '';

        foreach ($campos as $campo) {

            list($desde, $hasta, $valor, $nombre) = $campo;

            $this->assertSame($siguiente, $desde, $contexto.': el campo "'.$nombre.'" tiene que empezar en la posicion '.$siguiente.' (sin huecos).');
            $this->assertSame($hasta - $desde + 1, strlen($valor), $contexto.': el valor esperado de "'.$nombre.'" no mide '.($hasta - $desde + 1).'.');
            $this->assertSame($valor, substr($registro, $desde - 1, $hasta - $desde + 1), $contexto.': campo "'.$nombre.'" ('.$desde.'-'.$hasta.').');

            $esperado .= $valor;
            $siguiente = $hasta + 1;
        }

        $this->assertSame($largo + 1, $siguiente, $contexto.': los campos tienen que cubrir hasta la posicion '.$largo.'.');
        $this->assertSame($esperado, $registro, $contexto.': registro completo.');
    }

    /**
     * Texto de ancho fijo con relleno de espacios a la derecha.
     *
     * @param string $texto
     * @param int $ancho
     * @return string
     */
    protected function t($texto, $ancho)
    {
        return str_pad($texto, $ancho, ' ');
    }

    /**
     * Numero entero de ancho fijo con ceros a la izquierda.
     *
     * @param int|string $numero
     * @param int $ancho
     * @return string
     */
    protected function n($numero, $ancho)
    {
        return str_pad((string) $numero, $ancho, '0', STR_PAD_LEFT);
    }

    /**
     * Importe en pesos con 2 decimales implicitos y 15 posiciones (123,45 -> 000000000012345).
     *
     * @param float $importe
     * @return string
     */
    protected function imp($importe)
    {
        return str_pad((string) (int) round(abs($importe) * 100), 15, '0', STR_PAD_LEFT);
    }

    /**
     * Alicuota de un renglon o de los totales por codigo ARCA ('0005'...).
     *
     * @param array $contenedor  Renglon o `totals`, con la clave `alicuotas`.
     * @param string $codigo
     * @return array|null  {codigo, neto, iva} o null si no esta.
     */
    protected function alicuota_de($contenedor, $codigo)
    {
        foreach ($contenedor['alicuotas'] as $alicuota) {

            if ((string) $alicuota['codigo'] === $codigo) {
                return $alicuota;
            }
        }

        return null;
    }

    /**
     * Renglon de un libro por tipo de comprobante y numero.
     *
     * @param array $modelos
     * @param int $tipo
     * @param int $numero
     * @return array|null
     */
    protected function renglon_de($modelos, $tipo, $numero)
    {
        foreach ($modelos as $renglon) {

            if ((int) $renglon['cbte_tipo'] === $tipo && (int) $renglon['cbte_numero'] === $numero) {
                return $renglon;
            }
        }

        return null;
    }

    /**
     * Renglon de un libro por documento de origen.
     *
     * @param array $modelos
     * @param string $source_type
     * @param int $source_id
     * @return array|null
     */
    protected function renglon_por_origen($modelos, $source_type, $source_id)
    {
        foreach ($modelos as $renglon) {

            if ($renglon['source_type'] === $source_type && (int) $renglon['source_id'] === (int) $source_id) {
                return $renglon;
            }
        }

        return null;
    }

    /**
     * Item del `detalle` de un cuadre por motivo (y, si se indica, por documento).
     *
     * @param array $detalle
     * @param string $motivo
     * @param int|null $source_id
     * @return array|null
     */
    protected function detalle_con_motivo($detalle, $motivo, $source_id = null)
    {
        foreach ($detalle as $item) {

            if ($item['motivo'] === $motivo && (is_null($source_id) || (isset($item['source_id']) && (int) $item['source_id'] === (int) $source_id))) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Busca un nodo (por codigo de cuenta) en el arbol de un estado contable.
     *
     * @param array $nodos  Lista de nodos {code, name, balance, children}.
     * @param string $codigo
     * @return array|null
     */
    protected function nodo($nodos, $codigo)
    {
        foreach ($nodos as $nodo) {

            if ((string) $nodo['code'] === $codigo) {
                return $nodo;
            }

            if (!empty($nodo['children'])) {

                $hijo = $this->nodo($nodo['children'], $codigo);

                if (!is_null($hijo)) {
                    return $hijo;
                }
            }
        }

        return null;
    }

    /**
     * Estado de resultados por el endpoint real.
     *
     * @param string $desde
     * @param string $hasta
     * @param bool $comparar
     * @return array
     */
    protected function estado_de_resultados($desde, $hasta, $comparar = false)
    {
        $respuesta = $this->getJson('api/contabilidad/estado-de-resultados?desde='.$desde.'&hasta='.$hasta.($comparar ? '&comparar=1' : ''));

        $respuesta->assertStatus(200);

        return $respuesta->json();
    }

    /**
     * Balance por el endpoint real.
     *
     * @param string $fecha
     * @param bool $comparar
     * @return array
     */
    protected function balance($fecha, $comparar = false)
    {
        $respuesta = $this->getJson('api/contabilidad/balance?fecha='.$fecha.($comparar ? '&comparar=1' : ''));

        $respuesta->assertStatus(200);

        return $respuesta->json();
    }

    // ------------------------------------------------------------------------------------------
    // Ejercicios, cierre y cotizaciones
    // ------------------------------------------------------------------------------------------

    /**
     * Registra una cotizacion del dolar del dueño.
     *
     * @param float $valor
     * @param string $momento  'Y-m-d H:i:s'
     * @return void
     */
    protected function registrar_cotizacion($valor, $momento)
    {
        DB::table('dolar_cotizacion_registros')->insert([
            'user_id' => $this->usuario()->id, 'origen' => 'manual', 'disparo' => 'manual', 'valor_dolar' => $valor,
            'created_at' => $momento, 'updated_at' => $momento,
        ]);
    }

    /**
     * Ejercicios del dueño por el endpoint real (la primera vez crea el primero).
     *
     * @return array  La respuesta (`models`, `logs`).
     */
    protected function ejercicios()
    {
        $respuesta = $this->getJson('api/contabilidad/ejercicios');

        $respuesta->assertStatus(200);

        return $respuesta->json();
    }

    /**
     * Ejercicio que empieza en una fecha.
     *
     * @param string $inicio  'Y-m-d'
     * @return array|null
     */
    protected function ejercicio_que_empieza($inicio)
    {
        foreach ($this->ejercicios()['models'] as $ejercicio) {

            if (substr((string) $ejercicio['start_date'], 0, 10) === $inicio) {
                return $ejercicio;
            }
        }

        return null;
    }

    /**
     * Cierra un ejercicio por el endpoint real (sin exigir el status: lo decide cada test).
     *
     * @param int $id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function cerrar_ejercicio($id)
    {
        return $this->postJson('api/contabilidad/ejercicios/'.$id.'/cerrar');
    }

    /**
     * Reabre un ejercicio por el endpoint real.
     *
     * @param int $id
     * @param string|null $motivo
     * @return \Illuminate\Testing\TestResponse
     */
    protected function reabrir_ejercicio($id, $motivo)
    {
        return $this->postJson('api/contabilidad/ejercicios/'.$id.'/reabrir', is_null($motivo) ? [] : ['motivo' => $motivo]);
    }

    /**
     * Asientos de un tipo de cierre de un ejercicio, del mas viejo al mas nuevo.
     *
     * @param string $tipo  'fx_revaluation', 'fiscal_year_result', 'fiscal_year_closing',
     *                      'fiscal_year_opening' o 'fiscal_year_result_assignment'.
     * @param int $ejercicio_id
     * @return \Illuminate\Support\Collection
     */
    protected function asientos_del_cierre($tipo, $ejercicio_id)
    {
        return $this->asientos_de($tipo, $ejercicio_id);
    }

    /**
     * Lineas de un asiento como filas ordenadas (cuenta, referencia, moneda, debe, haber), para comparar el
     * cierre contra la apertura.
     *
     * @param int $asiento_id
     * @return array
     */
    protected function lineas_ordenadas($asiento_id)
    {
        $filas = DB::table('journal_entry_lines')
            ->where('journal_entry_id', $asiento_id)
            ->get(['accounting_account_id', 'reference_type', 'reference_id', 'currency_id', 'currency_amount', 'debit', 'credit']);

        $resultado = [];

        foreach ($filas as $fila) {

            $resultado[] = [
                'cuenta'  => (int) $fila->accounting_account_id,
                'ref'     => (string) $fila->reference_type.':'.(int) $fila->reference_id,
                'moneda'  => is_null($fila->currency_id) ? 0 : (int) $fila->currency_id,
                'moneda_importe' => round((float) $fila->currency_amount, 2),
                'debe'    => round((float) $fila->debit, 2),
                'haber'   => round((float) $fila->credit, 2),
            ];
        }

        usort($resultado, function ($a, $b) {
            return strcmp(json_encode([$a['cuenta'], $a['ref'], $a['moneda']]), json_encode([$b['cuenta'], $b['ref'], $b['moneda']]));
        });

        return $resultado;
    }

    /**
     * Escenario de estados contables y cierre (Fase B): activa el 01/06/2030, vende 1 unidad a cuenta
     * corriente el 10/07/2030 (precio 12.100, costo 6.000, factura A con IVA 2.100) y paga un gasto de 1.000
     * sin IVA en efectivo el 15/08/2030. Resultado del ejercicio: ventas 10.000, CMV 6.000, gastos 1.000 =
     * 3.000.
     *
     * @param bool $con_dolares  true = suma una deuda en dolares de un cliente (saldos iniciales, u$s1.000 a
     *        1.000) y una compra a un proveedor en dolares (01/07/2030, u$s1.000 a 1.000): al cierre con el
     *        dolar a 1.200 la revaluacion se compensa (perdida de 200.000 en proveedores contra ganancia de
     *        200.000 en deudores) y el resultado sigue siendo 3.000.
     * @return array  ['venta', 'ticket', 'gasto', 'concepto', 'caja'] (+ 'cliente_usd', 'proveedor_usd' con dolares).
     */
    protected function escenario_de_estados($con_dolares = false)
    {
        $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2030-12-31');

        $extra = [];

        if ($con_dolares) {

            $cliente_usd = \App\Models\Client::create(['name' => 'zz Cliente con deuda en dolares libro', 'user_id' => $this->usuario()->id]);

            CreditAccount::create(['model_name' => 'client', 'model_id' => $cliente_usd->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 1000]);

            DB::table('users')->where('id', $this->usuario()->id)->update(['dollar' => 1000]);

            $extra['cliente_usd'] = $cliente_usd;
        }

        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo estados contables', 6000);
        $concepto = $this->crear_concepto_de_gasto('zz Servicios del ejercicio');

        if ($con_dolares) {

            $this->registrar_cotizacion(1000, '2030-06-30 09:00:00');

            $this->mover_reloj('2030-07-01');
            $extra['proveedor_usd'] = $this->compra_en_dolares_a_proveedor(1000);
        }

        $this->mover_reloj('2030-07-10');
        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 12100);
        $ticket = $this->facturar_venta($venta, 2100, '2030-07-10');

        $gasto = $this->gasto_con_iva($concepto, 1000, 0, $caja, '2030-08-15');

        $this->procesar();

        $this->assertEqualsWithDelta(1000, (float) $gasto->amount, self::DELTA, 'Precondicion: el gasto es de 1.000.');

        return array_merge(['venta' => $venta, 'ticket' => $ticket, 'gasto' => $gasto, 'concepto' => $concepto, 'caja' => $caja], $extra);
    }

    /**
     * Compra de u$s1.000 a un proveedor con cuenta corriente en dolares, asentada a la cotizacion registrada
     * a la fecha del reloj (la deuda queda en pesos al cambio de la compra).
     *
     * @param float $dolares
     * @return array  ['proveedor', 'cuenta' => CreditAccount, 'compra']
     */
    protected function compra_en_dolares_a_proveedor($dolares)
    {
        $proveedor = $this->crear_proveedor_cc('zz Proveedor en dolares libro');

        $cuenta = CreditAccount::create(['model_name' => 'provider', 'model_id' => $proveedor->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 0]);

        $compra = ProviderOrder::create([
            'user_id' => $this->usuario()->id, 'provider_id' => $proveedor->id, 'total' => $dolares, 'moneda_id' => 2,
            'generate_current_acount' => 1, 'num' => 99301,
        ]);

        CurrentAcount::create([
            'detalle' => 'Compra', 'debe' => $dolares, 'status' => 'sin_pagar', 'provider_id' => $proveedor->id, 'provider_order_id' => $compra->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $cuenta->id, 'moneda_id' => 2,
        ]);

        return ['proveedor' => $proveedor, 'cuenta' => $cuenta, 'compra' => $compra];
    }

    /**
     * Pago de la cuenta en dolares de un proveedor: se paga en pesos desde una caja a una cotizacion.
     *
     * @param array $proveedor_usd  Lo que devuelve `compra_en_dolares_a_proveedor`.
     * @param \App\Models\Caja $caja
     * @param float $dolares
     * @param float $cotizacion
     * @return \App\Models\CurrentAcount
     */
    protected function pago_en_dolares_a_proveedor($proveedor_usd, $caja, $dolares, $cotizacion)
    {
        $pago = CurrentAcount::create([
            'detalle' => 'Pago', 'haber' => $dolares, 'status' => 'pago_from_client', 'provider_id' => $proveedor_usd['proveedor']->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $proveedor_usd['cuenta']->id, 'moneda_id' => 2,
        ]);

        DB::table('current_acount_current_acount_payment_method')->insert([
            'current_acount_id' => $pago->id, 'current_acount_payment_method_id' => $this->metodo_de_pago('Transferencia')->id,
            'amount' => $dolares * $cotizacion, 'amount_cotizado' => $dolares, 'cotizacion' => $cotizacion, 'moneda_id' => 1, 'caja_id' => $caja->id,
        ]);

        return $pago;
    }

    /**
     * Cantidad de asientos vigentes de un tipo de origen del dueño.
     *
     * @param string $source_type
     * @return int
     */
    protected function cantidad_de_asientos_vigentes($source_type)
    {
        return DB::table('journal_entries')
            ->where('user_id', $this->usuario()->id)
            ->where('source_type', $source_type)
            ->where('status', 'active')
            ->count();
    }
}
