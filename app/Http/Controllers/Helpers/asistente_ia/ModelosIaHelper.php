<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * El modelo de IA de cada TAREA, elegible por cliente desde el admin (misión modelos-ia-por-cliente,
 * 30/9/2026, pedido de Lucas: "elegir desde el admin, entrando en un cliente, el modelo de IA del
 * asistente, del bot de WhatsApp, de la verificación de imágenes y de la importación de Excel; por
 * defecto todo con DeepSeek").
 *
 * 🔴 MISIÓN producto-sin-anthropic (8/12/2026): DeepSeek es el ÚNICO proveedor. El catálogo ofrece sólo
 * `deepseek_flash` y `deepseek_pro`; las opciones `claude_*` que algún cliente tenga guardadas en su base se
 * NORMALIZAN al leer (OPCIONES_LEGADAS, la misma regla con la que DeepSeek mapea los ids `claude-*`:
 * Haiku/Sonnet → Flash, Opus → Pro) sin reescribir la fila, y un admin viejo que todavía las mande por PUT
 * tiene su valor aceptado y guardado ya normalizado. Sin clave de DeepSeek en la instalación `resolver()`
 * devuelve null (con un warning) y cada flujo hace lo que ya hacía "sin configurar": nunca llama a otro proveedor.
 *
 * Es el único lugar que sabe tres cosas:
 *
 * 1. EL CATÁLOGO DE OPCIONES (OPCIONES): un id por modelo con su proveedor, si ve imágenes y la clave de
 *    config de donde sale el id REAL del modelo. Los ids reales nunca se hardcodean: salen de
 *    config/services.php y se mueven por .env. Evidencia de las capacidades (api-docs.deepseek.com
 *    /quick_start/pricing, leída el 8/12/2026): Flash (`deepseek-flash`) ve imágenes; Pro
 *    (`deepseek-v4-pro`) razona y NO ve imágenes (contesta como si la foto no estuviera).
 *
 * 2. LAS TAREAS (TAREAS) y su default. El asistente no tiene columna propia: su opción se traduce a
 *    las dos columnas que ya usa el modal "Configurá tu asistente" (`agente_proveedor` +
 *    `agente_pensamiento`), así el dueño y el admin escriben lo mismo y "gana el último" sale solo
 *    (decisión 2 de Lucas). Las otras tres tienen su columna en el dueño (`ia_modelo_*`), con null =
 *    el default de la tarea, que vive en DEFAULTS_POR_TAREA (en código, no en la migración: moverlo
 *    es un deploy, no reescribir filas).
 *
 * 3. CON QUÉ SE LLAMA DE VERDAD (resolver()).
 *
 * Reusa ProveedorIaHelper (clave, cliente HTTP, URL, thinking, errores transitorios): este helper
 * decide QUÉ modelo, aquel sabe CÓMO se le habla al proveedor.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types, sin ?->.
 */
class ModelosIaHelper
{
    /** El asistente del dueño (chat del sistema y por WhatsApp): acciones, informes, cargas. */
    const TAREA_ASISTENTE = 'asistente';

    /** El bot de WhatsApp que les contesta a los clientes del negocio (WhatsappBotAiService). */
    const TAREA_WHATSAPP = 'whatsapp';

    /** La verificación de imágenes de la asignación automática (ArticleImageValidationService). */
    const TAREA_IMAGENES = 'imagenes';

    /** La importación de Excel: identificar columnas y la recomendación (los tres Ai*Analyzer). */
    const TAREA_EXCEL = 'excel';

    /**
     * La búsqueda masiva de peso y medidas en internet (misión medidas-masivas-catalogo, 27/10/2026):
     * una llamada barata por artículo que lee páginas web (DimensionSearch\ArticleDimensionSearchEngine).
     *
     * 🔴 A PROPÓSITO NO ESTÁ EN `TAREAS`: esa lista es la que el admin muestra y escribe (columnas
     * `ia_modelo_*` del dueño y el contrato `admin-sync/modelos-ia`), y esta tarea no tiene columna ni
     * pantalla en el admin. Usa el default de DEFAULTS_POR_TAREA (DeepSeek Flash, sin pensamiento).
     * Moverla a TAREAS (con su columna y su pantalla) es una misión del admin, no de esta.
     */
    const TAREA_BUSQUEDA_MEDIDAS = 'busqueda_medidas';

    /** Las tareas, en el orden en que se muestran en el admin. */
    const TAREAS = [self::TAREA_ASISTENTE, self::TAREA_WHATSAPP, self::TAREA_IMAGENES, self::TAREA_EXCEL];

    /** El nombre de cada tarea tal como lo lee una persona (lo muestra el admin). */
    const NOMBRES_DE_TAREA = [
        self::TAREA_ASISTENTE => 'Asistente del dueño',
        self::TAREA_WHATSAPP  => 'WhatsApp a clientes',
        self::TAREA_IMAGENES  => 'Verificación de imágenes',
        self::TAREA_EXCEL     => 'Importación de Excel',
    ];

    const DEEPSEEK_FLASH = 'deepseek_flash';
    const DEEPSEEK_PRO   = 'deepseek_pro';

    /**
     * El catálogo. `config_modelo` es la clave de config de donde sale el id real del modelo;
     * `profundo` dice si el thinking va prendido (Pro razona, Flash no).
     *
     * 🔴 `deepseek_pro` NO VE IMÁGENES (api-docs.deepseek.com: Flash "Vision: Supported", Pro "Not
     * supported") y DeepSeek no lo denuncia: contesta como si la foto no estuviera. Por eso no vale
     * para `imagenes` y, en WhatsApp, un turno con foto va al modelo de visión (ver resolver()).
     */
    const OPCIONES = [
        self::DEEPSEEK_FLASH => [
            'proveedor'     => ProveedorIaHelper::DEEPSEEK,
            'nombre'        => 'DeepSeek Flash',
            'config_modelo' => 'services.deepseek.model_agil',
            'vision'        => true,
            'profundo'      => false,
        ],
        self::DEEPSEEK_PRO => [
            'proveedor'     => ProveedorIaHelper::DEEPSEEK,
            'nombre'        => 'DeepSeek Pro',
            'config_modelo' => 'services.deepseek.model_profundo',
            'vision'        => false,
            'profundo'      => true,
        ],
    ];

    /**
     * Las opciones VIEJAS que un cliente puede tener guardadas (`users.ia_modelo_*`, o que un admin viejo
     * todavía manda por PUT) y a qué opción de DeepSeek corresponden. Es la misma regla con la que DeepSeek
     * mapea los ids de modelo `claude-*` (api-docs.deepseek.com/guides/anthropic_api, 8/12/2026): Haiku y
     * Sonnet → Flash, Opus → Pro. Se normaliza al LEER; la fila de la base no se reescribe. Para la tarea
     * `imagenes` (que no acepta Pro) cualquier opción vieja es Flash.
     */
    const OPCIONES_LEGADAS = [
        'claude_haiku'  => self::DEEPSEEK_FLASH,
        'claude_sonnet' => self::DEEPSEEK_FLASH,
        'claude_opus'   => self::DEEPSEEK_PRO,
    ];

    /**
     * El default de cada tarea (null en la columna = esto). Flash donde importa la latencia o hay
     * fotos; Pro en Excel, que es una llamada por archivo y donde un mapeo mal hecho ensucia un
     * catálogo entero (tabla "Flash o Pro, por tarea" del plan de la misión).
     */
    const DEFAULTS_POR_TAREA = [
        self::TAREA_ASISTENTE => self::DEEPSEEK_FLASH,
        self::TAREA_WHATSAPP  => self::DEEPSEEK_FLASH,
        self::TAREA_IMAGENES  => self::DEEPSEEK_FLASH,
        self::TAREA_EXCEL     => self::DEEPSEEK_PRO,
        self::TAREA_BUSQUEDA_MEDIDAS => self::DEEPSEEK_FLASH,
    ];

    /** La columna del dueño de cada tarea que tiene columna propia (el asistente no la tiene). */
    const COLUMNAS_POR_TAREA = [
        self::TAREA_WHATSAPP => 'ia_modelo_whatsapp',
        self::TAREA_IMAGENES => 'ia_modelo_imagenes',
        self::TAREA_EXCEL    => 'ia_modelo_excel',
    ];

    /**
     * La traducción de una opción del asistente a las dos columnas que usa el modal del dueño:
     * [agente_proveedor, agente_pensamiento]. Es biyectiva con los pensamientos válidos de cada
     * proveedor (ProveedorIaHelper::PENSAMIENTOS_POR_PROVEEDOR).
     */
    const ASISTENTE_POR_OPCION = [
        self::DEEPSEEK_FLASH => [ProveedorIaHelper::DEEPSEEK, 'agil'],
        self::DEEPSEEK_PRO   => [ProveedorIaHelper::DEEPSEEK, 'profundo'],
    ];

    /**
     * Avisos de "sin clave de DeepSeek" ya escritos en este proceso PHP, por "owner_id:tarea": uno por dueño y
     * tarea, no uno por llamada (una asignación de imágenes son cientos de llamadas y repetir el warning
     * entierra el log).
     *
     * @var array<string, bool>
     */
    protected static $avisados = [];

    /**
     * true si el id es una tarea conocida.
     *
     * @param  string  $tarea
     * @return bool
     */
    public static function es_tarea($tarea): bool
    {
        return in_array((string) $tarea, self::TAREAS, true);
    }

    /**
     * Las opciones que valen para una tarea, en el orden del catálogo. `imagenes` solo acepta las que
     * ven imágenes (sin `deepseek_pro`): es una tarea de visión pura y Pro contestaría sin mirar.
     *
     * @param  string  $tarea
     * @return array<int, string>
     */
    public static function opciones_validas($tarea): array
    {
        $validas = [];

        foreach (self::OPCIONES as $id => $opcion) {
            if ((string) $tarea === self::TAREA_IMAGENES && ! $opcion['vision']) {
                continue;
            }

            $validas[] = $id;
        }

        return $validas;
    }

    /**
     * El proveedor de una opción del catálogo ('' si la opción no existe).
     *
     * @param  string  $opcion
     * @return string
     */
    public static function proveedor_de_opcion($opcion): string
    {
        return isset(self::OPCIONES[(string) $opcion]) ? self::OPCIONES[(string) $opcion]['proveedor'] : '';
    }

    /**
     * Lleva una opción —del catálogo o VIEJA (`claude_*`)— a la opción de DeepSeek que vale para la tarea, o
     * null si no existe (un id desconocido sigue siendo un error). Es la normalización de OPCIONES_LEGADAS:
     * para la tarea `imagenes`, que no acepta Pro, una opción vieja que cae en Pro pasa a Flash.
     *
     * @param  string  $tarea
     * @param  mixed   $valor
     * @return string|null
     */
    public static function normalizar_opcion($tarea, $valor)
    {
        if (! is_string($valor)) {
            return null;
        }

        if (in_array($valor, self::opciones_validas($tarea), true)) {
            return $valor;
        }

        if (isset(self::OPCIONES_LEGADAS[$valor])) {
            $equivalente = self::OPCIONES_LEGADAS[$valor];

            return in_array($equivalente, self::opciones_validas($tarea), true) ? $equivalente : self::DEEPSEEK_FLASH;
        }

        return null;
    }

    /**
     * El valor CRUDO que el dueño tiene guardado para una tarea (`users.ia_modelo_*`), o null si no tiene
     * nada o si la tarea no tiene columna. El admin lo usa para mostrar «se usaba Claude Sonnet; ahora corre
     * DeepSeek Flash»: es la opción vieja, antes de normalizarla.
     *
     * @param  \App\Models\User|null  $owner
     * @param  string  $tarea
     * @return string|null
     */
    public static function opcion_guardada($owner, $tarea)
    {
        if (is_null($owner) || ! isset(self::COLUMNAS_POR_TAREA[(string) $tarea])) {
            return null;
        }

        $valor = (string) $owner->{self::COLUMNAS_POR_TAREA[(string) $tarea]};

        return $valor === '' ? null : $valor;
    }

    /**
     * El id REAL del modelo de una opción, leído de config. Si la clave de config viniera vacía
     * (config mal armada), cae al `services.<proveedor>.model` general: una tarea nunca queda sin
     * modelo. Mismo criterio que ProveedorIaHelper::modelo_o_general().
     *
     * @param  string  $opcion
     * @return string
     */
    public static function modelo_de_opcion($opcion): string
    {
        if (! isset(self::OPCIONES[(string) $opcion])) {
            return '';
        }

        $datos  = self::OPCIONES[(string) $opcion];
        $modelo = (string) config($datos['config_modelo']);

        if ($modelo === '') {
            $modelo = (string) config('services.deepseek.model');
        }

        return $modelo;
    }

    /**
     * La opción que el dueño tiene ELEGIDA para una tarea (o el default si no eligió o si lo guardado
     * no vale para esa tarea). Sin mirar las claves: es lo que se muestra y lo que se compara.
     *
     * Para el asistente se lee de `agente_proveedor` + `agente_pensamiento` con los mismos criterios
     * que ProveedorIaHelper (un 'equilibrado' guardado con DeepSeek es Flash, porque así corre).
     *
     * @param  \App\Models\User|null  $owner
     * @param  string  $tarea
     * @return string
     */
    public static function opcion_elegida($owner, $tarea): string
    {
        $tarea = (string) $tarea;

        if ($tarea === self::TAREA_ASISTENTE) {
            $proveedor   = ProveedorIaHelper::proveedor_elegido($owner);
            $pensamiento = ProveedorIaHelper::pensamiento_de($owner, $proveedor);

            return self::opcion_del_asistente($proveedor, $pensamiento);
        }

        $default = isset(self::DEFAULTS_POR_TAREA[$tarea]) ? self::DEFAULTS_POR_TAREA[$tarea] : self::DEEPSEEK_FLASH;

        if (is_null($owner) || ! isset(self::COLUMNAS_POR_TAREA[$tarea])) {
            return $default;
        }

        /* Lo guardado vale si es del catálogo o una opción VIEJA (claude_*): se normaliza al leer, sin escribir. */
        $normalizada = self::normalizar_opcion($tarea, (string) $owner->{self::COLUMNAS_POR_TAREA[$tarea]});

        return is_null($normalizada) ? $default : $normalizada;
    }

    /**
     * Con qué se llama DE VERDAD para una tarea: la opción elegida (normalizada) si la instalación tiene clave
     * de DeepSeek; sin clave, null (y un warning): no hay otro proveedor al que caer.
     *
     * `$necesita_vision`: el pedido lleva al menos un bloque `image`. Si la opción efectiva no ve
     * (solo `deepseek_pro`), la llamada va con el modelo de visión de DeepSeek
     * (ProveedorIaHelper::modelo_de_vision_de_deepseek(), Flash), igual que ya hace el asistente, con el
     * thinking de la opción elegida (Flash también razona).
     *
     * Para el asistente delega en ProveedorIaHelper::modelo_del_asistente(): el chat del dueño sigue sus dos
     * columnas; con una foto corre en el modelo de visión.
     *
     * @param  \App\Models\User|null  $owner
     * @param  string  $tarea
     * @param  bool  $necesita_vision
     * @return array|null  {tarea, opcion_elegida, opcion_efectiva, proveedor, modelo, thinking (array),
     *                     vision (bool: el modelo que corre ve), fallback (siempre false: ya no hay)};
     *                     null si la instalación no tiene la clave de DeepSeek.
     */
    public static function resolver($owner, $tarea, $necesita_vision = false)
    {
        $tarea   = (string) $tarea;
        $elegida = self::opcion_elegida($owner, $tarea);

        if (! ProveedorIaHelper::hay_credenciales(ProveedorIaHelper::DEEPSEEK)) {
            self::avisar_sin_clave($owner, $tarea, $elegida);

            return null;
        }

        if ($tarea === self::TAREA_ASISTENTE) {
            return self::resolver_asistente($owner, $elegida, $necesita_vision);
        }

        return self::resolucion_de_opcion($tarea, $elegida, $elegida, (bool) $necesita_vision, false);
    }

    /**
     * Valida y guarda en el dueño las opciones que vinieron (una tarea ausente no se toca). Todo se
     * valida ANTES de escribir nada: con un solo error no se guarda ninguna.
     *
     * 🔴 NO EXIGE QUE LA INSTALACIÓN TENGA LA CLAVE, a diferencia del PUT del modal del dueño: el admin
     * tiene que poder dejar DeepSeek elegido ANTES de cargar la clave en el .env del cliente (la
     * herramienta de flota la carga después). Mientras tanto la tarea queda "sin configurar" y el payload
     * del admin lo muestra (`efectiva: null`).
     *
     * Para el asistente escribe `agente_proveedor` + `agente_pensamiento` (ASISTENTE_POR_OPCION), las
     * mismas columnas que el PUT user/asistente-config: gana el último que escribe.
     *
     * @param  \App\Models\User  $owner
     * @param  array  $cambios  tarea => id de opción.
     * @return array  {ok: bool, errors: array<string, array<int, string>>}
     */
    public static function guardar($owner, array $cambios): array
    {
        $errores = [];

        foreach (self::TAREAS as $tarea) {
            if (! array_key_exists($tarea, $cambios)) {
                continue;
            }

            $valor   = $cambios[$tarea];
            $validas = self::opciones_validas($tarea);

            /* Una opción VIEJA (claude_*) de un admin sin actualizar vale: se guarda ya normalizada. */
            if (is_null(self::normalizar_opcion($tarea, $valor))) {
                $errores[$tarea] = [self::mensaje_de_opcion_invalida($tarea, $valor, $validas)];
            }
        }

        if (count($errores) > 0) {
            return ['ok' => false, 'errors' => $errores];
        }

        foreach (self::TAREAS as $tarea) {
            if (! array_key_exists($tarea, $cambios)) {
                continue;
            }

            $opcion = (string) self::normalizar_opcion($tarea, $cambios[$tarea]);

            if ($tarea === self::TAREA_ASISTENTE) {
                $owner->agente_proveedor = ProveedorIaHelper::DEEPSEEK;
                $pensamiento = self::ASISTENTE_POR_OPCION[$opcion][1];
                $owner->agente_pensamiento = in_array($pensamiento, ProveedorIaHelper::pensamientos_de(ProveedorIaHelper::DEEPSEEK), true)
                    ? $pensamiento
                    : ProveedorIaHelper::PENSAMIENTO_POR_DEFECTO;
                continue;
            }

            $owner->{self::COLUMNAS_POR_TAREA[$tarea]} = $opcion;
        }

        $owner->save();

        return ['ok' => true, 'errors' => []];
    }

    /**
     * El payload del contrato `GET|PUT admin-sync/modelos-ia` (ver el plan de la misión): el catálogo
     * con la disponibilidad de cada opción en esta instalación, y por tarea lo elegido, lo que vale y
     * lo que corre de verdad.
     *
     * `efectiva` es null si la instalación no tiene la clave de DeepSeek (la tarea queda "sin configurar").
     * `opcion_guardada` (campo opcional, misión producto-sin-anthropic) es el valor CRUDO de la columna del
     * dueño —p. ej. `claude_sonnet`— o null: el admin lo usa para decir «se usaba Claude Sonnet; ahora corre
     * DeepSeek Flash». `opcion` ya viene normalizada.
     *
     * @param  \App\Models\User|null  $owner
     * @return array
     */
    public static function payload_para_admin($owner): array
    {
        $opciones = [];

        foreach (self::OPCIONES as $id => $datos) {
            $opciones[] = [
                'id'         => $id,
                'proveedor'  => $datos['proveedor'],
                'nombre'     => $datos['nombre'],
                'modelo'     => self::modelo_de_opcion($id),
                'vision'     => (bool) $datos['vision'],
                'disponible' => ProveedorIaHelper::hay_credenciales($datos['proveedor']),
            ];
        }

        $tareas = [];

        foreach (self::TAREAS as $tarea) {
            $resolucion = self::resolver($owner, $tarea);

            $tareas[$tarea] = [
                'nombre'           => self::NOMBRES_DE_TAREA[$tarea],
                'opcion'           => self::opcion_elegida($owner, $tarea),
                'opcion_guardada'  => self::opcion_guardada($owner, $tarea),
                'opciones_validas' => self::opciones_validas($tarea),
                'efectiva'         => is_null($resolucion) ? null : [
                    'opcion'    => $resolucion['opcion_efectiva'],
                    'proveedor' => $resolucion['proveedor'],
                    'modelo'    => $resolucion['modelo'],
                    'fallback'  => (bool) $resolucion['fallback'],
                ],
            ];
        }

        return [
            'ok'       => true,
            'opciones' => $opciones,
            'tareas'   => $tareas,
        ];
    }

    /**
     * El texto de una respuesta de la API de Messages: el del PRIMER bloque `type = text`, o null
     * si no hay ninguno.
     *
     * 🔴 NO ES `content[0]['text']`, que es lo que leían los tres analizadores de Excel. Con el
     * thinking prendido (DeepSeek Pro, el default de la importación) el PRIMER bloque es `thinking`
     * —el razonamiento, sin clave `text`— y el texto de la respuesta viene después. Leer content[0]
     * daría null y la importación diría "la IA no pudo interpretar esta planilla" con una respuesta
     * perfectamente buena. Tampoco se concatenan todos los bloques `text`: el JSON que se espera es
     * uno solo, y pegarle un segundo bloque lo rompería.
     *
     * Un bloque que NO declara `type` pero trae `text` también cuenta como texto: es lo que devolvía
     * content[0]['text'] para un body así (varios tests de la importación lo arman de esa forma), y
     * no hay riesgo de confundirlo con un `thinking`, que siempre declara su tipo y lleva su
     * contenido en la clave `thinking`, no en `text`.
     *
     * @param  mixed  $body  El body decodificado de la respuesta.
     * @return string|null
     */
    public static function texto_de_respuesta($body)
    {
        if (! is_array($body) || ! isset($body['content']) || ! is_array($body['content'])) {
            return null;
        }

        foreach ($body['content'] as $bloque) {
            if (! is_array($bloque) || ! isset($bloque['text'])) {
                continue;
            }

            $tipo = isset($bloque['type']) ? (string) $bloque['type'] : 'text';

            if ($tipo === 'text') {
                return (string) $bloque['text'];
            }
        }

        return null;
    }

    /**
     * El objeto JSON que devolvió la IA adentro de su texto, tolerando lo que los modelos agregan
     * alrededor aunque el prompt pida "solo JSON". Devuelve el primer candidato que decodifica a un
     * array Y pasa `$es_valido` (la forma esperada por quien llama), o null si no hay ninguno.
     *
     * 🔴 POR QUÉ NO ALCANZA "DEL PRIMER `{` AL ÚLTIMO `}`" (lo que hacían los parsers de imágenes):
     * la comparación real Flash vs Haiku del 30/9/2026 mostró que DeepSeek Flash a veces escribe
     * PROSA antes del JSON ("Analizo las candidatas: ... {ejemplo} ..."). Si esa prosa trae una llave,
     * el recorte arranca en ella y el JSON queda ilegible: la candidata vuelve `sin_evaluar` aunque la
     * respuesta fuera buena. Y los analizadores de Excel directamente decodificaban el texto entero,
     * así que cualquier prosa los tiraba. Orden de búsqueda:
     *   1. El bloque cercado ```json ... ``` (o ``` ... ```), si existe: es lo que hace Haiku y es la
     *      señal más clara de dónde está el JSON.
     *   2. El texto entero (el caso de siempre: JSON pelado).
     *   3. Desde CADA `{` del texto, el objeto balanceado que abre (el escaneo respeta los strings,
     *      así una llave adentro de un "motivo" no corta nada), y si ese no sirve, desde esa `{`
     *      hasta la última `}`. Gana el primero que tenga la forma esperada: una `{ejemplo}` de la
     *      prosa decodifica mal o no pasa `$es_valido`, y se sigue con la próxima.
     *
     * @param  string  $texto
     * @param  callable|null  $es_valido  fn(array $candidato): bool. Null = cualquier array.
     * @return array|null
     */
    public static function extraer_json($texto, $es_valido = null)
    {
        $texto = trim((string) $texto);

        if ($texto === '') {
            return null;
        }

        $candidatos = [];

        /* 1. Bloques cercados con ``` (con o sin "json"), en orden. */
        if (preg_match_all('/```(?:json)?\s*(.*?)```/is', $texto, $cercados)) {
            foreach ($cercados[1] as $cercado) {
                $candidatos[] = trim($cercado);
            }
        }

        /* 2. El texto entero, sin las cercas de las puntas (el comportamiento de siempre). */
        $sin_cercas = preg_replace('/^```(?:json)?\s*/i', '', $texto);
        $sin_cercas = preg_replace('/\s*```$/', '', (string) $sin_cercas);
        $candidatos[] = trim((string) $sin_cercas);

        foreach ($candidatos as $candidato) {
            $decodificado = self::decodificar_si_sirve($candidato, $es_valido);

            if (! is_null($decodificado)) {
                return $decodificado;
            }
        }

        /* 3. Desde cada `{`: el objeto balanceado y, si no, hasta la última `}`. */
        $ultima = strrpos($texto, '}');
        $offset = 0;

        while (($inicio = strpos($texto, '{', $offset)) !== false) {
            $offset = $inicio + 1;

            $balanceado = self::objeto_balanceado($texto, $inicio);

            if (! is_null($balanceado)) {
                $decodificado = self::decodificar_si_sirve($balanceado, $es_valido);

                if (! is_null($decodificado)) {
                    return $decodificado;
                }
            }

            if ($ultima !== false && $ultima > $inicio) {
                $decodificado = self::decodificar_si_sirve(substr($texto, $inicio, $ultima - $inicio + 1), $es_valido);

                if (! is_null($decodificado)) {
                    return $decodificado;
                }
            }
        }

        return null;
    }

    /**
     * json_decode del candidato, solo si da un array y tiene la forma esperada.
     *
     * @param  string  $candidato
     * @param  callable|null  $es_valido
     * @return array|null
     */
    protected static function decodificar_si_sirve($candidato, $es_valido)
    {
        if ($candidato === '' || $candidato[0] !== '{') {
            return null;
        }

        $decodificado = json_decode($candidato, true);

        if (! is_array($decodificado)) {
            return null;
        }

        if (! is_null($es_valido) && ! call_user_func($es_valido, $decodificado)) {
            return null;
        }

        return $decodificado;
    }

    /**
     * El objeto `{...}` balanceado que abre la llave de la posición `$inicio`, o null si no cierra.
     * Las llaves adentro de strings JSON (con sus escapes) no cuentan. Trabaja por bytes: las llaves,
     * las comillas y la barra son ASCII y en UTF-8 ningún byte de un carácter multibyte coincide con
     * ellas, así que no parte caracteres.
     *
     * @param  string  $texto
     * @param  int  $inicio
     * @return string|null
     */
    protected static function objeto_balanceado($texto, $inicio)
    {
        $profundidad = 0;
        $en_string   = false;
        $escapado    = false;
        $largo       = strlen($texto);

        for ($i = $inicio; $i < $largo; $i++) {
            $caracter = $texto[$i];

            if ($en_string) {
                if ($escapado) {
                    $escapado = false;
                } elseif ($caracter === '\\') {
                    $escapado = true;
                } elseif ($caracter === '"') {
                    $en_string = false;
                }

                continue;
            }

            if ($caracter === '"') {
                $en_string = true;
            } elseif ($caracter === '{') {
                $profundidad++;
            } elseif ($caracter === '}') {
                $profundidad--;

                if ($profundidad === 0) {
                    return substr($texto, $inicio, $i - $inicio + 1);
                }
            }
        }

        return null;
    }

    /**
     * true si un error de la importación de Excel es TRANSITORIO ("el servicio no está disponible,
     * esperá unos segundos") y no un rechazo. Lo usan los tres Ai*Analyzer.
     *
     * Es la regla de DeepSeek (ProveedorIaHelper::es_error_transitorio()): DeepSeek saturado contesta
     * 429/500/503 sin `overloaded_error` ni 529, y el usuario tiene que leer "no disponible, esperá unos
     * segundos" y no "rechazó el pedido". El parámetro `$proveedor` se conserva por compatibilidad con los
     * llamadores (ya no hay otro proveedor).
     *
     * @param  \Illuminate\Http\Client\Response  $response
     * @param  string  $proveedor
     * @return bool
     */
    public static function error_transitorio_de_importacion($response, $proveedor): bool
    {
        // 408 y 504 (timeout del lado del proveedor) también son "no disponible" en la importación;
        // se suman acá y no en es_error_transitorio(), que comparte el asistente.
        return ProveedorIaHelper::es_error_transitorio($response)
            || in_array((int) $response->status(), [408, 504], true);
    }

    /**
     * Segundos del presupuesto total de un análisis de importación (RunExcelAnalysisJob tiene
     * `$timeout = 900`): 840 deja 60 s de margen para leer la respuesta y guardar el resultado. Ahí
     * tienen que entrar el pedido a Pro y, si falla, el reintento con Flash.
     */
    const PRESUPUESTO_IMPORTACION_SEGUNDOS = 840;

    /** Piso del timeout del reintento con Flash: menos que esto no alcanza ni para una planilla chica. */
    const TIMEOUT_MINIMO_RESPALDO_SEGUNDOS = 30;

    /**
     * Llama a la IA de una importación de Excel (artículos, clientes o proveedores) y devuelve
     * [respuesta, modelo con el que se contestó].
     *
     * 🔴 RESPALDO A FLASH (misión excel-ia-respaldo-flash, 10/11/2026, soporte de Mayorista de Pesca):
     * con una planilla de ~1.100 filas DeepSeek Pro agotaba los 120 s de timeout, y el respaldo que
     * trae ProveedorIaHelper::pedir_mensaje() (reservar 1/4 del timeout para la otra variante) dejaba a
     * Flash con 30 s: también fallaba. Acá el orden es otro:
     *
     * 1. Se llama al modelo resuelto con el TIMEOUT COMPLETO y sin el respaldo interno
     *    (`permitir_respaldo = false`): Pro tiene todo el tiempo que se le dio.
     * 2. Solo si el modelo efectivo es DeepSeek Pro y falló de forma transitoria (se cortó o venció la
     *    conexión, 408, 504 o un error que ProveedorIaHelper::es_error_transitorio() cuenta como
     *    saturación) se reintenta UNA vez con Flash: sin razonamiento y con el techo de salida base.
     *    Flash tiene timeout propio: lo que le queda del presupuesto del job, con un piso, sin pasar
     *    nunca del timeout configurado.
     *
     * Un error NO transitorio (clave, saldo, pedido inválido) no se reintenta: con Flash fallaría igual.
     * Anthropic y Flash elegido hacen una sola llamada, como siempre.
     *
     * Si Flash también falla, ConnectionException se propaga y una respuesta fallida se devuelve tal
     * cual, así el analizador usa sus mensajes de siempre.
     *
     * @param  array  $ia  Lo que devolvió resolver() para la tarea Excel.
     * @param  int    $timeout  Timeout configurado para una llamada (segundos).
     * @param  array  $payload  El pedido armado para el modelo resuelto.
     * @param  int    $max_tokens_sin_razonamiento  Techo de salida base del analizador (con el factor
     *                                              de reintento ya aplicado), para el pedido a Flash.
     * @return array  [\Illuminate\Http\Client\Response, string]  La respuesta y el modelo que contestó.
     *
     * @throws \Illuminate\Http\Client\ConnectionException  Si la conexión falla y no hay respaldo, o si falla también el respaldo.
     */
    public static function pedir_importacion(array $ia, int $timeout, array $payload, int $max_tokens_sin_razonamiento): array
    {
        // Momento de inicio: de acá se descuenta lo gastado para el presupuesto del respaldo.
        $inicio = hrtime(true);

        // Solo DeepSeek Pro tiene a Flash como respaldo; cualquier otra combinación llama una sola vez.
        $tiene_respaldo = isset($ia['proveedor'], $ia['opcion_efectiva'])
            && (string) $ia['proveedor'] === ProveedorIaHelper::DEEPSEEK
            && (string) $ia['opcion_efectiva'] === self::DEEPSEEK_PRO;

        // Motivo del cambio a Flash, para el log (null mientras no haya falla).
        $motivo = null;

        try {
            [$respuesta, $modelo] = ProveedorIaHelper::pedir_mensaje((string) $ia['proveedor'], $timeout, $payload, false);
        } catch (ConnectionException $e) {
            if (! $tiene_respaldo) {
                throw $e;
            }

            $motivo = 'conexion';
        }

        if (is_null($motivo)) {
            // Contestó: se respalda solo si es una falla transitoria (saturación o timeout del lado del proveedor).
            $falla_transitoria = ! $respuesta->successful()
                && self::error_transitorio_de_importacion($respuesta, ProveedorIaHelper::DEEPSEEK);

            if (! $tiene_respaldo || ! $falla_transitoria) {
                return [$respuesta, $modelo];
            }

            $motivo = 'http_' . (int) $respuesta->status();
        }

        // Segundos que ya se gastaron con Pro y timeout del reintento: lo que queda del job, con piso, sin pasar del configurado.
        $gastados         = (int) ceil((hrtime(true) - $inicio) / 1e9);
        $timeout_respaldo = min(
            $timeout,
            max(self::TIMEOUT_MINIMO_RESPALDO_SEGUNDOS, self::PRESUPUESTO_IMPORTACION_SEGUNDOS - $gastados)
        );

        // El pedido a Flash: mismo contenido, su modelo, sin razonamiento y con el techo de salida base.
        $modelo_flash                = self::modelo_de_opcion(self::DEEPSEEK_FLASH);
        $payload_flash               = $payload;
        $payload_flash['model']      = $modelo_flash;
        $payload_flash['max_tokens'] = $max_tokens_sin_razonamiento;
        unset($payload_flash['thinking']);
        $payload_flash = ProveedorIaHelper::agregar_thinking($payload_flash, ProveedorIaHelper::thinking_de_deepseek(false));

        Log::warning('Importación con IA: DeepSeek Pro falló, se reintenta con Flash.', [
            'motivo'             => $motivo,
            'modelo_inicial'     => (string) $payload['model'],
            'modelo_de_respaldo' => $modelo_flash,
            'segundos_gastados'  => $gastados,
            'timeout_respaldo'   => $timeout_respaldo,
        ]);

        // Un único reintento, sin respaldo interno: si falla, la excepción o la respuesta llegan al analizador.
        return ProveedorIaHelper::pedir_mensaje(ProveedorIaHelper::DEEPSEEK, $timeout_respaldo, $payload_flash, false);
    }

    /**
     * Timeout del reintento por corte de la importación con IA (la respuesta llegó cortada por el
     * techo de salida y se repite el pedido con el doble de techo). Tiene plazo PROPIO: el doble del
     * timeout configurado, recortado a lo que queda del presupuesto del análisis. No hereda el
     * remanente del primer pedido (con un primer pedido rápido, ese remanente era de unos pocos
     * segundos y el reintento moría antes de empezar).
     *
     * @param  int  $timeout  Timeout configurado para una llamada (segundos).
     * @param  int  $factor  Multiplicador del reintento (2 = el reintento por corte).
     * @param  int  $segundos_gastados  Segundos que ya consumió el análisis (el primer pedido).
     * @return int  Timeout en segundos, o 0 si no queda tiempo (menos del piso de TIMEOUT_MINIMO_RESPALDO_SEGUNDOS).
     */
    public static function timeout_del_reintento_por_corte(int $timeout, int $factor, int $segundos_gastados): int
    {
        // Lo que queda del presupuesto total del análisis.
        $restante = self::PRESUPUESTO_IMPORTACION_SEGUNDOS - $segundos_gastados;

        // Con menos del piso no alcanza ni para una planilla chica: no se pide.
        if ($restante < self::TIMEOUT_MINIMO_RESPALDO_SEGUNDOS) {
            return 0;
        }

        return min($timeout * $factor, $restante);
    }

    /**
     * La IA con la que se hace el reintento por corte. Si el modelo era DeepSeek Pro con razonamiento
     * prendido pasa a Flash sin razonamiento: el razonamiento de DeepSeek no tiene tope propio y puede
     * volver a gastarse el techo pensando; Flash sólo escribe el JSON, más rápido y más barato. En
     * cualquier otro caso (Anthropic, Flash elegido, Pro con razonamiento apagado) devuelve la misma
     * IA, sin tocar: mismo modelo, techo doble.
     *
     * @param  array  $ia  Lo que devolvió resolver() para la tarea Excel.
     * @return array  La misma $ia, o la resolución de Flash sin thinking.
     */
    public static function ia_del_reintento_por_corte(array $ia): array
    {
        // Sólo DeepSeek Pro con thinking enabled cambia de modelo.
        $es_pro_con_razonamiento = isset($ia['proveedor'], $ia['opcion_efectiva'])
            && (string) $ia['proveedor'] === ProveedorIaHelper::DEEPSEEK
            && (string) $ia['opcion_efectiva'] === self::DEEPSEEK_PRO
            && is_array($ia['thinking'] ?? null)
            && isset($ia['thinking']['type'])
            && (string) $ia['thinking']['type'] === 'enabled';

        if (! $es_pro_con_razonamiento) {
            return $ia;
        }

        return self::resolucion_de_opcion(
            $ia['tarea'],
            $ia['opcion_elegida'],
            self::DEEPSEEK_FLASH,
            false,
            (bool) $ia['fallback']
        );
    }

    /**
     * El dueño del comercio de un usuario: él mismo si no tiene `owner_id`, si no su dueño. La
     * configuración de modelos vive en la fila del dueño; los servicios reciben un user_id que casi
     * siempre ya es el del dueño, pero no cuesta nada asegurarlo.
     *
     * @param  int|null  $user_id
     * @return \App\Models\User|null
     */
    public static function dueno_de($user_id)
    {
        if (is_null($user_id) || (int) $user_id <= 0) {
            return null;
        }

        $user = User::find((int) $user_id);

        if (is_null($user)) {
            return null;
        }

        if (! empty($user->owner_id)) {
            $dueno = User::find((int) $user->owner_id);

            return is_null($dueno) ? $user : $dueno;
        }

        return $user;
    }

    /**
     * La opción del catálogo que corresponde a un par (proveedor, pensamiento) del asistente.
     *
     * @param  string  $proveedor
     * @param  string  $pensamiento
     * @return string
     */
    protected static function opcion_del_asistente($proveedor, $pensamiento): string
    {
        foreach (self::ASISTENTE_POR_OPCION as $opcion => $par) {
            if ($par[0] === (string) $proveedor && $par[1] === (string) $pensamiento) {
                return $opcion;
            }
        }

        /* No debería pasar (pensamiento_de() ya normaliza); el default de la tarea. */
        return self::DEFAULTS_POR_TAREA[self::TAREA_ASISTENTE];
    }

    /**
     * resolver() para el asistente: delega en ProveedorIaHelper (sin cambiar nada del chat del dueño)
     * y traduce su resultado a la forma común.
     *
     * @param  \App\Models\User|null  $owner
     * @param  string  $elegida
     * @param  bool  $necesita_vision
     * @return array|null
     */
    protected static function resolver_asistente($owner, $elegida, $necesita_vision)
    {
        $eleccion = ProveedorIaHelper::modelo_del_asistente($owner, (bool) $necesita_vision);

        $efectiva = self::opcion_del_asistente($eleccion['proveedor'], $eleccion['pensamiento']);

        return [
            'tarea'           => self::TAREA_ASISTENTE,
            'opcion_elegida'  => $elegida,
            'opcion_efectiva' => $efectiva,
            'proveedor'       => $eleccion['proveedor'],
            'modelo'          => $eleccion['modelo'],
            'thinking'        => $eleccion['thinking'],
            'vision'          => $necesita_vision || self::OPCIONES[$efectiva]['vision'],
            'fallback'        => false,
        ];
    }

    /**
     * La resolución de una opción del catálogo que efectivamente se va a llamar, con la guarda de
     * visión de DeepSeek Pro.
     *
     * @param  string  $tarea
     * @param  string  $elegida
     * @param  string  $efectiva
     * @param  bool  $necesita_vision
     * @param  bool  $fallback
     * @return array
     */
    protected static function resolucion_de_opcion($tarea, $elegida, $efectiva, $necesita_vision, $fallback): array
    {
        $datos     = self::OPCIONES[$efectiva];
        $proveedor = $datos['proveedor'];
        $modelo    = self::modelo_de_opcion($efectiva);
        $vision    = (bool) $datos['vision'];

        if ($necesita_vision && ! $vision) {
            /*
             * 🔴 Pro no ve y DeepSeek no avisa: la foto viajaría y la respuesta la ignoraría. Ese
             * turno va al modelo con visión, como el asistente. El thinking sigue siendo el de la
             * opción elegida (abajo), porque Flash también razona.
             */
            $modelo = ProveedorIaHelper::modelo_de_vision_de_deepseek();
            $vision = true;
        }

        /* El thinking de la opción: Pro razona (enabled), Flash no (disabled). */
        $thinking = ProveedorIaHelper::thinking_de_deepseek((bool) $datos['profundo']);

        return [
            'tarea'           => (string) $tarea,
            'opcion_elegida'  => (string) $elegida,
            'opcion_efectiva' => (string) $efectiva,
            'proveedor'       => $proveedor,
            'modelo'          => $modelo,
            'thinking'        => $thinking,
            'vision'          => $vision,
            'fallback'        => (bool) $fallback,
        ];
    }

    /**
     * Warning de "esta instalación no tiene la clave de DeepSeek": la tarea queda sin configurar y NO hay otro
     * proveedor al que caer. Uno por dueño y tarea por proceso PHP.
     *
     * @param  \App\Models\User|null  $owner
     * @param  string  $tarea
     * @param  string  $elegida
     * @return void
     */
    protected static function avisar_sin_clave($owner, $tarea, $elegida)
    {
        $clave = (is_null($owner) ? 0 : (int) $owner->id) . ':' . $tarea;

        if (isset(self::$avisados[$clave])) {
            return;
        }

        self::$avisados[$clave] = true;

        Log::warning(
            'ModelosIaHelper: la tarea ' . $tarea . ' tiene elegido ' . $elegida . ' pero esta instalación no tiene la clave '
            . 'de DeepSeek (DEEPSEEK_API_KEY): la tarea queda sin configurar.',
            [
                'owner_id' => is_null($owner) ? null : $owner->id,
                'tarea'    => $tarea,
                'elegida'  => $elegida,
            ]
        );
    }

    /**
     * El mensaje de un 422 por opción inválida para una tarea.
     *
     * @param  string  $tarea
     * @param  mixed  $valor
     * @param  array  $validas
     * @return string
     */
    protected static function mensaje_de_opcion_invalida($tarea, $valor, array $validas): string
    {
        $mostrado = is_scalar($valor) ? (string) $valor : gettype($valor);

        if ($tarea === self::TAREA_IMAGENES && $mostrado === self::DEEPSEEK_PRO) {
            return 'DeepSeek Pro no ve imágenes: la verificación de imágenes necesita un modelo con visión. '
                 . 'Elegí una de: ' . implode(', ', $validas) . '.';
        }

        return 'La opción "' . $mostrado . '" no existe o no vale para ' . self::NOMBRES_DE_TAREA[$tarea]
             . '. Elegí una de: ' . implode(', ', $validas) . '.';
    }
}
