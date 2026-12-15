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

    /** La conversación con el aguinaldo propuesto (pendiente) y el pedido de la fecha. Devuelve [conv, assistant, tarjeta vieja]. */
    protected function escena()
    {
        list($c, $p) = $this->vuelta('Registrame el aguinaldo de 2.800.000, lo pagué en efectivo', null, null);

        $r = json_decode(HerramientasDeCarga::ejecutar('proponer_gasto', $this->gasto_input(['fecha' => Carbon::today()->format('Y-m-d')]), $c, $p)['content'], true);

        $vieja = AiMessageAction::find($r['tarjeta_id']);

        $p->contenido = 'Te dejé la tarjeta del aguinaldo para confirmar.';
        $p->estado = 'listo';
        $p->save();

        list($c, $a) = $this->vuelta('SABADO 12/12', $c, null);

        return [$c, $a, $vieja];
    }

    // ------------------------------------------------------------------ (a) nunca reemplaza el texto

    /** 🔴 (a) U8: si el reintento insiste, el texto del modelo queda y se le agrega la línea objetiva de la tarjeta pendiente. */
    public function test_u8_si_insiste_el_texto_queda_con_la_linea_de_la_pendiente()
    {
        list($c, $a, $vieja) = $this->escena();
        $this->modelo([$this->end_turn(self::CORREGI), $this->end_turn(self::CORREGI)]);

        $texto = (new AsistenteIaService())->responder($c, $a);

        $this->assertCount(2, $this->bodies());
        $this->assertStringStartsWith(self::CORREGI, $texto, 'El texto del modelo queda.');
        $this->assertStringContainsString('La tarjeta que está para confirmar dice: ', $texto);
        $this->assertStringContainsString('Aguinaldo A9', $texto, 'El resumen sale de la acción pendiente.');
        $this->assertStringNotContainsString('No pude armar', $texto);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($vieja->id)->estado);
    }

    /** 🔴 (a) R6: si insiste y NO hay tarjeta pendiente, el texto queda tal cual y no se agrega nada. */
    public function test_r6_si_insiste_sin_pendiente_el_texto_queda_tal_cual()
    {
        $this->modelo([$this->end_turn(self::LO_DEJE), $this->end_turn(self::LO_DEJE)]);

        list($c, $a) = $this->vuelta('NECESITO PONERLO EN 0 DE NUEVO', null, null);

        $this->assertSame(self::LO_DEJE, (new AsistenteIaService())->responder($c, $a));
        $this->assertCount(2, $this->bodies());
    }

    // ------------------------------------------------------------------ (b) U8 dispara sólo si…

    public function frases_que_no_corrigen_la_tarjeta_del_asistente()
    {
        return [
            'recargo de tarjeta de crédito'  => ['Actualicé el recargo de la tarjeta de crédito al 15%. Confirmalo cuando quieras.'],
            'método de pago a débito'        => ['Cambié el método de pago de la venta 3102 a tarjeta de débito. Confirmala cuando puedas.'],
            'tarjeta de memoria'             => ['Actualicé el precio de la tarjeta de memoria 32GB a $12.000. Confirmá el cambio.'],
            'la lista Tarjeta'               => ['Ayer cambié 3 precios y la lista Tarjeta. Confirmame si está bien.'],
            'sin pedir confirmar'            => ['Corregí la tarjeta del aguinaldo con fecha sábado 12/12.'],
            'el verbo no toca la tarjeta'    => ['Cambié la fecha del gasto. Confirmá esa tarjeta nueva.'],
        ];
    }

    /**
     * 🔴 (b) El detector nuevo: el verbo toca directo la tarjeta del asistente («la/esa/esta/tu tarjeta», sin los medios de pago) Y el texto pide confirmarla.
     *
     * @dataProvider frases_que_no_corrigen_la_tarjeta_del_asistente
     */
    public function test_el_detector_no_toma_los_medios_de_pago_ni_las_frases_sin_pedir_confirmar($texto)
    {
        $this->assertFalse(TarjetaPrometidaIaHelper::corrige_la_tarjeta_y_pide_confirmarla($texto), $texto);
    }

    public function test_el_detector_toma_la_frase_real_de_1169()
    {
        $this->assertTrue(TarjetaPrometidaIaHelper::corrige_la_tarjeta_y_pide_confirmarla(self::CORREGI));
        $this->assertTrue(TarjetaPrometidaIaHelper::corrige_la_tarjeta_y_pide_confirmarla('Rehíce tu tarjeta con la otra caja, confirmala y listo.'));
    }

    /** 🔴 (b/d) La tarjeta ya se corrigió en el turno ANTERIOR (la pendiente es un reemplazo): «ya corregí la tarjeta» es cierto y no dispara. */
    public function test_la_pendiente_que_ya_es_un_reemplazo_no_dispara()
    {
        list($c, $a, $vieja) = $this->escena();

        HerramientasDeCarga::ejecutar('proponer_gasto', $this->gasto_input(['reemplaza_a' => (int) $vieja->id]), $c, $a);

        $a->contenido = 'Dejé la tarjeta corregida con fecha sábado.';
        $a->estado = 'listo';
        $a->save();

        list($c, $a2) = $this->vuelta('¿le pusiste la fecha del sábado?', $c, null);

        $x = 'Sí, ya corregí la tarjeta: tiene fecha sábado 12/12. Confirmala cuando quieras.';

        $this->modelo([$this->end_turn($x)]);

        $this->assertSame($x, (new AsistenteIaService())->responder($c, $a2));
        $this->assertCount(1, $this->bodies(), 'Sin reintento.');
    }

    /** 🔴 (b/d) La tarjeta ya se confirmó con el botón: no hay pendiente y no dispara. */
    public function test_la_tarjeta_ya_confirmada_con_el_boton_no_dispara()
    {
        list($c, $a, $vieja) = $this->escena();

        AiMessageAction::where('id', $vieja->id)->update(['estado' => 'confirmada']);

        $x = 'Corregí la tarjeta ayer y ya la confirmaste vos con el botón. Confirmala de nuevo si querés otra.';

        $this->modelo([$this->end_turn($x)]);

        $this->assertSame($x, (new AsistenteIaService())->responder($c, $a));
        $this->assertCount(1, $this->bodies());
    }

    /** 🔴 (b/d) Modo directo: el gasto se registró en el acto, no hay segunda tarjeta ni pendiente: no dispara. */
    public function test_modo_directo_sin_segunda_tarjeta_no_dispara()
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'directo']);
        $this->dueno = User::find($this->dueno->id);

        list($c, $p) = $this->vuelta('Registrame el aguinaldo de 2.800.000 del sábado en efectivo', null, null);
        HerramientasDeCarga::ejecutar('proponer_gasto', $this->gasto_input(), $c, $p);
        $p->contenido = 'Registré el aguinaldo con fecha sábado.';
        $p->estado = 'listo';
        $p->save();

        list($c, $a) = $this->vuelta('¿le pusiste la fecha del sábado?', $c, null);

        $x = 'Sí, corregí la tarjeta con la fecha del sábado 12/12. Confirmala en Gastos si querés revisarla.';

        $this->modelo([$this->end_turn($x)]);

        $this->assertSame($x, (new AsistenteIaService())->responder($c, $a));
        $this->assertCount(1, $this->bodies());
    }

    /** 🔴 (b) La nota del reintento no ordena «AHORA»: dice qué tarjeta hay pendiente, con sus datos, y que la rearme con reemplaza_a si no coinciden. */
    public function test_la_nota_dice_la_pendiente_y_sus_datos()
    {
        list($c, $a, $vieja) = $this->escena();
        $this->modelo([$this->end_turn(self::CORREGI), $this->end_turn('No la pude armar.')]);

        (new AsistenteIaService())->responder($c, $a);

        $nota = $this->ultimo($this->bodies()[1]);

        $this->assertStringContainsString('Aguinaldo A9', $nota);
        $this->assertStringContainsString('#' . $vieja->id, $nota);
        $this->assertStringContainsString('reemplaza_a', $nota);
        $this->assertStringNotContainsString('AHORA', $nota);
    }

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
