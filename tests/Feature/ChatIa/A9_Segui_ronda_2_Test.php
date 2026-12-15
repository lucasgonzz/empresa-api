<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivoPrometidoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TextoFinalIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215, REVISIÓN 1 (ronda 2) — U2.
 *
 *  1. El reintento por una llamada cortada NO apaga la llamada de cierre: si vuelve a cortarse o termina sin texto, el turno cierra como en develop y no
 *     pierde el link de un archivo ya creado.
 *  2. La invitación escrita por el modelo se saca sólo con el criterio del recorte (menos de 600 caracteres visibles).
 *  3. La nota del reintento depende de la herramienta cortada: una de archivo o lectura → las herramientas del servidor; una carga (proponer_*) → rehacer la
 *     misma carga más corta; y el reintento de una carga tiene más tope de salida.
 *  4. `archivo_prometido`: el objeto va pegado al verbo y no sigue «que», «de la factura» ni «pdf»; cualquier link desarma la guarda.
 *
 * @group chat-ia
 */
class A9_Segui_ronda_2_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);

        config(['services.deepseek.api_key' => 'clave-a9s', 'services.deepseek.model' => 'm', 'services.deepseek.model_agil' => 'f', 'services.deepseek.model_profundo' => 'p', 'services.deepseek.model_vision' => 'v']);

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
    }

    protected function respuesta($stop, array $bloques)
    {
        return ['model' => 'x', 'stop_reason' => $stop, 'content' => $bloques, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    }

    protected function end_turn($t)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $t]]);
    }

    protected function usa($nombre, array $input, $stop = 'tool_use')
    {
        return $this->respuesta($stop, [['type' => 'tool_use', 'id' => 'toolu_' . uniqid(), 'name' => $nombre, 'input' => $input]]);
    }

    protected function modelo(array $respuestas)
    {
        $paso = 0;

        Http::swap(new \Tests\Fakes\HttpFactorySinSalida(app('events')));

        Http::fake([
            'api.deepseek.com/*' => function ($request) use (&$paso, $respuestas) {
                $r = isset($respuestas[$paso]) ? $respuestas[$paso] : null;
                $paso++;

                return is_null($r) ? Http::response(['error' => ['type' => 'api_error', 'message' => 'agotada']], 500) : Http::response(is_callable($r) ? $r($request) : $r, 200);
            },
            '*' => Http::response(['error' => 'sin stub'], 500),
        ]);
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

    protected function escena($anterior, $pedido)
    {
        $c = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        if (!is_null($anterior)) {
            AiMessage::create(['ai_conversation_id' => $c->id, 'rol' => 'user', 'contenido' => 'quiero el detalle', 'estado' => 'listo']);
            AiMessage::create(['ai_conversation_id' => $c->id, 'rol' => 'assistant', 'contenido' => $anterior, 'estado' => 'listo', 'acciones_habilitadas' => true]);
        }

        return $this->vuelta($pedido, $c, null);
    }

    protected function una_compra()
    {
        $p = DB::table('providers')->insertGetId(['name' => 'Alfa A9', 'user_id' => $this->dueno->id, 'created_at' => now(), 'updated_at' => now()]);
        $a = DB::table('articles')->insertGetId(['name' => 'zz-a9 TORNILLO', 'user_id' => $this->dueno->id, 'status' => 'active', 'stock' => 5, 'cost' => 10, 'created_at' => now(), 'updated_at' => now()]);
        $o = DB::table('provider_orders')->insertGetId(['num' => 1, 'provider_id' => $p, 'user_id' => $this->dueno->id, 'update_stock' => 1, 'update_prices' => 0, 'generate_current_acount' => 0, 'moneda_id' => 1, 'precios_incluyen_iva' => 0, 'cost_center_allocated' => 0, 'created_at' => '2026-12-08 10:00:00', 'updated_at' => '2026-12-08 10:00:00']);
        DB::table('article_provider_order')->insert(['article_id' => $a, 'provider_order_id' => $o, 'amount' => 3, 'cost' => 10, 'update_provider_explicit' => 0, 'update_cost_explicit' => 0, 'overwrite_negative_stock' => 0]);
    }

    protected function el_link_del_tool_result()
    {
        return function ($request) {
            $link = '';

            foreach ($request->data()['messages'] as $m) {
                if (!is_array($m['content'])) {
                    continue;
                }

                foreach ($m['content'] as $b) {
                    if (($b['type'] ?? '') === 'tool_result') {
                        $x = json_decode(is_string($b['content']) ? $b['content'] : json_encode($b['content']), true);

                        if (is_array($x) && !empty($x['link'])) {
                            $link = $x['link'];
                        }
                    }
                }
            }

            return $this->end_turn('Listo, el Excel de las compras: ' . $link);
        };
    }

    // ------------------------------------------------------------------ 1. el cierre sigue andando

    /** 🔴 1: ya hay un archivo creado y el reintento por la llamada cortada vuelve a cortarse: la llamada de cierre (tool_choice none) se hace y el link no se pierde. */
    public function test_si_el_reintento_vuelve_a_cortarse_el_turno_cierra_con_el_link()
    {
        $this->una_compra();

        $this->modelo([
            $this->usa('exportar_compras_excel', ['desde' => '2026-12-07', 'hasta' => '2026-12-13']),
            $this->usa('exportar_excel', ['titulo' => 'otro'], 'max_tokens'),
            $this->usa('exportar_excel', ['titulo' => 'otro más'], 'max_tokens'),
            $this->el_link_del_tool_result(),
        ]);

        list($c, $a) = $this->escena(null, 'quiero el excel de las compras');

        $texto = (new AsistenteIaService())->responder($c, $a);

        $bodies = $this->bodies();

        $this->assertCount(4, $bodies, 'La exportación, la cortada, el reintento (cortado otra vez) y la llamada de cierre.');
        $this->assertSame('none', $bodies[3]['tool_choice']['type'], 'La última es la llamada de cierre: sólo puede escribir.');
        $this->assertStringContainsString('/asistente/archivo/', $texto, 'El link ya creado no se pierde.');
    }

    /** 🔴 1: el reintento termina SIN texto: también cierra como en develop. */
    public function test_si_el_reintento_vuelve_sin_texto_el_turno_cierra()
    {
        $this->una_compra();

        $this->modelo([
            $this->usa('exportar_compras_excel', ['desde' => '2026-12-07', 'hasta' => '2026-12-13']),
            $this->usa('exportar_excel', ['titulo' => 'otro'], 'max_tokens'),
            $this->respuesta('end_turn', []),
            $this->el_link_del_tool_result(),
        ]);

        list($c, $a) = $this->escena(null, 'quiero el excel de las compras');

        $texto = (new AsistenteIaService())->responder($c, $a);

        $this->assertCount(4, $this->bodies());
        $this->assertStringContainsString('/asistente/archivo/', $texto);
    }

    // ------------------------------------------------------------------ 2. la invitación del modelo, con el criterio del recorte

    /** 🔴 2: una respuesta de 600 caracteres visibles o más que termina invitando a «seguí» NO se toca (como el recorte, que ahí sigue invitando). */
    public function test_la_invitacion_del_modelo_se_conserva_si_la_respuesta_avanza()
    {
        $largo = '';

        for ($i = 1; $i <= 20; $i++) {
            $largo .= 'Compra ' . $i . ' de Alfa con doce renglones de tornillos y tuercas. ';
        }

        $this->assertGreaterThan(600, mb_strlen($largo));

        $texto = $largo . 'Escribime «seguí» y te paso el resto.';

        $this->modelo([$this->end_turn($texto)]);

        list($c, $a) = $this->escena("Compra 3 · Alfa\n\n" . TextoFinalIaHelper::AVISO_DE_RESPUESTA_RECORTADA, 'seguí');

        $this->assertSame($texto, (new AsistenteIaService())->responder($c, $a));
    }

    // ------------------------------------------------------------------ 3. la nota según la herramienta cortada

    /** 🔴 3: una CARGA cortada (proponer_*) se reintenta con «rehacé la misma carga más corta» y más tope de salida; una de archivo, con las herramientas del servidor. */
    public function test_la_nota_depende_de_la_herramienta_cortada()
    {
        $this->modelo([$this->usa('proponer_gasto', ['monto' => 1], 'max_tokens'), $this->end_turn('Listo.')]);

        list($c, $a) = $this->escena(null, 'cargá estos gastos');

        (new AsistenteIaService())->responder($c, $a);

        $b = $this->bodies();

        $nota = $this->ultimo($b[1]);

        $this->assertStringContainsString('misma carga', $nota);
        $this->assertStringNotContainsString('exportar_compras_excel', $nota);
        $this->assertGreaterThan($b[0]['max_tokens'], $b[1]['max_tokens'], 'El reintento de una carga larga tiene más tope de salida.');

        $this->modelo([$this->usa('exportar_excel', ['titulo' => 'x'], 'max_tokens'), $this->end_turn('Listo.')]);

        list($c, $a) = $this->escena(null, 'pasame un excel');

        (new AsistenteIaService())->responder($c, $a);

        $b = $this->bodies();

        $this->assertStringContainsString('exportar_compras_excel', $this->ultimo($b[1]));
        $this->assertStringNotContainsString('misma carga', $this->ultimo($b[1]));
        $this->assertSame($b[0]['max_tokens'], $b[1]['max_tokens']);
    }

    // ------------------------------------------------------------------ 4. archivo_prometido más estricta

    public function textos_de_archivo()
    {
        return [
            'te dejo acá el excel'          => ['Te dejo acá el Excel con el detalle.', true],
            'te paso ahora la planilla'     => ['Te paso ahora la planilla de los precios.', true],
            'el objeto no está pegado'      => ['Te dejo para vos todo el detalle y el Excel.', false],
            'que me pediste'                => ['Te dejo el Excel que me pediste ayer.', false],
            'de la factura'                 => ['Te paso el archivo de la factura de Alfa.', false],
            'pdf'                           => ['Te dejo el archivo pdf del presupuesto.', false],
            'pdf antes'                     => ['Te mando el PDF de la factura.', false],
        ];
    }

    /**
     * 🔴 4: el objeto va pegado al verbo y no sigue «que», «de la factura» ni «pdf».
     *
     * @dataProvider textos_de_archivo
     */
    public function test_el_archivo_prometido_exige_el_objeto_pegado_al_verbo($texto, $afirma)
    {
        $this->assertSame($afirma, ArchivoPrometidoIaHelper::afirma_la_entrega($texto), $texto);
    }

    /** 🔴 4: cualquier link en el texto desarma la guarda (no sólo el del sistema). */
    public function test_cualquier_link_desarma_el_archivo_prometido()
    {
        $texto = 'Te dejo el Excel en https://otro-sitio.test/pedido.xlsx por si lo querés.';

        $this->modelo([$this->end_turn($texto)]);

        list($c, $a) = $this->escena(null, 'pasame las compras en excel');

        (new AsistenteIaService())->responder($c, $a);

        $this->assertCount(1, $this->bodies());
    }
}
