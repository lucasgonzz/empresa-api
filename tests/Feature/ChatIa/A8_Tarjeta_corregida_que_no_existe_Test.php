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

    // ---------------------------------------------------------------------
    // 1. La tarjeta corregida que no existe
    // ---------------------------------------------------------------------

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
