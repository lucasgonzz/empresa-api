<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Models\AiConversation;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261213-b (P2) — un cero de la cuenta corriente en un período no se lee como «no tiene movimientos».
 *
 * 🔴 EL CASO REAL (San Cayetano, conversación 80, mensajes 185-188): «movimientos de cuenta corriente de este cliente del mes de
 * diciembre nomás». El asistente contestó que no tenía ninguno y el cliente tenía movimientos de diciembre. El sistema no se
 * equivocó en el conteo: lo que llegó fue un rango de otro año, o la cuenta en dólares, o un tipo (sólo pagos), y la respuesta
 * decía «0» sin ninguna pista de que el cliente SÍ tenía movimientos. Y hay un bug de la misma familia: «01/12/2026» se leía como
 * 12 de enero (m/d/Y de strtotime) y «31/12/2026» como «sin techo».
 *
 * Lo que fija este archivo:
 *  - CA15: con 0 movimientos en el rango pedido (año equivocado), la respuesta trae `contraste` con la fecha del último
 *    movimiento del cliente y la nota que manda revisar año, tipo y cuenta antes de decir que no tiene;
 *  - CA16: con la cuenta en dólares (sin movimientos) en el rango correcto, `contraste.en_el_rango_sin_filtros` cuenta los
 *    movimientos de las otras cuentas;
 *  - CA17: las fechas dichas día/mes/año («01/12/2026», «31/12/2026») valen como las escribe una persona argentina; con
 *    movimientos no hay `contraste`.
 *
 * Los datos se siembran por DB::table (sin observers) dentro de la transacción del test. Nada sale a la red. PHP 7.4.
 *
 * @group chat-ia
 * @group asistente-diario-20261213-b
 */
class P2_Cuenta_corriente_por_periodo_Test extends EmpresaTestCase
{
    /** @var \App\Models\User El dueño del fixture. */
    protected $dueno;

    /** @var int */
    protected $cliente_id;

    /** @var int La cuenta en pesos. */
    protected $cuenta_pesos_id;

    /** @var int La cuenta en dólares, sin movimientos. */
    protected $cuenta_dolares_id;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-deepseek-de-prueba-p2']);

        $this->dueno = User::find(500);

        $this->cliente_id = DB::table('clients')->insertGetId([
            'name'       => 'GERARDO FLORES P2',
            'user_id'    => $this->dueno->id,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        $this->cuenta_pesos_id   = $this->cuenta($this->cliente_id, 1);
        $this->cuenta_dolares_id = $this->cuenta($this->cliente_id, 2);

        // Dos ventas a cuenta corriente en pesos (diciembre 2026) y un pago anterior (noviembre 2026).
        $this->movimiento($this->cuenta_pesos_id, '2026-12-01 10:00:00', 'debe', 1000);
        $this->movimiento($this->cuenta_pesos_id, '2026-12-10 11:30:00', 'debe', 2500);
        $this->movimiento($this->cuenta_pesos_id, '2026-11-06 09:15:00', 'haber', 400);
    }

    /**
     * Una cuenta corriente del cliente.
     *
     * @param  int  $cliente_id
     * @param  int  $moneda_id  1 = pesos, 2 = dólares.
     * @return int
     */
    protected function cuenta($cliente_id, $moneda_id)
    {
        return DB::table('credit_accounts')->insertGetId([
            'model_name' => 'client',
            'model_id'   => $cliente_id,
            'moneda_id'  => $moneda_id,
            'user_id'    => $this->dueno->id,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * Un movimiento de la cuenta corriente del cliente.
     *
     * @param  int  $cuenta_id
     * @param  string  $cuando  Y-m-d H:i:s
     * @param  string  $lado  debe | haber
     * @param  float  $importe
     * @return int
     */
    protected function movimiento($cuenta_id, $cuando, $lado, $importe)
    {
        return DB::table('current_acounts')->insertGetId([
            'status'            => $lado === 'debe' ? 'sin_pagar' : 'pago_from_client',
            'detalle'           => $lado === 'debe' ? 'Venta P2' : 'Pago P2',
            'credit_account_id' => $cuenta_id,
            'client_id'         => $this->cliente_id,
            'user_id'           => $this->dueno->id,
            'moneda_id'         => 1,
            $lado               => $importe,
            'created_at'        => $cuando,
            'updated_at'        => $cuando,
        ]);
    }

    /**
     * La consulta por la tool real del asistente (es como la llama el loop).
     *
     * @param  array  $input
     * @return array
     */
    protected function por_la_tool(array $input)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([
            ['type' => 'tool_use', 'id' => 'toolu_p2', 'name' => 'consultar_movimientos_de_cuenta_corriente', 'input' => array_merge(['client_id' => $this->cliente_id], $input)],
        ], $conversation);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * CA15 — Año equivocado (diciembre de 2025): 0 movimientos, pero la respuesta dice cuál fue el último y manda revisar.
     *
     * @test
     */
    public function ca15_el_cero_de_otro_anio_trae_el_ultimo_movimiento_del_cliente()
    {
        $respuesta = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle($this->dueno->id, $this->cliente_id, 'todos', '2025-12-01', '2025-12-31');

        $this->assertSame(0, $respuesta['movimientos_encontrados']);
        $this->assertArrayHasKey('contraste', $respuesta, 'Un cero con filtros tiene que traer el contraste.');
        $this->assertSame('10/12/2026', $respuesta['contraste']['ultimo_movimiento']);
        $this->assertStringContainsString('antes de decir que no tiene movimientos', $respuesta['contraste']['nota']);
    }

    /**
     * CA15 — Lo mismo por el handler de la tool, que es lo que lee el modelo.
     *
     * @test
     */
    public function ca15_por_la_tool_el_contraste_llega_al_modelo()
    {
        $respuesta = $this->por_la_tool(['desde' => '2025-12-01', 'hasta' => '2025-12-31']);

        $this->assertSame(0, $respuesta['movimientos_encontrados']);
        $this->assertArrayHasKey('contraste', $respuesta);
        $this->assertSame('10/12/2026', $respuesta['contraste']['ultimo_movimiento']);
        $this->assertStringContainsString('antes de decir que no tiene movimientos', $respuesta['contraste']['nota']);
    }

    /**
     * CA16 — La cuenta en dólares (sin movimientos) con el rango de diciembre de 2026: 0, y el contraste cuenta los 2 que hay en
     * otra cuenta en ese mismo rango.
     *
     * @test
     */
    public function ca16_la_cuenta_equivocada_cuenta_lo_que_hay_en_el_rango_sin_filtros()
    {
        $respuesta = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle(
            $this->dueno->id, $this->cliente_id, 'todos', '2026-12-01', '2026-12-31', 'mas_nuevos', 1, 0, $this->cuenta_dolares_id
        );

        $this->assertSame(0, $respuesta['movimientos_encontrados']);
        $this->assertArrayHasKey('contraste', $respuesta);
        $this->assertSame(2, $respuesta['contraste']['en_el_rango_sin_filtros']);
    }

    /**
     * CA17 — «01/12/2026» a «31/12/2026» (día/mes/año): las 2 ventas de diciembre y nada más. Hoy «01/12» se lee 12 de enero y
     * «31/12/2026» no se entiende (sin techo): trae 3.
     *
     * @test
     */
    public function ca17_las_fechas_dia_mes_anio_valen_como_las_escribe_una_persona()
    {
        $respuesta = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle($this->dueno->id, $this->cliente_id, 'todos', '01/12/2026', '31/12/2026');

        $this->assertSame(2, $respuesta['movimientos_encontrados'], 'Sólo las dos ventas de diciembre.');
        $this->assertSame('2026-12-01', $respuesta['filtro']['desde']);
        $this->assertSame('2026-12-31', $respuesta['filtro']['hasta']);
        $this->assertArrayNotHasKey('contraste', $respuesta, 'Con movimientos no hay contraste.');
    }

    /**
     * CA17 (guarda) — El rango de diciembre de 2026 en formato ISO, sin otros filtros: los mismos 2 movimientos y sin contraste.
     *
     * @test
     */
    public function ca17_el_rango_iso_de_diciembre_sin_filtros_trae_los_dos_y_no_lleva_contraste()
    {
        $respuesta = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle($this->dueno->id, $this->cliente_id, 'todos', '2026-12-01', '2026-12-31');

        $this->assertSame(2, $respuesta['movimientos_encontrados']);
        $this->assertArrayNotHasKey('contraste', $respuesta);
    }
}
