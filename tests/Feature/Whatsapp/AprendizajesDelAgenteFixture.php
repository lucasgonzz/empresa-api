<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Models\AiTokenUsage;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\EscondeColumnas;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;

/**
 * Fixture común de los tests de la misión aprendizajes-agente-wpp (93 a 96).
 *
 * Arma, dentro de la transacción del test (`DatabaseTransactions` lo pone la clase que usa el trait):
 *  - un dueño D (owner_id null, con `agentes_ia`), un empleado E (owner_id = D), la configuración del bot,
 *    un chat C con el entrante «¿tenés taladro percutor?»;
 *  - un segundo dueño D2 con su propia configuración y su chat C2 (dos comercios que comparten la base
 *    no se ven);
 *  - un `Http::fake` configurable de DeepSeek (la IA) y de Kapso (WhatsApp), que cuenta las llamadas.
 *
 * Nada sale a la red: el `'*'` final del fake evita que una request sin stub salga de verdad.
 *
 * Las tablas nuevas de la misión se leen y escriben con `DB::table()` a propósito: así, mientras la
 * migración no exista, el test falla por «la tabla no existe» y no por una clase que falta.
 *
 * PHP 7.4 estricto: nada de sintaxis de PHP 8 (match, nullsafe, argumentos nombrados, str_contains, etc.).
 */
trait AprendizajesDelAgenteFixture
{
    use OtorgaAgentesIa;
    use EscondeColumnas;

    /** Texto del entrante de los dos chats. */
    protected $texto_del_cliente = '¿tenés taladro percutor?';

    /** @var User Dueño D. */
    protected $comercio;

    /** @var User Empleado E del dueño D. */
    protected $empleado;

    /** @var WhatsappBotConfig Configuración del bot de D. */
    protected $config;

    /** @var WhatsappChat Chat C de D. */
    protected $chat;

    /** @var User Segundo dueño D2. */
    protected $comercio_2;

    /** @var WhatsappBotConfig Configuración del bot de D2. */
    protected $config_2;

    /** @var WhatsappChat Chat C2 de D2. */
    protected $chat_2;

    /** @var array Cuerpos (payload) de cada request que llegó a DeepSeek, en orden. */
    protected $solicitudes_ia = [];

    /** @var int Cantidad de requests que llegaron a Kapso. */
    protected $solicitudes_kapso = 0;

    /** @var int Status HTTP que devuelve el stub de DeepSeek. */
    protected $status_ia = 200;

    /** @var string Texto que contesta el stub de DeepSeek (por defecto, una clasificación «puntual»). */
    protected $texto_ia = '';

    /** @var int Status HTTP que devuelve el stub de Kapso. */
    protected $status_kapso = 200;

    /**
     * Arma todo el escenario. Se llama desde el `setUp()` de cada test, después de `parent::setUp()`.
     *
     * @return void
     */
    protected function preparar_aprendizajes()
    {
        // Nunca las claves reales del .env.testing.
        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        // WhatsappChatUpdated es ShouldBroadcastNow: sin esto los tests pegan en Pusher de verdad.
        config(['broadcasting.default' => 'null']);

        // La guarda de esquema del helper nuevo se memoiza por proceso: cada test arranca de cero.
        $this->resetear_guarda_de_aprendizajes();

        $this->comercio = $this->crear_dueno('D', '5491100009301');
        $this->empleado = User::create([
            'name'     => 'Empleado aprendizajes',
            'email'    => 'whatsapp-aprendizajes-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
        ]);
        $this->config = $this->crear_config($this->comercio, '5491100009301');
        $this->chat   = $this->crear_chat($this->comercio, '5493416009301');

        $this->comercio_2 = $this->crear_dueno('D2', '5491100009302');
        $this->config_2   = $this->crear_config($this->comercio_2, '5491100009302');
        $this->chat_2     = $this->crear_chat($this->comercio_2, '5493416009302');

        $this->texto_ia = $this->json_de_clasificacion('puntual');
        $this->registrar_fakes_de_red();
    }

    /**
     * Si el helper de aprendizajes ya existe, le limpia la guarda de esquema memoizada. Mientras no exista
     * (antes de implementar) no hace nada: cada test falla por su propio motivo, no por este.
     *
     * @return void
     */
    protected function resetear_guarda_de_aprendizajes()
    {
        $clase = 'App\\Http\\Controllers\\Helpers\\WhatsappAgentLearningHelper';

        if (class_exists($clase) && method_exists($clase, 'reset_cache')) {
            call_user_func([$clase, 'reset_cache']);
        }
    }

    /**
     * Crea un dueño (owner_id null) con el módulo de agentes.
     *
     * @param  string  $etiqueta  Para distinguir en los nombres.
     * @param  string  $telefono  No se usa en el usuario; sólo mantiene la firma pareja con crear_config.
     * @return User
     */
    protected function crear_dueno($etiqueta, $telefono)
    {
        $usuario = User::create([
            'name'         => 'Comercio aprendizajes ' . $etiqueta,
            'company_name' => 'Ferretería aprendizajes ' . $etiqueta,
            'email'        => 'whatsapp-aprendizajes-' . strtolower($etiqueta) . '-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->otorgar_agentes_ia($usuario);

        return $usuario;
    }

    /**
     * Crea la configuración del bot del dueño, en modo semiautomático (el borrador espera confirmación).
     *
     * @param  User  $dueno
     * @param  string  $phone_number_id
     * @return WhatsappBotConfig
     */
    protected function crear_config(User $dueno, $phone_number_id)
    {
        return WhatsappBotConfig::create([
            'user_id'                  => $dueno->id,
            'kapso_api_key'            => 'kapso-aprendizajes-' . $dueno->id,
            'phone_number_id'          => $phone_number_id,
            'webhook_secret'           => 'secreto-aprendizajes-' . $dueno->id,
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'agent_personality'        => 'Sos el vendedor de la ferretería del barrio, tuteás y sos breve.',
            'agent_skills'             => 'Sos experto en ferretería y bulonería.',
        ]);
    }

    /**
     * Crea un chat con la ventana de 24 h abierta y el entrante «¿tenés taladro percutor?».
     *
     * @param  User  $dueno
     * @param  string  $telefono
     * @return WhatsappChat
     */
    protected function crear_chat(User $dueno, $telefono)
    {
        $chat = WhatsappChat::create([
            'user_id'                => $dueno->id,
            'phone'                  => $telefono,
            'ai_enabled'             => true,
            'unread_count'           => 1,
            'last_message_at'        => now(),
            'last_inbound_at'        => now(),
            'last_inbound_simulated' => 0,
        ]);

        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => $this->texto_del_cliente,
        ]);

        return $chat;
    }

    // ------------------------------------------------------------------------------------------
    // Red falsa: DeepSeek (IA) y Kapso (WhatsApp)
    // ------------------------------------------------------------------------------------------

    /**
     * Registra los stubs. Los cierres leen las propiedades en el momento de cada request, así que un
     * test puede cambiar `$texto_ia`, `$status_ia` o `$status_kapso` después de llamar a esto.
     *
     * @return void
     */
    protected function registrar_fakes_de_red()
    {
        $this->solicitudes_ia    = [];
        $this->solicitudes_kapso = 0;

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*'  => function ($request) {
                $this->solicitudes_ia[] = $request->data();

                if ($this->status_ia !== 200) {
                    return Http::response(['error' => 'falla simulada'], $this->status_ia);
                }

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            // La subida de un adjunto (más específico) va primero: gana el primero que matchea.
            'api.kapso.ai/*/media' => function () {
                $this->solicitudes_kapso++;

                return Http::response(['id' => 'MEDIA-APRENDIZAJES'], 200);
            },
            'api.kapso.ai/*'      => function () {
                $this->solicitudes_kapso++;

                if ($this->status_kapso !== 200) {
                    return Http::response(['error' => 'falla simulada'], $this->status_kapso);
                }

                return Http::response(['messages' => [['id' => 'wamid.APRENDIZAJES' . $this->solicitudes_kapso]]], 200);
            },
            '*'                   => Http::response([], 200),
        ]);
    }

    /**
     * Arma el JSON que la IA tiene que devolver al clasificar una corrección (contrato de PLAN §2.4).
     *
     * @param  string  $clasificacion  estilo | politica | dato | puntual.
     * @param  string  $regla  Regla de una línea (vacía si no corresponde).
     * @param  int|null  $misma_regla_id  Id de la regla existente que dice lo mismo, o null.
     * @param  string  $aviso_dato  Aviso para el dueño cuando es un dato.
     * @return string
     */
    protected function json_de_clasificacion($clasificacion, $regla = '', $misma_regla_id = null, $aviso_dato = '')
    {
        return json_encode([
            'clasificacion'  => $clasificacion,
            'regla'          => $regla,
            'misma_regla_id' => $misma_regla_id,
            'aviso_dato'     => $aviso_dato,
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Hace que la IA clasifique las próximas correcciones de esta manera.
     *
     * @param  string  $clasificacion
     * @param  string  $regla
     * @param  int|null  $misma_regla_id
     * @param  string  $aviso_dato
     * @return void
     */
    protected function ia_clasifica($clasificacion, $regla = '', $misma_regla_id = null, $aviso_dato = '')
    {
        $this->status_ia = 200;
        $this->texto_ia  = $this->json_de_clasificacion($clasificacion, $regla, $misma_regla_id, $aviso_dato);
    }

    /**
     * Cuántas requests llegaron a DeepSeek (con la variante de respaldo un fallo cuenta más de una).
     *
     * @return int
     */
    protected function llamadas_a_ia()
    {
        return count($this->solicitudes_ia);
    }

    /**
     * Todo lo que viajó a la IA en la última request (system + mensajes), como un solo texto, para
     * afirmar que ciertos textos «viajaron en el pedido».
     *
     * @return string
     */
    protected function ultimo_pedido_a_la_ia()
    {
        if (empty($this->solicitudes_ia)) {
            return '';
        }

        return json_encode(end($this->solicitudes_ia), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ------------------------------------------------------------------------------------------
    // Usuario autenticado
    // ------------------------------------------------------------------------------------------

    /**
     * Las próximas requests las hace el empleado E.
     *
     * @return void
     */
    protected function como_empleado()
    {
        $this->actingAs($this->empleado, 'web');
    }

    /**
     * Las próximas requests las hace un dueño (por defecto D).
     *
     * @param  User|null  $dueno
     * @return void
     */
    protected function como_dueno($dueno = null)
    {
        $this->actingAs($dueno ?: $this->comercio, 'web');
    }

    // ------------------------------------------------------------------------------------------
    // Mensajes
    // ------------------------------------------------------------------------------------------

    /**
     * Borrador del agente esperando confirmación (`source=ia`, `ai_status=a_confirmar`).
     *
     * @param  string  $body
     * @param  WhatsappChat|null  $chat  Por defecto C.
     * @return WhatsappChatMessage
     */
    protected function borrador($body, $chat = null)
    {
        return WhatsappChatHelper::store_pending_ai_message($chat ?: $this->chat, $body);
    }

    /**
     * Respuesta del agente que YA salió (`source=ia`, `ai_status=enviado`).
     *
     * @param  string  $body
     * @param  WhatsappChat|null  $chat  Por defecto C.
     * @return WhatsappChatMessage
     */
    protected function respuesta_enviada_del_agente($body, $chat = null)
    {
        return WhatsappChatHelper::store_outbound_ai_message($chat ?: $this->chat, $body, 'wamid.ENVIADO' . uniqid());
    }

    /**
     * Cuántos borradores esperan confirmación en el chat.
     *
     * @param  WhatsappChat|null  $chat  Por defecto C.
     * @return int
     */
    protected function borradores_pendientes($chat = null)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', ($chat ?: $this->chat)->id)
            ->where('ai_status', 'a_confirmar')
            ->count();
    }

    // ------------------------------------------------------------------------------------------
    // Tablas nuevas (se leen con DB::table para que el rojo sea «la tabla no existe»)
    // ------------------------------------------------------------------------------------------

    /**
     * Afirma que las tablas nuevas existen. Los tests «negativos» (0 correcciones) la llaman primero:
     * sin esto pasarían por el motivo equivocado (no hay tabla donde guardar nada).
     *
     * @return void
     */
    protected function afirmar_tablas_de_aprendizajes()
    {
        foreach (['whatsapp_agent_corrections', 'whatsapp_agent_rules', 'whatsapp_agent_rule_events'] as $tabla) {
            $this->assertTrue(Schema::hasTable($tabla), 'Falta la migración: la tabla ' . $tabla . ' no existe.');
        }
    }

    /**
     * Correcciones guardadas, más viejas primero.
     *
     * @param  int|null  $user_id  Dueño; por defecto D.
     * @return \Illuminate\Support\Collection
     */
    protected function correcciones($user_id = null)
    {
        $this->afirmar_tablas_de_aprendizajes();

        return DB::table('whatsapp_agent_corrections')
            ->where('user_id', $user_id ?: $this->comercio->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * La única corrección del dueño; falla si hay cero o más de una.
     *
     * @param  int|null  $user_id
     * @return object
     */
    protected function correccion_unica($user_id = null)
    {
        $filas = $this->correcciones($user_id);
        $this->assertCount(1, $filas, 'Tenía que haber exactamente UNA corrección guardada.');

        return $filas->first();
    }

    /**
     * Una corrección por id, leída fresca de la base.
     *
     * @param  int  $id
     * @return object|null
     */
    protected function correccion($id)
    {
        return DB::table('whatsapp_agent_corrections')->where('id', $id)->first();
    }

    /**
     * Reglas del dueño, más viejas primero.
     *
     * @param  int|null  $user_id  Dueño; por defecto D.
     * @return \Illuminate\Support\Collection
     */
    protected function reglas($user_id = null)
    {
        $this->afirmar_tablas_de_aprendizajes();

        return DB::table('whatsapp_agent_rules')
            ->where('user_id', $user_id ?: $this->comercio->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Una regla por id, leída fresca de la base.
     *
     * @param  int  $id
     * @return object|null
     */
    protected function regla($id)
    {
        return DB::table('whatsapp_agent_rules')->where('id', $id)->first();
    }

    /**
     * Eventos del historial de una regla, más viejos primero.
     *
     * @param  int  $regla_id
     * @return \Illuminate\Support\Collection
     */
    protected function eventos_de($regla_id)
    {
        return DB::table('whatsapp_agent_rule_events')
            ->where('whatsapp_agent_rule_id', $regla_id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Inserta una regla directo en la base (sin pasar por la IA).
     *
     * @param  array  $atributos  Pisa los valores por defecto (user_id D, estilo, propuesta, 1 vez).
     * @return int  Id de la regla.
     */
    protected function crear_regla(array $atributos = [])
    {
        $ahora = Carbon::now();

        return DB::table('whatsapp_agent_rules')->insertGetId(array_merge([
            'user_id'               => $this->comercio->id,
            'text'                  => 'Ofrecé separar el producto cuando el cliente confirma interés.',
            'classification'        => 'estilo',
            'status'                => 'propuesta',
            'times_corrected'       => 1,
            'proposed_by_user_id'   => $this->empleado->id,
            'decided_by_user_id'    => null,
            'decided_at'            => null,
            'source_correction_id'  => null,
            'created_at'            => $ahora,
            'updated_at'            => $ahora,
        ], $atributos));
    }

    /**
     * Inserta una corrección directo en la base (sin pasar por la captura ni la IA).
     *
     * @param  array  $atributos  Pisa los valores por defecto (user_id D, chat C, edición destilada).
     * @return int  Id de la corrección.
     */
    protected function crear_correccion(array $atributos = [])
    {
        $ahora = Carbon::now();

        return DB::table('whatsapp_agent_corrections')->insertGetId(array_merge([
            'user_id'               => $this->comercio->id,
            'created_by_user_id'    => $this->empleado->id,
            'whatsapp_chat_id'      => $this->chat->id,
            'kind'                  => 'edicion',
            'scope'                 => 'siempre',
            'agent_text'            => 'Sí, tenemos taladro percutor.',
            'human_text'            => '¡Hola! Sí, tenemos el taladro percutor Bosch. ¿Te lo separo?',
            'status'                => 'destilada',
            'classification'        => 'estilo',
            'distill_attempts'      => 1,
            'created_at'            => $ahora,
            'updated_at'            => $ahora,
        ], $atributos));
    }

    // ------------------------------------------------------------------------------------------
    // Saldo y esquema
    // ------------------------------------------------------------------------------------------

    /**
     * Deja el saldo mensual de IA del dueño D agotado: tope US$ 10 y 400.000 tokens de salida de
     * claude-opus-5 a US$ 25 el millón (mismo patrón que `85_Corte_por_saldo_agotado_Test`).
     *
     * @return void
     */
    protected function agotar_el_saldo_de_ia()
    {
        $this->comercio->plan_ia_tope_gasto_usd_mensual = 10;
        $this->comercio->plan_ia_precios = json_encode([
            'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
        ]);
        $this->comercio->save();

        AiTokenUsage::create([
            'user_id'                     => $this->comercio->id,
            'auth_user_id'                => $this->comercio->id,
            'proceso'                     => 'chat_mensaje',
            'proveedor'                   => 'anthropic',
            'modelo'                      => 'claude-opus-5',
            'input_tokens'                => 0,
            'output_tokens'               => 400000,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);
    }

    /**
     * Corre `$cuerpo` con una TABLA escondida (renombrada por una conexión aparte), para simular una
     * instalación con la API nueva y la migración todavía sin correr. Misma técnica que
     * `EscondeColumnas::sin_la_columna()`, que cierra la transacción del test: por eso el cuerpo tiene
     * que volver a armar su escenario (`preparar_aprendizajes()`) y la tabla se devuelve siempre.
     *
     * @param  string  $tabla
     * @param  \Closure  $cuerpo
     * @return void
     */
    protected function sin_la_tabla($tabla, \Closure $cuerpo)
    {
        $escondida = $tabla . '_escondida_por_el_test';

        DB::rollBack();

        $this->conexion_aparte_para_ddl()->exec('RENAME TABLE `' . $tabla . '` TO `' . $escondida . '`');

        DB::beginTransaction();

        try {

            $this->assertFalse(Schema::hasTable($tabla), 'El escenario no se armó: la base sigue viendo ' . $tabla . '.');

            $cuerpo();

        } finally {

            DB::rollBack();

            $this->conexion_aparte_para_ddl()->exec('RENAME TABLE `' . $escondida . '` TO `' . $tabla . '`');

            // Para que el rollback del tearDown de DatabaseTransactions tenga una transacción.
            DB::beginTransaction();
        }
    }
}
