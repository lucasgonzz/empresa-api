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
 * PEDIDOS CORTOS DEL DUEÑO (misión asistente-diario-20261211: L2, y las bajas L7/L8 y K10).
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
            if (is_null($anterior) || trim((string) $anterior->contenido) === '' || TarjetaPrometidaIaHelper::termina_preguntando((string) $anterior->contenido, true)) {

                return null;
            }

            $hay_tarjetas_vivas = AiMessageAction::where('ai_conversation_id', $conversation->id)
                                                 ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                                                 ->exists();

            if ($hay_tarjetas_vivas) {

                return null;
            }

            return '[El sistema: la persona sólo saluda, agradece o hace un acuse. Contestá en una línea cordial; no repitas tu respuesta anterior, '
                . 'no la vuelvas a consultar y no preguntes qué necesita.]';

        } catch (\Throwable $e) {

            Log::warning('PedidosCortosIaHelper: no se pudo armar la nota de cortesía; el turno sigue sin ella.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * La nota para un «agregame…» sin ninguna venta ni presupuesto a la vista en la charla (K10).
     *
     * 🔴 EL CASO REAL: «Me podés agregar 1/2 de arena y 2 cemento y 2 calero» en una conversación sin nada en curso: el asistente armó algo en vez de
     * preguntar a qué iba. Aplica si el pedido EMPIEZA con agregar/sumar («agregame», «agregale», «sumame», «Me podés agregar…»), y en los últimos 6
     * mensajes de la charla no hay una tarjeta de venta o presupuesto viva (o confirmada en los últimos 30 minutos) ni se habla de un presupuesto o
     * una venta: con «mostrame el presupuesto 3» y después «agregale 2 de cemento» se sabe a qué va y no hay nota.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  El assistant que se está generando.
     * @return string|null
     */
    public static function nota_de_agregar_sin_contexto(AiConversation $conversation, AiMessage $assistant)
    {
        try {

            $ultimo = self::ultimo_de_la_persona($conversation, $assistant);

            if (is_null($ultimo)) {

                return null;
            }

            $pedido = self::normalizar($ultimo->contenido);

            if (!preg_match('/^(?:(?:me|te)\s+)?(?:(?:podes|podrias|puedes)\s+)?(?:agregame|agregale|agregar|agrega|sumame|sumale|sumar|suma)\b/u', $pedido)) {

                return null;
            }

            /*
             * R1 (revisión 1): sólo aplica cuando lo que se agrega son ARTÍCULOS CON CANTIDADES y el propio pedido no dice a qué va. Si nombra un
             * presupuesto, una venta, un pedido, el stock, los precios, un cliente, un proveedor, una categoría o un comprobante («al presupuesto 45»),
             * o trae un porcentaje, no hay nota; y sin ninguna cantidad («Agregá un cliente nuevo») tampoco.
             */
            if (preg_match('/\b(?:presupuestos?|ventas?|pedidos?|stock|precios?|clientes?|proveedor(?:es)?|categorias?|marcas?|listas?|facturas?|comprobantes?|remitos?|recibos?|depositos?|sucursal(?:es)?|n|nro|numero)\b|%|\bal\s+\d/u', $pedido)
                || !preg_match('/\d/', $pedido)) {

                return null;
            }

            // Los últimos 6 mensajes de la charla, sin el que se está generando.
            $recientes = AiMessage::where('ai_conversation_id', $conversation->id)
                                  ->where('id', '<', $assistant->id)
                                  ->orderBy('id', 'DESC')
                                  ->limit(6)
                                  ->get(['id', 'rol', 'contenido']);

            foreach ($recientes as $mensaje) {

                // El pedido de ahora ya dice «agregar»: se mira lo anterior (y lo del asistente) por si habla de una venta o un presupuesto.
                if ((int) $mensaje->id === (int) $ultimo->id) {

                    continue;
                }

                if (preg_match('/\b(?:presupuesto|venta|ventas|pedido|factura|comprobante)\b/u', self::normalizar($mensaje->contenido))) {

                    return null;
                }
            }

            $en_curso = AiMessageAction::where('ai_conversation_id', $conversation->id)
                                       ->whereIn('tipo', [AiMessageAction::TIPO_VENTA, AiMessageAction::TIPO_PRESUPUESTO])
                                       ->whereIn('ai_message_id', $recientes->pluck('id')->all())
                                       ->where(function ($vivas) {
                                           $vivas->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                                                 ->orWhere(function ($confirmadas) {
                                                     $confirmadas->where('estado', AiMessageAction::ESTADO_CONFIRMADA)
                                                                 ->where('updated_at', '>=', Carbon::now()->subMinutes(self::MINUTOS_DE_LA_EDICION));
                                                 });
                                       })
                                       ->exists();

            if ($en_curso) {

                return null;
            }

            return '[El sistema: la persona pide agregar algo sin decir a qué, y en esta charla no hay una venta ni un presupuesto en curso. '
                . 'Preguntá en una línea si va a un presupuesto (cuál) o es una venta nueva; no armes nada todavía.]';

        } catch (\Throwable $e) {

            Log::warning('PedidosCortosIaHelper: no se pudo armar la nota de agregar sin contexto; el turno sigue sin ella.', ['error' => $e->getMessage()]);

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
