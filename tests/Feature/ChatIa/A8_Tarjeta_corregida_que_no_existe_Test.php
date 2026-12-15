<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\AccionesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\FormatoIaHelper;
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
 * Misión asistente-diario-20261215 (A8, U8; R17, alta, plata) — «corregí la tarjeta» sin haber armado ninguna, y lo que el modelo ve de un gasto confirmado.
 *
 * 🔴 EL CASO REAL (Ferre Total, 14/12/2026, conv 179, msgs 1163–1171). La tarjeta de un gasto de $2.800.000 (el aguinaldo, del 1163, con fecha de hoy) seguía
 * pendiente. Pablo pidió la fecha «SABADO 12/12» y el asistente contestó (1169) «Corregí la tarjeta del aguinaldo con fecha sábado 12/12… Confirmá esa
 * tarjeta nueva y queda registrado» SIN haber armado ninguna tarjeta. Pablo confirmó a las 09:53:49 la única que había, la vieja, y el 1171 afirmó «quedó
 * registrado con fecha sábado 12/12». El gasto N° 23 quedó con fecha 14/12. Dos defectos, que acá se fijan:
 *
 *  1. La guarda de la tarjeta prometida sólo miraba «dejé / armé la tarjeta»: «corregí / actualicé / cambié / modifiqué / rehíce la tarjeta» y «confirmá esa tarjeta
 *     nueva» pasaban. Y a diferencia de «lo dejé armado» (U5), que haya una tarjeta pendiente de antes NO lo disculpa: es justamente la vieja, con los datos
 *     anteriores. Un reintento para que arme la corregida con `reemplaza_a`; si tampoco la arma, un texto honesto que dice que la tarjeta a la vista sigue
 *     con los datos anteriores y que no la confirme todavía. No dispara si el turno creó o reemplazó una tarjeta, ni en preguntas ni en condicionales.
 *  2. La línea `[Tarjeta …]` del historial de un gasto CONFIRMADO tiene que decir con qué fecha y monto quedó (sólo lo ve el modelo: el texto que lee la persona no
 *     cambia), para que, si la persona pidió otra fecha, el asistente pueda notar la diferencia.
 *
 * Ningún test sale a la red: Http::fake en todos. PHP 7.4.
 *
 * @group chat-ia
 */
class A8_Tarjeta_corregida_que_no_existe_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** Lo que dijo el asistente en 1169, sin tarjeta. */
    const CORREGI_LA_TARJETA = 'Corregí la tarjeta del aguinaldo con fecha sábado 12/12. Confirmá esa tarjeta nueva y queda registrado.';

    /** @var AiMessageAction La tarjeta vieja del 1163, todavía pendiente. */
    protected $tarjeta_vieja;

    /** @var int La subcategoría del gasto. */
    protected $subcategoria_id;

    /** @var int El método Efectivo. */
    protected $efectivo_id;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-a8',
            'services.deepseek.model'          => 'deepseek-general-a8',
            'services.deepseek.model_agil'     => 'deepseek-flash-a8',
            'services.deepseek.model_profundo' => 'deepseek-pro-a8',
            'services.deepseek.model_vision'   => 'deepseek-vision-a8',
        ]);

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->subcategoria_id = (int) ExpenseConcept::create([
            'num' => (int) ExpenseConcept::where('user_id', $this->dueno->id)->max('num') + 1, 'name' => 'Aguinaldo A8', 'user_id' => $this->dueno->id,
        ])->id;

        $efectivo = CurrentAcountPaymentMethod::where('name', 'Efectivo')->whereNull('c_a_payment_method_type_id')->where('id', '!=', 1)->first()
            ?: CurrentAcountPaymentMethod::create(['name' => 'Efectivo']);

        $this->efectivo_id = (int) $efectivo->id;
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * @param  string  $stop_reason
     * @param  array  $bloques
     * @return array
     */
    protected function respuesta($stop_reason, array $bloques)
    {
        return ['model' => 'lo-que-diga-el-proveedor', 'stop_reason' => $stop_reason, 'content' => $bloques, 'usage' => ['input_tokens' => 11, 'output_tokens' => 7]];
    }

    /**
     * @param  string  $texto
     * @return array
     */
    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    /**
     * El `proponer_gasto` corregido: el aguinaldo con la fecha del sábado, reemplazando a la tarjeta vieja.
     *
     * @return array
     */
    protected function tarjeta_corregida()
    {
        return $this->respuesta('tool_use', [[
            'type' => 'tool_use', 'id' => 'toolu_a8_' . uniqid(), 'name' => 'proponer_gasto',
            'input' => [
                'subcategoria_id' => $this->subcategoria_id, 'subcategoria' => 'Aguinaldo A8', 'monto' => 2800000, 'fecha' => Carbon::today()->subDays(3)->format('Y-m-d'),
                'pagos' => [['metodo_de_pago_id' => $this->efectivo_id]], 'reemplaza_a' => (int) $this->tarjeta_vieja->id,
            ],
        ]]);
    }

    /**
     * El modelo contesta, en orden, lo indicado; al agotarse, un 500 (una llamada de más queda grabada y cuenta).
     *
     * @param  array  $respuestas
     * @return void
     */
    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'se agotó la secuencia (A8)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake(['api.deepseek.com/*' => $secuencia, '*' => Http::response(['error' => 'host sin stub'], 500)]);
    }

    /**
     * @return array<int, array>
     */
    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        return $bodies;
    }

    /**
     * @param  array  $body
     * @return string
     */
    protected function ultimo_turno_como_texto(array $body)
    {
        $ultimo = $body['messages'][count($body['messages']) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $textos = [];

        foreach ($ultimo['content'] as $bloque) {
            if (($bloque['type'] ?? '') === 'text') {
                $textos[] = $bloque['text'];
            }
        }

        return implode("\n", $textos);
    }

    /**
     * La secuencia 1163 → 1169: el pedido del aguinaldo con su tarjeta pendiente (fecha de hoy), y el pedido de la fecha del sábado con el assistant pendiente.
     *
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function escena_del_aguinaldo()
    {
        list($conversation, $primero) = $this->vuelta('Registrame el aguinaldo de 2.800.000, lo pagué en efectivo', null, null);

        $r = HerramientasDeCarga::ejecutar('proponer_gasto', [
            'subcategoria_id' => $this->subcategoria_id, 'subcategoria' => 'Aguinaldo A8', 'monto' => 2800000,
            'pagos' => [['metodo_de_pago_id' => $this->efectivo_id]],
        ], $conversation, $primero);

        $cuerpo = json_decode($r['content'], true);

        $this->assertTrue(!empty($cuerpo['ok']), $r['content']);

        $this->tarjeta_vieja = AiMessageAction::find($cuerpo['tarjeta_id']);

        $primero->contenido = 'Te dejé la tarjeta del aguinaldo para confirmar.';
        $primero->estado    = 'listo';
        $primero->save();

        return $this->vuelta('SABADO 12/12', $conversation, null);
    }

    /**
     * @param  AiMessage  $assistant
     * @return int
     */
    protected function tarjetas_de($assistant)
    {
        return AiMessageAction::where('ai_message_id', $assistant->id)->count();
    }

    // ---------------------------------------------------------------------
    // 1. La tarjeta corregida que no existe
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array<int, mixed>>
     */
    public function textos_de_correccion()
    {
        return [
            // Afirman una tarjeta corregida o nueva.
            'el de 1169'                 => [self::CORREGI_LA_TARJETA, true],
            'sólo la segunda oración'    => ['Confirmá esa tarjeta nueva y queda registrado.', true],
            'actualicé'                  => ['Actualicé la tarjeta con el nuevo monto.', true],
            'cambié la fecha'            => ['Cambié la fecha de la tarjeta al sábado.', true],
            'modifiqué'                  => ['Modifiqué la tarjeta del aguinaldo.', true],
            'rehíce'                     => ['Rehíce la tarjeta con la otra caja.', true],
            // No la afirman: preguntas, condicionales, ofrecimientos, negaciones u otras formas.
            'pregunta (corrija)'         => ['¿Querés que corrija la tarjeta?', false],
            'condicional (si cambié)'    => ['Si cambié la tarjeta, avisame y la rehago.', false],
            'ofrecimiento'               => ['Si querés, corrijo la tarjeta con la fecha del sábado.', false],
            'cuando'                     => ['Cuando cambie la tarjeta te aviso.', false],
            'negación'                   => ['No corregí la tarjeta todavía: decime la fecha exacta.', false],
            'otra afirmación (dejé)'     => ['Te dejé la tarjeta para confirmar.', false],
            'sin tarjeta'                => ['Corregí el monto del gasto en el Excel.', false],
        ];
    }

    /**
     * El detector, oración por oración: «corregí / actualicé / cambié / modifiqué / rehíce la tarjeta» y «confirmá esa tarjeta nueva».
     *
     * @dataProvider textos_de_correccion
     * @test
     */
    public function el_detector_de_la_tarjeta_corregida($texto, $esperado)
    {
        $this->assertSame($esperado, TarjetaPrometidaIaHelper::afirma_una_tarjeta_corregida($texto), $texto);
    }

    /**
     * 🔴 La secuencia 1163 → 1171: con la tarjeta vieja todavía pendiente, el texto dice «corregí la tarjeta…» sin llamar a ninguna herramienta. Eso NO lo
     * disculpa la tarjeta pendiente: reintenta con la nota que pide armar la corregida con `reemplaza_a`; el reintento la arma y la vieja queda reemplazada.
     *
     * @test
     */
    public function la_tarjeta_corregida_prometida_sin_armarla_reintenta_aunque_haya_una_pendiente()
    {
        list($conversation, $assistant) = $this->escena_del_aguinaldo();

        $this->el_modelo_contesta([
            $this->end_turn(self::CORREGI_LA_TARJETA),
            $this->tarjeta_corregida(),
            $this->end_turn('Ahora sí: dejé la tarjeta corregida con fecha sábado. Confirmala y queda registrado.'),
        ]);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(3, $bodies, 'El texto sin tarjeta, el reintento con la herramienta y el texto final.');
        $this->assertSame('Ahora sí: dejé la tarjeta corregida con fecha sábado. Confirmala y queda registrado.', $texto);
        $this->assertSame(1, $this->tarjetas_de($assistant), 'El reintento armó la tarjeta corregida.');
        $this->assertSame(AiMessageAction::ESTADO_REEMPLAZADA, AiMessageAction::find($this->tarjeta_vieja->id)->estado, 'La vieja quedó reemplazada: no se puede confirmar por error.');

        $nota = $this->ultimo_turno_como_texto($bodies[1]);

        $this->assertStringContainsString('NO se creó', $nota);
        $this->assertStringContainsString('reemplaza_a', $nota);
        $this->assertStringContainsString('datos anteriores', $nota, 'Dice que la tarjeta que está a la vista sigue con los datos anteriores.');
    }

    /**
     * 🔴 Si el reintento tampoco arma la tarjeta, la persona NO lee «corregí la tarjeta»: lee el texto honesto, que dice que la tarjeta a la vista sigue con los
     * datos anteriores y que no la confirme todavía. La vieja sigue pendiente.
     *
     * @test
     */
    public function si_el_reintento_tampoco_la_arma_el_texto_queda_con_la_linea_de_la_pendiente()
    {
        list($conversation, $assistant) = $this->escena_del_aguinaldo();

        $this->el_modelo_contesta([$this->end_turn(self::CORREGI_LA_TARJETA), $this->end_turn(self::CORREGI_LA_TARJETA)]);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados());
        // Revisión 1: nunca se reemplaza el texto del modelo; se le agrega una línea objetiva con la tarjeta que está para confirmar.
        $this->assertStringStartsWith(self::CORREGI_LA_TARJETA, $texto);
        $this->assertStringContainsString('La tarjeta que está para confirmar dice: ', $texto);
        $this->assertSame(0, $this->tarjetas_de($assistant));
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($this->tarjeta_vieja->id)->estado);
    }

    /**
     * 🔴 Lo que NO dispara: si el turno SÍ reemplazó la tarjeta (llamó a `proponer_gasto` con `reemplaza_a`), el texto se deja y no hay reintento.
     *
     * @test
     */
    public function el_turno_que_si_reemplazo_la_tarjeta_no_reintenta()
    {
        list($conversation, $assistant) = $this->escena_del_aguinaldo();

        $this->el_modelo_contesta([$this->tarjeta_corregida(), $this->end_turn(self::CORREGI_LA_TARJETA)]);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La herramienta y el texto: ningún reintento.');
        $this->assertSame(self::CORREGI_LA_TARJETA, $texto);
        $this->assertSame(1, $this->tarjetas_de($assistant));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function textos_que_no_reintentan()
    {
        return [
            'pregunta'     => ['¿Querés que corrija la tarjeta?'],
            'condicional'  => ['Si cambié la tarjeta, avisame y la rehago.'],
            'ofrecimiento' => ['Si querés, corrijo la tarjeta con la fecha del sábado.'],
        ];
    }

    /**
     * 🔴 Lo que NO dispara: una pregunta, un condicional o un ofrecimiento no afirman una tarjeta corregida: una sola llamada.
     *
     * @dataProvider textos_que_no_reintentan
     * @test
     */
    public function las_preguntas_y_los_condicionales_no_reintentan($texto)
    {
        list($conversation, $assistant) = $this->escena_del_aguinaldo();

        $this->el_modelo_contesta([$this->end_turn($texto)]);

        $this->assertSame($texto, (new AsistenteIaService())->responder($conversation, $assistant));

        $this->assertCount(1, $this->bodies_enviados());
    }

    // ---------------------------------------------------------------------
    // 2. Lo que el modelo ve de un gasto confirmado
    // ---------------------------------------------------------------------

    /**
     * Una tarjeta de gasto ya confirmada, como la deja el ejecutor: datos con la fecha y el monto, y el resultado con el texto y la fecha en la ruta.
     *
     * @param  string  $estado
     * @param  string  $tipo
     * @return AiMessageAction
     */
    protected function tarjeta_de_gasto($estado, $tipo = AiMessageAction::TIPO_GASTO)
    {
        list($conversation, $assistant) = $this->vuelta('Registrame el aguinaldo');

        return AiMessageAction::create([
            'ai_conversation_id' => $conversation->id, 'ai_message_id' => $assistant->id, 'user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id,
            'tipo' => $tipo, 'clave' => 'gasto:a8-' . uniqid(), 'estado' => $estado,
            'datos' => ['fecha' => '2026-12-14', 'amount' => 2800000, 'moneda_id' => 1],
            'presentacion' => ['titulo' => 'Gasto', 'renglones' => [['etiqueta' => 'Monto', 'valor' => '$ 2.800.000'], ['etiqueta' => 'Fecha', 'valor' => 'lunes 14/12/2026']], 'aviso' => null],
            'resultado' => $estado === AiMessageAction::ESTADO_CONFIRMADA ? ['texto' => 'Gasto N° 23 registrado', 'ruta' => ['name' => 'expense', 'fecha' => '2026-12-14']] : null,
        ])->fresh();
    }

    /**
     * 🔴 La línea `[Tarjeta …]` de un gasto CONFIRMADO dice con qué fecha y monto quedó (lo que ejecutó el sistema), sin tocar el texto del resultado que ve
     * la persona.
     *
     * @test
     */
    public function la_linea_de_un_gasto_confirmado_dice_la_fecha_y_el_monto_con_los_que_quedo()
    {
        $linea = AccionesIaHelper::linea_de_historial($this->tarjeta_de_gasto(AiMessageAction::ESTADO_CONFIRMADA));

        $this->assertStringContainsString('estado: confirmada (Gasto N° 23 registrado)', $linea, 'El resultado visible no cambia.');
        $this->assertStringContainsString('quedó registrado con fecha ' . FormatoIaHelper::fecha_con_dia(Carbon::create(2026, 12, 14)), $linea);
        $this->assertStringContainsString('monto ' . FormatoIaHelper::monto(2800000, 1), $linea);
    }

    /**
     * La línea de un gasto que todavía NO se confirmó no dice «quedó registrado»; la de una confirmación de otro tipo tampoco.
     *
     * @test
     */
    public function la_linea_de_lo_que_no_es_un_gasto_confirmado_no_cambia()
    {
        $pendiente = AccionesIaHelper::linea_de_historial($this->tarjeta_de_gasto(AiMessageAction::ESTADO_PROPUESTA));

        $this->assertStringNotContainsString('quedó registrado con fecha', $pendiente);

        $de_otro_tipo = AccionesIaHelper::linea_de_historial($this->tarjeta_de_gasto(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::TIPO_PAGO));

        $this->assertStringNotContainsString('quedó registrado con fecha', $de_otro_tipo);
    }
}
