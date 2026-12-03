<?php

namespace Tests\Feature\FceMipyme;

use App\Http\Controllers\Helpers\Afip\TransporteDeFacturaHelper;
use App\Models\AfipTicket;
use App\Models\AfipTipoComprobante;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Contabilidad\ContabilidadTestCase;

/**
 * Base comun de los tests de "Facturas de credito MiPyME con seguimiento" (mision fce-mipyme).
 *
 * Extiende `ContabilidadTestCase` (fixture del dueño de testing, articulos "zz", ventas por el endpoint
 * real, cobros por `POST api/current-acount/pago` y los helpers de asientos de la suite contable) pero
 * FIJA OTRA FECHA: "hoy" es 2026-12-03 10:00 (`HOY_FCE`). La contabilidad NO se activa sola: solo los tests de
 * `7_Contabilidad_...` llaman a `activar_contabilidad()`.
 *
 * ESCENARIO BASE (`escenario_base()`), del PLAN §6:
 *  - F1: venta a cuenta corriente de 1.500.000 (cliente propio), ticket 201 resultado A, PV 9 n° 15, emitida
 *    2026-11-01, con `<ns1:FchVtoPago>20261201</ns1:FchVtoPago>` dentro de `afip_tickets.request`.
 *  - F2: venta a cuenta corriente de 300.000 (otro cliente), ticket 206, PV 9 n° 16, emitida 2026-11-20,
 *    `FchVtoPago` 20261220.
 *  - C1: factura comun (tipo 1) de 200.000: nunca entra al seguimiento.
 *  Cada venta lleva su propio cliente para que un cobro siempre caiga en la deuda que el test quiere medir.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan no define las claves JSON de las respuestas; las rutas
 * y los textos son los de PLAN §2.5 y §6). Todas bajo `api/`, con `auth:sanctum` y `check_extencion_empresa:fce_mipyme`:
 *  - `GET api/fce-trackings[?acceptance=&collection=&alert=&client_id=&from=&until=&page=&per_page=]`:
 *    `models` (filas, orden: vencimiento de pago ascendente), `total`, `per_page`, `current_page`, `last_page`.
 *  - `GET api/fce-trackings/summary`: `due_soon {count, amount}`, `overdue {count, amount}`,
 *    `acceptance_soon {count}`, `rejected_without_credit_note {count}`, `pending_total_amount`.
 *    Los importes son lo PENDIENTE DE COBRO de las facturas que caen en cada alerta.
 *  - `GET api/fce-trackings/{id}`: `model` (una fila mas `events`). Otro dueño: 404.
 *  - `PUT api/fce-trackings/{id}` con `{action, date?, reason?, agent_name?, notes?}`: 200 con `model` (la fila
 *    con sus estados efectivos). Errores de negocio: 422 con `message`. No existe `POST api/fce-trackings`.
 *  - Cada fila (`models[]` y `model`): `id`, `afip_ticket_id`, `sale_id`, `client_id`, `client_name`,
 *    `number` ('0009-00000015': punto de venta de 4 digitos, guion, numero de 8), `punto_venta`, `cbte_numero`,
 *    `cbte_letra`, `cbte_tipo` (201/206/211), `issue_date`, `total` (importe de la factura), `currency`,
 *    `payment_due_date`, `payment_due_date_estimated` (bool), `acceptance_deadline`,
 *    `acceptance` (efectivo: pending|accepted|rejected|tacit), `acceptance_status_date`, `rejection_reason`,
 *    `transferred_to_agent` (bool), `transferred_at`, `agent_name`,
 *    `collection` (efectivo: collected|partial|uncollected|no_account), `collected_amount`, `pending_amount`,
 *    `manual_collected_at`, `overdue` (bool), `days_to_due` (int, negativo si vencio),
 *    `cancelled_by_credit_note` (bool), `alerts` (lista de: due_soon, overdue, acceptance_soon,
 *    rejected_without_credit_note), `notes`.
 *  - Cada evento de `model.events` (en orden cronologico): `action`, `from_status`, `to_status`, `detail`,
 *    `employee_id`.
 *  - Las fechas viajan como 'Y-m-d' (los tests comparan los primeros 10 caracteres).
 *  - Tablas: `fce_trackings` y `fce_tracking_events`; modelos `FceTracking` y `FceTrackingEvent`; helper
 *    `App\Http\Controllers\Helpers\fce\FceTrackingHelper` y resolvedor puro `...\FceTrackingStatusResolver`.
 *
 * REGLAS DE ESTA BASE
 *  - Cada test arma sus datos; nada supone que la base ya tiene la extension: se crea dentro de la transaccion.
 *  - Los tickets de ARCA se siembran por modelo (no se llama a ARCA), como `ContabilidadTestCase::facturar_venta`.
 *  - Todo se verifica leyendo la BASE o las respuestas de los endpoints, nunca el retorno de un helper.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class FceMipymeTestCase extends ContabilidadTestCase
{
    /** Slug de la extension que gatea el modulo. */
    const SLUG_FCE = 'fce_mipyme';

    /** "Hoy" de todos los tests de esta mision. */
    const HOY_FCE = '2026-12-03 10:00:00';

    /** Mensajes exactos que fija el plan (PLAN §2.3, §2.5 y §6 CA7/CA11/CA15). */
    const MSJ_SIN_MOTIVO = 'Escribí el motivo del rechazo';
    const MSJ_FECHA_FUTURA = 'La fecha no puede ser posterior a hoy';
    const MSJ_COBRO_EN_CUENTA_CORRIENTE = 'El cobro de esta factura se registra en la cuenta corriente del cliente';
    const MSJ_SIN_PERMISO = 'No tenés permiso para ver las Facturas de Crédito';

    /**
     * Si el setUp le da al dueño la extension `fce_mipyme` (las clases de "sin extension" y las de seeders la apagan).
     *
     * @var bool
     */
    protected $con_extension_fce = true;

    /**
     * setUp: fecha fija de la mision (pisa la de la suite contable) y extension del dueño.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::HOY_FCE));

        if ($this->con_extension_fce) {
            $this->dar_extension_fce();
        }
    }

    // ------------------------------------------------------------------------------------------
    // Extension y otros usuarios
    // ------------------------------------------------------------------------------------------

    /**
     * Le da la extension `fce_mipyme` a un dueño (la crea en el catalogo si falta).
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function dar_extension_fce($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_FCE)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG_FCE,
                'name' => 'Facturas de crédito MiPyME',
            ]);
        }

        $user->extencions()->syncWithoutDetaching([$extension->id]);
    }

    /**
     * Le saca la extension `fce_mipyme` a un dueño (precondicion de los tests "sin extension").
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function quitar_extension_fce($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_FCE)->first();

        if (!is_null($extension)) {
            $user->extencions()->detach($extension->id);
        }
    }

    /**
     * Otro dueño (sin `owner_id`) con la extension, para probar que no se mezclan los datos.
     *
     * @return \App\Models\User
     */
    protected function crear_otro_duenio()
    {
        $otro = User::create([
            'name'         => 'Otro dueño FCE',
            'company_name' => 'Otra empresa FCE',
            'email'        => 'otro-fce-'.uniqid().'@test.local',
            'password'     => bcrypt('x'),
        ]);

        $this->dar_extension_fce($otro);

        return $otro->fresh();
    }

    // ------------------------------------------------------------------------------------------
    // Escenarios
    // ------------------------------------------------------------------------------------------

    /**
     * Cliente propio con cuenta corriente y CUIT (una FCE exige CUIT del comprador).
     *
     * @param string $nombre
     * @return \App\Models\Client
     */
    protected function cliente_con_cuit($nombre)
    {
        $cliente = $this->crear_cliente_cc($nombre);

        $cliente->update(['cuit' => '30711111118']);

        return $cliente->fresh();
    }

    /**
     * Venta a cuenta corriente de un solo renglon por el endpoint real, con su propio cliente.
     *
     * @param float $monto  Total de la venta (un articulo a ese precio).
     * @param \App\Models\Client|null $cliente  null = cliente propio nuevo.
     * @return \App\Models\Sale
     */
    protected function venta_fce($monto, $cliente = null)
    {
        $cliente = is_null($cliente) ? $this->cliente_con_cuit('zz Cliente FCE '.uniqid()) : $cliente;

        $articulo = $this->articulo_con_costo('zz Articulo FCE '.uniqid(), 100);

        return $this->venta_a_cuenta_corriente($articulo, 1, $monto, $cliente)->fresh();
    }

    /**
     * Venta de contado (sin deuda en cuenta corriente) cobrada en una caja.
     *
     * @param float $monto
     * @return \App\Models\Sale
     */
    protected function venta_de_contado_fce($monto)
    {
        $caja = $this->crear_caja_abierta('zz Caja contado FCE '.uniqid());

        $articulo = $this->articulo_con_costo('zz Articulo contado FCE '.uniqid(), 100);

        $venta = $this->venta_de_contado($articulo, 1, $monto, $caja)->fresh();

        $this->assertSame(
            0,
            \App\Models\CurrentAcount::where('sale_id', $venta->id)->count(),
            'Precondicion: la venta de contado no deja deuda en cuenta corriente.'
        );

        return $venta;
    }

    /**
     * XML del pedido a ARCA como lo guarda `afip_tickets.request` (con el prefijo de namespace del SOAP real).
     *
     * @param string|null $vencimiento  'Ymd' del `FchVtoPago`; null = pedido sin esa etiqueta (factura vieja).
     * @return string
     */
    protected function xml_del_pedido($vencimiento)
    {
        $vto = is_null($vencimiento) ? '' : '<ns1:FchVtoPago>'.$vencimiento.'</ns1:FchVtoPago>';

        return '<?xml version="1.0" encoding="UTF-8"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" '
            .'xmlns:ns1="http://ar.gov.afip.dif.FEV1/"><SOAP-ENV:Body><ns1:FECAESolicitar><ns1:FeCAEReq><ns1:FeDetReq>'
            .'<ns1:FECAEDetRequest><ns1:Concepto>1</ns1:Concepto><ns1:DocTipo>80</ns1:DocTipo><ns1:ImpTotal>1500000</ns1:ImpTotal>'
            .$vto
            .'<ns1:MonId>PES</ns1:MonId></ns1:FECAEDetRequest></ns1:FeDetReq></ns1:FeCAEReq></ns1:FECAESolicitar>'
            .'</SOAP-ENV:Body></SOAP-ENV:Envelope>';
    }

    /**
     * Siembra un comprobante autorizado sobre una venta, sin hablar con ARCA.
     *
     * @param \App\Models\Sale $venta
     * @param array $opciones  Claves: tipo (201), emision ('Y-m-d' o null), vto ('Ymd' o null = sin etiqueta),
     *                         sin_request (bool: deja `request` en NULL), numero (15), punto_venta (9),
     *                         resultado ('A'), importe_iva (0), total (el de la venta), letra ('A'),
     *                         created_at ('Y-m-d H:i:s': lo fuerza por SQL), atributos (columnas a pisar).
     * @return \App\Models\AfipTicket
     */
    protected function sembrar_fce($venta, $opciones = [])
    {
        $opciones = array_merge([
            'tipo'         => 201,
            'emision'      => '2026-11-01',
            'vto'          => '20261201',
            'sin_request'  => false,
            'numero'       => 15,
            'punto_venta'  => 9,
            'resultado'    => 'A',
            'importe_iva'  => 0,
            'total'        => null,
            'letra'        => 'A',
            'created_at'   => null,
            'atributos'    => [],
        ], $opciones);

        $tipo_comprobante = AfipTipoComprobante::where('codigo', $opciones['tipo'])->first();

        $datos = array_merge([
            'sale_id'                  => $venta->id,
            'resultado'                => $opciones['resultado'],
            'importe_iva'              => $opciones['importe_iva'],
            'importe_total'            => is_null($opciones['total']) ? $venta->total : $opciones['total'],
            'afip_fecha_emision'       => $opciones['emision'],
            'punto_venta'              => (string) $opciones['punto_venta'],
            'cbte_numero'              => (string) $opciones['numero'],
            'cbte_letra'               => $opciones['letra'],
            'cbte_tipo'                => (string) $opciones['tipo'],
            'afip_tipo_comprobante_id' => is_null($tipo_comprobante) ? null : $tipo_comprobante->id,
            'cuit_negocio'             => '20111111112',
            'moneda_id'                => 'PES',
            'cae'                      => '70000000000000',
            'request'                  => $opciones['sin_request'] ? null : $this->xml_del_pedido($opciones['vto']),
        ], $opciones['atributos']);

        $ticket = AfipTicket::create($datos);

        if (!is_null($opciones['created_at'])) {
            DB::table('afip_tickets')->where('id', $ticket->id)->update(['created_at' => $opciones['created_at']]);
        }

        return $ticket->fresh();
    }

    /**
     * Siembra una nota de credito electronica autorizada que anula (total o parcialmente) una FCE: queda
     * vinculada con `sale_afip_ticket_id` = la FCE, como la deja `AfipNotaCreditoHelper` (sin `sale_id`).
     *
     * @param \App\Models\AfipTicket $fce
     * @param float $importe
     * @param string $resultado  'A' autorizada, 'R' rechazada por ARCA.
     * @param int $tipo  203 (de 201), 208 (de 206), 213 (de 211).
     * @return \App\Models\AfipTicket
     */
    protected function sembrar_nc_de_fce($fce, $importe, $resultado = 'A', $tipo = 203)
    {
        return AfipTicket::create([
            'sale_id'              => null,
            'sale_nota_credito_id' => $fce->sale_id,
            'sale_afip_ticket_id'  => $fce->id,
            'resultado'            => $resultado,
            'importe_total'        => $importe,
            'importe_iva'          => 0,
            'afip_fecha_emision'   => Carbon::now()->format('Y-m-d'),
            'punto_venta'          => '9',
            'cbte_numero'          => (string) (900 + $fce->id % 90),
            'cbte_letra'           => 'A',
            'cbte_tipo'            => (string) $tipo,
            'cuit_negocio'         => '20111111112',
            'moneda_id'            => 'PES',
            'cae'                  => '70000000000001',
        ])->fresh();
    }

    /**
     * El escenario base del PLAN §6: F1, F2 y la factura comun C1 (ver el encabezado de la clase).
     *
     * @return array  Claves: f1, f2, c1 (AfipTicket), venta_f1, venta_f2, venta_c1 (Sale), cliente_f1, cliente_f2.
     */
    protected function escenario_base()
    {
        $cliente_f1 = $this->cliente_con_cuit('zz Cliente FCE uno');
        $cliente_f2 = $this->cliente_con_cuit('zz Cliente FCE dos');

        $venta_f1 = $this->venta_fce(1500000, $cliente_f1);
        $venta_f2 = $this->venta_fce(300000, $cliente_f2);
        $venta_c1 = $this->venta_fce(200000);

        $f1 = $this->sembrar_fce($venta_f1, ['tipo' => 201, 'emision' => '2026-11-01', 'vto' => '20261201', 'numero' => 15]);
        $f2 = $this->sembrar_fce($venta_f2, ['tipo' => 206, 'emision' => '2026-11-20', 'vto' => '20261220', 'numero' => 16]);
        $c1 = $this->sembrar_fce($venta_c1, ['tipo' => 1, 'emision' => '2026-11-15', 'vto' => null, 'numero' => 17, 'letra' => 'A']);

        return [
            'f1' => $f1, 'f2' => $f2, 'c1' => $c1,
            'venta_f1' => $venta_f1, 'venta_f2' => $venta_f2, 'venta_c1' => $venta_c1,
            'cliente_f1' => $cliente_f1, 'cliente_f2' => $cliente_f2,
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Llamadas a la API y lecturas
    // ------------------------------------------------------------------------------------------

    /**
     * `GET api/fce-trackings` con la query indicada.
     *
     * @param string $query  Con el signo '?' incluido, o vacio.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function listar($query = '')
    {
        return $this->getJson('api/fce-trackings'.$query);
    }

    /**
     * Fila de la lista (200 exigido) que corresponde a un comprobante.
     *
     * @param \App\Models\AfipTicket $ticket
     * @param string $query
     * @return array|null  null si el comprobante no esta en la lista.
     */
    protected function fila_de($ticket, $query = '')
    {
        $respuesta = $this->listar($query);

        $respuesta->assertStatus(200);

        foreach ((array) $respuesta->json('models') as $fila) {

            if ((int) $fila['afip_ticket_id'] === (int) $ticket->id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * Id del seguimiento de un comprobante (lo crea la alta perezosa al listar). Falla si no esta.
     *
     * @param \App\Models\AfipTicket $ticket
     * @return int
     */
    protected function seguimiento_id($ticket)
    {
        $fila = $this->fila_de($ticket);

        $this->assertNotNull($fila, 'El comprobante '.$ticket->id.' tendria que estar en el seguimiento.');

        return (int) $fila['id'];
    }

    /**
     * `PUT api/fce-trackings/{id}` con una accion.
     *
     * @param int $id
     * @param string $accion
     * @param array $datos  date, reason, agent_name, notes.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function accionar($id, $accion, $datos = [])
    {
        return $this->putJson('api/fce-trackings/'.$id, array_merge(['action' => $accion], $datos));
    }

    /**
     * Los dias ('Y-m-d') de una fecha que la API pueda devolver con hora.
     *
     * @param string|null $valor
     * @return string|null
     */
    protected function dia($valor)
    {
        return is_null($valor) ? null : substr((string) $valor, 0, 10);
    }

    /**
     * Cobra a un cliente en efectivo por el endpoint real de cuenta corriente.
     *
     * @param \App\Models\Client $cliente
     * @param float $monto
     * @param \App\Models\Caja|null $caja  null = caja propia nueva con turno abierto.
     * @return \App\Models\CurrentAcount
     */
    protected function cobrar_en_efectivo($cliente, $monto, $caja = null)
    {
        $caja = is_null($caja) ? $this->crear_caja_abierta('zz Caja cobro FCE '.uniqid()) : $caja;

        return $this->registrar_pago('client', $cliente->id, [$this->fila_de_pago('Efectivo', $monto, $caja->id)]);
    }
}

/**
 * Transporte de facturas que cuenta las emisiones y no sale a la red (mismo molde que el de
 * `Tests\Feature\Facturacion\21_Fce_Usa_El_Cbu_De_La_Razon_Social_Test`, que no se puede reutilizar: vive
 * en el archivo de ese test).
 */
class TransporteFceMipymeSimulado extends TransporteDeFacturaHelper
{
    /** Cantidad de comprobantes "emitidos". */
    public $emisiones = 0;

    /**
     * Autoriza el comprobante sin llamar a ARCA.
     *
     * @param \App\Models\AfipTicket $ticket
     * @return void
     */
    public function emitir($ticket): void
    {
        $this->emisiones++;

        $ticket->update([
            'cbte_numero'      => $ticket->id,
            'cbte_tipo'        => $ticket->afip_tipo_comprobante->codigo,
            'imp_total_enviado' => $ticket->sale->total,
            'cae'              => 'cae-'.$ticket->id,
            'resultado'        => 'A',
            'importe_total'    => $ticket->sale->total,
            'importe_iva'      => 0,
            'moneda_id'        => 'PES',
        ]);
    }

    /**
     * @param \App\Models\AfipTicket $ticket
     * @return void
     */
    public function conciliar($ticket): void
    {
    }

    /**
     * @param \App\Models\AfipTicket $ticket
     * @return void
     */
    public function consultar($ticket): void
    {
    }
}
