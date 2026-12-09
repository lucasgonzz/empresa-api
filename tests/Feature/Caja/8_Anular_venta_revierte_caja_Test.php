<?php

namespace Tests\Feature\Caja;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as Catalogo;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\CurrentAcount;
use App\Models\Expense;
use App\Models\ExtencionEmpresa;
use App\Models\MovimientoCaja;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión anular-venta-revierte-caja (9/12/2026) — tests de aceptación (CA1 a CA10 de PLAN.md §6).
 *
 * Caso real (Truvari): el asistente personal anuló una venta de $674.000 cobrada en efectivo y la
 * plata quedó en CAJA EFECTIVO. Causa: compensar la caja era opt-in (`compensar_caja`) y el
 * asistente manda la baja sin ese flag. Lo que se fija acá:
 *
 * - Anular una venta SIN el flag devuelve a cada caja lo que la venta había ingresado, con un
 *   movimiento concepto 7 atado a la venta (`sale_id`) y con el texto «Eliminación de venta N° X».
 * - La compensación sale del libro de caja de la venta (no del pivote de métodos de pago): una
 *   venta cuyo cobro nunca movió caja no genera un egreso de plata que nunca entró.
 * - Es idempotente: anular dos veces no descuenta dos veces.
 * - Con una caja cerrada se rechaza con 422 y un mensaje claro, sin tocar nada.
 * - `compensar_caja=0` explícito (el checkbox destildado de la pantalla) sigue sin compensar.
 * - Restaurar de la papelera re-ingresa lo compensado (y sólo eso).
 *
 * Los tests «guarda» (CA7, CA9) pasan ya en verde contra el código actual: fijan compatibilidad.
 *
 * @group caja
 */
class Anular_venta_revierte_caja_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Tolerancia para comparar saldos en pesos. */
    const DELTA = 0.01;

    /** @var User Dueño del fixture de la ferretería (usuario autenticado de los tests). */
    protected $dueno;

    /** @var AsistenteIaService Servicio del asistente, para los tests que anulan por la tarjeta. */
    protected $service;

    /**
     * Prepara el asistente (extensión `agentes_ia`, clave falsa: este archivo no sale a la red).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Nunca la clave real del .env.testing.
        config(['services.anthropic.api_key' => 'clave-de-prueba']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        $this->service = new AsistenteIaService();

        Catalogo::olvidar();
    }

    /**
     * Libera lo que creó el trait de escenarios antes del rollback de la transacción.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------
    // Helpers del asistente (copiados de 35_Cargas_genericas_de_punta_a_punta_Test)
    // ---------------------------------------------------------------------------------------------

    /**
     * Conversación del dueño con su mensaje assistant pendiente y las acciones habilitadas.
     *
     * @return array [AiConversation, AiMessage]
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->dueno->id,
            'auth_user_id' => $this->dueno->id,
        ]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Anulame esa venta',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Llama a una herramienta del asistente por el mismo camino que el loop del servicio.
     *
     * @param AiConversation $conversation
     * @param AiMessage $assistant
     * @param string $herramienta
     * @param array $input
     * @return array Resultado decodificado.
     */
    protected function herramienta($conversation, $assistant, $herramienta, array $input)
    {
        $resultados = $this->service->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], 'La herramienta devolvió una falla técnica: ' . $resultados[0]['content']);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * Confirma la tarjeta por el endpoint de la pantalla.
     *
     * @param AiConversation $conversation
     * @param AiMessage $assistant
     * @param int $tarjeta_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * Propone la baja de la venta por su número y devuelve la tarjeta lista para confirmar.
     *
     * @param Sale $venta
     * @return array [AiConversation, AiMessage, int tarjeta_id]
     */
    protected function proponer_baja_de_venta($venta)
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_baja', [
            'entidad'  => 'sale',
            'registro' => (int) $venta->num,
        ]);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        return [$conversation, $assistant, $respuesta['tarjeta_id']];
    }

    // ---------------------------------------------------------------------------------------------
    // Helpers de los escenarios
    // ---------------------------------------------------------------------------------------------

    /**
     * Movimientos de caja de una venta (todos los que llevan su `sale_id`), por id.
     *
     * @param int $sale_id
     * @return \Illuminate\Support\Collection
     */
    protected function movimientos_de_la_venta($sale_id)
    {
        return MovimientoCaja::where('sale_id', $sale_id)->orderBy('id')->get();
    }

    /**
     * Compensatorios (concepto 7) de una venta, opcionalmente de una sola caja.
     *
     * @param int $sale_id
     * @param int|null $caja_id
     * @return \Illuminate\Support\Collection
     */
    protected function compensatorios_de_la_venta($sale_id, $caja_id = null)
    {
        $consulta = MovimientoCaja::where('sale_id', $sale_id)
            ->where('concepto_movimiento_caja_id', MovimientoCaja::CONCEPTO_ELIMINACION_VENTA);

        if (!is_null($caja_id)) {
            $consulta->where('caja_id', $caja_id);
        }

        return $consulta->orderBy('id')->get();
    }

    /**
     * DELETE api/sale/{id} registrando los movimientos nuevos para el cleanup del trait.
     *
     * @param int $sale_id
     * @param array $cuerpo Cuerpo del DELETE (vacío = sin el flag, como el asistente).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function anular_venta($sale_id, $cuerpo = [])
    {
        $antes = $this->max_id_movimiento_caja();

        $respuesta = $this->deleteJson('api/sale/' . $sale_id, $cuerpo);

        $this->registrar_movimientos_caja_nuevos($antes);

        return $respuesta;
    }

    /**
     * Cierra una caja por el endpoint real.
     *
     * @param string $caja_nombre
     * @return void
     */
    protected function cerrar_caja($caja_nombre)
    {
        $caja = $this->resolver_caja_por_nombre($caja_nombre);

        $this->putJson('api/cerrar-caja/' . $caja->id)->assertStatus(200);
    }

    // ---------------------------------------------------------------------------------------------
    // CA1 — el caso Truvari, por el asistente
    // ---------------------------------------------------------------------------------------------

    /**
     * CA1: venta de $674.000 en efectivo anulada por la tarjeta del asistente. La plata tiene que
     * salir de Caja Efectivo con un compensatorio atado a la venta. Hoy la plata queda en la caja.
     *
     * @test
     */
    public function anular_por_el_asistente_saca_la_plata_de_la_caja()
    {
        $saldos_antes = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            674000
        );
        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $this->assertEqualsWithDelta(
            $saldos_antes['saldo_contable'] + 674000,
            $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'],
            self::DELTA,
            'Precondición: la venta ingresó $674.000 a la caja.'
        );

        list($conversation, $assistant, $tarjeta_id) = $this->proponer_baja_de_venta($venta);

        $antes = $this->max_id_movimiento_caja();
        $confirmacion = $this->confirmar($conversation, $assistant, $tarjeta_id);
        $this->registrar_movimientos_caja_nuevos($antes);

        $confirmacion->assertStatus(200);
        $this->assertSame('Venta N° ' . $venta->num . ' anulada', $confirmacion->json('model.resultado.texto'));
        $this->assertNotNull(DB::table('sales')->where('id', $venta->id)->value('deleted_at'));

        // La plata salió de la caja: el saldo vuelve al de antes de la venta.
        $this->assertEqualsWithDelta(
            $saldos_antes['saldo_contable'],
            $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'],
            self::DELTA,
            'La plata de la venta anulada por el asistente quedó en Caja Efectivo.'
        );

        // Exactamente un compensatorio, atado a la venta, por el total cobrado.
        $compensatorios = $this->compensatorios_de_la_venta($venta->id);
        $this->assertCount(1, $compensatorios, 'Tiene que haber exactamente 1 movimiento concepto 7 con el sale_id de la venta.');

        $compensatorio = $compensatorios->first();
        $this->assertEquals($caja->id, $compensatorio->caja_id);
        $this->assertEqualsWithDelta(674000, (float) $compensatorio->egreso, self::DELTA);
        $this->assertNull($compensatorio->ingreso);
        $this->assertSame('Eliminación de venta N° ' . $venta->num, $compensatorio->notas);
    }

    // ---------------------------------------------------------------------------------------------
    // CA2 y CA10 — llamada directa sin flag + trazabilidad
    // ---------------------------------------------------------------------------------------------

    /**
     * CA2 y CA10: DELETE api/sale/{id} sin `compensar_caja` compensa y el movimiento queda atado a
     * la venta; el compensatorio se muestra como compensación y no se edita ni se borra a mano.
     *
     * @test
     */
    public function anular_sin_flag_compensa_y_el_movimiento_queda_atado_a_la_venta()
    {
        $saldos_antes = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000
        );

        $this->anular_venta($venta->id)->assertStatus(200);

        $this->assertEqualsWithDelta(
            $saldos_antes['saldo_contable'],
            $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'],
            self::DELTA,
            'Anular sin el flag no sacó la plata de la caja.'
        );

        $compensatorios = $this->compensatorios_de_la_venta($venta->id);
        $this->assertCount(1, $compensatorios, 'Tiene que haber 1 compensatorio concepto 7 con el sale_id de la venta.');

        $compensatorio = $compensatorios->first();
        $this->assertEqualsWithDelta(1000, (float) $compensatorio->egreso, self::DELTA);

        // CA10: se muestra como compensación (no como «venta») y no se toca a mano.
        $this->assertSame(
            MovimientoCaja::ORIGEN_COMPENSACION,
            $compensatorio->fresh()->origen_automatico(),
            'El compensatorio, aunque lleve sale_id, tiene que seguir mostrándose como compensación.'
        );

        $this->putJson('api/movimiento-caja/' . $compensatorio->id, [
            'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => 1,
            'egreso'                      => null,
            'notas'                       => 'Pisado desde la caja',
        ])->assertStatus(422);

        $this->deleteJson('api/movimiento-caja/' . $compensatorio->id)->assertStatus(422);
    }

    // ---------------------------------------------------------------------------------------------
    // CA3 — varios medios de pago y varias cajas
    // ---------------------------------------------------------------------------------------------

    /**
     * CA3: venta de $1.000 = 600 efectivo en Caja Efectivo + 400 crédito en Caja Mercado Pago.
     * Cada caja recupera lo suyo, los tres saldos de Mercado Pago vuelven y desaparece el gasto de
     * comisión del ingreso original.
     *
     * @test
     */
    public function venta_con_dos_medios_en_dos_cajas_devuelve_cada_caja_y_borra_la_comision()
    {
        $this->asegurar_caja_abierta($this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO));
        $this->asegurar_caja_abierta($this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_MP));

        $efectivo_antes = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $mp_antes = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_MP);

        $caja_efectivo = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $caja_mp = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_MP);
        $metodo_efectivo = $this->resolver_metodo_pago_por_nombre(TestingFerreteriaSeeder::PAGO_EFECTIVO);
        $metodo_credito = $this->resolver_metodo_pago_por_nombre(TestingFerreteriaSeeder::PAGO_TARJETA_CREDITO);

        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000,
            ['selected_payment_methods' => [
                ['current_acount_payment_method_id' => $metodo_efectivo->id, 'amount' => 600, 'caja_id' => $caja_efectivo->id],
                ['current_acount_payment_method_id' => $metodo_credito->id, 'amount' => 400, 'caja_id' => $caja_mp->id],
            ]]
        );

        // Precondición con mensaje: el ingreso de Caja MP generó el gasto de comisión.
        $ingreso_mp = MovimientoCaja::where('sale_id', $venta->id)->where('caja_id', $caja_mp->id)->first();
        $this->assertNotNull($ingreso_mp, 'Precondición: la venta tiene que haber ingresado 400 en Caja Mercado Pago.');
        $this->assertNotNull($ingreso_mp->comision_expense_id, 'Precondición: el ingreso de Caja MP tiene que tener su gasto de comisión.');
        $comision_expense_id = $ingreso_mp->comision_expense_id;

        $this->anular_venta($venta->id)->assertStatus(200);

        $efectivo_despues = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $mp_despues = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_MP);

        $this->assertEqualsWithDelta($efectivo_antes['saldo_contable'], $efectivo_despues['saldo_contable'], self::DELTA, 'Caja Efectivo no recuperó sus 600.');
        $this->assertEqualsWithDelta($mp_antes['saldo_contable'], $mp_despues['saldo_contable'], self::DELTA, 'Caja MP: saldo_contable no volvió.');
        $this->assertEqualsWithDelta($mp_antes['saldo_disponible'], $mp_despues['saldo_disponible'], self::DELTA, 'Caja MP: saldo_disponible no volvió.');
        $this->assertEqualsWithDelta($mp_antes['saldo_a_liquidar'], $mp_despues['saldo_a_liquidar'], self::DELTA, 'Caja MP: saldo_a_liquidar no volvió.');

        $this->assertCount(1, $this->compensatorios_de_la_venta($venta->id, $caja_efectivo->id));
        $this->assertEqualsWithDelta(600, (float) $this->compensatorios_de_la_venta($venta->id, $caja_efectivo->id)->first()->egreso, self::DELTA);
        $this->assertCount(1, $this->compensatorios_de_la_venta($venta->id, $caja_mp->id));
        $this->assertEqualsWithDelta(400, (float) $this->compensatorios_de_la_venta($venta->id, $caja_mp->id)->first()->egreso, self::DELTA);

        $this->assertNull(Expense::find($comision_expense_id), 'El gasto de comisión del ingreso original sigue existiendo.');
    }

    // ---------------------------------------------------------------------------------------------
    // CA4 — idempotencia
    // ---------------------------------------------------------------------------------------------

    /**
     * CA4: un segundo DELETE responde 404 sin descontar de nuevo, y el helper nuevo, llamado sobre
     * la venta ya anulada, no crea nada.
     *
     * @test
     */
    public function anular_dos_veces_no_descuenta_dos_veces()
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000
        );
        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $this->anular_venta($venta->id)->assertStatus(200);

        $saldo_tras_la_primera = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'];
        $this->assertCount(1, $this->compensatorios_de_la_venta($venta->id, $caja->id), 'Tras la primera anulación tiene que haber 1 compensatorio.');

        // (a) Segundo DELETE: 404, un solo compensatorio, saldo sin cambio.
        $this->anular_venta($venta->id)->assertStatus(404);

        $this->assertCount(1, $this->compensatorios_de_la_venta($venta->id, $caja->id), 'La segunda anulación creó otro compensatorio.');
        $this->assertEqualsWithDelta(
            $saldo_tras_la_primera,
            $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'],
            self::DELTA
        );

        // (b) El helper de reversión, sobre una venta ya compensada, no crea movimientos.
        $helper = 'App\\Http\\Controllers\\Helpers\\sale\\SaleCajaReversionHelper';
        $this->assertTrue(class_exists($helper), 'Falta el helper ' . $helper . ' (libro de caja de la venta).');

        $venta_anulada = Sale::withTrashed()->find($venta->id);
        $antes = $this->max_id_movimiento_caja();

        $creados = $helper::compensar_venta($venta_anulada);

        $this->registrar_movimientos_caja_nuevos($antes);

        $this->assertSame(0, $creados, 'compensar_venta() sobre una venta ya compensada tiene que devolver 0.');
        $this->assertSame($antes, $this->max_id_movimiento_caja(), 'compensar_venta() creó movimientos de más.');
    }

    // ---------------------------------------------------------------------------------------------
    // CA5 — pivote sin plata en caja
    // ---------------------------------------------------------------------------------------------

    /**
     * CA5: una venta con métodos de pago en el pivote pero SIN movimiento de caja (to_check, o cobro
     * cargado por edición) no puede generar un egreso de plata que nunca entró. Se usa
     * `compensar_caja=1` explícito porque es el camino que hoy recorre el pivote.
     *
     * @test
     */
    public function pivote_sin_movimiento_de_caja_no_genera_egreso()
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000
        );

        $this->assertGreaterThan(0, $venta->current_acount_payment_methods()->count(), 'Precondición: la venta tiene su cobro en el pivote.');

        // Se simula que el cobro nunca movió caja: se borra por DB el movimiento concepto 1.
        DB::table('movimiento_cajas')->where('sale_id', $venta->id)->delete();
        $this->assertCount(0, $this->movimientos_de_la_venta($venta->id), 'Precondición: la venta quedó sin movimientos de caja.');

        $saldo_justo_antes = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'];
        $maximo_antes = $this->max_id_movimiento_caja();

        $this->anular_venta($venta->id, ['compensar_caja' => 1])->assertStatus(200);

        // Hoy el compensatorio sale del pivote y no lleva sale_id: se detecta por el id máximo.
        $this->assertSame(
            $maximo_antes,
            $this->max_id_movimiento_caja(),
            'Se creó un egreso por una plata que nunca entró a la caja (se compensó por el pivote, no por el libro de caja).'
        );
        $this->assertEqualsWithDelta(
            $saldo_justo_antes,
            $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'],
            self::DELTA
        );
    }

    // ---------------------------------------------------------------------------------------------
    // CA6 — caja cerrada
    // ---------------------------------------------------------------------------------------------

    /**
     * CA6 (endpoint): con la caja cerrada anular se rechaza con 422 y mensaje claro, y no se toca
     * nada (la venta sigue viva y los movimientos quedan como estaban).
     *
     * @test
     */
    public function caja_cerrada_rechaza_sin_tocar_nada()
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000
        );

        $movimientos_antes = $this->movimientos_de_la_venta($venta->id)->pluck('id')->all();
        $stock_antes = DB::table('articles')->sum('stock');

        $this->cerrar_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $respuesta = $this->anular_venta($venta->id);

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('Caja Efectivo', (string) $respuesta->json('message'));
        $this->assertStringContainsString('Abrilas y volvé a anularla', (string) $respuesta->json('message'));
        $this->assertTrue((bool) $respuesta->json('error_caja_cerrada'), 'Falta la clave error_caja_cerrada = true.');

        $this->assertNull(DB::table('sales')->where('id', $venta->id)->value('deleted_at'), 'La venta se anuló igual.');
        $this->assertEquals($stock_antes, DB::table('articles')->sum('stock'));
        $this->assertSame($movimientos_antes, $this->movimientos_de_la_venta($venta->id)->pluck('id')->all());
    }

    /**
     * CA6 (asistente): con la caja cerrada la confirmación no anula y el mensaje trae el mismo texto.
     *
     * @test
     */
    public function caja_cerrada_por_el_asistente_rechaza_la_tarjeta()
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000
        );

        list($conversation, $assistant, $tarjeta_id) = $this->proponer_baja_de_venta($venta);

        $this->cerrar_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $antes = $this->max_id_movimiento_caja();
        $confirmacion = $this->confirmar($conversation, $assistant, $tarjeta_id);
        $this->registrar_movimientos_caja_nuevos($antes);

        $confirmacion->assertStatus(422);
        $this->assertStringContainsString(
            'Abrilas y volvé a anularla',
            json_encode($confirmacion->json(), JSON_UNESCAPED_UNICODE),
            'El rechazo del asistente tiene que traer el texto de la caja cerrada.'
        );
        $this->assertNull(DB::table('sales')->where('id', $venta->id)->value('deleted_at'), 'La venta se anuló igual.');
    }

    // ---------------------------------------------------------------------------------------------
    // CA7 — opt-out explícito (guarda de compatibilidad)
    // ---------------------------------------------------------------------------------------------

    /**
     * CA7 (GUARDA, verde ya hoy): `compensar_caja=0` no compensa y no exige la caja abierta (el
     * checkbox destildado de la pantalla). No debe ponerse rojo con la misión.
     *
     * @test
     */
    public function compensar_caja_cero_no_compensa_ni_exige_caja_abierta()
    {
        $venta_abierta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000
        );
        $venta_cerrada = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            2000
        );

        // Con la caja abierta: 200, sin compensatorio, el saldo conserva la venta.
        $saldo_con_las_dos = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'];

        $this->anular_venta($venta_abierta->id, ['compensar_caja' => 0])->assertStatus(200);

        $this->assertCount(0, $this->compensatorios_de_la_venta($venta_abierta->id));
        $this->assertEqualsWithDelta($saldo_con_las_dos, $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'], self::DELTA);

        // Con la caja cerrada: también 200 y tampoco compensa.
        $this->cerrar_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $this->anular_venta($venta_cerrada->id, ['compensar_caja' => 0])->assertStatus(200);

        $this->assertNotNull(DB::table('sales')->where('id', $venta_cerrada->id)->value('deleted_at'));
        $this->assertCount(0, $this->compensatorios_de_la_venta($venta_cerrada->id));
    }

    // ---------------------------------------------------------------------------------------------
    // CA8 — restaurar de la papelera
    // ---------------------------------------------------------------------------------------------

    /**
     * CA8 (a): anulada sin flag y restaurada, la plata vuelve a la caja con un ingreso atado a la
     * venta; anularla de nuevo la saca otra vez (2 compensatorios en total).
     *
     * @test
     */
    public function restaurar_reingresa_y_volver_a_anular_compensa_una_vez()
    {
        $saldo_previo_a_la_venta = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'];

        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000
        );
        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $saldo_con_la_venta = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'];

        $this->anular_venta($venta->id)->assertStatus(200);
        $this->assertCount(1, $this->compensatorios_de_la_venta($venta->id), 'Precondición: la primera anulación compensó.');

        // Restaurar de la papelera.
        $antes = $this->max_id_movimiento_caja();
        $this->putJson('api/papelera/restaurar/sale/' . $venta->id)->assertStatus(200);
        $this->registrar_movimientos_caja_nuevos($antes);

        $this->assertEqualsWithDelta(
            $saldo_con_la_venta,
            $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'],
            self::DELTA,
            'Restaurar la venta no devolvió la plata a la caja.'
        );

        $reingresos = MovimientoCaja::where('sale_id', $venta->id)
            ->where('concepto_movimiento_caja_id', MovimientoCaja::CONCEPTO_VENTA)
            ->where('id', '>', $antes)
            ->get();
        $this->assertCount(1, $reingresos, 'Tiene que haber 1 ingreso concepto 1 nuevo con el sale_id de la venta.');
        $this->assertEquals($caja->id, $reingresos->first()->caja_id);
        $this->assertEqualsWithDelta(1000, (float) $reingresos->first()->ingreso, self::DELTA);
        $this->assertSame('Restauración de venta N° ' . $venta->num, $reingresos->first()->notas);

        // Anularla de nuevo: vuelve al saldo previo a la venta y suma el segundo compensatorio.
        $this->anular_venta($venta->id)->assertStatus(200);

        $this->assertEqualsWithDelta(
            $saldo_previo_a_la_venta,
            $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'],
            self::DELTA,
            'La segunda anulación no dejó la caja como antes de la venta.'
        );
        $this->assertCount(2, $this->compensatorios_de_la_venta($venta->id), 'Tienen que ser 2 compensatorios en total (uno por anulación).');
    }

    /**
     * CA8 (b): anulada con `compensar_caja=0` (la plata quedó en la caja) y restaurada, no se
     * crea ningún movimiento: no hay nada que re-ingresar.
     *
     * @test
     */
    public function restaurar_sin_compensacion_previa_no_reingresa()
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000
        );

        $this->anular_venta($venta->id, ['compensar_caja' => 0])->assertStatus(200);

        $saldo = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'];
        $cantidad_antes = $this->movimientos_de_la_venta($venta->id)->count();

        $antes = $this->max_id_movimiento_caja();
        $this->putJson('api/papelera/restaurar/sale/' . $venta->id)->assertStatus(200);
        $this->registrar_movimientos_caja_nuevos($antes);

        $this->assertSame($cantidad_antes, $this->movimientos_de_la_venta($venta->id)->count(), 'Restaurar una venta anulada sin compensar no debe crear movimientos.');
        $this->assertEqualsWithDelta($saldo, $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'], self::DELTA);
    }

    /**
     * CA8 (c): anulada (compensa), caja cerrada, restaurar -> 422 y la venta sigue en la papelera.
     *
     * @test
     */
    public function restaurar_con_caja_cerrada_rechaza()
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000
        );

        $this->anular_venta($venta->id)->assertStatus(200);
        $this->assertCount(1, $this->compensatorios_de_la_venta($venta->id), 'Precondición: la anulación compensó.');

        $this->cerrar_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $antes = $this->max_id_movimiento_caja();
        $respuesta = $this->putJson('api/papelera/restaurar/sale/' . $venta->id);
        $this->registrar_movimientos_caja_nuevos($antes);

        $respuesta->assertStatus(422);
        $this->assertNotNull(
            Sale::withTrashed()->find($venta->id)->deleted_at,
            'La venta se restauró aunque la caja estaba cerrada.'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // CA9 — cuenta corriente sin cobro (guarda)
    // ---------------------------------------------------------------------------------------------

    /**
     * CA9 (GUARDA, verde ya hoy): una venta a cuenta corriente sin métodos de pago no mueve caja al
     * anularse, y su movimiento de cuenta corriente desaparece.
     *
     * @test
     */
    public function venta_a_cuenta_corriente_sin_cobro_no_mueve_caja()
    {
        $cliente = $this->resolver_cliente_por_nombre(TestingFerreteriaSeeder::CLIENTE_CC);

        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1500,
            [
                'client_id'                  => $cliente->id,
                'save_current_acount'        => 1,
                'omitir_en_cuenta_corriente' => 0,
                'selected_payment_methods'   => [],
            ]
        );

        $this->assertTrue(CurrentAcount::where('sale_id', $venta->id)->exists(), 'Precondición: la venta tiene su débito de cuenta corriente.');
        $this->assertCount(0, $this->movimientos_de_la_venta($venta->id), 'Precondición: sin cobro no hay movimientos de caja.');

        $maximo_antes = $this->max_id_movimiento_caja();

        $this->anular_venta($venta->id)->assertStatus(200);

        $this->assertSame($maximo_antes, $this->max_id_movimiento_caja(), 'Anular una venta sin cobro no debe crear movimientos de caja.');
        $this->assertFalse(CurrentAcount::where('sale_id', $venta->id)->exists(), 'El débito de cuenta corriente de la venta sigue existiendo.');
    }
}
