<?php

namespace Tests\Feature\MercadoPagoQr;

use App\Models\Address;
use App\Models\AfipInformation;
use App\Models\IvaCondition;
use App\Models\MercadoPagoQrCaja;
use App\Models\MercadoPagoQrCobro;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Punto de venta de ARCA opcional por QR (misión punto-venta-por-qr, CA1 a CA5).
 *
 * Datos de cada test (adentro de la transacción): sucursales A y B del usuario 500; puntos P1 (del
 * 500, sin sucursal), P2 (del 500, sucursal A) y P3 (de otro dueño).
 *
 * Compatible con PHP 7.4.
 *
 * @group mercado_pago_qr
 */
class Punto_de_venta_del_qr_Test extends MercadoPagoQrTestCase
{
    /** @var int Dueño que no es el del fixture (afip_information no tiene FK). */
    const OTRO_DUENO = 987654;

    /** @var Address Sucursal A. */
    protected $sucursal_a;

    /** @var Address Sucursal B. */
    protected $sucursal_b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sucursal_a = Address::create(['street' => 'zz Sucursal A', 'user_id' => self::USER_ID]);
        $this->sucursal_b = Address::create(['street' => 'zz Sucursal B', 'user_id' => self::USER_ID]);
    }

    /**
     * Crea un punto de venta fiscal.
     *
     * @param int $punto_venta Número de punto de venta.
     * @param array $atributos Para pisar dueño, sucursal o descripción.
     * @return AfipInformation
     */
    protected function punto_de_venta($punto_venta, array $atributos = [])
    {
        return AfipInformation::create(array_merge([
            'user_id'          => self::USER_ID,
            'iva_condition_id' => IvaCondition::query()->value('id'),
            'description'      => 'zz Punto ' . $punto_venta,
            'razon_social'     => 'zz Razon ' . $punto_venta,
            'punto_venta'      => $punto_venta,
            'address_id'       => null,
        ], $atributos));
    }

    /**
     * Valor crudo de la columna del punto de venta de un QR.
     *
     * @param MercadoPagoQrCaja $qr
     * @return int|null
     */
    protected function punto_guardado(MercadoPagoQrCaja $qr)
    {
        $valor = DB::table('mercado_pago_qr_cajas')->where('id', $qr->id)->first()->afip_information_id;

        return is_null($valor) ? null : (int) $valor;
    }

    /**
     * Pide el cambio de punto de venta de un QR.
     *
     * @param int $qr_id
     * @param mixed $valor
     * @return \Illuminate\Testing\TestResponse
     */
    protected function put_punto($qr_id, $valor)
    {
        return $this->putJson('api/mercado-pago/qr/cajas/' . $qr_id, ['afip_information_id' => $valor]);
    }

    /**
     * El QR de la lista de `GET mercado-pago/qr` con ese id.
     *
     * @param MercadoPagoQrCaja $qr
     * @return array
     */
    protected function qr_de_la_lista(MercadoPagoQrCaja $qr)
    {
        $response = $this->getJson('api/mercado-pago/qr');
        $response->assertStatus(200);

        $por_id = collect($response->json('qrs'))->keyBy('id');

        return $por_id[$qr->id];
    }

    /**
     * Rutas de MP para que un cobro nuevo se cree (y se pueda cancelar el anterior).
     *
     * @return array
     */
    protected function rutas_orden_ok()
    {
        return [
            ['POST', '#^/v1/orders$#', $this->orden_creada_mp('ORDPV01')],
            ['POST', '#^/v1/orders/[^/]+/cancel$#', [200, ['id' => 'ORDVIEJA', 'status' => 'canceled']]],
        ];
    }

    /**
     * CA1: asignar un punto lo guarda, lo devuelve y no llama a Mercado Pago.
     *
     * @test
     */
    public function se_puede_asignar_un_punto_de_venta_a_un_qr_sin_llamar_a_mercado_pago()
    {
        $this->conectar_mp();
        $this->fake_mp([]);

        $p1 = $this->punto_de_venta(71);
        $qr = $this->qr_en_base([
            'caja_id'    => $this->cajas_del_fixture()[0]->id,
            'address_id' => $this->sucursal_a->id,
        ]);
        $nombre = $qr->name;

        $response = $this->putJson('api/mercado-pago/qr/cajas/' . $qr->id, [
            'afip_information_id' => $p1->id,
            'name'                => 'otro nombre que se ignora',
        ]);

        $response->assertStatus(200);
        $this->assert_sin_token($response);
        $response->assertJsonPath('qr.id', $qr->id);
        $response->assertJsonPath('qr.afip_information_id', $p1->id);
        $response->assertJsonPath('qr.afip_information_name', 'zz Punto 71 — PV 71');
        $response->assertJsonPath('qr.activo', true);

        $this->assertSame($p1->id, $this->punto_guardado($qr));
        $this->assertSame($nombre, MercadoPagoQrCaja::find($qr->id)->name, 'El PUT sólo cambia el punto de venta.');

        Http::assertNothingSent();
    }

    /**
     * CA1: un punto de la misma sucursal que el QR vale; sin descripción, el nombre sale de la
     * razón social.
     *
     * @test
     */
    public function se_puede_asignar_un_punto_de_la_sucursal_del_qr()
    {
        $this->conectar_mp();
        $this->fake_mp([]);

        $p2 = $this->punto_de_venta(72, ['address_id' => $this->sucursal_a->id, 'description' => null]);
        $qr = $this->qr_en_base(['address_id' => $this->sucursal_a->id]);

        $response = $this->put_punto($qr->id, $p2->id);

        $response->assertStatus(200);
        $response->assertJsonPath('qr.afip_information_id', $p2->id);
        $response->assertJsonPath('qr.afip_information_name', 'zz Razon 72 — PV 72');
        $this->assertSame($p2->id, $this->punto_guardado($qr));
    }

    /**
     * CA1: null, 0 y '' dejan el QR sin punto de venta.
     *
     * @test
     */
    public function null_cero_o_vacio_quitan_el_punto_de_venta()
    {
        $this->conectar_mp();
        $this->fake_mp([]);

        $p1 = $this->punto_de_venta(71);
        $qr = $this->qr_en_base();

        foreach ([null, 0, ''] as $vacio) {
            $this->put_punto($qr->id, $p1->id)->assertStatus(200);
            $this->assertSame($p1->id, $this->punto_guardado($qr));

            $response = $this->put_punto($qr->id, $vacio);

            $response->assertStatus(200);
            $response->assertJsonPath('qr.afip_information_id', null);
            $response->assertJsonPath('qr.afip_information_name', null);
            $this->assertNull($this->punto_guardado($qr), 'Con ' . var_export($vacio, true) . ' queda sin punto.');
        }

        Http::assertNothingSent();
    }

    /**
     * CA2: un punto de otro dueño se rechaza y no cambia la columna.
     *
     * @test
     */
    public function un_punto_de_otro_negocio_se_rechaza()
    {
        $this->conectar_mp();
        $this->fake_mp([]);

        $p1 = $this->punto_de_venta(71);
        $p3 = $this->punto_de_venta(73, ['user_id' => self::OTRO_DUENO]);
        $qr = $this->qr_en_base();

        $this->put_punto($qr->id, $p1->id)->assertStatus(200);

        $response = $this->put_punto($qr->id, $p3->id);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'El punto de venta elegido no es de este negocio.');
        $this->assertSame($p1->id, $this->punto_guardado($qr));
    }

    /**
     * CA2: el QR de otro comercio no existe para este.
     *
     * @test
     */
    public function el_qr_de_otro_comercio_da_404()
    {
        $this->conectar_mp();
        $this->fake_mp([]);

        $p1 = $this->punto_de_venta(71);
        $qr_ajeno = $this->qr_en_base(['user_id' => self::OTRO_DUENO]);

        $response = $this->put_punto($qr_ajeno->id, $p1->id);

        $response->assertStatus(404);
        $response->assertJsonPath('message', 'El QR no existe.');
        $this->assertNull($this->punto_guardado($qr_ajeno));
    }

    /**
     * CA2: un punto de otra sucursal que la del QR se rechaza.
     *
     * @test
     */
    public function un_punto_de_otra_sucursal_que_la_del_qr_se_rechaza()
    {
        $this->conectar_mp();
        $this->fake_mp([]);

        $punto_b = $this->punto_de_venta(74, ['address_id' => $this->sucursal_b->id]);
        $qr = $this->qr_en_base(['address_id' => $this->sucursal_a->id]);

        $response = $this->put_punto($qr->id, $punto_b->id);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Ese punto de venta es de otra sucursal que la del QR.');
        $this->assertNull($this->punto_guardado($qr));
    }

    /**
     * CA3: la lista trae el punto de cada QR (null sin punto).
     *
     * @test
     */
    public function la_lista_de_qrs_trae_el_punto_de_venta_de_cada_uno()
    {
        $this->conectar_mp();
        $this->fake_mp([]);

        $p1      = $this->punto_de_venta(71);
        $con     = $this->qr_en_base();
        $sin     = $this->qr_en_base();

        $this->put_punto($con->id, $p1->id)->assertStatus(200);

        $de_la_lista = $this->qr_de_la_lista($con);
        $this->assertSame($p1->id, $de_la_lista['afip_information_id']);
        $this->assertSame('zz Punto 71 — PV 71', $de_la_lista['afip_information_name']);

        $de_la_lista = $this->qr_de_la_lista($sin);
        $this->assertArrayHasKey('afip_information_id', $de_la_lista);
        $this->assertNull($de_la_lista['afip_information_id']);
        $this->assertArrayHasKey('afip_information_name', $de_la_lista);
        $this->assertNull($de_la_lista['afip_information_name']);
    }

    /**
     * CA3: borrado el punto, el QR sale sin punto y reenviar el id viejo no da 422.
     *
     * @test
     */
    public function un_punto_borrado_se_lista_sin_punto_y_reenviarlo_no_falla()
    {
        $this->conectar_mp();
        $this->fake_mp([]);

        $p1 = $this->punto_de_venta(71);
        $qr = $this->qr_en_base();

        $this->put_punto($qr->id, $p1->id)->assertStatus(200);

        $id_viejo = $p1->id;
        $p1->delete();

        $de_la_lista = $this->qr_de_la_lista($qr);
        $this->assertArrayHasKey('afip_information_id', $de_la_lista);
        $this->assertNull($de_la_lista['afip_information_id']);
        $this->assertNull($de_la_lista['afip_information_name']);

        $response = $this->put_punto($qr->id, $id_viejo);

        $response->assertStatus(200);
        $response->assertJsonPath('qr.afip_information_id', null);
    }

    /**
     * CA4: el cobro (alta y consulta) trae el punto de venta de su QR.
     *
     * @test
     */
    public function el_cobro_trae_el_punto_de_venta_de_su_qr()
    {
        $this->conectar_mp();
        $this->fake_mp($this->rutas_orden_ok());

        $p1 = $this->punto_de_venta(71);
        $qr = $this->qr_en_base();

        $this->put_punto($qr->id, $p1->id)->assertStatus(200);

        $alta = $this->postJson('api/mercado-pago/qr/cobros', ['total' => 1500]);

        $alta->assertStatus(201);
        $alta->assertJsonPath('cobro.qr.id', $qr->id);
        $alta->assertJsonPath('cobro.qr.afip_information_id', $p1->id);

        // Un cobro ya pagado: consultarlo no sale a Mercado Pago.
        $pagado = $this->cobro_en_base($qr, ['estado' => MercadoPagoQrCobro::ESTADO_PAGADO]);

        $consulta = $this->getJson('api/mercado-pago/qr/cobros/' . $pagado->id);

        $consulta->assertStatus(200);
        $consulta->assertJsonPath('cobro.qr.afip_information_id', $p1->id);
    }

    /**
     * CA5: si el SPA cree que va a usar otro QR, no se carga nada ni se cancela nada.
     *
     * @test
     */
    public function un_qr_id_distinto_del_que_resuelve_la_caja_no_crea_el_cobro()
    {
        $this->conectar_mp();
        $this->fake_mp($this->rutas_orden_ok());

        $caja    = $this->cajas_del_fixture()[0];
        $general = $this->qr_en_base();
        $de_caja = $this->qr_en_base(['caja_id' => $caja->id]);

        $anterior = $this->cobro_en_base($de_caja);
        $cobros_antes = MercadoPagoQrCobro::count();

        $response = $this->postJson('api/mercado-pago/qr/cobros', [
            'total'   => 1500,
            'caja_id' => $caja->id,
            'qr_id'   => $general->id,
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('qr_cambio', true);
        $response->assertJsonPath('message', 'La configuración de los QR cambió. Volvé a tocar "Cobrar con QR".');

        $this->assertCount(0, $this->posts_de_ordenes());
        Http::assertNothingSent();
        $this->assertSame($cobros_antes, MercadoPagoQrCobro::count(), 'No se crea ninguna fila.');
        $this->assertSame(MercadoPagoQrCobro::ESTADO_PENDIENTE, $anterior->fresh()->estado);
    }

    /**
     * CA5: con el qr_id correcto se cobra como siempre.
     *
     * @test
     */
    public function con_el_qr_id_correcto_el_cobro_se_crea()
    {
        $this->conectar_mp();
        $this->fake_mp($this->rutas_orden_ok());

        $caja    = $this->cajas_del_fixture()[0];
        $this->qr_en_base();
        $de_caja = $this->qr_en_base(['caja_id' => $caja->id]);

        $response = $this->postJson('api/mercado-pago/qr/cobros', [
            'total'   => 1500,
            'caja_id' => $caja->id,
            'qr_id'   => $de_caja->id,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('cobro.qr.id', $de_caja->id);
        $this->assertCount(1, $this->posts_de_ordenes());
    }

    /**
     * CA5: una SPA vieja, que no manda qr_id, cobra como hoy.
     *
     * @test
     */
    public function sin_qr_id_el_cobro_se_crea_como_hoy()
    {
        $this->conectar_mp();
        $this->fake_mp($this->rutas_orden_ok());

        $qr = $this->qr_en_base();

        $response = $this->postJson('api/mercado-pago/qr/cobros', ['total' => 1500]);

        $response->assertStatus(201);
        $response->assertJsonPath('cobro.qr.id', $qr->id);
        $this->assertCount(1, $this->posts_de_ordenes());
    }
}
