<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261208, unidad U271 (I7 + I8 + I9 + I10, media) — conocimiento y reglas de cuenta corriente y de
 * consultas, en el prompt del asistente.
 *
 * 🔴 LOS CASOS REALES (San Blas, 07/12):
 *  - I7: la persona preguntó qué hace «Chequear saldos» (botón de la cuenta corriente) y el asistente no lo sabía: el prompt no lo menciona.
 *  - I8: «actualizá la deuda de este cliente al costo de hoy». Existe por venta («Actualizar precios» en el detalle de la venta), no por
 *    cuenta; el asistente lo confundió con el dólar o con una masiva de artículos.
 *  - I9: «¿ventas de hoy?» → el asistente preguntó «¿el total o las fiadas?», y «¿quién vendió cemento?» → «¿quién cargó o a qué
 *    clientes?». Las dos tienen una respuesta por defecto.
 *  - I10: el dato estaba a una consulta de distancia («¿quién cargó ese movimiento?») y el asistente preguntó «¿querés que lo busque?».
 *
 * Lo que se fija es el texto que le llega al modelo (el system prompt), con las frases del PLAN (CA13 y CA14).
 *
 * Nada sale a la red. IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U271_Cuenta_corriente_y_repreguntas_Test extends EmpresaTestCase
{
    /** @var User El dueño autenticado del fixture. */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba-u271',
            'broadcasting.default'       => 'null',
        ]);

        $this->dueno = auth()->user();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');
    }

    // ---------------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------------

    /**
     * El system prompt completo que ve el modelo en un turno del dueño con acciones habilitadas.
     *
     * @return string
     */
    protected function prompt_del_dueno()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿Qué hace Chequear saldos?', 'estado' => 'listo']);

        return (new AsistenteIaService())->build_system_prompt($conversation, $this->dueno, true, false, false);
    }

    /**
     * Afirma que el prompt contiene la frase, sin volcar el prompt entero si falla.
     *
     * @param  string  $frase
     * @param  string  $prompt
     * @param  string  $motivo
     * @return void
     */
    protected function assertEnElPrompt($frase, $prompt, $motivo)
    {
        $this->assertTrue(strpos($prompt, $frase) !== false, $motivo . ' — No figura en el system: «' . $frase . '»');
    }

    // ---------------------------------------------------------------------
    // CA13 y CA14
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA13 (I7, I8): el prompt explica qué hace «Chequear saldos» (recalcula el saldo en orden y vuelve a imputar los pagos) y cómo se
     * actualiza una venta fiada al precio de hoy (venta por venta, con «Actualizar precios»), y NO ofrece hacerlo desde el chat.
     *
     * @test
     */
    public function test_chequear_saldos_y_actualizar_precios()
    {
        $prompt = $this->prompt_del_dueno();

        $this->assertEnElPrompt('Chequear saldos', $prompt, 'I7: qué hace el botón de la cuenta corriente.');
        $this->assertEnElPrompt('vuelve a imputar los pagos', $prompt, 'I7: recalcula saldos y rehace la imputación de pagos.');

        $this->assertEnElPrompt('Actualizar precios', $prompt, 'I8: el botón del detalle de la venta.');
        $this->assertEnElPrompt('venta por venta', $prompt, 'I8: no hay una acción de toda la cuenta junta.');
        $this->assertEnElPrompt('Desde el chat no lo hacés', $prompt, 'I8: no se ofrece hacerlo desde el chat (explicar dónde y ofrecer listar las ventas impagas).');
    }

    /**
     * 🔴 CA14 (I9, I10): el prompt dice qué contestar ante «ventas de hoy» (el total del día con lo fiado aparte, sin preguntar), que
     * «quién vendió X» es quién cargó (`cargadas_por`) y que si el dato está a una consulta de distancia se consulta sin pedir permiso.
     *
     * @test
     */
    public function test_ventas_de_hoy_quien_vendio_y_consultar_sin_pedir_permiso()
    {
        $prompt = $this->prompt_del_dueno();

        $this->assertEnElPrompt('no preguntes si total o fiadas', $prompt, 'I9: «ventas de hoy» es el total del día con lo fiado aparte.');
        $this->assertEnElPrompt('cargadas_por', $prompt, 'I9: «quién vendió X» es quién cargó (el dato de consultar_quien_compro_un_articulo).');
        $this->assertEnElPrompt('sin preguntar «¿querés que lo busque?»', $prompt, 'I10: si el dato está a una consulta de distancia, se consulta.');
    }
}
