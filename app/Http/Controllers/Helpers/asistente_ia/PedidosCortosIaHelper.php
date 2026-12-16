<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * PEDIDOS CORTOS DEL DUEÑO (misión asistente-diario-20261211: L2, y las bajas L7/L8).
 *
 * Reúne las notas que viajan pegadas al último mensaje de la persona cuando el pedido es tan corto que el modelo no tiene a qué agarrarse,
 * y la guarda que corrige el texto en que el modelo inventa una falla técnica. Nunca lanza: si algo falla, no hay nota y el turno sigue como
 * antes. Nunca confirma ni carga nada: sólo le da contexto al modelo (la carga sigue su camino de siempre, con todas las guardas).
 *
 * 🔴 EL CASO REAL DE L2 (Truvari, conversación 148, mensajes 1162-1171): el dueño le pidió costo 57.250 al «WHISKY JACK DANIELS GENTLEMAN 750»
 * (edición confirmada), preguntó por el margen («Tiene *20 %* de margen…») y dijo «Ponele el 25, no el 20.». El asistente contestó «No pude
 * cambiarlo: el proceso no llegó a ejecutarse. Puede deberse a que la memoria se cortó…» sin llamar a ninguna herramienta; con «Poné 25% de
 * margen.» anduvo. Ese texto no sale del código: lo escribió el modelo. Acá se hace lo que sí se puede: decirle de qué artículo habla un pedido
 * elíptico (el de la edición más nueva de la charla) y reintentar si igual se excusa con una falla que no existió.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class PedidosCortosIaHelper
{
    /** Nombre de la guarda de veracidad: el texto dice que algo falló pero el turno no llamó a ninguna herramienta. */
    const GUARDA_FALLA_INVENTADA = 'falla_inventada';

    /** Largo máximo (en caracteres) de un pedido para considerarlo una corrección corta. */
    const LARGO_MAXIMO_DEL_PEDIDO = 60;

    /** Cuántos mensajes del asistente hacia atrás se mira para encontrar el artículo recién tocado. */
    const MENSAJES_DEL_ASISTENTE_A_MIRAR = 3;

    /** Hasta cuántos minutos atrás se tocó el artículo para que «Ponele el 25» sea sobre él. */
    const MINUTOS_DE_LA_EDICION = 30;

    /**
     * Las únicas palabras de 4 letras o más que puede tener un pedido elíptico. Si trae otra («Ponele 25 al Rutini»), nombra otra cosa: no
     * es una corrección sobre el artículo de recién y no hay nota.
     */
    const PALABRAS_DE_UNA_CORRECCION = [
        'margen', 'costo', 'precio', 'stock', 'unidades', 'unidad', 'porciento', 'ciento', 'pesos', 'ponele', 'pone', 'ponelo', 'dejalo',
        'dejale', 'cambialo', 'subilo', 'bajalo', 'mejor', 'que', 'sea',
    ];

    /** Frases (normalizadas) con las que el modelo se excusa con una falla técnica que no existió. */
    const FALLAS_TECNICAS_DICHAS = [
        'no llego a ejecutarse', 'el proceso no llego', 'la memoria se corto', 'se corto la memoria',
    ];

    /** Frases (normalizadas) de una falla técnica que sólo cuentan junto a un «no pude». */
    const FALLAS_TECNICAS_CON_NO_PUDE = ['falla tecnica', 'error tecnico', 'problema tecnico', 'no se pudo ejecutar'];

    /**
     * Normaliza un texto para compararlo: minúsculas, sin tildes y con los espacios colapsados.
     *
     * @param  string  $texto
     * @return string
     */
    public static function normalizar($texto)
    {
        $ascii = Str::ascii(mb_strtolower((string) $texto, 'UTF-8'));

        return trim((string) preg_replace('/\s+/u', ' ', $ascii));
    }

    /**
     * El último mensaje de la persona anterior al assistant que se está generando.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  El assistant del turno.
     * @return \App\Models\AiMessage|null
     */
    protected static function ultimo_de_la_persona(AiConversation $conversation, AiMessage $assistant)
    {
        return AiMessage::where('ai_conversation_id', $conversation->id)
                        ->where('rol', 'user')
                        ->where('id', '<', $assistant->id)
                        ->orderBy('id', 'DESC')
                        ->first();
    }

    /**
     * true si el pedido es una corrección corta y elíptica: «Ponele el 25, no el 20», «mejor 30», «dejalo en 15 %».
     *
     * Mide ≤ 60 caracteres, trae un número, empieza con un verbo de corrección (o es la forma «el N, no el M») y no trae ninguna otra palabra
     * de 4 letras o más que las de PALABRAS_DE_UNA_CORRECCION: si nombra otra cosa, no es elíptico.
     *
     * @param  string  $pedido  El texto de la persona.
     * @return bool
     */
    public static function es_una_correccion_corta($pedido)
    {
        $largo = mb_strlen(trim((string) $pedido));

        if ($largo === 0 || $largo > self::LARGO_MAXIMO_DEL_PEDIDO) {

            return false;
        }

        $normalizado = trim(self::normalizar($pedido), " \t\n\r\0\x0B.!¡?¿");

        if (!preg_match('/\d/', $normalizado)) {

            return false;
        }

        $verbo = '/^(?:ponele|pone|ponelo|dejalo en|dejale|cambialo a|subilo a|bajalo a|que sea|mejor)\b/u';
        $forma_no = '/^(?:(?:el|la|a|en)\s+)?\d+(?:[.,]\d+)?\s*%?\s*,?\s*no\s+(?:(?:el|la|a|en)\s+)?\d+(?:[.,]\d+)?\s*%?$/u';

        if (!preg_match($verbo, $normalizado) && !preg_match($forma_no, $normalizado)) {

            return false;
        }

        // Ninguna otra palabra de 4 letras o más: si nombra otra cosa, no es una corrección elíptica.
        if (preg_match_all('/[a-z]{4,}/u', $normalizado, $palabras)) {

            foreach ($palabras[0] as $palabra) {

                if (!in_array($palabra, self::PALABRAS_DE_UNA_CORRECCION, true)) {

                    return false;
                }
            }
        }

        return true;
    }

    /**
     * La nota para el último mensaje de la persona si es una corrección corta sobre el artículo que se tocó hace poco, o null.
     *
     * El artículo es el de la edición más nueva (`tipo edicion`, clave `edicion:article:<id>`, no descartada) de los últimos 3 mensajes del
     * asistente y de los últimos 30 minutos: sale de las tarjetas, no de adivinar un nombre en el texto.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  El assistant que se está generando.
     * @return string|null  La nota, o null si no hay.
     */
    public static function nota_de_correccion_corta(AiConversation $conversation, AiMessage $assistant)
    {
        try {

            $ultimo = self::ultimo_de_la_persona($conversation, $assistant);

            if (is_null($ultimo) || !self::es_una_correccion_corta($ultimo->contenido)) {

                return null;
            }

            // Los últimos mensajes del asistente (sin el que se está generando), del más nuevo al más viejo.
            $anteriores = AiMessage::where('ai_conversation_id', $conversation->id)
                                   ->where('rol', 'assistant')
                                   ->where('id', '<', $assistant->id)
                                   ->orderBy('id', 'DESC')
                                   ->limit(self::MENSAJES_DEL_ASISTENTE_A_MIRAR)
                                   ->get(['id', 'contenido']);

            if (!count($anteriores)) {

                return null;
            }

            $edicion = AiMessageAction::where('ai_conversation_id', $conversation->id)
                                      ->where('tipo', AiMessageAction::TIPO_EDICION)
                                      ->where('clave', 'LIKE', 'edicion:article:%')
                                      ->where('estado', '!=', AiMessageAction::ESTADO_DESCARTADA)
                                      ->whereIn('ai_message_id', $anteriores->pluck('id')->all())
                                      ->where('created_at', '>=', Carbon::now()->subMinutes(self::MINUTOS_DE_LA_EDICION))
                                      ->orderBy('id', 'DESC')
                                      ->first();

            if (is_null($edicion)) {

                return null;
            }

            $article_id = (int) substr((string) $edicion->clave, strlen('edicion:article:'));

            $articulo = $article_id > 0 ? Article::where('id', $article_id)->where('user_id', $conversation->user_id)->first() : null;

            if (is_null($articulo)) {

                return null;
            }

            $pedido = trim((string) $ultimo->contenido);

            $campo = self::campo_de_la_correccion($pedido, (string) $anteriores[0]->contenido);

            preg_match('/\d+(?:[.,]\d+)?/', $pedido, $numero);
            $nuevo = isset($numero[0]) ? $numero[0] : '';

            $sobre_el_campo = '';

            if ($campo === 'margen') {
                $sobre_el_campo = '; el campo es el margen: el valor nuevo es ' . $nuevo . ' %';
            } elseif ($campo === 'costo') {
                $sobre_el_campo = '; el campo es el costo: el valor nuevo es ' . $nuevo;
            } elseif ($campo === 'precio') {
                $sobre_el_campo = '; el campo es el precio de venta: el valor nuevo es ' . $nuevo;
            }

            return '[El sistema: «' . $pedido . '» es una corrección corta sobre el artículo «' . $articulo->name . '» (id ' . (int) $articulo->id
                . ') que se tocó recién en esta charla' . $sobre_el_campo . '. Armá ahora el cambio con proponer_edicion sobre ese id; no hace falta '
                . 'buscarlo ni preguntar. No digas que algo falló ni que el proceso no se ejecutó: no hubo ninguna falla.]';

        } catch (\Throwable $e) {

            Log::warning('PedidosCortosIaHelper: no se pudo armar la nota de la corrección corta; el turno sigue sin ella.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * A qué campo se refiere una corrección corta: margen, costo, precio o '' si no se sabe.
     *
     * Primero lo que dice el pedido («%» o «margen»; «costo»; «precio»); si no, lo que dijo el asistente junto al número viejo («20 %» es el
     * margen; «costo $ 20» el costo) y, si tampoco, de qué venía hablando.
     *
     * @param  string  $pedido  Lo que escribió la persona.
     * @param  string  $ultimo_del_asistente  Lo último que dijo el asistente.
     * @return string  'margen' | 'costo' | 'precio' | ''
     */
    protected static function campo_de_la_correccion($pedido, $ultimo_del_asistente)
    {
        $pedido_normalizado = self::normalizar($pedido);

        if (mb_strpos($pedido_normalizado, '%') !== false || mb_strpos($pedido_normalizado, 'margen') !== false) {

            return 'margen';
        }

        if (mb_strpos($pedido_normalizado, 'costo') !== false) {

            return 'costo';
        }

        if (mb_strpos($pedido_normalizado, 'precio') !== false) {

            return 'precio';
        }

        $asistente = self::normalizar($ultimo_del_asistente);

        // El número viejo («no el 20») junto a un «%» en lo que dijo el asistente: es el margen.
        if (preg_match('/no\s+(?:(?:el|la|a|en)\s+)?(\d+(?:[.,]\d+)?)/u', $pedido_normalizado, $viejo)) {

            $numero = preg_quote($viejo[1], '/');

            if (preg_match('/\b' . $numero . '\s*%/u', $asistente)) {

                return 'margen';
            }

            if (preg_match('/costo[^.]{0,25}\b' . $numero . '\b/u', $asistente)) {

                return 'costo';
            }
        }

        foreach (['margen', 'costo', 'precio'] as $palabra) {

            if (mb_strpos($asistente, $palabra) !== false) {

                return $palabra;
            }
        }

        return '';
    }

    /** T5 / S5: hasta cuántos minutos atrás vale que la persona haya dicho «consumidor final». */
    const MINUTOS_DEL_CONSUMIDOR_FINAL = 30;

    /**
     * La nota «ya dijo que va a Consumidor Final» (misión asistente-diario-20261216, T5, S5).
     *
     * 🔴 San Cayetano, conversación 116 (mensajes 311-316): «Presupuesto a nombre de consumidor final…» y dos mensajes después el asistente seguía pidiendo
     * «el nombre del cliente»: Ernesto tuvo que repetir «Ponele consumidor final». Viaja si un mensaje de LA PERSONA de los últimos 30 minutos lo dice
     * (no el asistente, ni una tarea programada, ni una pregunta; sin un «no» en las 3 palabras de antes ni en su cláusula), la última mención no lo niega,
     * no nombró después a otro cliente («a nombre de Juan», «el cliente es…») y no se confirmó después un presupuesto ni una venta. Sólo da contexto: el
     * presupuesto sigue esperando el sí de siempre.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  El assistant que se está generando.
     * @return string|null
     */
    public static function nota_de_consumidor_final(AiConversation $conversation, AiMessage $assistant)
    {
        try {
            if (!$assistant->acciones_habilitadas) {
                return null;
            }

            $mensajes = AiMessage::where('ai_conversation_id', $conversation->id)->where('rol', 'user')->where('id', '<', $assistant->id)
                ->where('created_at', '>=', Carbon::now()->subMinutes(self::MINUTOS_DEL_CONSUMIDOR_FINAL))
                ->where(function ($q) {
                    $q->whereNull('tipo')->orWhere('tipo', '!=', AiMessage::TIPO_TAREA_PROGRAMADA);
                })
                ->orderBy('id', 'DESC')->limit(15)->get(['id', 'contenido']);

            $dicho = null;

            // La mención más reciente manda: si la niega, aunque antes lo hubiera dicho, no hay nota. Y sólo cuenta como DESTINATARIO de la carga (ronda 2, H9):
            // «ventas de consumidor final» es una consulta, no el cliente de un presupuesto.
            foreach ($mensajes as $mensaje) {
                $dice = self::dice_consumidor_final($mensaje->contenido);

                if ($dice === false) {
                    return null;
                }

                if ($dice === 'otra_cosa' && self::contesta_el_cliente_que_preguntaron($conversation, $mensaje)) {
                    $dice = 'destinatario';
                }

                if ($dice === 'destinatario') {
                    $dicho = $mensaje;
                    break;
                }
            }

            if (is_null($dicho)) {
                return null;
            }

            // Un mensaje posterior que nombra a otro cliente o empieza una carga nueva cierra lo del consumidor final.
            foreach ($mensajes as $mensaje) {
                if ($mensaje->id > $dicho->id && (self::nombra_a_otro_cliente($mensaje->contenido) || self::empieza_una_carga_nueva($mensaje->contenido))) {
                    return null;
                }
            }

            $cerrada = AiMessageAction::where('ai_conversation_id', $conversation->id)
                ->whereIn('tipo', [AiMessageAction::TIPO_PRESUPUESTO, AiMessageAction::TIPO_VENTA])
                ->where('estado', AiMessageAction::ESTADO_CONFIRMADA)->where('ai_message_id', '>', $dicho->id)->exists();

            return $cerrada ? null : '[El sistema: la persona ya dijo que va a Consumidor Final: no vuelvas a pedir el cliente, salvo que después haya nombrado otro.]';

        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Qué dice un texto de la persona sobre «consumidor final»: false si lo niega («no es a consumidor final», «a consumidor final no»), 'destinatario' si lo
     * dice como cliente de la carga («a nombre de», «ponele», «para», «a» consumidor final), 'otra_cosa' si lo nombra de otra forma («las ventas de consumidor
     * final de hoy») y null si no lo menciona. Lo que está dentro de una pregunta no cuenta.
     *
     * @param  string|null  $texto
     * @return bool|string|null
     */
    protected static function dice_consumidor_final($texto)
    {
        $sin_preguntas = (string) preg_replace(['/¿[^?]*\??/u', '/[^.!?¿\n]*\?/u'], ' ', (string) $texto);

        $normalizado = self::normalizar($sin_preguntas);

        if (!preg_match_all('/consumidor final/u', $normalizado, $menciones, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $negacion = '/^(?:no|ni|sin|nunca|jamas|tampoco)$/';

        foreach ($menciones[0] as $mencion) {
            $antes = substr($normalizado, 0, $mencion[1]);
            $despues = preg_split('/[^a-z0-9]+/', substr($normalizado, $mencion[1] + strlen($mencion[0])), -1, PREG_SPLIT_NO_EMPTY);

            // Las 3 palabras de antes, o cualquiera de su misma cláusula (sin cortar en coma), o un «no» pegado detrás.
            $palabras = preg_split('/[^a-z0-9]+/', $antes, -1, PREG_SPLIT_NO_EMPTY);
            $clausula = preg_split('/[^a-z0-9]+/', (string) preg_replace('/^.*[,.;:]/s', '', $antes), -1, PREG_SPLIT_NO_EMPTY);

            foreach (array_merge(array_slice($palabras, -3), $clausula, array_slice($despues, 0, 1)) as $palabra) {
                if (preg_match($negacion, $palabra)) {
                    return false;
                }
            }
        }

        $es_consulta = preg_match('/\b(?:ventas|vendimos|cuanto|cuantas|cuantos|listado|resumen|reporte|total)\b/u', $normalizado) === 1;

        if (preg_match('/\b(?:a nombre de|ponele|poneme|ponelo|pone|dejalo|dejala)\b[^.,;]{0,20}consumidor final/u', $normalizado)
            || (!$es_consulta && preg_match('/\b(?:para|a|al|cliente|es|sera)\s+consumidor final/u', $normalizado))) {
            return 'destinatario';
        }

        return 'otra_cosa';
    }

    /**
     * true si `$mensaje` es la respuesta corta a una pregunta del asistente por el cliente de la carga («¿A nombre de quién lo hago?» → «Consumidor final»).
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $mensaje  Un mensaje de la persona.
     * @return bool
     */
    protected static function contesta_el_cliente_que_preguntaron(AiConversation $conversation, $mensaje)
    {
        $normalizado = self::normalizar((string) $mensaje->contenido);

        if (count(preg_split('/[^a-z0-9]+/', $normalizado, -1, PREG_SPLIT_NO_EMPTY)) > 5) {
            return false;
        }

        $pregunto = AiMessage::where('ai_conversation_id', $conversation->id)->where('rol', 'assistant')->where('id', '<', $mensaje->id)->orderBy('id', 'DESC')->value('contenido');

        return preg_match('/nombre del cliente|a nombre de quien|cual es el cliente|que cliente|cliente es|para quien|a quien/u', self::normalizar((string) $pregunto)) === 1;
    }

    /**
     * true si el texto empieza una carga nueva («ahora armame otro presupuesto», «registrame una venta»).
     *
     * @param  string|null  $texto
     * @return bool
     */
    protected static function empieza_una_carga_nueva($texto)
    {
        $normalizado = self::normalizar((string) $texto);

        return preg_match('/^(?:ahora|otro|otra|ademas|tambien)\b/u', $normalizado) === 1
            || preg_match('/^(?:armame|arma|haceme|hace|registrame|cargame|carga|anotame|generame|pasame|dame)\b.*\b(?:presupuesto|venta|pedido|remito)\b/u', $normalizado) === 1;
    }

    /**
     * true si el texto nombra a un cliente que no es «consumidor final»: «a nombre de Juan», «el cliente es Marcos Gomez».
     *
     * @param  string|null  $texto
     * @return bool
     */
    protected static function nombra_a_otro_cliente($texto)
    {
        $normalizado = self::normalizar((string) $texto);

        // «Mejor para Juan Perez», «Cambialo a Ferretería López»: un nombre propio (con mayúscula) como nuevo destinatario.
        return preg_match('/\ba nombre de (?!consumidor final)[a-z]/u', $normalizado) === 1
            || preg_match('/\bcliente (?:es |sera |seria )?(?!consumidor|final)[a-z]{3}/u', $normalizado) === 1
            || preg_match('/\bpara\s+(?:el\s+|la\s+)?(?!Consumidor)[A-ZÁÉÍÓÚÑ]\p{L}+/u', (string) $texto) === 1
            || preg_match('/\b(?i:cambial[oa]|cambiale|ponel[eo]|pasal[oa]|hacel[oa]|mejor)\s+a\s+(?!Consumidor)[A-ZÁÉÍÓÚÑ]/u', (string) $texto) === 1;
    }

    /**
     * La nota con la(s) tarjeta(s) que SIGUEN esperando cuando la persona escribe algo que no las confirma (misión
     * asistente-diario-20261216, T2, S9).
     *
     * 🔴 San Cayetano, conversación 127: con la venta del Éccole esperando, Ernesto dijo «Disculpa, tampoco registré eso.
     * Registrame una zapatilla…». No había zapatilla, el asistente sólo lo dijo y la tarjeta quedó pendiente, sin darla de baja.
     * El servidor decide el MOMENTO: la nota nombra la tarjeta y le dice al modelo que, si la persona la rechaza, llame a
     * `cancelar_carga_pendiente` aunque no encuentre lo nuevo que pide. NUNCA cancela solo. Sale con un mensaje que no es una
     * pregunta ni un «sí», en un canal que confirma por texto, y con las tarjetas vivas (< 30 minutos) del ÚLTIMO mensaje del
     * asistente: en el turno siguiente no se repite. Sólo mira el texto de la persona. Nunca lanza.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  El assistant que se está generando.
     * @return string|null
     */
    public static function nota_de_tarjeta_que_sigue_esperando(AiConversation $conversation, AiMessage $assistant)
    {
        try {
            $ultimo = self::ultimo_de_la_persona($conversation, $assistant);

            if (!$assistant->acciones_habilitadas || !$assistant->confirma_por_texto() || is_null($ultimo)
                || mb_strpos((string) $ultimo->contenido, '?') !== false || mb_strpos((string) $ultimo->contenido, '¿') !== false
                || ConfirmacionDeterministaIaHelper::es_afirmacion($ultimo->contenido)) {

                return null;
            }

            // Ronda 2 (H1): un rechazo solo («No, dejá») o una aceptación («Sí, registralo a Cutipa») no piden otra cosa: sin nota. Con otro pedido, sí.
            $normalizado = self::normalizar($ultimo->contenido);
            $cantidad_de_palabras = count(preg_split('/[^a-z0-9]+/', $normalizado, -1, PREG_SPLIT_NO_EMPTY));

            if (($cantidad_de_palabras <= 5 && preg_match('/^(?:no|nop|nope|basta|cancela|cancelalo|deja|dejalo)\b/', $normalizado))
                || preg_match('/^(?:si|sii|dale|ok|okey|esta bien|bueno|listo|perfecto|de una|claro|genial|joya)\b/', $normalizado)) {
                return null;
            }

            $tarjetas = AiMessageAction::where('ai_conversation_id', $conversation->id)
                ->where('ai_message_id', (int) AiMessage::where('ai_conversation_id', $conversation->id)->where('rol', 'assistant')->where('id', '<', $assistant->id)->max('id'))
                ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                ->where('created_at', '>=', Carbon::now()->subMinutes(ConfirmacionDeterministaIaHelper::MINUTOS_MAXIMOS))
                ->orderBy('id')->limit(3)->get();

            $nombres = [];

            foreach ($tarjetas as $tarjeta) {
                $presentacion = is_array($tarjeta->presentacion) ? $tarjeta->presentacion : [];

                $primer_renglon = isset($presentacion['renglones'][0]['valor']) ? ' (' . $presentacion['renglones'][0]['valor'] . ')' : '';

                $nombres[] = 'la tarjeta N° ' . $tarjeta->id . ' «' . (isset($presentacion['titulo']) ? $presentacion['titulo'] : $tarjeta->tipo) . '»' . $primer_renglon;
            }

            if (!count($nombres)) {
                return null;
            }

            return '[El sistema: ' . implode(' y ', $nombres) . ' ' . (count($nombres) > 1 ? 'siguen esperando' : 'sigue esperando') . ' la decisión de la persona. '
                . 'Si este mensaje la rechaza («tampoco registré eso», «no, dejá»), llamá a cancelar_carga_pendiente con esa tarjeta aunque no encuentres lo nuevo que pide, y decile que la diste de baja; '
                . 'si la corrige, reemplazala con la herramienta que corresponda; si habla de otra cosa, no la toques.]';

        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * La nota para el pedido de cambiar la FOTO DE PERFIL de WhatsApp del asistente (misión asistente-diario-20261215, U6, R8).
     *
     * 🔴 EL CASO REAL (Truvari, conv 164, msgs 1246–1247, con 👎): «Ponete esta imagen en foto de perfil de WhatsApp». El asistente contestó «No puedo… Ajustes → tu foto de
     * perfil»: esa indicación cambia la foto del teléfono de Fernando, no la del asistente. No hay herramienta para cambiarla (depende del canal de Meta): la
     * pone el equipo de ComercioCity. Es una NOTA del turno, no una guarda de texto: le dice al modelo qué responder y le ofrece `pedir_ayuda_a_soporte` con la
     * imagen. No aplica si el pedido es GENERAR la imagen («generame una imagen para el perfil»): ahí la foto de perfil no es lo que se pide cambiar.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  El assistant que se está generando.
     * @return string|null
     */
    public static function nota_de_foto_de_perfil(AiConversation $conversation, AiMessage $assistant)
    {
        try {

            $ultimo = self::ultimo_de_la_persona($conversation, $assistant);

            if (is_null($ultimo)) {

                return null;
            }

            $pedido = self::normalizar($ultimo->contenido);

            $es_la_foto_de_perfil = preg_match('/\b(?:foto|imagen) de perfil\b/', $pedido) === 1;
            $pide_cambiarla = preg_match('/\b(?:pon\w*|cambi\w*|usa\w*|configur\w*|actualiz\w*|sub[ie]\w*)\b/', $pedido) === 1;
            $pide_generarla = preg_match('/\b(?:genera\w*|hace\w*|crea\w*|dise\w*|armame|armar)\b/', $pedido) === 1;

            if (!$es_la_foto_de_perfil || !$pide_cambiarla || $pide_generarla) {

                return null;
            }

            return '[El sistema: la persona pide cambiar la foto de perfil de WhatsApp del asistente. No tenés ninguna herramienta para eso: esa foto la pone el equipo de ComercioCity. '
                . '🔴 NO le digas que entre a Ajustes de WhatsApp ni que la cambie desde su teléfono: eso cambiaría la foto de SU cuenta, no la del asistente. '
                . 'Decile que no podés cambiarla vos y ofrecé pasarle el pedido a soporte con pedir_ayuda_a_soporte (mandá la imagen_id de la foto que mandó, si la mandó, para que soporte la reciba). '
                . 'Si ya aceptó, llamala; si no, preguntalo en una línea.]';

        } catch (\Throwable $e) {

            return null;
        }
    }

    /**
     * La nota para un acuse o un saludo suelto («👌», «Buen dia», «Gracias») que contesta una respuesta que no preguntaba nada (L7 y L8).
     *
     * 🔴 LOS CASOS REALES: San Cayetano 147-148 («👌» → el asistente volvió con otra pregunta) y San Blas 567-568 («Buen dia» después de una cuenta →
     * repitió el saldo). Si el pedido es sólo una cortesía (SaludoOAcuseIaHelper), NO es una afirmación que confirme algo («dale», «sí», «ok»), el
     * último mensaje del asistente no terminaba preguntando y la conversación no tiene tarjetas esperando, el modelo contesta en una línea sin repetir
     * lo anterior ni preguntar qué necesita. Con un asistente anterior que preguntó, o con una tarjeta viva, el acuse CONTESTA algo: no hay nota.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  El assistant que se está generando.
     * @return string|null
     */
    public static function nota_de_cortesia(AiConversation $conversation, AiMessage $assistant)
    {
        try {

            $ultimo = self::ultimo_de_la_persona($conversation, $assistant);

            if (is_null($ultimo)
                || !SaludoOAcuseIaHelper::es_saludo_o_acuse($ultimo->contenido)
                || ConfirmacionDeterministaIaHelper::es_afirmacion($ultimo->contenido)) {

                return null;
            }

            $anterior = AiMessage::where('ai_conversation_id', $conversation->id)
                                 ->where('rol', 'assistant')
                                 ->where('id', '<', $assistant->id)
                                 ->orderBy('id', 'DESC')
                                 ->first(['id', 'contenido']);

            // Sin respuesta anterior es un saludo de apertura: se contesta normal.
            if (is_null($anterior) || trim((string) $anterior->contenido) === '' || TarjetaPrometidaIaHelper::termina_preguntando((string) $anterior->contenido, false)) {

                return null;
            }

            $hay_tarjetas_vivas = AiMessageAction::where('ai_conversation_id', $conversation->id)
                                                 ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                                                 ->exists();

            if ($hay_tarjetas_vivas) {

                return null;
            }

            /*
             * T5 / S12 (asistente-diario-20261216; San Cayetano, mensajes 357-358): la respuesta terminó OFRECIENDO sin preguntar («Si querés, te armo el
             * presupuesto…») y la persona contestó sólo «👌»: el modelo repitió precio y stock. Con un ofrecimiento sólo un emoji tiene nota propia; un
             * agradecimiento con letras se contesta como siempre.
             */
            if (TarjetaPrometidaIaHelper::termina_preguntando((string) $anterior->contenido, true)) {

                return preg_match('/[\p{L}\p{N}]/u', (string) $ultimo->contenido) === 1
                    ? null
                    : '[El sistema: la persona contestó sólo con un emoji y tu respuesta anterior terminó ofreciendo algo sin preguntar: puede ser un sí o un acuse; si aceptó tu ofrecimiento y no falta ningún dato, hacelo; '
                        . 'si falta, pedí sólo el dato que falta (por ejemplo la cantidad); si es un acuse, contestá en una línea, sin repetir precio ni stock.]';
            }

            return '[El sistema: la persona sólo saluda, agradece o hace un acuse. Contestá en una línea cordial; no repitas tu respuesta anterior, '
                . 'no la vuelvas a consultar y no preguntes qué necesita.]';

        } catch (\Throwable $e) {

            Log::warning('PedidosCortosIaHelper: no se pudo armar la nota de cortesía; el turno sigue sin ella.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * true si el texto afirma una falla técnica («el proceso no llegó a ejecutarse», «la memoria se cortó», «no pude… por un error técnico»).
     *
     * 🔴 Sólo se las lee como inventadas cuando el turno no pidió ninguna herramienta (eso lo decide el servicio): sin herramientas no hubo qué
     * fallar. Las frases muy específicas bastan solas; las genéricas («error técnico») sólo junto a un «no pude» para no confundir una
     * explicación de soporte con una excusa.
     *
     * @param  string  $saneado  El texto final saneado.
     * @return bool
     */
    public static function afirma_una_falla_tecnica($saneado)
    {
        $normalizado = self::normalizar($saneado);

        foreach (self::FALLAS_TECNICAS_DICHAS as $frase) {

            if (mb_strpos($normalizado, $frase) !== false) {

                return true;
            }
        }

        if (mb_strpos($normalizado, 'no pude') === false) {

            return false;
        }

        foreach (self::FALLAS_TECNICAS_CON_NO_PUDE as $frase) {

            if (mb_strpos($normalizado, $frase) !== false) {

                return true;
            }
        }

        return false;
    }

    /**
     * La nota del reintento cuando el texto afirma una falla técnica sin que el turno haya pedido ninguna herramienta.
     *
     * @return string
     */
    public static function nota_para_reintentar_la_falla()
    {
        return '[El sistema: tu respuesta dice que algo falló, pero en este turno no llamaste a ninguna herramienta: no falló nada. Si la persona '
            . 'pidió un cambio, llamá ahora a la herramienta que corresponde y contá el resultado real. No le menciones este aviso.]';
    }
}
