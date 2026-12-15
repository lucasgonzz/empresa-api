<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivoPrometidoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\SeguiTrasUnCorteIaHelper;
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
 * Misión asistente-diario-20261215 (A1, U2) — cortar el bucle del «seguí» y no prometer un archivo que no existe.
 *
 * 🔴 EL CASO REAL (Ferre Total, conv 170, msgs 1142–1159): Pablo pidió un Excel de las compras. El modelo intentó escribir las 208 filas con
 * `exportar_excel`, la respuesta se cortó por largo (`max_tokens`, 1500) y el aviso fijo le pidió «escribime seguí»; el «seguí» recibió
 * otra respuesta igual de larga, otra vez el aviso, y así nueve veces. Tres de esas respuestas ni siquiera eran el texto fijo: las escribió el
 * modelo imitándolo. En la última admitió que no tenía la herramienta y volvió a pedir «seguí». Además dijo «te dejo el Excel» sin ningún archivo.
 *
 * Lo que fija este archivo (CA7–CA12 del PLAN), con los textos reales de las charlas y con las respuestas correctas de las mismas charlas:
 *  - CA7   una llamada cortada por `max_tokens` no se ejecuta: un único reintento con la nota que manda a las herramientas del servidor;
 *  - CA8   si la respuesta anterior ya invitaba a «seguí» y ésta avanza poco (< 600 caracteres), el aviso no vuelve a invitar;
 *  - CA9   si avanza (≥ 600) o es el primer recorte de la charla, la invitación se mantiene como hoy;
 *  - CA10  la invitación que escribió el modelo imitando el aviso (respuesta terminada sola, sin link) se saca;
 *  - CA11  «NECESITO EL EXCEL» después de un recorte recibe la nota del recorte por largo, con la herramienta de compras;
 *  - CA12  «te dejo el Excel» sin link ni exportación del turno reintenta una vez; los ofrecimientos y las preguntas no.
 *
 * Ningún test sale a la red: Http::fake en todos, con claves e ids de modelo inventados. PHP 7.4.
 *
 * @group chat-ia
 */
class A1_Segui_sin_bucle_y_archivo_prometido_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** La invitación que escribe el aviso fijo y que el modelo imita. */
    const INVITACION = 'Escribime «seguí»';

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-a1',
            'services.deepseek.model'          => 'deepseek-general-a1',
            'services.deepseek.model_agil'     => 'deepseek-flash-a1',
            'services.deepseek.model_profundo' => 'deepseek-pro-a1',
            'services.deepseek.model_vision'   => 'deepseek-vision-a1',
        ]);

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Una respuesta del proveedor con los bloques y el stop_reason pedidos.
     *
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
     * @param  string  $texto
     * @return array
     */
    protected function recortada($texto)
    {
        return $this->respuesta('max_tokens', [['type' => 'text', 'text' => $texto]]);
    }

    /**
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function tool_use($nombre, array $input)
    {
        return $this->respuesta('tool_use', [['type' => 'tool_use', 'id' => 'toolu_a1_' . uniqid(), 'name' => $nombre, 'input' => $input]]);
    }

    /**
     * El modelo contesta, en orden, lo que se le indique: un arreglo (la respuesta tal cual) o una función ($request) que la arma mirando
     * lo que se le mandó. Al agotarse contesta un 500, para que una llamada de más quede grabada y cuente.
     *
     * @param  array  $respuestas
     * @return void
     */
    protected function el_modelo_contesta(array $respuestas)
    {
        $paso = 0;

        // Un test que cambia de guion a mitad de camino: el primer Http::fake que matchea gana, así que se parte de un cliente limpio.
        Http::swap(new \Tests\Fakes\HttpFactorySinSalida(app('events')));

        Http::fake([
            'api.deepseek.com/*' => function ($request) use (&$paso, $respuestas) {

                if (!isset($respuestas[$paso])) {
                    $paso++;

                    return Http::response(['error' => ['type' => 'api_error', 'message' => 'se agotó la secuencia (A1)']], 500);
                }

                $respuesta = $respuestas[$paso];
                $paso++;

                return Http::response(is_callable($respuesta) ? $respuesta($request) : $respuesta, 200);
            },
            '*' => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Los bodies de todos los pedidos al proveedor, en orden.
     *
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
     * El texto del último turno de un body.
     *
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
     * La conversación del caso: el pedido, una respuesta anterior ya guardada y el pedido actual con su assistant pendiente.
     *
     * @param  string|null  $respuesta_anterior  null = es la primera respuesta de la charla.
     * @param  string  $pedido_actual
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function escena($respuesta_anterior, $pedido_actual)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        if (!is_null($respuesta_anterior)) {

            AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'quiero el excel de las compras con bonificación de la semana', 'estado' => 'listo']);

            AiMessage::create([
                'ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => $respuesta_anterior, 'estado' => 'listo', 'acciones_habilitadas' => true,
            ]);
        }

        return $this->vuelta($pedido_actual, $conversation, null);
    }

    /**
     * Una respuesta anterior recortada por largo, como la deja el aviso fijo.
     *
     * @return string
     */
    protected function recorte_anterior()
    {
        return "Compra 3 · Alfa · 12 renglones\nCompra 4 · Beta · 9 renglones\n\n" . TextoFinalIaHelper::AVISO_DE_RESPUESTA_RECORTADA;
    }

    /**
     * Responde el turno con el servicio real y devuelve el texto que le llegaría a la persona.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @return string
     */
    protected function responder($conversation, $assistant)
    {
        return (new AsistenteIaService())->responder($conversation, $assistant);
    }

    /**
     * Una compra con dos renglones, para que `exportar_compras_excel` tenga qué armar.
     *
     * @return void
     */
    protected function sembrar_una_compra()
    {
        $proveedor = DB::table('providers')->insertGetId(['name' => 'Alfa A1b', 'user_id' => $this->dueno->id, 'created_at' => now(), 'updated_at' => now()]);
        $articulo  = DB::table('articles')->insertGetId(['name' => 'zz-a1b TORNILLO', 'user_id' => $this->dueno->id, 'status' => 'active', 'stock' => 5, 'cost' => 10, 'created_at' => now(), 'updated_at' => now()]);

        $compra = DB::table('provider_orders')->insertGetId([
            'num' => 1, 'provider_id' => $proveedor, 'user_id' => $this->dueno->id, 'update_stock' => 1, 'update_prices' => 0, 'generate_current_acount' => 0,
            'moneda_id' => 1, 'precios_incluyen_iva' => 0, 'cost_center_allocated' => 0, 'created_at' => '2026-12-08 10:00:00', 'updated_at' => '2026-12-08 10:00:00',
        ]);

        DB::table('article_provider_order')->insert([
            'article_id' => $articulo, 'provider_order_id' => $compra, 'amount' => 3, 'cost' => 10,
            'update_provider_explicit' => 0, 'update_cost_explicit' => 0, 'overwrite_negative_stock' => 0,
        ]);
    }

    // ---------------------------------------------------------------------
    // CA7: la llamada cortada por max_tokens
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA7: una respuesta con `max_tokens` y un `tool_use` de `exportar_excel` cortado NO se ejecuta: hay una segunda llamada al proveedor
     * con la nota (la llamada se cortó, un archivo se arma con las herramientas del servidor, no se escriben filas) y el turno del asistente
     * que viaja no está en blanco. Si esa vuelta llama a `exportar_compras_excel`, el texto final trae el link.
     *
     * @test
     */
    public function ca7_la_llamada_cortada_por_largo_se_reintenta_con_la_nota_y_termina_con_el_link()
    {
        $this->sembrar_una_compra();

        $con_el_link = function ($request) {

            $link = '';

            foreach ($request->data()['messages'] as $mensaje) {
                if (!is_array($mensaje['content'])) {
                    continue;
                }

                foreach ($mensaje['content'] as $bloque) {
                    if (($bloque['type'] ?? '') === 'tool_result') {
                        $cuerpo = json_decode(is_string($bloque['content']) ? $bloque['content'] : json_encode($bloque['content']), true);

                        if (is_array($cuerpo) && !empty($cuerpo['link'])) {
                            $link = $cuerpo['link'];
                        }
                    }
                }
            }

            return $this->end_turn('Listo, acá tenés el Excel de las compras, una fila por artículo: ' . $link);
        };

        $this->el_modelo_contesta([
            // Cortada en medio de las filas: sin texto y con el tool_use a medias.
            $this->respuesta('max_tokens', [['type' => 'tool_use', 'id' => 'toolu_a1_cortada', 'name' => 'exportar_excel', 'input' => ['titulo' => 'Compras con bonificación']]]),
            $this->tool_use('exportar_compras_excel', ['desde' => '2026-12-07', 'hasta' => '2026-12-13']),
            $con_el_link,
        ]);

        list($conversation, $assistant) = $this->escena(null, 'quiero el excel de las compras con bonificación de la semana');

        $texto = $this->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(3, $bodies, 'La cortada, el reintento con la nota (que llama a la herramienta) y el texto final.');

        $mensajes = $bodies[1]['messages'];

        $previo = $mensajes[count($mensajes) - 2];

        $this->assertSame('assistant', $previo['role']);
        $this->assertNotSame('', trim(is_string($previo['content']) ? $previo['content'] : json_encode($previo['content'])), 'El turno del asistente no puede ir en blanco: la API lo rechaza.');
        $this->assertSame('user', $mensajes[count($mensajes) - 1]['role']);

        $nota = $this->ultimo_turno_como_texto($bodies[1]);

        $this->assertStringContainsString('se cortó', $nota);
        $this->assertStringContainsString('no se ejecutó', $nota);
        $this->assertStringContainsString('exportar_compras_excel', $nota, 'Nombra la herramienta del servidor que arma el archivo.');

        $this->assertStringContainsString('/asistente/archivo/', $texto, 'El texto final trae el link del Excel armado por el servidor.');
        $this->assertStringNotContainsString(self::INVITACION, $texto);
    }

    // ---------------------------------------------------------------------
    // CA8 y CA9: el aviso del recorte
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA8: si la respuesta anterior era un recorte y la nueva se recorta con «Ya tengo los 208 renglones.» (poco texto visible), el texto NO
     * contiene «Escribime «seguí»» y ofrece el Excel o una parte.
     *
     * @test
     */
    public function ca8_un_segundo_recorte_que_no_avanza_no_vuelve_a_invitar_a_segui()
    {
        $this->el_modelo_contesta([$this->recortada('Ya tengo los 208 renglones.')]);

        list($conversation, $assistant) = $this->escena($this->recorte_anterior(), 'seguí');

        $texto = $this->responder($conversation, $assistant);

        $this->assertStringContainsString('Ya tengo los 208 renglones.', $texto);
        $this->assertStringNotContainsString(self::INVITACION, $texto);
        $this->assertStringStartsWith('Ya tengo los 208 renglones.', $texto);
        $this->assertStringContainsString('No hace falta que escribas «seguí»', $texto);
        $this->assertStringContainsString('Excel', $texto, 'Ofrece el archivo o una parte en vez de otro «seguí».');
        $this->assertStringContainsString('La respuesta era más larga y la recorté', $texto, 'Sigue empezando igual: el turno siguiente lo reconoce como recorte por largo.');
    }

    /**
     * 🔴 CA9: si la respuesta nueva SÍ avanza (≥ 600 caracteres visibles) la invitación se mantiene, y el primer recorte de una charla también
     * invita, como hoy.
     *
     * @test
     */
    public function ca9_un_recorte_que_avanza_o_el_primero_de_la_charla_siguen_invitando()
    {
        $renglones = [];

        for ($i = 1; $i <= 25; $i++) {
            $renglones[] = 'Compra ' . $i . ' · Proveedor número ' . $i . ' · 9 renglones';
        }

        $largo = implode("\n", $renglones) . "\nCompra 26 · Prov";

        // Una respuesta anterior que ya invitaba, pero ésta muestra mucho más de 600 caracteres: sigue invitando.
        $this->el_modelo_contesta([$this->recortada($largo)]);

        list($conversation, $assistant) = $this->escena($this->recorte_anterior(), 'seguí');

        $texto = $this->responder($conversation, $assistant);

        $this->assertStringContainsString(self::INVITACION, $texto, 'Un listado que avanza sigue invitando.');
        $this->assertStringContainsString('Compra 25 · Proveedor número 25', $texto);

        // El primer recorte de la charla invita aunque el texto sea corto.
        $this->el_modelo_contesta([$this->recortada('Ya tengo los 208 renglones.')]);

        list($conversation, $assistant) = $this->escena(null, 'pasame el detalle de las compras de la semana');

        $primero = $this->responder($conversation, $assistant);

        $this->assertStringContainsString(self::INVITACION, $primero);
    }

    // ---------------------------------------------------------------------
    // CA10: la invitación que escribió el modelo
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array<int, string>>
     */
    public function invitaciones_escritas_por_el_modelo()
    {
        return [
            'con las comillas del aviso' => [
                'Ya tengo los 208 renglones de las compras con bonificación, de 12 proveedores. Escribime «seguí» y te paso el detalle.',
                'Ya tengo los 208 renglones de las compras con bonificación, de 12 proveedores.',
            ],
            'sin comillas' => [
                'Armé el detalle de las compras de la semana: son 208 renglones. Escribime seguí y sigo con el resto.',
                'Armé el detalle de las compras de la semana: son 208 renglones.',
            ],
        ];
    }

    /**
     * 🔴 CA10: con la respuesta anterior invitando, una respuesta que terminó sola (sin `max_tokens`) y sin link sale SIN su última oración
     * «Escribime «seguí»…» y con el resto igual (son los textos de los mensajes 1147, 1155 y 1159, escritos por el modelo imitando el aviso).
     *
     * @dataProvider invitaciones_escritas_por_el_modelo
     * @test
     */
    public function ca10_la_invitacion_escrita_por_el_modelo_se_saca($escrito, $esperado)
    {
        $this->el_modelo_contesta([$this->end_turn($escrito)]);

        list($conversation, $assistant) = $this->escena($this->recorte_anterior(), 'seguí');

        $this->assertSame($esperado, $this->responder($conversation, $assistant));

        $this->assertCount(1, $this->bodies_enviados(), 'La oración se saca sin gastar otra llamada.');
    }

    /**
     * CA10 (lo que NO se toca): si la respuesta anterior no invitaba, o la nueva trae el link, o es el único texto de la respuesta, queda como
     * está.
     *
     * @test
     */
    public function ca10_no_toca_la_invitacion_cuando_no_corresponde()
    {
        $texto_con_invitacion = 'Ya tengo los 208 renglones de las compras con bonificación. Escribime «seguí» y te paso el detalle.';

        // La respuesta anterior NO invitaba: la oración queda.
        $this->el_modelo_contesta([$this->end_turn($texto_con_invitacion)]);

        list($conversation, $assistant) = $this->escena('Compra 3 · Alfa · 12 renglones. ¿Querés ver otra?', 'sí');

        $this->assertSame($texto_con_invitacion, $this->responder($conversation, $assistant));

        // Un texto que es sólo la invitación no se deja vacío.
        $solo = 'Escribime «seguí» y continúo.';

        $this->el_modelo_contesta([$this->end_turn($solo)]);

        list($conversation, $assistant) = $this->escena($this->recorte_anterior(), 'seguí');

        $this->assertNotSame('', trim($this->responder($conversation, $assistant)));
    }

    // ---------------------------------------------------------------------
    // CA11: «NECESITO EL EXCEL» después de un recorte
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array<int, string>>
     */
    public function pedidos_del_archivo()
    {
        return [
            'el de la charla'       => ['quiero el archivo de excel'],
            'en mayúsculas'         => ['NECESITO EL EXCEL'],
            'planilla'              => ['pasame la planilla'],
            'xlsx'                  => ['mandame el xlsx'],
        ];
    }

    /**
     * 🔴 CA11: «NECESITO EL EXCEL» (o «quiero el archivo de excel») después de un recorte por largo recibe la nota del recorte, que nombra
     * `exportar_compras_excel`; sin recorte previo no recibe nada.
     *
     * @dataProvider pedidos_del_archivo
     * @test
     */
    public function ca11_el_pedido_del_archivo_tras_un_recorte_lleva_la_nota_del_largo($pedido)
    {
        list($conversation, $assistant) = $this->escena($this->recorte_anterior(), $pedido);

        $nota = SeguiTrasUnCorteIaHelper::nota($conversation, $assistant);

        $this->assertNotNull($nota, 'Después de un recorte, pedir el archivo es retomar lo que quedó.');
        $this->assertStringContainsString('por LARGO', $nota);
        $this->assertStringContainsString('exportar_compras_excel', $nota);
        $this->assertStringContainsString('exportar_pedido_de_reposicion', $nota, 'Lo que ya estaba sigue estando.');
        $this->assertStringContainsString('no llames a confirmar_carga_pendiente', $nota);

        // Sin recorte previo, es un pedido común.
        list($conversation, $assistant) = $this->escena('Compra 3 · Alfa · 12 renglones. ¿Querés ver otra?', $pedido);

        $this->assertNull(SeguiTrasUnCorteIaHelper::nota($conversation, $assistant));
    }

    /**
     * CA11: la nota del «seguí» de siempre menciona la herramienta nueva, y un mensaje largo que no es un pedido de archivo no recibe nota.
     *
     * @test
     */
    public function ca11_el_segui_menciona_la_herramienta_de_compras_y_un_pedido_cualquiera_no_recibe_nota()
    {
        list($conversation, $assistant) = $this->escena($this->recorte_anterior(), 'seguí');

        $this->assertStringContainsString('exportar_compras_excel', (string) SeguiTrasUnCorteIaHelper::nota($conversation, $assistant));

        list($conversation, $assistant) = $this->escena($this->recorte_anterior(), 'cuánto vendimos hoy en la sucursal del centro');

        $this->assertNull(SeguiTrasUnCorteIaHelper::nota($conversation, $assistant));
    }

    // ---------------------------------------------------------------------
    // CA12: el archivo prometido
    // ---------------------------------------------------------------------

    /**
     * Los textos que afirman la entrega de un archivo (los de las charlas reales) y los que no la afirman.
     *
     * @return array<string, array<int, mixed>>
     */
    public function textos_sobre_archivos()
    {
        return [
            // Afirman que el archivo se entrega.
            'te dejo el excel (1143)'      => ['Te dejo el Excel con el detalle por renglón.', true],
            'te dejo el excel largo'       => ['Revisé las 12 compras con bonificación. Te dejo el Excel con el detalle por renglón de cada una.', true],
            'te paso el archivo'           => ['Te paso el archivo con las compras de la semana.', true],
            'te mando la planilla'         => ['Te mando la planilla ahora.', true],
            'acá tenés el excel'           => ['Acá tenés el Excel con los artículos.', true],
            'te adjunto'                   => ['Ya te adjunto el Excel con el resumen.', true],
            // No lo afirman: ofrecimientos, preguntas, condiciones, negaciones o descripciones.
            'si querés, te paso (284)'     => ['Si querés, te paso el Excel de estos movimientos.', false],
            'pregunta'                     => ['¿Te paso el Excel?', false],
            'cuando'                       => ['Cuando me digas el período te paso el Excel.', false],
            'en cuanto'                    => ['En cuanto lo tenga te mando el archivo.', false],
            'apenas'                       => ['Apenas me confirmes te paso la planilla.', false],
            'decime'                       => ['Decime si querés el Excel y te lo paso.', false],
            'no puedo'                     => ['No puedo mandarte el Excel desde acá.', false],
            'descripción'                  => ['El Excel con las compras vence en 7 días.', false],
            'sin excel'                    => ['Armé el resumen en el texto, sin Excel.', false],
        ];
    }

    /**
     * CA12 (el detector): oración por oración, con los textos reales y los de las respuestas correctas de las mismas charlas.
     *
     * @dataProvider textos_sobre_archivos
     * @test
     */
    public function ca12_el_detector_distingue_afirmar_la_entrega_de_ofrecerla($texto, $afirma)
    {
        $this->assertSame($afirma, ArchivoPrometidoIaHelper::afirma_la_entrega($texto), $texto);
    }

    /**
     * 🔴 CA12: «Te dejo el Excel con el detalle por renglón» sin link ni exportación del turno reintenta UNA vez, con la nota; lo que contesta el
     * reintento es lo que lee la persona.
     *
     * @test
     */
    public function ca12_el_archivo_prometido_sin_entregar_reintenta_una_vez()
    {
        $this->el_modelo_contesta([
            $this->end_turn('Te dejo el Excel con el detalle por renglón.'),
            $this->end_turn('No pude armar el archivo desde acá. Decime el período y lo intento de nuevo.'),
        ]);

        list($conversation, $assistant) = $this->escena(null, 'pasame las compras con bonificación en excel');

        $texto = $this->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies, 'El texto prometido y el único reintento.');
        $this->assertSame('No pude armar el archivo desde acá. Decime el período y lo intento de nuevo.', $texto);

        $nota = $this->ultimo_turno_como_texto($bodies[1]);

        $this->assertStringContainsString('NO se armó', $nota);
        $this->assertStringContainsString('exportar_compras_excel', $nota);

        $mensajes = $bodies[1]['messages'];

        $this->assertSame('Te dejo el Excel con el detalle por renglón.', $mensajes[count($mensajes) - 2]['content'], 'El texto prometido viaja como turno del asistente.');
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function textos_que_no_reintentan()
    {
        return [
            'ofrecimiento (284)' => ['Si querés, te paso el Excel de estos movimientos.'],
            'pregunta'           => ['¿Te paso el Excel?'],
            'condicional'        => ['Cuando me digas el período te paso el Excel.'],
        ];
    }

    /**
     * 🔴 CA12 (lo que NO dispara): un ofrecimiento, una pregunta o una condición no es una entrega prometida: una sola llamada al proveedor.
     *
     * @dataProvider textos_que_no_reintentan
     * @test
     */
    public function ca12_un_ofrecimiento_no_reintenta($texto)
    {
        $this->el_modelo_contesta([$this->end_turn($texto)]);

        list($conversation, $assistant) = $this->escena(null, 'cuánto se movió en la cuenta corriente de Gerardo');

        $this->assertSame($texto, $this->responder($conversation, $assistant));

        $this->assertCount(1, $this->bodies_enviados());
    }

    /**
     * 🔴 CA12 (lo que NO dispara): si en el turno una herramienta `exportar_*` contestó ok, el archivo existe aunque el texto no pegue el link
     * (el link lo verifica y lo arregla otra guarda): sin reintento.
     *
     * @test
     */
    public function ca12_con_una_exportacion_ok_en_el_turno_no_reintenta()
    {
        DB::table('articles')->insert(['name' => 'zz-a1b ARTICULO', 'user_id' => $this->dueno->id, 'status' => 'active', 'stock' => 5, 'cost' => 10, 'created_at' => now(), 'updated_at' => now()]);

        $this->el_modelo_contesta([
            $this->tool_use('exportar_articulos_excel', ['filtros' => []]),
            $this->end_turn('Te dejo el Excel con los artículos.'),
        ]);

        list($conversation, $assistant) = $this->escena(null, 'pasame un excel con todos los artículos');

        $this->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La exportación y el texto: ningún reintento.');
    }
}
