<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\TarjetaPrometidaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\ExpenseConcept;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215, REVISIÓN 1 (ronda 2) — las guardas de «lo dejé armado» (R6) y «corregí la tarjeta» (U8) pisaban respuestas correctas.
 *
 * Regla general: NINGUNA de las dos reemplaza el texto del modelo. Un solo reintento; si insiste, el texto queda y, si hay una tarjeta pendiente de
 * verdad, el sistema agrega al final «La tarjeta que está para confirmar dice: …» (armada desde la base: es cierta siempre); sin pendiente no agrega nada.
 *
 * Los casos del revisor: la tarjeta ya corregida en el turno anterior, la ya confirmada con el botón, el modo directo sin segunda tarjeta, «Actualicé el
 * recargo de la tarjeta de crédito…», el método de pago a tarjeta de débito, la tarjeta de memoria y el Excel de un pedido (con link o con una exportación ok).
 * La secuencia real de la conv 179 sigue reintentando (A8).
 *
 * @group chat-ia
 */
class A9_Tarjetas_ronda_2_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    const CORREGI = 'Corregí la tarjeta del aguinaldo con fecha sábado 12/12. Confirmá esa tarjeta nueva y queda registrado.';

    const LO_DEJE = 'Lo dejé armado para fijar el stock del 06391 en 0. Al confirmarlo, el artículo pasa a 0 en todas las sucursales.';

    /** @var int */
    protected $subcategoria_id;

    /** @var int */
    protected $efectivo_id;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        config(['services.deepseek.api_key' => 'clave-a9', 'services.deepseek.model' => 'm-a9', 'services.deepseek.model_agil' => 'f-a9', 'services.deepseek.model_profundo' => 'p-a9', 'services.deepseek.model_vision' => 'v-a9']);

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->subcategoria_id = (int) ExpenseConcept::create(['num' => (int) ExpenseConcept::where('user_id', $this->dueno->id)->max('num') + 1, 'name' => 'Aguinaldo A9', 'user_id' => $this->dueno->id])->id;

        $efectivo = CurrentAcountPaymentMethod::where('name', 'Efectivo')->whereNull('c_a_payment_method_type_id')->where('id', '!=', 1)->first() ?: CurrentAcountPaymentMethod::create(['name' => 'Efectivo']);
        $this->efectivo_id = (int) $efectivo->id;
    }

    protected function respuesta($stop, array $bloques)
    {
        return ['model' => 'x', 'stop_reason' => $stop, 'content' => $bloques, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    }

    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    protected function gasto_input($extra = [])
    {
        return array_merge([
            'subcategoria_id' => $this->subcategoria_id, 'subcategoria' => 'Aguinaldo A9', 'monto' => 2800000, 'fecha' => Carbon::today()->subDays(3)->format('Y-m-d'),
            'pagos' => [['metodo_de_pago_id' => $this->efectivo_id]],
        ], $extra);
    }

    protected function tool_use_gasto(array $extra = [])
    {
        return $this->respuesta('tool_use', [['type' => 'tool_use', 'id' => 'toolu_a9_' . uniqid(), 'name' => 'proponer_gasto', 'input' => $this->gasto_input($extra)]]);
    }

    protected function modelo(array $respuestas)
    {
        // Un test que cambia de guion a mitad de camino parte de un cliente HTTP limpio (el primer Http::fake que matchea gana).
        Http::swap(new \Tests\Fakes\HttpFactorySinSalida(app('events')));

        $s = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'se agotó (A9)']], 500));

        foreach ($respuestas as $r) {
            $s->push($r, 200);
        }

        Http::fake(['api.deepseek.com/*' => $s, '*' => Http::response(['error' => 'sin stub'], 500)]);
    }

    protected function bodies()
    {
        $b = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $b[] = json_decode($par[0]->body(), true);
            }
        }

        return $b;
    }

    protected function ultimo($body)
    {
        $u = $body['messages'][count($body['messages']) - 1];

        return is_string($u['content']) ? $u['content'] : json_encode($u['content'], JSON_UNESCAPED_UNICODE);
    }

    // ------------------------------------------------------------------ (a) nunca reemplaza el texto

    /** 🔴 (a) R6: si insiste y NO hay tarjeta pendiente, el texto queda tal cual y no se agrega nada. */
    public function test_r6_si_insiste_sin_pendiente_el_texto_queda_tal_cual()
    {
        $this->modelo([$this->end_turn(self::LO_DEJE), $this->end_turn(self::LO_DEJE)]);

        list($c, $a) = $this->vuelta('NECESITO PONERLO EN 0 DE NUEVO', null, null);

        $this->assertSame(self::LO_DEJE, (new AsistenteIaService())->responder($c, $a));
        $this->assertCount(2, $this->bodies());
    }

    // ------------------------------------------------------------------ (b) U8 dispara sólo si…

    // ------------------------------------------------------------------ (c) R6 no dispara

    public function frases_del_excel_del_pedido()
    {
        return [
            'confirmar con el proveedor' => ['El pedido a Bulonera ya te lo dejé armado en el Excel de abajo. Cuando lo confirmes con el proveedor, avisame y cargo la compra.'],
            'confirmalo con el cliente'  => ['Te lo dejé listo en la planilla. Confirmalo con el cliente antes de mandarlo.'],
        ];
    }

    /**
     * 🔴 (c) «Cuando lo confirmes con el proveedor»: confirmar se dirige a un tercero, no a una tarjeta.
     *
     * @dataProvider frases_del_excel_del_pedido
     */
    public function test_r6_no_toma_el_confirmar_con_un_tercero($texto)
    {
        $this->assertFalse(TarjetaPrometidaIaHelper::dice_que_lo_dejo_armado($texto), $texto);
    }

    /** 🔴 (c) Una exportación ok del turno o un link en el texto desarman R6: sin reintento ni texto agregado. */
    public function test_r6_no_dispara_con_una_exportacion_ok_ni_con_un_link()
    {
        \Illuminate\Support\Facades\DB::table('articles')->insert(['name' => 'zz-a9 ARTICULO', 'user_id' => $this->dueno->id, 'status' => 'active', 'stock' => 5, 'cost' => 10, 'created_at' => now(), 'updated_at' => now()]);

        $con_excel = 'El pedido te lo dejé armado en el Excel. Cuando lo confirmes, cargo la compra.';

        $this->modelo([$this->respuesta('tool_use', [['type' => 'tool_use', 'id' => 't9', 'name' => 'exportar_articulos_excel', 'input' => ['filtros' => []]]]), $this->end_turn($con_excel)]);

        list($c, $a) = $this->vuelta('armame el pedido en excel', null, null);

        (new AsistenteIaService())->responder($c, $a);

        $this->assertCount(2, $this->bodies(), 'La exportación y el texto: ningún reintento.');

        $con_link = 'Te lo dejé armado acá: https://ejemplo.test/pedido.xlsx. Cuando lo confirmes, cargo la compra.';

        $this->modelo([$this->end_turn($con_link)]);

        list($c, $a) = $this->vuelta('armame el pedido en excel otra vez', null, null);

        $this->assertSame($con_link, (new AsistenteIaService())->responder($c, $a));
        $this->assertCount(1, $this->bodies());
    }
}
