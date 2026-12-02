<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Http\Controllers\Helpers\WhatsappTurnCatalogHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Misión agente-cierre-referencial-articulos-acordados: cuando el cliente cierra el pedido sin nombrar
 * el producto («1 de cada uno», «los dos», «ese»), el agente de WhatsApp tiene que tener en el catálogo
 * del turno los productos que ya se le ofrecieron en la charla, aunque hayan sido varios turnos atrás,
 * y los que no tienen stock no tienen que entrar al cierre.
 *
 * Causa medida: el arrastre del catálogo (t172) es de UNA sola generación. Con un turno intermedio cuya
 * búsqueda llena los 8 lugares, los productos acordados quedan fuera de `ai_catalog_article_ids`.
 * Por eso las pruebas distintivas son de TRES turnos o más (la de dos turnos de la suite 40 no la ve).
 *
 * Criterios cubiertos (PLAN §6):
 *  - CA1: «1 de cada uno» multivuelta (el caso real de Ferretotal, tres turnos).
 *  - CA2: el agotado informado va en su propia sección, marcado, y el elegido no.
 *  - CA3: «los dos» con productos de turnos distintos.
 *  - CA4: «ese» dos turnos después.
 *  - CA5: sin productos cotizados el payload no cambia (compatibilidad).
 *  - CA6: topes, aislamiento entre dueños y artículos inactivos.
 *  - CA7: cálculo aislado de `mentions_article` y `split_sold_out`.
 *
 * Los textos de los encabezados se fijan LITERALES acá (como CONSIGNA_ALTERNATIVAS en la suite 40):
 * así, mientras el helper nuevo no exista, los CA1-CA4 fallan por comportamiento (la línea no está en
 * el payload) y no por una constante indefinida; y un cambio de redacción tiene que ser explícito.
 *
 * Todo sin red real: IA y embeddings con `Http::fake`, Kapso también.
 * Vectores fingidos: consulta [1,0,0], artículo `[s, sqrt(1 - s²), 0]` → coseno = `s`.
 *
 * @group whatsapp
 */
class Cierre_referencial_articulos_acordados_Test extends TestCase
{
    use DatabaseTransactions;

    /** Slug de la extensión que gatea el módulo. */
    const SLUG = 'agentes_ia';

    /** Teléfono (sólo para chats reales; los de prueba llevan `test-`). */
    const PHONE = '5493416053053';

    /** Encabezado de la sección de productos ya ofrecidos (texto exacto del PLAN §2.1). */
    const AGREED_HEADER = '[Nota interna del sistema, el cliente no la ve] Productos que ya se le ofrecieron al cliente en esta conversación, el más reciente primero. Si el cliente se refiere a ellos sin nombrarlos (por ejemplo «los dos», «ese», «1 de cada uno» o «anotame»), son estos: si de varios parecidos eligió uno, usá el que eligió y no otro.';

    /** Encabezado de la sección de productos sin stock (texto exacto del PLAN §2.1). */
    const SOLD_OUT_HEADER = '[Nota interna del sistema, el cliente no la ve] Productos de esta conversación que están SIN STOCK: no los ofrezcas ni los sumes a un pedido, aunque el cliente diga «los dos», «ese» o «1 de cada uno»; si los pide, decile que no hay stock y ofrecele los que sí tienen.';

    /** Sufijo de la línea de un producto sin stock (PLAN §2.1). */
    const SOLD_OUT_SUFFIX = ' | AGOTADO';

    /** Encabezado del arrastre de una generación (ya existe; se usa para el chequeo de compatibilidad). */
    const CARRIED_TEXT = 'Productos de los que ya se venía hablando';

    /** @var User */
    protected $comercio;

    /** @var User */
    protected $otro_comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /**
     * Respuestas que va devolviendo el proveedor de IA, una por llamada (la última se repite).
     *
     * @var array<int,string>
     */
    protected $respuestas_de_la_ia = ['Respuesta del agente.'];

    /**
     * Cuerpos de los requests que viajaron al proveedor de IA, en orden.
     *
     * @var array<int,array>
     */
    protected $payloads_ia = [];

    /**
     * Número de turno en curso (0 = primero). Decide qué grupo de ruido trae la búsqueda vectorial:
     * cada turno devuelve OTROS 8 artículos, como en una charla real donde cada frase busca cosas distintas.
     *
     * @var int
     */
    protected $turno_actual = 0;

    /** Cantidad de grupos de ruido (uno por turno posible; el último se repite si hay más turnos). */
    const GRUPOS_DE_RUIDO = 4;

    /** Dimensiones de los vectores fingidos: un eje por grupo de ruido, uno para los productos y uno de relleno. */
    const DIMENSIONES = 6;

    /**
     * Prepara el dueño, otro dueño (aislamiento), la config del bot y la extensión.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.openai.api_key'    => 'clave-openai-de-prueba',
            'broadcasting.default'       => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio cierre referencial',
            'company_name' => 'Ferreteria cierre referencial',
            'email'        => 'cierre-ref-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->otro_comercio = User::create([
            'name'         => 'Otro comercio cierre referencial',
            'company_name' => 'Otra ferreteria',
            'email'        => 'cierre-ref-otro-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-cierre-ref',
            'phone_number_id'          => '5491100000053',
            'webhook_secret'           => 'secreto-cierre-ref',
            'is_active'                => false,
            'ai_enabled_default'       => true,
            // Con espera la respuesta queda `a_confirmar` y se puede mirar antes de que salga.
            'ai_confirm_delay_seconds' => 120,
        ]);

        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first();
        if (! $extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => self::SLUG, 'name' => 'WhatsApp']);
        }
        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');
    }

    // ── Utilidades ──────────────────────────────────────────────────────────────────────────────

    /**
     * Fake de TODAS las APIs externas, guardando los payloads de IA. El '*' final evita salir a la red.
     * El embedding de la consulta cambia con el turno (ver `vector_de_consulta`).
     *
     * @return void
     */
    protected function fakes_de_red()
    {
        $this->payloads_ia = [];
        $this->turno_actual = 0;

        Http::fake([
            // Closure: el vector de la consulta se calcula en CADA request, según el turno en curso.
            'api.openai.com/*' => function () {
                return Http::response([
                    'model' => 'text-embedding-3-small',
                    'data'  => [['embedding' => $this->vector_de_consulta()]],
                    'usage' => ['prompt_tokens' => 7, 'total_tokens' => 7],
                ], 200);
            },
            'api.anthropic.com/*' => function ($request) {
                $indice = count($this->payloads_ia);
                $this->payloads_ia[] = $request->data();

                $texto = $this->respuestas_de_la_ia[min($indice, count($this->respuestas_de_la_ia) - 1)];

                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => $texto]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            'api.kapso.ai/*' => Http::response(['messages' => [['id' => 'wamid.CIERRE-REF']]], 200),
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Vector de la consulta del turno en curso: el eje del grupo de ruido de ese turno (0..3; si hay
     * más turnos, el último grupo).
     *
     * @return array<int,float>
     */
    protected function vector_de_consulta()
    {
        $vector = array_fill(0, self::DIMENSIONES, 0.0);
        $vector[min($this->turno_actual, self::GRUPOS_DE_RUIDO - 1)] = 1.0;

        return $vector;
    }

    /**
     * Vector de un artículo de ruido del grupo `$grupo` con coseno `$s` contra la consulta de ese grupo
     * y 0 contra las demás: `s` en el eje del grupo y el resto de la norma en el eje de relleno.
     *
     * @param int   $grupo Grupo de ruido (turno al que pertenece).
     * @param float $s     Similitud con la consulta de ese turno.
     * @return array<int,float>
     */
    protected function vector_de_ruido($grupo, $s)
    {
        $vector = array_fill(0, self::DIMENSIONES, 0.0);
        $vector[$grupo] = $s;
        $vector[self::DIMENSIONES - 1] = sqrt(max(0.0, 1 - $s * $s));

        return $vector;
    }

    /**
     * Vector de un producto del caso: ortogonal a todas las consultas (similitud 0). Sólo entra al
     * catálogo de un turno por la búsqueda léxica (si el cliente lo nombra) o por la memoria.
     *
     * @return array<int,float>
     */
    protected function vector_de_producto()
    {
        $vector = array_fill(0, self::DIMENSIONES, 0.0);
        $vector[self::GRUPOS_DE_RUIDO] = 1.0;

        return $vector;
    }

    /**
     * Crea un artículo del catálogo con su vector guardado por SQL crudo.
     *
     * @param string     $nombre
     * @param array|null $vector Vector de embedding; null = sin embedding.
     * @param array      $extra  Columnas extra (user_id, stock, final_price, status...).
     * @return Article
     */
    protected function articulo($nombre, $vector, array $extra = [])
    {
        $article = Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'stock'       => 10,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ], $extra));

        if (! is_null($vector)) {
            DB::table('articles')->where('id', $article->id)->update([
                'embedding' => json_encode($vector),
            ]);
        }

        return $article;
    }

    /**
     * Cuatro grupos de nueve artículos de ruido (uno por turno), stock 10, similitud alta (0.90…0.66)
     * sólo con la consulta de SU turno y nombres sin «disco», «soplador», «dientes» ni «factura».
     * Cada turno llena así los 8 lugares de la búsqueda con artículos DISTINTOS a los del turno anterior.
     *
     * @return void
     */
    protected function ruido_de_la_charla()
    {
        $nombres = ['MARTILLO', 'DESTORNILLADOR', 'PINZA', 'ALICATE', 'SERRUCHO', 'CINTA METRICA', 'NIVEL', 'ESCUADRA', 'TORNILLO'];
        for ($grupo = 0; $grupo < self::GRUPOS_DE_RUIDO; $grupo++) {
            foreach ($nombres as $i => $nombre) {
                $this->articulo($nombre . ' DE PRUEBA ' . ($grupo + 1), $this->vector_de_ruido($grupo, 0.90 - $i * 0.03));
            }
        }
    }

    /**
     * Los cuatro productos del caso real (valores de Ferretotal), con similitud 0 contra toda consulta, para que
     * sólo entren al catálogo del turno si la búsqueda léxica o la memoria los trae.
     *
     * @return array<string,Article> Claves: disco_80 (stock 0), disco_40, disco_60, soplador.
     */
    protected function productos_del_caso()
    {
        return [
            'disco_80' => $this->articulo('DISCO SIERRA BOSCH 254MM 80 DIENTES', $this->vector_de_producto(), ['stock' => 0, 'final_price' => 53122.56]),
            'disco_40' => $this->articulo('DISCO SIERRA BOSCH 254MM 40 DIENTES', $this->vector_de_producto(), ['stock' => 5, 'final_price' => 38932.84]),
            'disco_60' => $this->articulo('DISCO SIERRA BOSCH 254MM 60 DIENTES', $this->vector_de_producto(), ['stock' => 2, 'final_price' => 53658.13]),
            'soplador' => $this->articulo('SOPLADOR TOTAL 2.7', $this->vector_de_producto(), ['stock' => 3, 'final_price' => 71566.29]),
        ];
    }

    /**
     * Agrega un entrante del cliente y deja vigente el token del debounce.
     *
     * @param WhatsappChat $chat
     * @param string       $mensaje
     * @return void
     */
    protected function entrante(WhatsappChat $chat, $mensaje)
    {
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => $mensaje,
        ]);

        $chat->update(['last_inbound_at' => now()]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * Corre el job que genera la respuesta, igual que lo haría la cola.
     *
     * @param WhatsappChat $chat
     * @return void
     */
    protected function correr_job(WhatsappChat $chat)
    {
        config(['services.anthropic.api_key' => 'clave-de-prueba']);

        $token = (int) WhatsappChat::find($chat->id)->ai_schedule_token;

        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));
    }

    /**
     * La última respuesta saliente del agente.
     *
     * @param WhatsappChat $chat
     * @return WhatsappChatMessage|null
     */
    protected function ultima_saliente(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where('direction', 'out')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Manda la respuesta pendiente por el camino de producción.
     *
     * @param WhatsappChat $chat
     * @return void
     */
    protected function enviar_pendiente(WhatsappChat $chat)
    {
        $mensaje = $this->ultima_saliente($chat);
        $this->assertNotNull($mensaje, 'Tendría que haber una respuesta pendiente para enviar.');

        WhatsappChatHelper::send_pending_ai_message($mensaje, WhatsappChat::find($chat->id), $this->config->fresh());
    }

    /**
     * Primer turno de una charla de prueba: crea el chat con el entrante y corre el job.
     *
     * @param string $mensaje Texto del cliente.
     * @return WhatsappChat
     */
    protected function primer_turno($mensaje)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => 'test-' . uniqid(),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        $this->turno_actual = 0;
        $this->entrante($chat, $mensaje);
        $this->correr_job($chat);

        return $chat;
    }

    /**
     * Turno siguiente: envía la respuesta pendiente del turno anterior, agrega el entrante y corre el job.
     *
     * @param WhatsappChat $chat
     * @param string       $mensaje Texto del cliente.
     * @return void
     */
    protected function siguiente_turno(WhatsappChat $chat, $mensaje)
    {
        $this->enviar_pendiente($chat);
        $this->turno_actual++;
        $this->entrante($chat, $mensaje);
        $this->correr_job($chat);
    }

    /**
     * Aplana un payload de IA a texto plano (system + todos los strings de los mensajes).
     *
     * @param mixed $valor
     * @return string
     */
    protected function aplanar($valor)
    {
        if (is_array($valor)) {
            $partes = [];
            foreach ($valor as $hijo) {
                $partes[] = $this->aplanar($hijo);
            }

            return implode("\n", $partes);
        }

        return is_scalar($valor) ? (string) $valor : '';
    }

    /**
     * Texto completo del payload número `$indice` enviado al proveedor de IA.
     *
     * @param int $indice 0 = primero.
     * @return string
     */
    protected function texto_del_payload($indice)
    {
        $this->assertArrayHasKey($indice, $this->payloads_ia, 'Tendría que haber un request a la IA número ' . $indice);

        return $this->aplanar($this->payloads_ia[$indice]);
    }

    /**
     * Texto de la sección que abre `$encabezado`: desde ahí hasta el próximo «[Nota interna» o el fin.
     * Usa la ÚLTIMA aparición del encabezado (la del catálogo del turno, no una mención en otro lado).
     * Devuelve '' si el encabezado no está en el payload.
     *
     * @param string $payload    Texto aplanado.
     * @param string $encabezado Encabezado exacto de la sección.
     * @return string
     */
    protected function seccion($payload, $encabezado)
    {
        $inicio = strrpos($payload, $encabezado);
        if ($inicio === false) {
            return '';
        }

        $cuerpo = substr($payload, $inicio + strlen($encabezado));
        $fin    = strpos($cuerpo, '[Nota interna');

        return $fin === false ? $cuerpo : substr($cuerpo, 0, $fin);
    }

    /**
     * Ids de artículo (`| Ref: art<ID>`) de un texto, en orden de aparición.
     *
     * @param string $texto
     * @return array<int,int>
     */
    protected function ids_de_lineas($texto)
    {
        preg_match_all('/\| Ref: art(\d+)/', $texto, $coincidencias);

        return array_map('intval', $coincidencias[1]);
    }

    /**
     * Ids de artículo guardados en la última respuesta saliente del chat.
     *
     * @param WhatsappChat $chat
     * @return array<int,int>
     */
    protected function ids_guardados($chat)
    {
        return array_map('intval', (array) $this->ultima_saliente($chat)->ai_catalog_article_ids);
    }

    /**
     * Texto del catálogo del turno: desde el encabezado de la búsqueda hasta el final del payload.
     *
     * @param string $payload
     * @return string
     */
    protected function catalogo_del_turno($payload)
    {
        $inicio = strrpos($payload, 'Resultado de buscar la consulta');

        return $inicio === false ? '' : substr($payload, $inicio);
    }

    // ── CA1 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA1 — «anotame 1 de cada uno» tres turnos después de ofrecer los discos: el catálogo del turno
     * final tiene que traer el disco elegido (60) y el soplador bajo la sección de ya ofrecidos, antes
     * que el de 40, y no el de 80 (agotado). Reproduce el caso real de Ferretotal.
     *
     * @group whatsapp
     * @test
     */
    public function uno_de_cada_uno_trae_el_elegido_y_el_soplador()
    {
        Queue::fake();
        $this->respuestas_de_la_ia = [
            'El de 80 dientes ($53.122,56) no tiene stock. Tengo el de 40 dientes a $38.932,84 y el de 60 dientes a $53.658,13.',
            'Perfecto, el de 60 dientes a $53.658,13. Soplador Total 2.7 a $71.566,29.',
            'Listo, te anoto uno de cada uno.',
        ];
        $this->fakes_de_red();
        $p = $this->productos_del_caso();
        $this->ruido_de_la_charla();

        $chat = $this->primer_turno('Hola, tenés disco Bosch 254mm 80 dientes?');
        $this->siguiente_turno($chat, 'me quedo con el de 60, y tenés soplador?');

        // Precondición (la causa): lo que el arrastre de una generación recuerda tras el turno B,
        // recortado al cupo de 8 lugares de arrastre del turno C, no incluye el disco elegido.
        $historial = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->orderBy('id')->get();
        $recordados = array_slice(WhatsappTurnCatalogHelper::previous_catalog_article_ids($historial), 0, 8);
        $this->assertNotContains((int) $p['disco_60']->id, $recordados, 'Precondición: el disco de 60 ya no entra por el arrastre de una generación.');

        $this->siguiente_turno($chat, 'anotame 1 de cada uno a nombre de Lucas Prueba');

        $payload = $this->texto_del_payload(2);
        $this->assertStringContainsString(self::AGREED_HEADER, $payload, 'Falta la sección de productos ya ofrecidos en el turno final.');

        $acordados = $this->seccion($payload, self::AGREED_HEADER);
        $this->assertStringContainsString('| Ref: art' . $p['disco_60']->id, $acordados, 'Falta el disco de 60 (el que eligió el cliente).');
        $this->assertStringContainsString('| Ref: art' . $p['soplador']->id, $acordados, 'Falta el soplador.');
        $this->assertStringNotContainsString('| Ref: art' . $p['disco_80']->id, $acordados, 'El agotado no puede estar entre los acordados.');

        // Orden por mención más reciente: lo del turno B (60 y soplador) antes que el de 40, que sólo se nombró en el turno A.
        $this->assertStringContainsString('| Ref: art' . $p['disco_40']->id, $acordados, 'El de 40 se cotizó en el turno A y también es un producto ofrecido.');
        $this->assertLessThan(
            strpos($acordados, '| Ref: art' . $p['disco_40']->id),
            strpos($acordados, '| Ref: art' . $p['disco_60']->id),
            'El disco de 60 (mencionado último) va antes que el de 40.'
        );
        $this->assertLessThan(
            strpos($acordados, '| Ref: art' . $p['disco_40']->id),
            strpos($acordados, '| Ref: art' . $p['soplador']->id),
            'El soplador (mencionado último) va antes que el de 40.'
        );

        // La respuesta del turno final recuerda los acordados (y el agotado, en su sección).
        $guardados = $this->ids_guardados($chat);
        foreach (['disco_60', 'soplador', 'disco_80'] as $clave) {
            $this->assertContains((int) $p[$clave]->id, $guardados, 'ai_catalog_article_ids del turno final tiene que incluir ' . $clave . '.');
        }
    }

    // ── CA2 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA2 — El agotado que ya se informó va en una sección aparte, con la marca ` | AGOTADO`, y no
     * entra al cierre; el elegido (con stock) está en la sección de acordados y NO está marcado.
     *
     * @group whatsapp
     * @test
     */
    public function el_agotado_informado_va_aparte_y_no_al_cierre()
    {
        Queue::fake();
        $this->respuestas_de_la_ia = [
            'El de 80 dientes ($53.122,56) no tiene stock. Tengo el de 40 dientes a $38.932,84 y el de 60 dientes a $53.658,13.',
            'Perfecto, el de 60 dientes a $53.658,13. Soplador Total 2.7 a $71.566,29.',
            'Listo, te anoto uno de cada uno.',
        ];
        $this->fakes_de_red();
        $p = $this->productos_del_caso();
        $this->ruido_de_la_charla();

        $chat = $this->primer_turno('Hola, tenés disco Bosch 254mm 80 dientes?');
        $this->siguiente_turno($chat, 'me quedo con el de 60, y tenés soplador?');
        $this->siguiente_turno($chat, 'anotame 1 de cada uno a nombre de Lucas Prueba');

        $payload = $this->texto_del_payload(2);
        $this->assertStringContainsString(self::SOLD_OUT_HEADER, $payload, 'Falta la sección de productos sin stock.');

        $agotados = $this->seccion($payload, self::SOLD_OUT_HEADER);
        $this->assertStringContainsString(
            '| Ref: art' . $p['disco_80']->id . self::SOLD_OUT_SUFFIX,
            $agotados,
            'El disco de 80 tiene que estar en la sección de sin stock, marcado AGOTADO.'
        );

        // Exactamente una línea termina en AGOTADO en todo el catálogo del turno: la del de 80.
        $catalogo = $this->catalogo_del_turno($payload);
        $this->assertSame(1, preg_match_all('/\| AGOTADO$/m', $catalogo), 'Sólo el de 80 dientes puede estar marcado AGOTADO.');

        // El elegido está en la sección de acordados, no en la de agotados.
        $this->assertStringContainsString('| Ref: art' . $p['disco_60']->id, $this->seccion($payload, self::AGREED_HEADER));
        $this->assertStringNotContainsString('| Ref: art' . $p['disco_60']->id, $agotados);
    }

    // ── CA3 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA3 — «dale, llevo los dos»: el soplador (turno A) y el disco de 60 (turno B) se nombraron en
     * turnos distintos y entre medio hubo una charla sin productos. El de 60, mencionado después, va primero.
     *
     * @group whatsapp
     * @test
     */
    public function los_dos_recupera_productos_de_turnos_distintos()
    {
        Queue::fake();
        $this->respuestas_de_la_ia = [
            'Sí, Soplador Total 2.7 a $71.566,29.',
            'Sí, Disco Sierra Bosch 254mm 60 dientes a $53.658,13.',
            'Cerramos a las 19.',
            'Perfecto, te anoto los dos.',
        ];
        $this->fakes_de_red();
        $p = $this->productos_del_caso();
        $this->ruido_de_la_charla();

        $chat = $this->primer_turno('tenés soplador?');
        $this->siguiente_turno($chat, 'y disco de 60 dientes?');
        $this->siguiente_turno($chat, 'hola, a qué hora cierran?');
        $this->siguiente_turno($chat, 'dale, llevo los dos');

        $payload = $this->texto_del_payload(3);
        $this->assertStringContainsString(self::AGREED_HEADER, $payload, 'Falta la sección de productos ya ofrecidos en el turno final.');

        $acordados = $this->seccion($payload, self::AGREED_HEADER);
        $this->assertStringContainsString('| Ref: art' . $p['disco_60']->id, $acordados, 'Falta el disco de 60.');
        $this->assertStringContainsString('| Ref: art' . $p['soplador']->id, $acordados, 'Falta el soplador (nombrado tres turnos atrás).');
        $this->assertLessThan(
            strpos($acordados, '| Ref: art' . $p['soplador']->id),
            strpos($acordados, '| Ref: art' . $p['disco_60']->id),
            'El disco de 60 se mencionó después: va antes que el soplador.'
        );
    }

    // ── CA4 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA4 — «bueno, quiero ese»: el soplador se ofreció dos turnos atrás y el turno intermedio fue
     * de otro tema. El catálogo del turno final lo trae en la sección de ya ofrecidos.
     *
     * @group whatsapp
     * @test
     */
    public function ese_recupera_el_producto_de_dos_turnos_atras()
    {
        Queue::fake();
        $this->respuestas_de_la_ia = [
            'Sí, Soplador Total 2.7 a $71.566,29.',
            'Sí, hacemos factura A.',
            'Listo, te lo anoto.',
        ];
        $this->fakes_de_red();
        $p = $this->productos_del_caso();
        $this->ruido_de_la_charla();

        $chat = $this->primer_turno('tenés soplador?');
        $this->siguiente_turno($chat, 'hacen factura A?');
        $this->siguiente_turno($chat, 'bueno, quiero ese');

        $payload = $this->texto_del_payload(2);
        $this->assertStringContainsString(self::AGREED_HEADER, $payload, 'Falta la sección de productos ya ofrecidos en el turno final.');
        $this->assertStringContainsString(
            '| Ref: art' . $p['soplador']->id,
            $this->seccion($payload, self::AGREED_HEADER),
            'El soplador ofrecido dos turnos atrás tiene que estar entre los acordados.'
        );
    }

    // ── CA5 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA5a — Compatibilidad: si las respuestas anteriores no cotizaron ningún producto (sin precio ni
     * nombre completo), el segundo turno no trae las secciones nuevas y sí el arrastre de siempre.
     * Hoy pasa y tiene que seguir pasando.
     *
     * @group whatsapp
     * @test
     */
    public function sin_productos_cotizados_no_hay_secciones_nuevas()
    {
        Queue::fake();
        $this->respuestas_de_la_ia = ['Tengo cajas de herramientas Wadfow de 13, 16 y 19 pulgadas.', 'Claro, ¿de qué medida la querés?'];
        $this->fakes_de_red();

        foreach ([13, 16, 19] as $pulgadas) {
            $this->articulo('CAJA DE HERRAMIENTAS WADFOW ' . $pulgadas . '"', $this->vector_de_producto(), ['final_price' => 20000 + $pulgadas * 100]);
        }
        $this->ruido_de_la_charla();

        $chat = $this->primer_turno('Hola, tenés cajas de herramientas?');
        $this->siguiente_turno($chat, '¿me pasás la foto?');

        $payload = $this->texto_del_payload(1);
        $this->assertStringNotContainsString(self::AGREED_HEADER, $payload);
        $this->assertStringNotContainsString(self::SOLD_OUT_HEADER, $payload);
        $this->assertStringContainsString(self::CARRIED_TEXT, $payload, 'El arrastre de una generación sigue funcionando.');
    }

    /**
     * CA5b — Un solo turno: no hay nada ofrecido todavía, así que no hay secciones nuevas.
     *
     * @group whatsapp
     * @test
     */
    public function un_solo_turno_no_cambia()
    {
        Queue::fake();
        $this->fakes_de_red();
        $this->productos_del_caso();
        $this->ruido_de_la_charla();

        $this->primer_turno('Hola, tenés disco Bosch 254mm 80 dientes?');

        $payload = $this->texto_del_payload(0);
        $this->assertStringNotContainsString(self::AGREED_HEADER, $payload);
        $this->assertStringNotContainsString(self::SOLD_OUT_HEADER, $payload);
    }

    // ── CA6 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Arma una charla de prueba con un entrante inicial y una respuesta ya enviada que cotizó los
     * artículos dados (precio con `$` en el texto) y recuerda sus ids; deja listo un nuevo entrante
     * («dale, mandame todo») para que el test corra el turno final.
     *
     * @param array<int,Article> $articulos Artículos cotizados en la respuesta previa (ids se guardan todos).
     * @return WhatsappChat
     */
    protected function charla_con_cotizacion_previa(array $articulos)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => 'test-' . uniqid(),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
        $this->entrante($chat, 'Hola, necesito presupuesto');

        // Texto de la respuesta previa: cada artículo con su precio en el formato del catálogo.
        $partes = [];
        $ids    = [];
        foreach ($articulos as $articulo) {
            $partes[] = $articulo->name . ' a $' . number_format((float) $articulo->final_price, 2, ',', '.');
            $ids[]    = (int) $articulo->id;
        }

        WhatsappChatHelper::store_pending_ai_message($chat, 'Te cotizo: ' . implode(', ', $partes) . '.', [
            'ai_catalog_article_ids' => $ids,
        ]);
        $this->enviar_pendiente($chat);

        $this->entrante($chat, 'dale, mandame todo');

        return $chat;
    }

    /**
     * CA6a — Tope: con diez productos cotizados (tres sin stock), el turno siguiente lleva como mucho
     * 8 líneas entre las dos secciones nuevas, el catálogo total no pasa de 16 líneas de producto y el
     * saliente guarda como mucho 16 ids que incluyen todos los acordados mostrados.
     *
     * @group whatsapp
     * @test
     */
    public function topes_de_acordados_y_catalogo()
    {
        Queue::fake();
        $this->respuestas_de_la_ia = ['Respuesta del agente.'];
        $this->fakes_de_red();
        $this->ruido_de_la_charla();

        // Diez productos distintos con nombre largo y precio propio; los tres últimos sin stock.
        $articulos = [];
        for ($i = 1; $i <= 10; $i++) {
            $articulos[] = $this->articulo('LLAVE FIJA ESPECIAL MEDIDA ' . $i, $this->vector_de_producto(), [
                'final_price' => 20000 + $i * 137.35,
                'stock'       => $i > 7 ? 0 : 4,
            ]);
        }

        $chat = $this->charla_con_cotizacion_previa($articulos);
        $this->correr_job($chat);

        $payload = $this->texto_del_payload(0);
        $this->assertStringContainsString(self::AGREED_HEADER, $payload, 'Falta la sección de productos ya ofrecidos.');

        $lineas_acordadas = $this->ids_de_lineas($this->seccion($payload, self::AGREED_HEADER));
        $lineas_agotadas  = $this->ids_de_lineas($this->seccion($payload, self::SOLD_OUT_HEADER));
        $this->assertLessThanOrEqual(8, count($lineas_acordadas) + count($lineas_agotadas), 'Entre las dos secciones nuevas, como mucho 8 productos.');
        $this->assertNotEmpty($lineas_acordadas, 'Tiene que haber acordados con stock.');

        $this->assertLessThanOrEqual(16, count($this->ids_de_lineas($this->catalogo_del_turno($payload))), 'El catálogo total no pasa de 16 líneas.');

        $guardados = $this->ids_guardados($chat);
        $this->assertLessThanOrEqual(16, count($guardados), 'Se guardan como mucho 16 ids.');
        foreach (array_merge($lineas_acordadas, $lineas_agotadas) as $id) {
            $this->assertContains($id, $guardados, 'Todo acordado mostrado tiene que quedar guardado (art' . $id . ').');
        }
    }

    /**
     * CA6b — Aislamiento: un id de OTRO dueño metido en `ai_catalog_article_ids` de un saliente cuyo
     * texto trae su precio no aparece en el payload; el artículo propio cotizado en el mismo mensaje sí.
     *
     * @group whatsapp
     * @test
     */
    public function no_trae_acordados_de_otro_dueno()
    {
        Queue::fake();
        $this->respuestas_de_la_ia = ['Respuesta del agente.'];
        $this->fakes_de_red();
        $this->ruido_de_la_charla();

        $propio = $this->articulo('PRODUCTO PROPIO ACORDADO', $this->vector_de_producto(), ['final_price' => 41111.11]);
        $ajeno  = $this->articulo('PRODUCTO AJENO ACORDADO', $this->vector_de_producto(), ['final_price' => 42222.22, 'user_id' => $this->otro_comercio->id]);

        $chat = $this->charla_con_cotizacion_previa([$propio, $ajeno]);
        $this->correr_job($chat);

        $payload = $this->texto_del_payload(0);
        $this->assertStringContainsString(
            '| Ref: art' . $propio->id,
            $this->seccion($payload, self::AGREED_HEADER),
            'El artículo propio cotizado tiene que estar entre los acordados.'
        );
        $this->assertStringNotContainsString('art' . $ajeno->id . ' ', $payload . ' ', 'El artículo de otro dueño no puede aparecer.');
        $this->assertStringNotContainsString('PRODUCTO AJENO ACORDADO |', $payload);
    }

    /**
     * CA6c — Un acordado que pasó a inactivo, o borrado, no aparece; el activo cotizado junto sí.
     *
     * @group whatsapp
     * @test
     */
    public function no_trae_acordados_inactivos()
    {
        Queue::fake();
        $this->respuestas_de_la_ia = ['Respuesta del agente.'];
        $this->fakes_de_red();
        $this->ruido_de_la_charla();

        $activo   = $this->articulo('PRODUCTO ACTIVO ACORDADO', $this->vector_de_producto(), ['final_price' => 43333.33]);
        $inactivo = $this->articulo('PRODUCTO INACTIVO ACORDADO', $this->vector_de_producto(), ['final_price' => 44444.44]);
        $borrado  = $this->articulo('PRODUCTO BORRADO ACORDADO', $this->vector_de_producto(), ['final_price' => 45555.55]);

        $chat = $this->charla_con_cotizacion_previa([$activo, $inactivo, $borrado]);

        // Después de cotizados, uno se desactiva y otro se borra (borrado lógico).
        DB::table('articles')->where('id', $inactivo->id)->update(['status' => 'inactive']);
        DB::table('articles')->where('id', $borrado->id)->update(['deleted_at' => now()]);

        $this->correr_job($chat);

        $payload = $this->texto_del_payload(0);
        $this->assertStringContainsString(
            '| Ref: art' . $activo->id,
            $this->seccion($payload, self::AGREED_HEADER),
            'El artículo activo cotizado tiene que estar entre los acordados.'
        );
        $this->assertStringNotContainsString('PRODUCTO INACTIVO ACORDADO |', $payload);
        $this->assertStringNotContainsString('PRODUCTO BORRADO ACORDADO |', $payload);
    }

    // ── CA7 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA7a — `mentions_article`: detecta el precio con `$` en el formato del catálogo (con o sin espacio,
     * y sin decimales si son `,00`) o el nombre completo normalizado (≥ 8 caracteres), y nada más.
     *
     * @group whatsapp
     * @test
     */
    public function detecta_menciones_por_precio_y_nombre()
    {
        $this->assertTrue(method_exists(WhatsappTurnCatalogHelper::class, 'mentions_article'), 'Falta WhatsappTurnCatalogHelper::mentions_article().');

        $disco = (object) ['name' => 'DISCO SIERRA BOSCH 254MM 60 DIENTES', 'final_price' => 53658.13];
        $barra = (object) ['name' => 'BARRA', 'final_price' => 61000.00];
        $corto = (object) ['name' => 'PINZA 1', 'final_price' => null];
        $tilde = (object) ['name' => 'MÉCHA ACERO RÁPIDO 10MM', 'final_price' => 0];

        // Verdaderos.
        $this->assertTrue(WhatsappTurnCatalogHelper::mentions_article('El de 60 sale $53.658,13 hoy.', $disco), 'Precio con $ pegado.');
        $this->assertTrue(WhatsappTurnCatalogHelper::mentions_article('El de 60 sale $ 53.658,13 hoy.', $disco), 'Precio con $ y un espacio.');
        $this->assertTrue(WhatsappTurnCatalogHelper::mentions_article('La barra sale $61.000 con IVA.', $barra), 'Precio ,00 escrito sin decimales.');
        $this->assertTrue(WhatsappTurnCatalogHelper::mentions_article('Tengo el disco SIERRA bosch 254mm 60 dientes en stock', $disco), 'Nombre completo con otras mayúsculas.');
        $this->assertTrue(WhatsappTurnCatalogHelper::mentions_article('Tengo la mecha acero rapido 10mm en stock', $tilde), 'Nombre completo sin tildes.');

        // Falsos.
        $this->assertFalse(WhatsappTurnCatalogHelper::mentions_article('Sale $53.658,1 hoy.', $disco), 'Precio cortado.');
        $this->assertFalse(WhatsappTurnCatalogHelper::mentions_article('Sale $61.000,50 hoy.', $barra), 'Otro precio con centavos.');
        $this->assertFalse(WhatsappTurnCatalogHelper::mentions_article('Sale 53.658,13 hoy.', $disco), 'Precio sin el $.');
        $this->assertFalse(WhatsappTurnCatalogHelper::mentions_article('Tengo pinza 1 en stock', $corto), 'Nombre de menos de 8 caracteres.');
        $this->assertFalse(WhatsappTurnCatalogHelper::mentions_article('Tengo disco bosch en stock', $disco), 'Nombre parcial.');
    }

    /**
     * CA7b — `split_sold_out`: separa [con stock o sin dato, sin stock] conservando el orden.
     * Sin stock = stock no nulo, no vacío y ≤ 0.
     *
     * @group whatsapp
     * @test
     */
    public function separa_los_sin_stock()
    {
        $this->assertTrue(method_exists(WhatsappTurnCatalogHelper::class, 'split_sold_out'), 'Falta WhatsappTurnCatalogHelper::split_sold_out().');

        $filas = [
            (object) ['id' => 1, 'stock' => 0],
            (object) ['id' => 2, 'stock' => null],
            (object) ['id' => 3, 'stock' => -1],
            (object) ['id' => 4, 'stock' => ''],
            (object) ['id' => 5, 'stock' => 0.5],
            (object) ['id' => 6, 'stock' => 7],
        ];

        list($disponibles, $agotados) = WhatsappTurnCatalogHelper::split_sold_out($filas);

        $this->assertSame([2, 4, 5, 6], array_map(function ($fila) {
            return (int) $fila->id;
        }, $disponibles), 'Disponibles (null, vacío y 0.5 cuentan como disponibles), en el orden recibido.');
        $this->assertSame([1, 3], array_map(function ($fila) {
            return (int) $fila->id;
        }, $agotados), 'Sin stock (0 y -1), en el orden recibido.');
    }
}
