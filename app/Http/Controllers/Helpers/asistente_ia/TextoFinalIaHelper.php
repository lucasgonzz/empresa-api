<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * Limpia el texto final del asistente ANTES de que le llegue a la persona: saca las ORACIONES que
 * son razonamiento interno filtrado y no una respuesta (misión asistente-fotos-barras-y-compras,
 * 24/9/2026).
 *
 * 🔴 EL CASO REAL (demo3, msg 136, 24/9/2026). El dueño recibió por WhatsApp, entre dos párrafos en
 * español, éste:
 *
 *   "Confirmation needed; no report state until confirmar_carga_pendiente returns. Let me tell the
 *    user to confirm."
 *
 * Es el modelo pensando en voz alta: nombra una herramienta interna y está en inglés. El proveedor lo
 * devuelve como un bloque `text` más, igual que la respuesta, así que no hay forma de separarlo por
 * el tipo de bloque: se separa por lo que dice. Una oración se descarta si:
 *
 *   (a) nombra una herramienta registrada (`confirmar_carga_pendiente`, `proponer_alta`...) —
 *       también adentro de una viñeta: a una persona nunca se le habla con el nombre de una función;
 *   (b) trae un MARCADOR de razonamiento en inglés ("let me", "the user", "i need to"...) Y no tiene
 *       NINGUNA palabra funcional española Y no tiene ningún carácter con tilde, ñ, ¿ ni ¡;
 *   y además, como antes, una línea de sistema ("[Tarjeta ..." / "[El sistema ...") que el modelo
 *   a veces repite.
 *
 * 🔴 POR QUÉ POR ORACIÓN Y CON "CERO PALABRAS ESPAÑOLAS" (dos chequeos adversariales, 24/9/2026). La
 * primera versión contaba palabras inglesas y borraba catálogo ("Tenés 3 notebooks con stock:\n-
 * Lenovo IdeaPad Core i5..."). La segunda, por renglón y con "a lo sumo una palabra española",
 * todavía borraba datos —"Stock de Let's Go Naranja 1L: 12 u.", "Encontré: I Will Survive (DVD) — 3
 * u.", "Precio del Now I Know (libro): $8000"— y dejaba pasar "Te dejé la tarjeta de la compra. Let
 * me tell the user…" (el renglón tenía castellano) y "- Need to call confirmar_carga_pendiente" (era
 * una viñeta). Los nombres de productos están en inglés todo el tiempo; una oración del modelo
 * pensando para sí no tiene ni un "de" ni una tilde.
 *
 * 🔴 UNA LÍNEA DE LISTA SIN HERRAMIENTA NUNCA SE TOCA (empieza con "-", "*", "•" o número y punto): en
 * una lista están los datos, y ahí sobra un renglón raro antes que falte un artículo.
 *
 * limpiar() devuelve lo que queda, aunque sea vacío; sanear() devuelve el ORIGINAL si no queda nada
 * (un mensaje vacío no se puede mandar). AsistenteIaService decide qué hacer con el vacío: si hubo
 * una confirmación determinista, manda su resultado.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class TextoFinalIaHelper
{
    /**
     * Frases que sólo aparecen cuando el modelo razona en voz alta, en inglés. Se buscan en
     * minúsculas y como palabras enteras. Solas no alcanzan: ver la regla (b) del docblock.
     */
    const MARCADORES_DE_RAZONAMIENTO = [
        'let me', "let's", 'the user', 'i need to', 'need to', 'i should', "i'll", 'i will', 'we need',
        'confirmation needed', "i'm going to", 'i am going to', 'i must', 'i have to', 'i think',
        'now i', 'first i', 'i can now', 'no report state', 'wait for', 'the tool', 'tool call',
    ];

    /** Palabras funcionales del castellano: con una sola, la oración es en español. */
    const PALABRAS_ESPANOLAS = [
        'el', 'la', 'los', 'las', 'de', 'del', 'que', 'y', 'en', 'un', 'una', 'para', 'con', 'por',
        'se', 'lo', 'le', 'les', 'es', 'te', 'ya', 'al', 'su', 'sus', 'tu', 'mi', 'pero', 'como',
        'mas', 'si', 'esta', 'este', 'eso', 'esa', 'hay', 'fue', 'vos', 'o', 'queda', 'quedo',
        'foto', 'tienda', 'articulo', 'compra', 'venta', 'deje', 'cuando', 'porque', 'tenes',
    ];

    /**
     * Palabras funcionales del inglés con las que se reconoce una oración de razonamiento SIN etiqueta (misión
     * asistente-diario-20261130, P2). No incluye «a», «no» ni «me», que también son castellano.
     */
    const PALABRAS_INGLESAS_DE_RAZONAMIENTO = [
        'the', 'an', 'and', 'but', 'or', 'if', 'he', 'she', 'it', 'they', 'i', 'we', 'you', 'is', 'are', 'was',
        'were', 'be', 'been', 'has', 'have', 'had', "hasn't", "haven't", 'do', 'does', 'did', "didn't",
        "doesn't", "don't", "isn't", 'can', 'could', 'should', 'would', 'will', 'might', 'may', 'must', 'not',
        'to', 'of', 'in', 'on', 'at', 'for', 'with', 'about', 'that', 'this', 'there', "there's", "it's",
        "he's", 'what', 'which', 'who', 'maybe', 'actually', 'hmm', 'so', 'just', 'still', 'since', 'then',
        'also', 'already', 'now', 'wait', 'let', "let's", "i'll", "i'm", 'said', 'says', 'asked', 'wants',
    ];

    /**
     * Marcadores que, en una oración inglesa, alcanzan para tomar el párrafo como razonamiento aunque sea
     * una sola oración: los de MARCADORES_DE_RAZONAMIENTO más estos (P2 de asistente-diario-20261130).
     */
    const MARCADORES_SIN_ETIQUETA = [
        'actually', 'hmm', 'he says', 'she says', 'he said', 'he asked', 'he wants', 'maybe', 'i could', 'i did',
        'but there', 'in case',
    ];

    /** Una nota-instrucción que el modelo se escribe a sí mismo y que nunca es parte de una respuesta. */
    const NOTA_SIEMPRE = '/^(en (una|1|dos|2|tres|3) (l[ií]neas?|oraci[oó]n(es)?)|s[eé] (breve|corto|concisa?)|(respond[eé]|contest[aá]) (corto|breve|en una l[ií]nea)|sin rodeos|m[aá]ximo \d+ (l[ií]neas|palabras))\.?$/iu';

    /** Una nota-instrucción que sólo se saca cuando hay razonamiento en el mensaje o va junto a otra nota. */
    const NOTA_CON_RAZONAMIENTO = '/^no (prometas|inventes|repitas|menciones|expliques|agregues|ofrezcas|digas|uses|pongas)\b.{0,60}\.?$/iu';

    /**
     * El texto sin las oraciones filtradas, o el original si no queda nada.
     *
     * @param  string  $texto
     * @param  array<int, string>  $nombres_de_herramientas  Los `name` de las tools del turno.
     * @return string
     */
    public static function sanear($texto, array $nombres_de_herramientas)
    {
        $limpio = self::limpiar($texto, $nombres_de_herramientas);

        return trim($limpio) === '' ? (string) $texto : $limpio;
    }

    /**
     * Aviso que se agrega cuando una respuesta se recorta porque el modelo llegó al máximo de salida.
     */
    const AVISO_DE_RESPUESTA_RECORTADA = 'La respuesta era más larga y la recorté para que no quede cortada a la mitad. Escribime «seguí» y continúo desde acá.';

    /**
     * Aviso de un recorte que NO invita a escribir «seguí» (misión asistente-diario-20261215, U2, R1).
     *
     * 🔴 EL CASO REAL (Ferre Total, 14/12/2026, conv 170, msgs 1142–1159): cada «seguí» recibía otra respuesta igual de larga, otra vez cortada y
     * otra vez con la invitación a escribir «seguí»: nueve veces seguidas, sin avanzar. Cuando la respuesta anterior ya había invitado y ésta no
     * avanza (muestra poco), repetir la invitación es repetir el bucle: se ofrece el Excel o una parte.
     *
     * EMPIEZA IGUAL que AVISO_DE_RESPUESTA_RECORTADA (SeguiTrasUnCorteIaHelper::MARCA_DE_RECORTE_POR_LARGO): así el turno siguiente lo reconoce
     * como un recorte por largo. Y no contiene «Escribime «seguí»», que es lo que identifica una invitación.
     */
    const AVISO_RECORTADA_SIN_SEGUI = 'La respuesta era más larga y la recorté para que no quede cortada a la mitad. No hace falta que escribas «seguí»: pedímela en Excel o decime qué parte querés ver.';

    /** Desde cuántos caracteres visibles una respuesta recortada «avanza» y puede volver a invitar a escribir «seguí». */
    const MINIMO_VISIBLE_PARA_INVITAR = 600;

    /**
     * La parte de un texto que queda a la vista al recortarlo sin cortar frases: hasta el último salto de línea (o, si no hay, hasta el último
     * fin de oración). Si no hay dónde cortar con sentido, el texto entero.
     *
     * @param  string  $texto
     * @return string
     */
    public static function parte_visible_al_recortar($texto)
    {
        $texto = rtrim((string) $texto);

        $corte = mb_strrpos($texto, "\n");

        if ($corte === false || $corte < (int) (mb_strlen($texto) * 0.3)) {

            // Sin salto de línea útil: el último fin de oración.
            $punto = max(
                (int) mb_strrpos($texto, '. '),
                (int) mb_strrpos($texto, '! '),
                (int) mb_strrpos($texto, '? ')
            );

            $corte = $punto > (int) (mb_strlen($texto) * 0.3) ? $punto + 1 : false;
        }

        return $corte === false ? $texto : rtrim(mb_substr($texto, 0, $corte));
    }

    /**
     * El texto de una respuesta que el modelo cortó por el máximo de salida (stop_reason `max_tokens`), sin
     * dejar una frase a medias: se corta en el último salto de línea (o, si no hay, en el último punto) y se
     * agrega el aviso de que sigue.
     *
     * 🔴 Misión asistente-diario-20261118 (M3, Ferre Total conv 61): la respuesta con el listado de ventas
     * terminaba en «… la que más plata facturó en pocas unidades (10 unidad» y nada más: el dueño leyó una
     * frase cortada sin saber que faltaba algo. Si no hay dónde cortar con sentido (texto de una sola línea
     * sin punto), se deja entero y solo se suma el aviso.
     *
     * Misión asistente-diario-20261215 (U2): con `$invitar` en false el aviso es AVISO_RECORTADA_SIN_SEGUI, que ofrece el Excel o una parte
     * en vez de pedir otro «seguí» (lo decide el servicio: ver `AsistenteIaService::conviene_invitar_a_segui()`).
     *
     * @param  string  $texto
     * @param  bool  $invitar  true (por defecto) = el aviso de siempre, que invita a escribir «seguí».
     * @return string
     */
    public static function recortar_sin_cortar_frases($texto, $invitar = true)
    {
        return self::parte_visible_al_recortar($texto) . "\n\n" . ($invitar ? self::AVISO_DE_RESPUESTA_RECORTADA : self::AVISO_RECORTADA_SIN_SEGUI);
    }

    /** Una oración en otro idioma, separada de los nombres breves que pueden venir del catálogo. */
    public static function contiene_prosa_cjk(string $texto): bool
    {
        foreach (preg_split('/\R/u', $texto) ?: [] as $renglon) {
            $caracteres_cjk = preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $renglon);
            $letras_latinas = preg_match_all('/\p{Latin}/u', $renglon);

            if ($caracteres_cjk > $letras_latinas
                || preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]{6,}/u', $renglon) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Palabras que solo existen en portugués (minúsculas, con sus tildes). Con una sola alcanza: el caso real
     * fue una respuesta con «$228 milhões» (Ferre Total, 30/10, mensaje 202). Misión asistente-diario-20261116,
     * rama C, 30/10 #14.
     */
    const PALABRAS_PORTUGUESAS = [
        'não', 'você', 'vocês', 'também', 'então', 'obrigado', 'obrigada', 'milhões', 'milhão', 'estão',
        'isso', 'aqui está', 'está bem', 'até', 'já está', 'nós', 'muito obrigado', 'vendas de hoje',
    ];

    /**
     * Palabras funcionales del inglés. Una oración en inglés de verdad trae varias (CUATRO o más, ver
     * contiene_prosa_en_portugues_o_ingles()); un nombre de producto, a lo sumo una o dos.
     */
    const PALABRAS_INGLESAS = [
        'the', 'and', 'you', 'your', 'is', 'are', 'was', 'were', 'have', 'has', 'will', 'with', 'this', 'that',
        'for', 'of', 'to', 'it', 'today', 'sales', 'sold', 'here', 'there', 'can', 'not', 'what', 'which',
    ];

    /**
     * true si la respuesta tiene prosa en PORTUGUÉS o en INGLÉS (misión asistente-diario-20261116, rama C,
     * 30/10 #14), para reintentarla en español como ya se hace con el chino (contiene_prosa_cjk()).
     *
     * Se mira renglón por renglón y 🔴 NUNCA un renglón de lista: ahí están los nombres de los productos, que
     * pueden estar en otro idioma («Pão de queijo», «Let's Go Naranja»). En el resto:
     *   (antes se saca lo que está entre comillas: son nombres)
     *   - portugués: alguna palabra de PALABRAS_PORTUGUESAS escrita en minúscula, o una palabra en minúscula que termina en
     *     «ção», «ções», «ões» o «ão» (los nombres propios van con mayúscula y se dejan);
     *   - inglés: cuatro o más palabras de PALABRAS_INGLESAS (y la mitad o más del renglón), ninguna palabra funcional del castellano y ningún
     *     carácter con tilde, ñ, ¿ ni ¡.
     * Un falso positivo cuesta una llamada más al modelo (el reintento pide la misma respuesta en español);
     * el texto nunca se descarta por esto.
     *
     * @param  string  $texto
     * @return bool
     */
    public static function contiene_prosa_en_portugues_o_ingles($texto)
    {
        foreach (preg_split('/\R/u', (string) $texto) ?: [] as $renglon) {

            if (trim($renglon) === '' || self::es_de_lista($renglon)) {

                continue;
            }

            /*
             * Revisión de la rama C (B1): lo que está ENTRE COMILLAS es un nombre (un vino «Até o fim», un modelo
             * "for gaming"), no la voz del asistente: se saca antes de mirar.
             */
            $renglon = self::sin_lo_citado($renglon);

            // Las palabras portuguesas, solo EN MINÚSCULA en el texto original: «Tenis Não Pare» o «Isso Store» son marcas.
            $palabras = ' ' . preg_replace('/[^\p{L}\p{N}]+/u', ' ', $renglon) . ' ';

            foreach (self::PALABRAS_PORTUGUESAS as $palabra) {

                if (mb_strpos($palabras, ' ' . $palabra . ' ') !== false) {

                    return true;
                }
            }

            // Una palabra en minúscula con terminación portuguesa.
            if (preg_match('/(?<![\p{L}])\p{Ll}+(ção|ções|ões|ão)(?![\p{L}])/u', $renglon)) {

                return true;
            }

            /*
             * Inglés: cuatro o más palabras funcionales inglesas que además sean la MITAD o más de las palabras del
             * renglón (números incluidos), sin ninguna palabra funcional del castellano ni tildes. Un nombre de
             * producto largo en inglés («Monitor LG 24 for gaming with HDMI and the stand: $300.000») no llega.
             */
            $todas = preg_split('/\s+/u', trim(mb_strtolower($palabras))) ?: [];
            $inglesas = 0;

            foreach ($todas as $palabra) {

                if (in_array($palabra, self::PALABRAS_INGLESAS, true)) {

                    $inglesas++;
                }
            }

            if ($inglesas >= 4
                && $inglesas * 2 >= count($todas)
                && self::palabras_espanolas($renglon) === 0
                && !preg_match('/[áéíóúüñÁÉÍÓÚÜÑ¿¡]/u', $renglon)) {

                return true;
            }
        }

        return false;
    }

    /**
     * El renglón sin lo que está entre comillas ("…", «…», “…”), que son nombres y no prosa del asistente
     * (revisión de la rama C, B1). Una comilla suelta (las pulgadas de «24"») no se toca.
     *
     * @param  string  $renglon
     * @return string
     */
    protected static function sin_lo_citado($renglon)
    {
        return (string) preg_replace(['/"[^"\r\n]*"/u', '/«[^»\r\n]*»/u', '/“[^”\r\n]*”/u'], ' ', (string) $renglon);
    }

    /**
     * El texto sin las oraciones filtradas, AUNQUE quede vacío. Si no hubo nada que sacar, vuelve el
     * texto tal cual, byte por byte.
     *
     * @param  string  $texto
     * @param  array<int, string>  $nombres_de_herramientas
     * @return string
     */
    public static function limpiar($texto, array $nombres_de_herramientas)
    {
        $texto = (string) $texto;

        if (trim($texto) === '') {

            return $texto;
        }

        /*
         * Primero los bloques internos etiquetados (`<system>…</system>`, `<thinking>…</thinking>`): ver
         * sin_bloques_internos(). Si sacó algo, lo que sigue trabaja sobre lo que quedó.
         */
        $sin_bloques = self::sin_bloques_internos($texto);

        if ($sin_bloques !== $texto) {

            $texto = $sin_bloques;

            if (trim($texto) === '') {

                return '';
            }

            return trim(self::limpiar($texto, $nombres_de_herramientas));
        }

        /*
         * Después el razonamiento SIN etiqueta (misión asistente-diario-20261130, P2): párrafos en inglés dentro de una
         * respuesta en castellano, notas-instrucción y la respuesta final pegada al razonamiento. Si sacó algo, lo que
         * sigue trabaja sobre lo que quedó, igual que con los bloques etiquetados.
         */
        $sin_razonamiento = self::sin_razonamiento_sin_etiqueta($texto);

        if ($sin_razonamiento !== $texto) {

            if (trim($sin_razonamiento) === '') {

                return '';
            }

            return trim(self::limpiar($sin_razonamiento, $nombres_de_herramientas));
        }

        $renglones = preg_split('/\r\n|\n/u', $texto);

        if (!is_array($renglones)) {

            return $texto;
        }

        $quedan = [];
        $saque_algo = false;

        foreach ($renglones as $renglon) {

            if (trim($renglon) === '') {

                $quedan[] = '';

                continue;
            }

            $limpio = self::limpiar_renglon($renglon, $nombres_de_herramientas);

            if ($limpio !== $renglon) {

                $saque_algo = true;
            }

            if (trim($limpio) === '') {

                continue;
            }

            $quedan[] = $limpio;
        }

        if (!$saque_algo) {

            return $texto;
        }

        /* Los huecos que dejó un renglón sacado se colapsan a UNA línea en blanco, como un párrafo. */
        return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $quedan)));
    }

    /**
     * Las etiquetas de bloques internos que nunca le llegan a la persona (misión asistente-mejoras-4-dias, P4,
     * 16/11/2026): son las que usan los modelos para su razonamiento o para «hablarle al sistema».
     */
    const ETIQUETAS_INTERNAS = 'system|thinking|think|reasoning|analysis|internal|scratchpad|reflection|tool_call|function_calls';

    /**
     * El texto sin los BLOQUES INTERNOS etiquetados: `<system>…</system>`, `<thinking>…</thinking>` y sus
     * parientes (ETIQUETAS_INTERNAS), en cualquier canal. Si no hay nada que sacar, vuelve igual, byte por byte.
     *
     * 🔴 EL CASO REAL (Truvari, 13/11/2026, mensaje 259, por WhatsApp, ya en 4.3.59). Le llegó al dueño:
     *
     *   <system>El usuario aclara el criterio: el precio cargado es por caja y hay que dividirlo por la
     *   presentación. En el caso del Rutini, 89.000 / 6 = 14.833,33 por botella. Confirmo.</system>
     *
     * en castellano y sin nombrar ninguna herramienta, así que las reglas por oración (a) y (b) no lo
     * agarraban. Lo que lo delata es la etiqueta, y una persona nunca escribe una así.
     *
     *   - Un bloque cerrado se saca entero, aunque ocupe varios renglones.
     *   - Una etiqueta suelta (una que abre y nunca cierra, o un cierre huérfano) se saca sola, sin el texto de
     *     al lado: llevarse el párrafo podía comerse la respuesta.
     *   - No quedan dobles espacios donde estaba lo que se sacó.
     *
     * @param  string  $texto
     * @return string
     */
    public static function sin_bloques_internos($texto)
    {
        $texto = (string) $texto;

        if (strpos($texto, '<') === false) {

            return $texto;
        }

        $etiquetas = self::ETIQUETAS_INTERNAS;

        $limpio = preg_replace('/<\s*(' . $etiquetas . ')\b[^>]*>.*?<\s*\/\s*\1\s*>/isu', '', $texto);

        if (!is_string($limpio)) {

            return $texto;
        }

        /*
         * Las etiquetas sueltas: una que abre y no cierra, un cierre huérfano, las que se cierran solas. Se saca SOLO
         * la etiqueta (revisión independiente de la rama B: llevarse el párrafo podía comerse la respuesta).
         */
        $limpio = preg_replace('/<\s*\/?\s*(?:' . $etiquetas . ')\b[^>]*\/?\s*>/iu', '', $limpio);

        if (!is_string($limpio) || $limpio === $texto) {

            return $texto;
        }

        /* Sin el doble espacio ni el espacio en el borde de un renglón que deja lo que se sacó. */
        $limpio = (string) preg_replace('/(?<=\S)[ \t]{2,}(?=\S)/u', ' ', $limpio);
        $limpio = (string) preg_replace('/[ \t]+(\r?\n|$)/u', '$1', $limpio);
        $limpio = (string) preg_replace('/^[ \t]+(?=\S)/u', '', $limpio);

        return trim(preg_replace('/\n{3,}/', "\n\n", str_replace("\r\n", "\n", $limpio)));
    }

    /**
     * El texto sin el razonamiento del modelo que llegó SIN etiquetas, o el mismo texto (byte por byte) si no hay
     * nada que sacar. Misión asistente-diario-20261130, P2.
     *
     * 🔴 EL CASO REAL (Ferre Total, mensaje 869, WhatsApp): la respuesta en castellano, una nota para sí mismo («No
     * prometas tiempos. En una línea.»), cinco párrafos de razonamiento en inglés sin ningún marcador y, pegada al
     * último con un punto sin espacio («…doesn't match.Quedó reportado…»), la respuesta final. El filtro por
     * oración no los agarraba: casi ninguna oración tenía un marcador, y la pegada quedaba entera por tener castellano.
     *
     * Cómo decide (todo por párrafo, nunca por la proporción del mensaje: comía catálogos en inglés):
     *   1. Un párrafo con algún renglón de lista no se toca ni cuenta (ahí están los nombres de los productos).
     *   2. Se despegan las oraciones pegadas por un punto sin espacio (salvo links y mails).
     *   3. Una oración es «inglesa» si tiene 6 palabras o más, al menos 3 palabras funcionales inglesas (un tercio
     *      o más), ninguna castellana ni tildes, sin contar lo citado ni los links.
     *   4. Un párrafo es de razonamiento si tiene 2 oraciones inglesas o 1 con marcador, Y el mensaje tiene alguna
     *      oración en castellano fuera de esos párrafos (si no, es un mensaje en inglés y no se toca).
     *   5. En un párrafo de razonamiento se descarta toda oración inglesa; las que vienen DESPUÉS de la última
     *      descartada son la cola pegada, la respuesta final.
     *   6. Las notas-instrucción (NOTA_SIEMPRE) se sacan siempre; las de NOTA_CON_RAZONAMIENTO sólo si hay
     *      razonamiento en el mensaje o van junto a otra nota.
     *   7. Con razonamiento, queda lo de DESPUÉS (la cola más los párrafos que le siguen) si hubo cola pegada o si
     *      repite el comienzo de lo de ANTES (era un borrador repetido); si no, queda lo de antes y lo de después.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function sin_razonamiento_sin_etiqueta($texto)
    {
        $texto = (string) $texto;

        $bloques = preg_split('/(?:\r?\n[ \t]*){2,}/u', trim($texto));

        if (!is_array($bloques) || !count($bloques)) {

            return $texto;
        }

        // Cada párrafo analizado: ver analizar_parrafo().
        $parrafos = [];

        foreach ($bloques as $bloque) {

            $parrafos[] = self::analizar_parrafo($bloque);
        }

        // El mensaje tiene razonamiento si algún párrafo lo es, y es una respuesta en castellano si alguna oración
        // fuera de esos párrafos tiene dos palabras funcionales españolas.
        $primero = null;
        $ultimo = null;
        $hay_castellano = false;

        foreach ($parrafos as $indice => $parrafo) {

            if ($parrafo['razona']) {

                $primero = is_null($primero) ? $indice : $primero;
                $ultimo = $indice;

                continue;
            }

            foreach ($parrafo['lineas'] as $oraciones) {

                foreach ($oraciones as $oracion) {

                    if (self::palabras_espanolas(self::sin_lo_citado(self::sin_links($oracion))) >= 2) {

                        $hay_castellano = true;
                    }
                }
            }
        }

        $con_razonamiento = !is_null($primero) && $hay_castellano;

        /* Lo que queda de cada párrafo sin las notas; un párrafo que no cambió vuelve crudo. */
        $hay_nota_en_el_mensaje = false;
        $cambio = false;

        foreach ($parrafos as $indice => $parrafo) {

            if ($parrafo['lista']) {

                $parrafos[$indice]['queda'] = $parrafo['crudo'];

                continue;
            }

            $hay_nota_siempre = false;

            foreach ($parrafo['lineas'] as $oraciones) {

                foreach ($oraciones as $oracion) {

                    if (preg_match(self::NOTA_SIEMPRE, trim($oracion))) {

                        $hay_nota_siempre = true;
                    }
                }
            }

            $lineas_que_quedan = [];
            $saque = false;

            foreach ($parrafo['lineas'] as $oraciones) {

                $oraciones_que_quedan = [];

                foreach ($oraciones as $oracion) {

                    $es_nota = preg_match(self::NOTA_SIEMPRE, trim($oracion))
                        || (($con_razonamiento || $hay_nota_siempre) && preg_match(self::NOTA_CON_RAZONAMIENTO, trim($oracion)));

                    if ($es_nota) {

                        $saque = true;

                        continue;
                    }

                    $oraciones_que_quedan[] = $oracion;
                }

                $lineas_que_quedan[] = $oraciones_que_quedan;
            }

            $parrafos[$indice]['lineas_que_quedan'] = $lineas_que_quedan;
            $parrafos[$indice]['queda'] = $saque ? self::unir_lineas($lineas_que_quedan) : $parrafo['crudo'];

            if ($saque) {

                $cambio = true;
            }
        }

        if (!$con_razonamiento) {

            if (!$cambio) {

                return $texto;
            }

            $salida = [];

            foreach ($parrafos as $parrafo) {

                if (trim($parrafo['queda']) !== '') {

                    $salida[] = $parrafo['queda'];
                }
            }

            return implode("\n\n", $salida);
        }

        /* Con razonamiento: lo de antes del primero, y la cola pegada del último más lo que le sigue. */
        $antes = [];
        $despues = [];

        foreach ($parrafos as $indice => $parrafo) {

            if ($indice < $primero && trim($parrafo['queda']) !== '') {

                $antes[] = $parrafo['queda'];
            }

            if ($indice > $ultimo && trim($parrafo['queda']) !== '') {

                $despues[] = $parrafo['queda'];
            }
        }

        // La cola pegada: las oraciones que vienen después de la última descartada del último párrafo de razonamiento.
        $cola = self::cola_pegada($parrafos[$ultimo]['lineas_que_quedan']);

        if ($cola !== '') {

            array_unshift($despues, $cola);
        }

        $texto_de_antes = implode("\n\n", $antes);
        $texto_de_despues = implode("\n\n", $despues);

        if ($texto_de_despues !== ''
            && ($cola !== '' || self::primeras_palabras($texto_de_despues, 3) === self::primeras_palabras($texto_de_antes, 3))) {

            return $texto_de_despues;
        }

        return implode("\n\n", array_filter([$texto_de_antes, $texto_de_despues], function ($parte) {
            return $parte !== '';
        }));
    }

    /**
     * El análisis de un párrafo para sin_razonamiento_sin_etiqueta().
     *
     * @param  string  $bloque
     * @return array{crudo: string, lista: bool, lineas: array<int, array<int, string>>, razona: bool}
     */
    protected static function analizar_parrafo($bloque)
    {
        $lineas = preg_split('/\r?\n/u', trim((string) $bloque));

        $analisis = ['crudo' => (string) $bloque, 'lista' => false, 'lineas' => [], 'razona' => false];

        if (!is_array($lineas)) {

            return $analisis;
        }

        foreach ($lineas as $linea) {

            if (self::es_de_lista($linea)) {

                $analisis['lista'] = true;

                return $analisis;
            }
        }

        $inglesas = 0;
        $con_marcador = false;

        foreach ($lineas as $linea) {

            $oraciones = self::oraciones_despegadas($linea);

            $analisis['lineas'][] = $oraciones;

            foreach ($oraciones as $oracion) {

                if (self::es_oracion_inglesa($oracion)) {

                    $inglesas++;

                    if (self::tiene_marcador_sin_etiqueta($oracion)) {

                        $con_marcador = true;
                    }
                }
            }
        }

        $analisis['razona'] = $inglesas >= 2 || ($inglesas === 1 && $con_marcador);

        return $analisis;
    }

    /**
     * Las oraciones de un renglón, separando las que el modelo pegó con un punto sin espacio («match.Quedó»),
     * salvo adentro de un link o un mail.
     *
     * @param  string  $linea
     * @return array<int, string>
     */
    protected static function oraciones_despegadas($linea)
    {
        // Los links y los mails se guardan aparte: su punto no es un fin de oración.
        $protegidos = [];

        $protegida = preg_replace_callback('~(?:https?://|www\.)\S+|\S+@\S+~iu', function ($coincidencia) use (&$protegidos) {

            $clave = "\x01" . count($protegidos) . "\x02";

            $protegidos[$clave] = $coincidencia[0];

            return $clave;
        }, (string) $linea);

        if (!is_string($protegida)) {

            return [trim((string) $linea)];
        }

        // Una minúscula y su punto pegados a una mayúscula o a ¿¡: ahí empieza otra oración.
        $protegida = (string) preg_replace('/(?<=[a-záéíóúñ][.!?])(?=[A-ZÁÉÍÓÚÑ¿¡])/u', ' ', $protegida);

        $oraciones = preg_split('/(?<=[.!?…])\s+/u', trim($protegida), -1, PREG_SPLIT_NO_EMPTY);

        if (!is_array($oraciones)) {

            return [trim((string) $linea)];
        }

        return array_map(function ($oracion) use ($protegidos) {

            return strtr($oracion, $protegidos);
        }, $oraciones);
    }

    /**
     * El texto sin links ni mails (su mayúscula y sus puntos no son prosa).
     *
     * @param  string  $texto
     * @return string
     */
    protected static function sin_links($texto)
    {
        return (string) preg_replace('~(?:https?://|www\.)\S+|\S+@\S+~iu', ' ', (string) $texto);
    }

    /**
     * Las palabras de una oración en minúsculas, con su apóstrofo («doesn't»).
     *
     * @param  string  $oracion
     * @return array<int, string>
     */
    protected static function palabras_de($oracion)
    {
        $minusculas = str_replace("\u{2019}", "'", mb_strtolower((string) $oracion));

        preg_match_all("/\\p{L}[\\p{L}']*/u", $minusculas, $coincidencias);

        return $coincidencias[0];
    }

    /**
     * true si la oración es inglesa de razonamiento (regla 3 de sin_razonamiento_sin_etiqueta()).
     *
     * @param  string  $oracion
     * @return bool
     */
    protected static function es_oracion_inglesa($oracion)
    {
        $limpia = self::sin_lo_citado(self::sin_links($oracion));

        if (preg_match('/[áéíóúüñÁÉÍÓÚÜÑ¿¡]/u', $limpia) || self::palabras_espanolas($limpia) > 0) {

            return false;
        }

        $palabras = self::palabras_de($limpia);

        if (count($palabras) < 6) {

            return false;
        }

        $inglesas = self::cuantas_palabras_inglesas($palabras);

        return $inglesas >= 3 && $inglesas * 3 >= count($palabras);
    }

    /**
     * Cuántas de las palabras son funcionales del inglés de razonamiento.
     *
     * @param  array<int, string>  $palabras
     * @return int
     */
    protected static function cuantas_palabras_inglesas(array $palabras)
    {
        $cuantas = 0;

        foreach ($palabras as $palabra) {

            if (in_array($palabra, self::PALABRAS_INGLESAS_DE_RAZONAMIENTO, true)) {

                $cuantas++;
            }
        }

        return $cuantas;
    }

    /**
     * true si la oración, sin lo citado, no tiene castellano (ni palabras ni tildes) y tiene alguna palabra
     * inglesa: dentro de un párrafo de razonamiento, se descarta. Una oración corta sin palabras de ningún
     * idioma («Listo.») no se toma por razonamiento.
     *
     * @param  string  $oracion
     * @return bool
     */
    protected static function es_oracion_para_descartar($oracion)
    {
        $limpia = self::sin_lo_citado(self::sin_links($oracion));

        if (preg_match('/[áéíóúüñÁÉÍÓÚÜÑ¿¡]/u', $limpia) || self::palabras_espanolas($limpia) > 0) {

            return false;
        }

        return self::cuantas_palabras_inglesas(self::palabras_de($limpia)) >= 1 || self::tiene_marcador_sin_etiqueta($limpia);
    }

    /**
     * true si la oración tiene un marcador de razonamiento (los de siempre o los de MARCADORES_SIN_ETIQUETA).
     *
     * @param  string  $oracion
     * @return bool
     */
    protected static function tiene_marcador_sin_etiqueta($oracion)
    {
        if (self::tiene_marcador($oracion)) {

            return true;
        }

        $minusculas = str_replace("\u{2019}", "'", mb_strtolower((string) $oracion));

        foreach (self::MARCADORES_SIN_ETIQUETA as $marcador) {

            if (preg_match("/(?<![a-z'])" . preg_quote($marcador, '/') . "(?![a-z'])/u", $minusculas)) {

                return true;
            }
        }

        return false;
    }

    /**
     * Las oraciones de un párrafo de razonamiento que vienen después de la última descartada: la respuesta
     * final que el modelo pegó al razonamiento. '' si no hay.
     *
     * @param  array<int, array<int, string>>  $lineas  Las oraciones de cada renglón, sin las notas.
     * @return string
     */
    protected static function cola_pegada(array $lineas)
    {
        $oraciones = [];

        foreach ($lineas as $linea) {

            foreach ($linea as $oracion) {

                $oraciones[] = $oracion;
            }
        }

        $ultima_descartada = -1;

        foreach ($oraciones as $indice => $oracion) {

            if (self::es_oracion_para_descartar($oracion)) {

                $ultima_descartada = $indice;
            }
        }

        return trim(implode(' ', array_slice($oraciones, $ultima_descartada + 1)));
    }

    /**
     * Las líneas de oraciones de un párrafo unidas otra vez: un renglón por línea, oraciones separadas por un espacio.
     *
     * @param  array<int, array<int, string>>  $lineas
     * @return string
     */
    protected static function unir_lineas(array $lineas)
    {
        $renglones = [];

        foreach ($lineas as $oraciones) {

            if (count($oraciones)) {

                $renglones[] = implode(' ', $oraciones);
            }
        }

        return implode("\n", $renglones);
    }

    /**
     * Las primeras palabras de un texto, en minúsculas y sin tildes ni signos, para ver si dos textos arrancan igual.
     *
     * @param  string  $texto
     * @param  int  $cuantas
     * @return string
     */
    protected static function primeras_palabras($texto, $cuantas)
    {
        $normalizado = strtr(mb_strtolower((string) $texto), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        $palabras = preg_split('/[^a-z0-9]+/', $normalizado, -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_slice(is_array($palabras) ? $palabras : [], 0, $cuantas));
    }

    /**
     * true si el texto ENTERO es razonamiento filtrado (limpiarlo lo deja vacío). Lo usa también
     * AsistenteIaService para descartar un bloque `text` completo antes de unir los bloques.
     *
     * @param  string  $texto
     * @param  array<int, string>  $nombres_de_herramientas
     * @return bool
     */
    public static function es_razonamiento_filtrado($texto, array $nombres_de_herramientas)
    {
        return trim((string) $texto) !== '' && trim(self::limpiar($texto, $nombres_de_herramientas)) === '';
    }

    /**
     * Un renglón sin sus oraciones filtradas: la línea de lista entera si nombra una herramienta (si
     * no, intacta), y en el resto, oración por oración. Si no se saca nada, vuelve igual.
     *
     * @param  string  $renglon
     * @param  array<int, string>  $nombres_de_herramientas
     * @return string
     */
    protected static function limpiar_renglon($renglon, array $nombres_de_herramientas)
    {
        if (self::es_de_lista($renglon)) {

            return self::nombra_una_herramienta($renglon, $nombres_de_herramientas) ? '' : $renglon;
        }

        if (mb_stripos($renglon, '[Tarjeta') !== false || mb_stripos($renglon, '[El sistema') !== false) {

            return '';
        }

        $oraciones = preg_split('/(?<=[.!?…])\s+/u', trim($renglon));

        if (!is_array($oraciones)) {

            return $renglon;
        }

        $quedan = [];
        $saque = false;

        foreach ($oraciones as $oracion) {

            if (self::oracion_filtrada($oracion, $nombres_de_herramientas)) {

                $saque = true;

                continue;
            }

            $quedan[] = $oracion;
        }

        return $saque ? implode(' ', $quedan) : $renglon;
    }

    /**
     * Las reglas (a) y (b) del docblock de la clase, sobre una oración.
     *
     * @param  string  $oracion
     * @param  array<int, string>  $nombres_de_herramientas
     * @return bool
     */
    protected static function oracion_filtrada($oracion, array $nombres_de_herramientas)
    {
        if (trim($oracion) === '') {

            return false;
        }

        if (self::nombra_una_herramienta($oracion, $nombres_de_herramientas)) {

            return true;
        }

        return self::tiene_marcador($oracion)
            && self::palabras_espanolas($oracion) === 0
            && !preg_match('/[áéíóúüñÁÉÍÓÚÜÑ¿¡]/u', (string) $oracion);
    }

    /**
     * @param  string  $texto
     * @param  array<int, string>  $nombres_de_herramientas
     * @return bool
     */
    protected static function nombra_una_herramienta($texto, array $nombres_de_herramientas)
    {
        foreach ($nombres_de_herramientas as $nombre) {

            $nombre = trim((string) $nombre);

            if ($nombre !== '' && preg_match('/(?<![a-z0-9_])' . preg_quote($nombre, '/') . '(?![a-z0-9_])/i', (string) $texto)) {

                return true;
            }
        }

        return false;
    }

    /**
     * true si el renglón es un ítem de lista: "-", "*", "•" o un número con punto o paréntesis.
     *
     * @param  string  $renglon
     * @return bool
     */
    protected static function es_de_lista($renglon)
    {
        return (bool) preg_match('/^\s*([-*•·]|\d+[.)])\s/u', (string) $renglon);
    }

    /**
     * @param  string  $texto
     * @return bool
     */
    protected static function tiene_marcador($texto)
    {
        /* El apóstrofo tipográfico (’) se lleva al recto: "I’ll" es "i'll". */
        $minusculas = str_replace("\u{2019}", "'", mb_strtolower((string) $texto));

        foreach (self::MARCADORES_DE_RAZONAMIENTO as $marcador) {

            if (preg_match("/(?<![a-z'])" . preg_quote($marcador, '/') . "(?![a-z'])/u", $minusculas)) {

                return true;
            }
        }

        return false;
    }

    /**
     * Cuántas palabras funcionales del castellano tiene el texto.
     *
     * @param  string  $texto
     * @return int
     */
    protected static function palabras_espanolas($texto)
    {
        $normalizado = strtr(mb_strtolower((string) $texto), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        $palabras = preg_split('/[^a-z]+/', $normalizado, -1, PREG_SPLIT_NO_EMPTY);

        if (!is_array($palabras)) {

            return 0;
        }

        $cuantas = 0;

        foreach ($palabras as $palabra) {

            if (in_array($palabra, self::PALABRAS_ESPANOLAS, true)) {

                $cuantas++;
            }
        }

        return $cuantas;
    }
}
