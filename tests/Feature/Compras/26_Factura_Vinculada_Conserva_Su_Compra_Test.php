<?php

namespace Tests\Feature\Compras;

use App\Models\CurrentAcount;
use App\Models\Iva;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderAfipTicket;
use App\Models\ProviderOrderAfipTicketIva;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;

/**
 * Misión `soporte-t243-m79` (ticket de soporte #243, Ferretotal) — una factura de compra YA VINCULADA
 * conserva la compra a la que pertenece cuando se la guarda.
 *
 * El defecto: `ProviderOrderAfipTicketController::update` asignaba `provider_order_id` desde
 * `get_model_id()`, que prioriza el `model_id` del formulario. Ese `model_id` es el contexto de la
 * última compra donde se tocó "Agregar factura", no una intención del usuario: al guardar la factura
 * de la compra 1529 viajaba con `model_id = 1530` y la factura se reasociaba sola a la otra compra
 * (A.total quedaba en 0 y B sumaba la factura de A).
 *
 * Escenario base (las cifras salen de `FacturaDeCompraHelper::guardar_totales`: Σ(neto + iva) +
 * percepciones):
 *
 *   Compra A: proveedor Rosario. Factura FA: alícuota 21% neto 100000 / IVA 21000 + percepción IIBB
 *             3000, o sea FA.total = 124000 y FA.total_iva = 21000.
 *   Compra B: proveedor Buenos Aires. Factura FB: alícuota 21% neto 50000 / IVA 10500, o sea
 *             FB.total = 60500 y FB.total_iva = 10500.
 *
 * Las dos compras son manuales, suman por facturas y generan cuenta corriente. Todo se arma por los
 * endpoints reales y se verifica sobre la base: compra, factura, total, IVA, debe y saldo.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types,
 * promoción de constructor, readonly, enum ni #[...].
 *
 * @group compras
 */
class Factura_Vinculada_Conserva_Su_Compra_Test extends ComprasTestCase
{
    /** Tolerancia de las comparaciones de plata (las columnas son decimal(x,2)). */
    const DELTA = 0.01;

    /** Mensaje del 404 de una compra que no existe o es de otro comercio (ya vigente). */
    const MENSAJE_COMPRA_AJENA = 'La compra no existe o no es de tu cuenta.';

    /** Mensaje del 404 de una factura que no existe o es de otro comercio (ya vigente). */
    const MENSAJE_FACTURA_AJENA = 'La factura no existe o no es de tu cuenta.';

    /**
     * Ids de las compras creadas por el test en curso, para borrarlas en el tearDown.
     *
     * @var array<int,int>
     */
    protected $compras_creadas = [];

    /**
     * Ids de las facturas creadas por el test en curso (pueden haber quedado sin compra).
     *
     * @var array<int,int>
     */
    protected $facturas_creadas = [];

    /**
     * Ids de los usuarios creados a mano por el test en curso.
     *
     * @var array<int,int>
     */
    protected $usuarios_creados = [];

    /** @var \App\Models\ProviderOrder Compra A (proveedor Rosario). */
    protected $compra_a;

    /** @var \App\Models\ProviderOrder Compra B (proveedor Buenos Aires). */
    protected $compra_b;

    /** @var \App\Models\ProviderOrderAfipTicket Factura FA, colgada de A. */
    protected $factura_a;

    /** @var \App\Models\ProviderOrderAfipTicket Factura FB, colgada de B. */
    protected $factura_b;

    /** @var \App\Models\ProviderOrderAfipTicketIva Alícuota de FA. */
    protected $alicuota_a;

    /* ------------------------------------------------------------------ */
    /* Helpers del escenario                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Crea una compra por el endpoint real y la registra para la limpieza.
     *
     * Manual, sin tocar precios ni stock, con cuenta corriente y el total sumado desde sus facturas.
     *
     * @param  int                  $provider_id
     * @param  array<string,mixed>  $overrides  Overrides del payload (ver `payload_compra`).
     * @return \App\Models\ProviderOrder
     */
    protected function crear_compra($provider_id, $overrides = [])
    {
        $payload = $this->payload_compra(array_merge([
            'provider_id'                            => $provider_id,
            'modo_facturacion'                       => 'manual',
            'update_prices'                          => 0,
            'update_stock'                           => 0,
            'total_with_iva'                         => 0,
            'generate_current_acount'                => 1,
            'total_from_provider_order_afip_tickets' => 1,
            'articles'                               => [$this->item('Marco para cama', 1000, 1)],
        ], $overrides));

        $response = $this->postJson('api/provider-order', $payload);

        $response->assertStatus(201);

        $this->compras_creadas[] = $response->json('model.id');

        return ProviderOrder::find($response->json('model.id'));
    }

    /**
     * Crea una factura colgada de una compra (o sin compra, con `model_id` null), por el endpoint real.
     *
     * @param  int|null             $provider_order_id
     * @param  array<string,mixed>  $overrides
     * @return \App\Models\ProviderOrderAfipTicket
     */
    protected function crear_factura($provider_order_id, $overrides = [])
    {
        $cuerpo = array_merge([
            'code'            => '0001-00000001',
            'issued_at'       => '2026-12-18',
            'percepcion_iibb' => null,
            'percepcion_iva'  => null,
        ], $overrides);

        if (!is_null($provider_order_id)) {
            $cuerpo['model_id'] = $provider_order_id;
        }

        $response = $this->postJson('api/provider-order-afip-ticket', $cuerpo);

        $response->assertStatus(201);

        $this->facturas_creadas[] = $response->json('model.id');

        return ProviderOrderAfipTicket::find($response->json('model.id'));
    }

    /**
     * Agrega una alícuota 21% a una factura, por el endpoint real.
     *
     * @param  int    $ticket_id
     * @param  float  $neto
     * @param  float  $iva_importe
     * @return \App\Models\ProviderOrderAfipTicketIva
     */
    protected function agregar_alicuota($ticket_id, $neto, $iva_importe)
    {
        $iva = Iva::where('percentage', '21')->first();

        $this->assertNotNull($iva, 'La base de testing tiene que tener sembrada la alícuota "21".');

        $response = $this->postJson('api/provider-order-afip-ticket-iva', [
            'model_id'    => $ticket_id,
            'iva_id'      => $iva->id,
            'neto'        => $neto,
            'iva_importe' => $iva_importe,
        ]);

        $response->assertStatus(201);

        return ProviderOrderAfipTicketIva::find($response->json('model.id'));
    }

    /**
     * Arma el escenario base: compras A y B con sus facturas FA y FB, y verifica las cifras de
     * partida (si no se cumplen, el fixture está roto y el test no dice nada del defecto).
     *
     * @param  int  $total_desde_facturas  1 = la compra suma sus facturas; 0 = suma sus artículos.
     * @return void
     */
    protected function armar_escenario($total_desde_facturas = 1)
    {
        $this->quitar_bonificaciones_de_buenos_aires();

        $overrides = ['total_from_provider_order_afip_tickets' => $total_desde_facturas];

        $this->compra_a = $this->crear_compra($this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO)->id, $overrides);
        $this->compra_b = $this->crear_compra($this->proveedor(TestingFerreteriaSeeder::PROVIDER_BSAS)->id, $overrides);

        $this->factura_a  = $this->crear_factura($this->compra_a->id, ['code' => '0001-00000001', 'percepcion_iibb' => 3000]);
        $this->alicuota_a = $this->agregar_alicuota($this->factura_a->id, 100000, 21000);

        $this->factura_b = $this->crear_factura($this->compra_b->id, ['code' => '0001-00000002']);
        $this->agregar_alicuota($this->factura_b->id, 50000, 10500);

        $this->assertEqualsWithDelta(124000, (float) $this->factura_a->refresh()->total, self::DELTA, 'Punto de partida: FA.total = 100000 + 21000 + 3000.');
        $this->assertEqualsWithDelta(21000, (float) $this->factura_a->total_iva, self::DELTA, 'Punto de partida: FA.total_iva.');
        $this->assertEqualsWithDelta(60500, (float) $this->factura_b->refresh()->total, self::DELTA, 'Punto de partida: FB.total = 50000 + 10500.');
        $this->assertSame($this->compra_a->id, (int) $this->factura_a->provider_order_id, 'Punto de partida: FA cuelga de A.');
        $this->assertSame($this->compra_b->id, (int) $this->factura_b->provider_order_id, 'Punto de partida: FB cuelga de B.');

        if ($total_desde_facturas == 1) {
            $this->assertEqualsWithDelta(124000, (float) $this->compra_a->refresh()->total, self::DELTA, 'Punto de partida: A.total.');
            $this->assertEqualsWithDelta(60500, (float) $this->compra_b->refresh()->total, self::DELTA, 'Punto de partida: B.total.');
            $this->assertEqualsWithDelta(124000, (float) $this->debe_de($this->compra_a), self::DELTA, 'Punto de partida: CC(A).debe.');
            $this->assertEqualsWithDelta(60500, (float) $this->debe_de($this->compra_b), self::DELTA, 'Punto de partida: CC(B).debe.');
        }
    }

    /**
     * El `debe` del movimiento de cuenta corriente que la compra le generó al proveedor.
     *
     * @param  \App\Models\ProviderOrder  $compra
     * @return float|null
     */
    protected function debe_de($compra)
    {
        $movimiento = CurrentAcount::where('provider_order_id', $compra->id)->first();

        return is_null($movimiento) ? null : (float) $movimiento->debe;
    }

    /**
     * Saldo del último movimiento de la cuenta corriente del proveedor de la compra.
     *
     * @param  \App\Models\ProviderOrder  $compra
     * @return float|null
     */
    protected function saldo_del_proveedor_de($compra)
    {
        $movimiento = CurrentAcount::where('provider_id', $compra->provider_id)
                                    ->orderBy('id', 'DESC')
                                    ->first();

        return is_null($movimiento) ? null : (float) $movimiento->saldo;
    }

    /**
     * Foto del estado que el defecto toca: compra de cada factura, totales, IVA, debe y saldos.
     *
     * @return array<string,mixed>
     */
    protected function foto()
    {
        return [
            'fa_compra'  => (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id,
            'fb_compra'  => (int) ProviderOrderAfipTicket::find($this->factura_b->id)->provider_order_id,
            'a_total'    => (float) ProviderOrder::find($this->compra_a->id)->total,
            'b_total'    => (float) ProviderOrder::find($this->compra_b->id)->total,
            'a_total_iva' => (float) ProviderOrder::find($this->compra_a->id)->total_iva,
            'b_total_iva' => (float) ProviderOrder::find($this->compra_b->id)->total_iva,
            'a_debe'     => $this->debe_de($this->compra_a),
            'b_debe'     => $this->debe_de($this->compra_b),
            'a_saldo'    => $this->saldo_del_proveedor_de($this->compra_a),
            'b_saldo'    => $this->saldo_del_proveedor_de($this->compra_b),
        ];
    }

    /**
     * Cuerpo del PUT que manda el formulario de la factura al guardarla sin cambiar nada.
     *
     * @param  \App\Models\ProviderOrderAfipTicket  $ticket
     * @param  array<string,mixed>                  $overrides
     * @return array<string,mixed>
     */
    protected function cuerpo_de_guardado($ticket, $overrides = [])
    {
        $ticket = ProviderOrderAfipTicket::find($ticket->id);

        return array_merge([
            'code'              => $ticket->code,
            'issued_at'         => substr((string) $ticket->issued_at, 0, 10),
            'percepcion_iibb'   => $ticket->percepcion_iibb,
            'percepcion_iva'    => $ticket->percepcion_iva,
            'provider_order_id' => $ticket->provider_order_id,
            'total'             => 999999,
        ], $overrides);
    }

    /**
     * Las cifras del escenario base, que tienen que seguir iguales después de guardar sin cambios.
     *
     * @param  string  $contexto  Texto para el mensaje de las aserciones.
     * @return void
     */
    protected function assert_escenario_intacto($contexto)
    {
        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, $contexto . ': FA tiene que seguir en la compra A.');
        $this->assertSame($this->compra_b->id, (int) ProviderOrderAfipTicket::find($this->factura_b->id)->provider_order_id, $contexto . ': FB tiene que seguir en la compra B.');

        $this->assertEqualsWithDelta(124000, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, $contexto . ': A.total.');
        $this->assertEqualsWithDelta(60500, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, $contexto . ': B.total.');
        $this->assertEqualsWithDelta(21000, (float) ProviderOrder::find($this->compra_a->id)->total_iva, self::DELTA, $contexto . ': A.total_iva.');
        $this->assertEqualsWithDelta(10500, (float) ProviderOrder::find($this->compra_b->id)->total_iva, self::DELTA, $contexto . ': B.total_iva.');
        $this->assertEqualsWithDelta(124000, (float) $this->debe_de($this->compra_a), self::DELTA, $contexto . ': CC(A).debe.');
        $this->assertEqualsWithDelta(60500, (float) $this->debe_de($this->compra_b), self::DELTA, $contexto . ': CC(B).debe.');
    }

    /**
     * Una compra de OTRO comercio, insertada a mano (misma técnica que el test 21 de tenencia).
     *
     * @return \App\Models\ProviderOrder
     */
    protected function compra_ajena()
    {
        $otro = User::create([
            'name'     => 'zz Otro comercio factura vinculada',
            'email'    => 'factura-vinculada-otro-' . uniqid() . '@test.local',
            'password' => bcrypt('secreto-de-prueba'),
            'owner_id' => null,
        ]);

        $this->usuarios_creados[] = $otro->id;

        $compra = ProviderOrder::create([
            'user_id'                  => $otro->id,
            'provider_id'              => $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO)->id,
            'provider_order_status_id' => 1,
            'total_with_iva'           => 1,
            'modo_facturacion'         => 'manual',
            'numero_comprobante'       => 'AJENA-' . substr(uniqid(), -6),
        ]);

        $this->compras_creadas[] = $compra->id;

        return $compra;
    }

    /**
     * Borra todo lo que crearon los tests de esta clase (facturas, alícuotas, movimientos, compras y
     * usuarios): esta suite escribe saldos de cuenta corriente, que son acumulativos.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $ticket_ids = $this->facturas_creadas;

        foreach ($this->compras_creadas as $compra_id) {
            $ticket_ids = array_merge($ticket_ids, ProviderOrderAfipTicket::where('provider_order_id', $compra_id)->pluck('id')->all());
        }

        $ticket_ids = array_unique($ticket_ids);

        if (count($ticket_ids) > 0) {
            ProviderOrderAfipTicketIva::whereIn('provider_order_afip_ticket_id', $ticket_ids)->delete();
            ProviderOrderAfipTicket::whereIn('id', $ticket_ids)->delete();
        }

        foreach ($this->compras_creadas as $compra_id) {
            CurrentAcount::where('provider_order_id', $compra_id)->delete();
            ProviderOrder::where('id', $compra_id)->delete();
        }

        if (count($this->usuarios_creados) > 0) {
            User::whereIn('id', $this->usuarios_creados)->delete();
        }

        $this->compras_creadas  = [];
        $this->facturas_creadas = [];
        $this->usuarios_creados = [];

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* CA1 a CA9                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * CA1 — El caso original del ticket: guardar la factura de A, sin cambiar nada, con el `model_id`
     * obsoleto de B. La factura no se mueve y las dos compras conservan sus cifras.
     *
     * @group compras
     * @test
     */
    public function guardar_sin_cambios_con_model_id_de_otra_compra_no_la_mueve()
    {
        $this->armar_escenario();

        $antes = $this->foto();

        $this->putJson(
            'api/provider-order-afip-ticket/' . $this->factura_a->id,
            $this->cuerpo_de_guardado($this->factura_a, ['provider_order_id' => $this->compra_a->id, 'model_id' => $this->compra_b->id])
        )->assertStatus(200);

        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'FA tiene que seguir en la compra A: el model_id del contexto no es una intención de moverla.');
        $this->assertSame($this->compra_b->id, (int) ProviderOrderAfipTicket::find($this->factura_b->id)->provider_order_id, 'FB sigue en B.');

        $this->assert_escenario_intacto('Después de guardar FA con model_id=B');

        $this->assertEqualsWithDelta(3000, (float) ProviderOrderAfipTicket::find($this->factura_a->id)->percepcion_iibb, self::DELTA, 'La percepción de FA se conserva.');
        $this->assertEqualsWithDelta($antes['a_saldo'], (float) $this->saldo_del_proveedor_de($this->compra_a), self::DELTA, 'El saldo del proveedor de A no cambia.');
        $this->assertEqualsWithDelta($antes['b_saldo'], (float) $this->saldo_del_proveedor_de($this->compra_b), self::DELTA, 'El saldo del proveedor de B no cambia.');
    }

    /**
     * CA2 — Alícuota y factura sucesivas con el contexto obsoleto: la alícuota se guarda sin
     * moverse de FA y después la factura se guarda sin moverse de A.
     *
     * @group compras
     * @test
     */
    public function alicuota_y_factura_sucesivas_con_contexto_obsoleto()
    {
        $this->armar_escenario();

        $this->putJson('api/provider-order-afip-ticket-iva/' . $this->alicuota_a->id, [
            'provider_order_afip_ticket_id' => $this->factura_a->id,
            'model_id'                      => $this->factura_b->id,
            'iva_id'                        => $this->alicuota_a->iva_id,
            'neto'                          => 100000,
            'iva_importe'                   => 21000,
        ])->assertStatus(200);

        $this->assertSame($this->factura_a->id, (int) ProviderOrderAfipTicketIva::find($this->alicuota_a->id)->provider_order_afip_ticket_id, 'La alícuota sigue en FA.');

        $this->putJson(
            'api/provider-order-afip-ticket/' . $this->factura_a->id,
            $this->cuerpo_de_guardado($this->factura_a, ['model_id' => $this->compra_b->id])
        )->assertStatus(200);

        $this->assert_escenario_intacto('Después de la alícuota y la factura sucesivas');
    }

    /**
     * CA3 — Con la bandera `total_from_provider_order_afip_tickets` apagada en las dos compras, el
     * guardado con el `model_id` obsoleto no mueve el IVA ni el total de ninguna.
     *
     * @group compras
     * @test
     */
    public function con_la_bandera_apagada_el_iva_de_cada_compra_no_cambia()
    {
        $this->armar_escenario(0);

        $total_a = (float) ProviderOrder::find($this->compra_a->id)->total;
        $total_b = (float) ProviderOrder::find($this->compra_b->id)->total;

        $this->putJson(
            'api/provider-order-afip-ticket/' . $this->factura_a->id,
            $this->cuerpo_de_guardado($this->factura_a, ['provider_order_id' => $this->compra_a->id, 'model_id' => $this->compra_b->id])
        )->assertStatus(200);

        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'FA sigue en A.');

        $this->assertEqualsWithDelta($total_a, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, 'Con la bandera apagada el total de A sale de los artículos y no cambia.');
        $this->assertEqualsWithDelta($total_b, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'Idem el total de B.');
        $this->assertEqualsWithDelta(21000, (float) ProviderOrder::find($this->compra_a->id)->total_iva, self::DELTA, 'A.total_iva sigue siendo el IVA de FA.');
        $this->assertEqualsWithDelta(10500, (float) ProviderOrder::find($this->compra_b->id)->total_iva, self::DELTA, 'B.total_iva sigue siendo el IVA de FB.');
    }

    /**
     * CA4 — Sin `model_id` ni `provider_order_id` en el cuerpo, la factura vinculada no se
     * desvincula.
     *
     * El cuerpo trae solo `code` e `issued_at`, como pide el plan. Sin `percepcion_iibb` en el
     * cuerpo el controller la limpia (comportamiento que esta misión no cambia), por eso el total de A
     * queda en 121000 (100000 + 21000) y no en 124000: ver ## Pendientes del informe de tests.
     *
     * @group compras
     * @test
     */
    public function sin_model_id_ni_compra_en_el_cuerpo_la_factura_no_se_desvincula()
    {
        $this->armar_escenario();

        $this->putJson('api/provider-order-afip-ticket/' . $this->factura_a->id, [
            'code'      => '0001-00000001',
            'issued_at' => '2026-12-18',
        ])->assertStatus(200);

        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'FA sigue en A aunque el cuerpo no diga a qué compra pertenece.');

        $this->assertEqualsWithDelta(121000, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, 'A.total = neto + IVA de FA; la percepción no viajó en el cuerpo.');
        $this->assertEqualsWithDelta(60500, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'B no se toca.');
    }

    /**
     * CA5 — El `model_id` obsoleto apunta a una compra que ya se borró: el guardado de la factura no
     * se rechaza con 404, porque ese contexto no le importa a una factura ya vinculada.
     *
     * @group compras
     * @test
     */
    public function model_id_de_una_compra_borrada_no_rechaza_el_guardado()
    {
        $this->armar_escenario();

        $compra_c = $this->crear_compra($this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO)->id);

        $this->deleteJson('api/provider-order/' . $compra_c->id)->assertSuccessful();

        $this->assertNull(ProviderOrder::find($compra_c->id), 'Punto de partida: la compra C ya no existe.');

        $this->putJson(
            'api/provider-order-afip-ticket/' . $this->factura_a->id,
            $this->cuerpo_de_guardado($this->factura_a, ['model_id' => $compra_c->id])
        )->assertStatus(200);

        $this->assert_escenario_intacto('Después de guardar FA con el model_id de una compra borrada');
    }

    /**
     * CA6 — Pasar explícitamente la factura a otra compra PROPIA es un conflicto recuperable: 422
     * con un mensaje que dice cuál es el problema y qué hacer, sin escribir nada.
     *
     * @group compras
     * @test
     */
    public function pasarla_explicitamente_a_otra_compra_propia_da_422_con_mensaje_claro()
    {
        $this->armar_escenario();

        $antes = $this->foto();

        $numero = is_null($this->compra_a->num) ? $this->compra_a->id : $this->compra_a->num;

        $respuesta = $this->putJson(
            'api/provider-order-afip-ticket/' . $this->factura_a->id,
            $this->cuerpo_de_guardado($this->factura_a, ['provider_order_id' => $this->compra_b->id, 'code' => 'CODIGO-NUEVO'])
        );

        $respuesta->assertStatus(422);

        $this->assertSame(
            'Esta factura ya está cargada en la compra N° ' . $numero . '. No se puede pasar a otra compra desde acá: si la cargaste en la compra equivocada, borrala y volvé a cargarla en la compra correcta.',
            $respuesta->json('message'),
            'El mensaje del 422 tiene que decir dónde está la factura y qué puede hacer el usuario.'
        );

        $this->assertSame('0001-00000001', ProviderOrderAfipTicket::find($this->factura_a->id)->code, 'Un rechazo no escribe nada: ni siquiera el código nuevo.');
        $this->assertSame($antes, $this->foto(), 'Compras, totales, IVA, debe y saldos quedan idénticos.');
    }

    /**
     * CA6 (regresión) — Pasarla a una compra AJENA sigue siendo el 404 de siempre, con su mensaje.
     *
     * Hoy ya vale; tiene que seguir valiendo (es lo que fija el test 21 de tenencia).
     *
     * @group compras
     * @test
     */
    public function pasarla_a_una_compra_ajena_da_404_con_mensaje()
    {
        $this->armar_escenario();

        $antes = $this->foto();

        $ajena = $this->compra_ajena();

        $respuesta = $this->putJson(
            'api/provider-order-afip-ticket/' . $this->factura_a->id,
            $this->cuerpo_de_guardado($this->factura_a, ['provider_order_id' => $ajena->id])
        );

        $respuesta->assertStatus(404);

        $this->assertSame(self::MENSAJE_COMPRA_AJENA, $respuesta->json('message'));
        $this->assertSame($antes, $this->foto(), 'No se escribió nada.');
    }

    /**
     * CA7 — Una factura NUEVA sigue colgándose del `model_id` (el alta no cambia) y, guardada FA
     * después con ese mismo `model_id`, FA no se mueve.
     *
     * @group compras
     * @test
     */
    public function una_factura_nueva_sigue_colgandose_del_model_id()
    {
        $this->armar_escenario();

        $nueva = $this->crear_factura($this->compra_b->id, ['code' => '0001-00000003']);

        $this->agregar_alicuota($nueva->id, 10000, 2100);

        $this->assertSame($this->compra_b->id, (int) ProviderOrderAfipTicket::find($nueva->id)->provider_order_id, 'La factura nueva cuelga de B (model_id del alta).');
        $this->assertEqualsWithDelta(72600, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'B.total = 60500 + 10000 + 2100.');

        $this->putJson(
            'api/provider-order-afip-ticket/' . $this->factura_a->id,
            $this->cuerpo_de_guardado($this->factura_a, ['model_id' => $this->compra_b->id])
        )->assertStatus(200);

        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($this->factura_a->id)->provider_order_id, 'FA sigue en A.');
        $this->assertEqualsWithDelta(124000, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, 'A.total no cambia.');
        $this->assertEqualsWithDelta(72600, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, 'B.total no cambia.');
    }

    /**
     * CA8 — Altas temporales: una factura sin compra se vincula una sola vez (null -> A), después
     * conserva su compra aunque llegue otro `model_id`, y la que se engancha por `childrens` al
     * guardar una compra nueva queda en ella.
     *
     * @group compras
     * @test
     */
    public function alta_temporal_se_vincula_una_vez_y_despues_conserva_su_compra()
    {
        $this->armar_escenario();

        // (a) Alta sin compra: provider_order_id null y temporal_id para engancharla después.
        $temporal = $this->crear_factura(null, ['code' => '0001-00000004']);

        $this->assertNull($temporal->provider_order_id, '(a) La factura sin model_id nace sin compra.');
        $this->assertNotNull($temporal->temporal_id, '(a) Y con temporal_id.');

        $this->agregar_alicuota($temporal->id, 20000, 4200);

        // (b) El primer guardado con model_id=A la vincula a A (null -> A) y A suma su importe.
        $this->putJson(
            'api/provider-order-afip-ticket/' . $temporal->id,
            $this->cuerpo_de_guardado($temporal, ['provider_order_id' => null, 'model_id' => $this->compra_a->id])
        )->assertStatus(200);

        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($temporal->id)->provider_order_id, '(b) La factura temporal se vincula a A.');
        $this->assertEqualsWithDelta(148200, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, '(b) A.total = 124000 + 24200.');

        // (c) Un segundo guardado con model_id=B ya no la mueve.
        $this->putJson(
            'api/provider-order-afip-ticket/' . $temporal->id,
            $this->cuerpo_de_guardado($temporal, ['model_id' => $this->compra_b->id])
        )->assertStatus(200);

        $this->assertSame($this->compra_a->id, (int) ProviderOrderAfipTicket::find($temporal->id)->provider_order_id, '(c) Ya vinculada, la factura conserva su compra.');
        $this->assertEqualsWithDelta(148200, (float) ProviderOrder::find($this->compra_a->id)->total, self::DELTA, '(c) A.total no cambia.');
        $this->assertEqualsWithDelta(60500, (float) ProviderOrder::find($this->compra_b->id)->total, self::DELTA, '(c) B.total no cambia.');

        // (d) Otra factura temporal, enganchada por childrens al crear una compra nueva D.
        $enganchada = $this->crear_factura(null, ['code' => '0001-00000005']);

        $this->assertNotNull($enganchada->temporal_id, '(d) La factura nace con temporal_id.');

        $payload = $this->payload_compra([
            'provider_id'                            => $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO)->id,
            'modo_facturacion'                       => 'manual',
            'update_prices'                          => 0,
            'update_stock'                           => 0,
            'total_with_iva'                         => 0,
            'generate_current_acount'                => 0,
            'total_from_provider_order_afip_tickets' => 0,
            'articles'                               => [$this->item('Marco para cama', 1000, 1)],
            'childrens'                              => [['model_name' => 'provider_order_afip_ticket', 'temporal_id' => $enganchada->temporal_id]],
        ]);

        $respuesta = $this->postJson('api/provider-order', $payload);

        $respuesta->assertStatus(201);

        $this->compras_creadas[] = $respuesta->json('model.id');

        $this->assertSame((int) $respuesta->json('model.id'), (int) ProviderOrderAfipTicket::find($enganchada->id)->provider_order_id, '(d) La factura temporal queda colgada de la compra nueva D.');
    }

    /**
     * CA9 (regresión) — Una factura inexistente da el 404 de siempre, con su mensaje.
     *
     * @group compras
     * @test
     */
    public function factura_inexistente_da_404_con_mensaje()
    {
        $this->armar_escenario();

        $respuesta = $this->putJson('api/provider-order-afip-ticket/999999999', [
            'code'      => '0001-00000001',
            'issued_at' => '2026-12-18',
            'model_id'  => $this->compra_a->id,
        ]);

        $respuesta->assertStatus(404);

        $this->assertSame(self::MENSAJE_FACTURA_AJENA, $respuesta->json('message'));
    }
}
