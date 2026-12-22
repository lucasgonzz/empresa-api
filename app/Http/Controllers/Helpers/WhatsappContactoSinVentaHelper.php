<?php

namespace App\Http\Controllers\Helpers;

use App\Models\Client;
use App\Models\Provider;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\BusinessHoursReader;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LO QUE EL AGENTE DE CLIENTES POR WHATSAPP NO LE VENDE NI LE CONTESTA DE MÁS (misión asistente-diario-20261211: L6, L7 y K4).
 *
 * 🔴 L6 — EL CASO REAL: un distribuidor le escribió al comercio «Mañana andamos por la zona avisame si necesitan algo» y el agente le ofreció precios
 * como si fuera un cliente. Si el teléfono del chat es el de un proveedor cargado del MISMO dueño (se comparan los últimos 10 dígitos), el agente no
 * llama al modelo: deja una respuesta neutra y el chat queda marcado como consulta para el comercio. La regla del prompt cubre al viajante que no
 * está cargado como proveedor.
 *
 * 🔴 L7 — EL CASO REAL (Ferre Total, chat 134, mensajes 620-623): el agente se despidió («¡Gracias a vos! Que tengas buen día»), el cliente contestó
 * «Igualmente» y el agente volvió a despedirse. Si la última saliente de la IA fue un cierre de cortesía y lo único que escribió el cliente desde
 * entonces es otro cierre, el agente se calla.
 *
 * 🔴 K4 — EL CASO REAL: el agente dijo «mañana sábado de 8 a 13» un miércoles porque no sabía qué día era. `nota_de_fecha_y_horario()` arma la
 * línea interna con la fecha y la hora del comercio, mañana, y el horario de hoy y de mañana si está cargado.
 *
 * Nunca lanza: ante cualquier falla devuelve «no» (el agente contesta como siempre) o una nota vacía.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class WhatsappContactoSinVentaHelper
{
    /** Lo que se le contesta a un proveedor (sin llamar al modelo). */
    const RESPUESTA_A_PROVEEDOR = 'Gracias, le paso tu mensaje al equipo del comercio.';

    /** Cómo empieza la nota del seguimiento de un proveedor; sigue su nombre. */
    const NOTA_DE_PROVEEDOR = 'Mensaje de proveedor: ';

    /**
     * Las frases de AGRADECIMIENTO o DESPEDIDA (normalizadas: minúsculas, sin tildes ni signos). Un cierre de cortesía tiene que traer al menos una. Las más
     * largas primero, para que «muchas gracias» no se coma «gracias» a medias.
     */
    const FRASES_FUERTES = [
        'cualquier cosa me escribis', 'cualquier cosa escribime', 'cualquier cosa avisame', 'estamos en contacto', 'que tengas un buen dia',
        'que tengas buen dia', 'que tengas buenas tardes', 'que tengas buena tarde', 'que tengas buenas noches', 'que tengas buena noche',
        'que descanses', 'buen fin de semana', 'gracias a vos', 'a vos tambien', 'muchas gracias', 'mil gracias', 'hasta luego', 'hasta manana',
        'nos vemos', 'un abrazo', 'igualmente', 'de nada', 'gracias', 'saludos', 'abrazo', 'chau', 'chao', 'igual', 'a vos',
    ];

    /**
     * Las frases SUELTAS que acompañan un cierre pero solas NO lo son: un saludo («buen día») o un «dale» / «ok» / «perfecto» es el cliente que sigue la
     * charla o que acepta una oferta, no el que se despide.
     */
    const FRASES_DEBILES = [
        'buenas tardes', 'buenas noches', 'buenisimo', 'perfecto', 'buen dia', 'genial', 'okey', 'dale', 'listo', 'joya', 'ok',
    ];

    /** Hasta cuántos minutos atrás tiene que ser la despedida del agente para que el cierre del cliente no se conteste (2 h). */
    const MINUTOS_DE_LA_DESPEDIDA = 120;

    /** Las palabras con las que un proveedor ya atendido pide algo como si fuera un cliente (precio, producto, stock, comprar…). */
    const PEDIDO_DE_CLIENTE = '/\b(?:precios?|cuanto|cuesta|sale|salen|tenes|tienen|hay|stock|quiero|necesito|necesitamos|comprar|pedido|pedir|presupuesto|llevar|envio|envios)\b/u';

    /** R12: cómo empieza la nota del seguimiento cuando quien escribe dice que le cotiza al comercio y NO está cargado como proveedor. */
    const NOTA_DE_PROVEEDOR_NO_CARGADO = 'Mensaje de proveedor (no está cargado)';

    /** R12: nota interna del turno del modelo cuando quien escribe le cotiza al comercio y después pide algo como un cliente. */
    const NOTA_DEL_TURNO_DE_QUIEN_COTIZA = '[Nota interna del sistema, el cliente no la ve] Quien escribe le cotiza al comercio (es un proveedor, no un cliente): no le ofrezcas productos ni precios por tu cuenta; contestá sólo a lo que pide ahora como cliente.';

    /** R12: cuántos días hacia atrás se buscan los mensajes en los que el contacto dice que le cotiza al comercio. */
    const DIAS_DE_QUIEN_COTIZA = 30;

    /**
     * R12: frases en primera persona de quien le cotiza al comercio, sobre el texto normalizado: «te lo cotizo», «les cotizamos», «ya les coticé». Sólo el verbo con
     * pronombre (ronda 2: «te paso/mando la cotización» lo dice también un cliente que trae la de otro lado). Con el pronombre delante (te / les) queda sólo el proveedor: «¿cómo cotizo el envío?» (un
     * cliente) y «te paso la lista» (lo dice también un cliente) no entran.
     */
    const COTIZA_AL_COMERCIO = '/\b(?:te|les)\s+(?:lo|la|los|las)\s+(?:cotizo|cotizamos|cotice|cotizaremos)\b|\b(?:te|les)\s+(?:cotizo|cotizamos|cotice|cotizaremos)\b/';

    /** AA6 (asistente-diario-20261222): cuántos días hacia atrás vale el pedido de lista de precios que hizo el comercio. */
    const DIAS_DEL_PEDIDO_DE_LISTA = 7;

    /** AA6: las palabras de relleno que pueden quedar entre el verbo y «la lista» («me envías nuevamente la lista»). */
    const RELLENO_ANTES_DE_LA_LISTA = '(?:(?:la|las|los|el|una|un|su|tu|sus|tus|de|nueva|ultima|ultimas|nuevamente|por|favor|porfavor)\s+){0,5}';

    /** AA6: cómo se nombra lo que se pide: la lista de precios o los precios actualizados. */
    const LISTA_DE_PRECIOS = '(?:lista\s+de\s+precios?|lista\s+(?:actualizada|vigente)|precios?\s+actualizad\w*)';

    /**
     * AA6: un verbo de pedido dirigido al contacto PEGADO a la lista, sobre una oración normalizada. «Me pasás lo que necesitás»
     * o «cualquier cosa que quieras pedir» no piden ninguna lista.
     */
    const PIDE_LA_LISTA = '/\b(?:pedirte|pedirles|(?:te|les)\s+(?:puedo|podria)\s+pedir|me\s+(?:envias|envies|enviarias|mandas|mandes|mandarias|pasas|pases|pasarias)|necesitaria|necesito)\s+'
        . self::RELLENO_ANTES_DE_LA_LISTA . self::LISTA_DE_PRECIOS . '/';

    /** AA6: el comercio está ENTREGANDO su lista («te paso», «ahí te mandé la lista»): ese mensaje no pide nada. */
    const ENTREGA_LA_LISTA = '/\b(?:te|les)\s+(?:paso|mando|envio|adjunto|dejo|comparto|pase|mande|adjunte|deje|comparti)\s+'
        . self::RELLENO_ANTES_DE_LA_LISTA . self::LISTA_DE_PRECIOS . '/';

    /** B7 (asistente-diario-20261217, W17): «andamos por la zona», sobre el texto normalizado. */
    const OFRECE_VISITA_ZONA = '/\b(?:andamos|ando|estamos|pasamos)\s+por\s+la\s+zona\b/';

    /**
     * B7: «avisame si necesitan», «avisen si les hace falta», sobre el texto normalizado. Ronda 2: después del verbo tiene que venir «algo», «alguna cosa»,
     * «mercadería», «reponer» o el final de la frase (con un saludo de cierre): «avisame si necesitan el comprobante» es de un cliente.
     */
    const OFRECE_VISITA_AVISO = '/\b(?:avisame|avisanos|avisen|avisa)\s+si\s+(?:necesitan|precisan|les\s+hace\s+falta)(?:\s+(?:algo|alguna\s+cosa|mercaderia|reponer))?(?:\s+(?:gracias|saludos|abrazo|besos))?\s*$/';

    /** B7 (ronda 2): si el mensaje habla de esto, quien escribe es un cliente aunque diga «ando por la zona»: retirar, transferencia, pago, comprobante, pedido, compra, turno, presupuesto, «mis datos». */
    const NO_ES_UNA_OFERTA = '/\b(?:retir\w*|transfer\w*|pag\w*|comprobante\w*|pedido\w*|compra\w*|turno\w*|presupuesto\w*|mis\s+datos)\b/';

    /**
     * ¿El comercio le pidió a este contacto su lista de precios hace poco? (misión asistente-diario-20261222, AA6).
     *
     * 🔴 EL CASO REAL (Ferre Total, chats 115, 164, 166 y 167): el comercio pidió la lista desde el celular y la contestación del
     * proveedor («ahí te envié la lista de precios vigente») se trató como la de un cliente. Se miran los salientes que escribió UNA
     * PERSONA del comercio (no la IA) en los últimos DIAS_DEL_PEDIDO_DE_LISTA días: alguno tiene que pedir la lista (ver
     * {@see self::comercio_pide_la_lista()}). No se mira sólo el último: un «gracias!» después no lo anula. Un chat de un cliente nunca
     * es un proveedor.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return bool
     */
    public static function el_comercio_le_pidio_precios(WhatsappChat $chat)
    {
        try {

            if (! $chat->exists) {

                return false;
            }

            $salientes = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                                            ->where('direction', 'out')
                                            ->whereIn('source', WhatsappChatHelper::FUENTES_DE_UNA_PERSONA)
                                            ->where('created_at', '>=', now()->subDays(self::DIAS_DEL_PEDIDO_DE_LISTA))
                                            ->orderBy('id', 'DESC')
                                            ->limit(30)
                                            ->pluck('body');

            foreach ($salientes as $cuerpo) {

                if (self::comercio_pide_la_lista((string) $cuerpo)) {

                    return ! self::es_tambien_un_cliente($chat);
                }
            }

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('WhatsappContactoSinVentaHelper: no se pudo mirar si el comercio pidió precios; el agente contesta como siempre.', [
                'chat_id' => (int) $chat->id,
                'error'   => $e->getMessage(),
            ]);
        }

        return false;
    }

    /**
     * ¿Este mensaje del comercio le pide la lista al contacto? (AA6). Si en algún lado dice que la entrega él, no. El verbo y la lista
     * tienen que estar en la misma oración: por eso se parte antes de normalizar, que borra la puntuación.
     *
     * @param  string  $cuerpo  Mensaje saliente.
     * @return bool
     */
    protected static function comercio_pide_la_lista($cuerpo)
    {
        if (preg_match(self::ENTREGA_LA_LISTA, self::normalizar($cuerpo)) === 1) {

            return false;
        }

        foreach (preg_split('/[.!?\n]+/u', (string) $cuerpo) as $oracion) {

            if (preg_match(self::PIDE_LA_LISTA, self::normalizar($oracion)) === 1) {

                return true;
            }
        }

        return false;
    }

    /**
     * El proveedor del dueño del chat cuyo teléfono coincide con el del chat (últimos 10 dígitos), o null.
     *
     * Sólo proveedores del MISMO dueño (`user_id` del chat). Si dos proveedores comparten el número, el primero por id: es proveedor igual.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return \App\Models\Provider|null
     */
    public static function proveedor_del_chat(WhatsappChat $chat)
    {
        try {

            if (trim((string) $chat->phone) === '') {

                return null;
            }

            $candidatos = Provider::where('user_id', (int) $chat->user_id)
                                  ->whereNotNull('phone')
                                  ->where('phone', '!=', '')
                                  ->orderBy('id')
                                  ->get(['id', 'name', 'phone']);

            foreach ($candidatos as $proveedor) {

                if (WhatsappPhoneHelper::matches($proveedor->phone, $chat->phone)) {

                    // R1: un chat vinculado a un cliente, o con el teléfono de un cliente del dueño, es un cliente aunque el número también esté cargado
                    // como proveedor. Sólo se mira cuando YA hay un proveedor que coincide (no se leen los teléfonos de los clientes en cada job).
                    if (self::es_tambien_un_cliente($chat)) {

                        return null;
                    }

                    return $proveedor;
                }
            }

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('WhatsappContactoSinVentaHelper: no se pudo buscar el proveedor del chat; el agente contesta como siempre.', [
                'chat_id' => (int) $chat->id,
                'error'   => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * R12 de asistente-diario-20261215-b. ¿Alguien que NO está cargado como proveedor le dijo al comercio que le cotiza?
     *
     * 🔴 EL CASO REAL (Ferre Total, chat 126, mensajes 741 y 797–802): un proveedor escribió «Dale ya te lo cotizo» y el agente le contestó como si fuera un
     * cliente que pide cotización: L6 sólo cubre al contacto cuyo teléfono está en `providers`. Se mira lo que el contacto escribió en los últimos
     * DIAS_DE_QUIEN_COTIZA días: algún entrante, sin «?», que diga en primera persona que le cotiza al comercio (COTIZA_AL_COMERCIO). No aplica si el chat
     * es de un cliente (vinculado o con el teléfono de un Client del dueño).
     *
     * 🔴 Ante la duda NO dispara: se midió que «cotizo/cotizamos» dicho por un contacto aparece también en «¿cómo cotizo el envío?» (un cliente), y que «necesito la
     * lista» o «te paso la lista» los dice también un cliente; por eso sólo valen las frases con el pronombre delante y sin pregunta. Tres guardas de texto
     * se retiraron de corridas anteriores por falsos positivos: no sumes frases a este patrón sin un caso negativo real.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return bool
     */
    public static function cotiza_al_comercio(WhatsappChat $chat)
    {
        try {

            if (! $chat->exists) {

                return false;
            }

            $entrantes = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                                            ->where('direction', 'in')
                                            ->where('created_at', '>=', now()->subDays(self::DIAS_DE_QUIEN_COTIZA))
                                            ->orderBy('id', 'DESC')
                                            ->limit(100)
                                            ->pluck('body');

            $lo_dijo = false;

            foreach ($entrantes as $cuerpo) {

                $con_pregunta = strpos((string) $cuerpo, '?') !== false || strpos((string) $cuerpo, '¿') !== false;

                if (! $con_pregunta && preg_match(self::COTIZA_AL_COMERCIO, self::normalizar($cuerpo)) === 1) {

                    $lo_dijo = true;
                    break;
                }

                // B7: el ofrecimiento de una visita se mira por ORACIÓN (el «?» de un saludo no lo anula).
                if (self::ofrece_una_visita((string) $cuerpo)) {

                    $lo_dijo = true;
                    break;
                }
            }

            // Un chat de un cliente nunca es un proveedor, diga lo que diga (sólo se mira si hubo una frase, para no leer los clientes en cada turno).
            return $lo_dijo && ! self::es_tambien_un_cliente($chat);

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('WhatsappContactoSinVentaHelper: no se pudo mirar si el contacto le cotiza al comercio; el agente contesta como siempre.', [
                'chat_id' => (int) $chat->id,
                'error'   => $e->getMessage(),
            ]);
        }

        return false;
    }

    /**
     * B7 (asistente-diario-20261217, W17). ¿El mensaje ofrece una visita? Las DOS señales («andamos por la zona» y «avisame si necesitan») en la misma oración y
     * sin pregunta en esa oración. Las oraciones se cortan en «!», «?» y saltos de línea (un punto no corta: «Pasamos por la zona mañana. Avisen si necesitan algo»
     * es un solo ofrecimiento); una oración con «?» o «¿» no cuenta, así que «ando por la zona, avisame si necesitan algo, ¿llegan los tornillos?» es de un cliente.
     *
     * @param  string  $cuerpo  Un mensaje entrante.
     * @return bool
     */
    protected static function ofrece_una_visita($cuerpo)
    {
        // Ronda 2: un mensaje que habla de retirar, pagar o un pedido es de un cliente.
        if (preg_match(self::NO_ES_UNA_OFERTA, self::normalizar($cuerpo)) === 1) {

            return false;
        }

        foreach (preg_split('/(?<=[!?])\s+|\n+/u', $cuerpo) as $oracion) {

            if (strpos($oracion, '?') !== false || strpos($oracion, '¿') !== false) {

                continue;
            }

            $texto = self::normalizar($oracion);

            if (preg_match(self::OFRECE_VISITA_ZONA, $texto) === 1 && preg_match(self::OFRECE_VISITA_AVISO, $texto) === 1) {

                return true;
            }
        }

        return false;
    }

    /**
     * true si el chat está vinculado a un cliente o su teléfono es el de un Client del mismo dueño.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return bool
     */
    protected static function es_tambien_un_cliente(WhatsappChat $chat)
    {
        if (!is_null($chat->client_id) && (int) $chat->client_id > 0) {

            return true;
        }

        foreach (Client::where('user_id', (int) $chat->user_id)->whereNotNull('phone')->where('phone', '!=', '')->pluck('phone') as $telefono_del_cliente) {

            if (WhatsappPhoneHelper::matches($telefono_del_cliente, $chat->phone)) {

                return true;
            }
        }

        return false;
    }

    /**
     * La nota del seguimiento de un proveedor, acotada al largo de la columna (255).
     *
     * @param  \App\Models\Provider  $proveedor
     * @return string
     */
    public static function nota_del_proveedor(Provider $proveedor)
    {
        return mb_substr(self::NOTA_DE_PROVEEDOR . trim((string) $proveedor->name), 0, 200);
    }

    /**
     * true si ya se le contestó al proveedor y el chat sigue como consulta para el comercio: no se vuelve a contestar.
     *
     * Vale si la última saliente del chat es la respuesta neutra, o si el chat ya está marcado como consulta.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return bool
     */
    public static function ya_se_le_contesto_al_proveedor(WhatsappChat $chat)
    {
        if ((string) $chat->follow_up === WhatsappChat::FOLLOW_UP_CONSULTA) {

            return true;
        }

        $ultima = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                                     ->where('direction', 'out')
                                     ->orderBy('id', 'DESC')
                                     ->first();

        return !is_null($ultima) && trim((string) $ultima->body) === self::RESPUESTA_A_PROVEEDOR;
    }

    /**
     * true si lo que el cliente escribió y falta contestar pide productos o precios como lo haría un cliente (R1): a un proveedor ya atendido con la
     * respuesta neutra eso se le contesta normal; si sólo insiste («¿viste mi mensaje?») sigue callado.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return bool
     */
    public static function pide_como_un_cliente(WhatsappChat $chat)
    {
        $ultima_saliente = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $entrantes = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                                        ->where('direction', 'in')
                                        ->when(!is_null($ultima_saliente), function ($consulta) use ($ultima_saliente) {
                                            return $consulta->where('id', '>', (int) $ultima_saliente->id);
                                        })
                                        ->pluck('body');

        return preg_match(self::PEDIDO_DE_CLIENTE, self::normalizar(implode(' ', $entrantes->all()))) === 1;
    }

    /**
     * El texto sin acentos, en minúsculas, sin signos ni emojis y con los espacios colapsados.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function normalizar($texto)
    {
        $simple = Str::ascii(mb_strtolower((string) $texto, 'UTF-8'));

        $sin_signos = preg_replace('/[^a-z0-9\s]+/u', ' ', $simple);

        return trim((string) preg_replace('/\s+/u', ' ', (string) $sin_signos));
    }

    /**
     * Consume del texto normalizado, de a una, las frases de cierre (fuertes y débiles). Devuelve si el texto entero eran frases y si hubo alguna fuerte.
     *
     * @param  string  $resto  El texto normalizado.
     * @return array{0: bool, 1: bool}  [todo era cierre, hubo un agradecimiento o despedida]
     */
    protected static function consumir_frases($resto)
    {
        $hubo_fuerte = false;

        while ($resto !== '') {

            $consumio = false;

            foreach (array_merge(self::FRASES_FUERTES, self::FRASES_DEBILES) as $frase) {

                if ($resto === $frase || strpos($resto, $frase . ' ') === 0) {

                    $hubo_fuerte = $hubo_fuerte || in_array($frase, self::FRASES_FUERTES, true);
                    $resto = trim(substr($resto, strlen($frase)));
                    $consumio = true;

                    break;
                }
            }

            if (!$consumio) {

                return [false, $hubo_fuerte];
            }
        }

        return [true, $hubo_fuerte];
    }

    /**
     * true si el texto del CLIENTE es sólo un cierre de cortesía: un agradecimiento o una despedida («Igualmente», «Perfecto, muchas gracias», un 👍).
     *
     * 🔴 R1: un saludo («Buen día», «Buenas tardes») o un «dale» / «ok» / «perfecto» / «listo» SOLOS no son un cierre: son el cliente que vuelve a escribir o que acepta
     * una oferta, y se contestan. Hace falta al menos un agradecimiento o una despedida, sin ninguna otra palabra («Gracias, ¿tienen envío?» no es un cierre).
     * Un texto de sólo emojis o signos sí.
     *
     * @param  string  $texto
     * @return bool
     */
    public static function es_cierre_de_cortesia($texto)
    {
        $original = trim((string) $texto);

        if ($original === '' || mb_strpos($original, '?') !== false) {

            return false;
        }

        $resto = self::normalizar($original);

        // Sólo emojis o signos: un 👌 o un 👍 es un acuse.
        if ($resto === '') {

            return true;
        }

        list($todo_era_cierre, $hubo_fuerte) = self::consumir_frases($resto);

        return $todo_era_cierre && $hubo_fuerte;
    }

    /**
     * true si TODO lo que mandó el agente fue una despedida: sólo frases de cortesía de cierre (con al menos un agradecimiento o despedida) y, a lo sumo, el
     * nombre del cliente tras una coma («De nada, Diego. Que tengas buen día.»).
     *
     * 🔴 R1: no alcanza con CONTENER un saludo («¡Buen día! Tenemos cemento a $5.000. Si querés te lo reservo.» no es una despedida).
     *
     * @param  string  $texto
     * @return bool
     */
    public static function es_una_despedida($texto)
    {
        $original = trim((string) $texto);

        if ($original === '' || mb_strpos($original, '?') !== false || mb_strlen($original) > 140) {

            return false;
        }

        // El nombre del cliente tras una coma («De nada, Diego.») no cuenta como otra cosa que cortesía.
        $sin_el_nombre = (string) preg_replace('/,\s+\p{Lu}[\p{L}]{1,15}(?=[.,!\s]|$)/u', '', $original, 1);

        list($todo_era_cierre, $hubo_fuerte) = self::consumir_frases(self::normalizar($sin_el_nombre));

        return $todo_era_cierre && $hubo_fuerte;
    }

    /**
     * true si lo único que falta contestar son cierres de cortesía del cliente y lo último que dijo el agente fue una despedida (L7).
     *
     * La última saliente tiene que ser del agente (`source` `ia`) y estar enviada (no un borrador `a_confirmar`); todo lo que escribió el
     * cliente desde entonces tiene que ser un cierre. Con una saliente de una persona, o sin entrantes, no aplica.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return bool
     */
    public static function solo_hay_cortesia_tras_una_despedida(WhatsappChat $chat)
    {
        try {

            $ultima_saliente = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                                                  ->where('direction', 'out')
                                                  ->orderBy('id', 'DESC')
                                                  ->first();

            if (is_null($ultima_saliente) || (string) $ultima_saliente->source !== 'ia' || (string) $ultima_saliente->ai_status === 'a_confirmar') {

                return false;
            }

            // R1: la despedida tiene que ser reciente: un saludo de días después siempre se contesta.
            if (is_null($ultima_saliente->created_at) || Carbon::parse($ultima_saliente->created_at)->lt(Carbon::now()->subMinutes(self::MINUTOS_DE_LA_DESPEDIDA))) {

                return false;
            }

            if (!self::es_una_despedida((string) $ultima_saliente->body)) {

                return false;
            }

            $entrantes = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                                            ->where('direction', 'in')
                                            ->where('id', '>', (int) $ultima_saliente->id)
                                            ->orderBy('id')
                                            ->get(['id', 'body', 'media_type']);

            if (!count($entrantes)) {

                return false;
            }

            foreach ($entrantes as $entrante) {

                // Una foto o un audio no es un cierre aunque no traiga texto.
                if (trim((string) $entrante->media_type) !== '' || !self::es_cierre_de_cortesia((string) $entrante->body)) {

                    return false;
                }
            }

            return true;

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('WhatsappContactoSinVentaHelper: no se pudo revisar el cierre de cortesía; el agente contesta como siempre.', [
                'chat_id' => (int) $chat->id,
                'error'   => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Un rango del horario como «8 a 13» o «8:30 a 13:30».
     *
     * @param  array  $rango  `{desde: 'HH:MM', hasta: 'HH:MM'}`.
     * @return string
     */
    protected static function rango_en_palabras(array $rango)
    {
        $hora = function ($texto) {

            $partes = explode(':', (string) $texto);
            $horas  = (string) (int) $partes[0];
            $minutos = isset($partes[1]) ? $partes[1] : '00';

            return $minutos === '00' ? $horas : $horas . ':' . $minutos;
        };

        return $hora(isset($rango['desde']) ? $rango['desde'] : '') . ' a ' . $hora(isset($rango['hasta']) ? $rango['hasta'] : '');
    }

    /**
     * El horario de un día para decirlo en la nota: «8 a 13 y 16 a 20», «cerrado», o null si no se sabe (un día sin horario cargado NO es cerrado).
     *
     * @param  array  $dia  Lo que devuelve BusinessHoursReader::dia_de_fecha().
     * @return string|null
     */
    protected static function horario_del_dia(array $dia)
    {
        if (!isset($dia['abierto']) || is_null($dia['abierto'])) {

            return null;
        }

        if ($dia['abierto'] === false) {

            return 'cerrado';
        }

        $rangos = [];

        foreach ((isset($dia['rangos']) && is_array($dia['rangos'])) ? $dia['rangos'] : [] as $rango) {

            if (is_array($rango)) {
                $rangos[] = self::rango_en_palabras($rango);
            }
        }

        return count($rangos) ? implode(' y ', $rangos) : null;
    }

    /**
     * true si lo que escribió el cliente habla de un día, de «hoy» o «mañana», de la hora o del horario del comercio.
     *
     * @param  string  $texto
     * @return bool
     */
    public static function habla_de_dias_u_horarios($texto)
    {
        return preg_match(
            '/\b(?:hoy|manana|pasado|horarios?|horas?|abren|abris|abrimos|abre|abierto|cierran|cerrado|cierra|atienden|atiende|lunes|martes|miercoles|jueves|viernes|sabados?|domingos?|semana|feriado|tarde|noche|temprano|entrega|retiro|retirar|pasar|paso)\b/u',
            self::normalizar($texto)
        ) === 1;
    }

    /**
     * La nota interna que va en el último mensaje del turno con la fecha y la hora del comercio (K4).
     *
     * «[Nota interna del sistema] Hoy es miércoles 09/12/2026, 13:25 (hora del comercio). Mañana es jueves 10/12. Horario de hoy: 8 a 13.
     * Horario de mañana: 8 a 13 y 16 a 20.» Los horarios sólo si el comercio los cargó; un día sin horario no se dice cerrado. Va en la parte
     * variable del turno (no en el system) para no romper el caché del prompt.
     *
     * @param  int  $user_id  El dueño del bot.
     * @param  string  $mensajes_del_cliente  Lo que el cliente escribió y falta contestar.
     * @return string  La nota, o '' si no hace falta o no se pudo armar.
     */
    public static function nota_de_fecha_y_horario($user_id, $mensajes_del_cliente = '')
    {
        try {

            // Sólo cuando el cliente habla de días u horarios: en el resto de los turnos el payload queda byte por byte como antes.
            if (!self::habla_de_dias_u_horarios($mensajes_del_cliente)) {

                return '';
            }

            $lector = BusinessHoursReader::for_user_o_instancia((int) $user_id);

            $zona   = $lector->timezone();
            $hoy    = Carbon::now($zona)->locale('es');
            $manana = $hoy->copy()->addDay();

            $nota = '[Nota interna del sistema] Hoy es ' . $hoy->isoFormat('dddd DD/MM/YYYY, HH:mm') . ' (hora del comercio). Mañana es '
                . $manana->isoFormat('dddd DD/MM') . '.';

            if ($lector->hay_dato()) {

                $de_hoy    = self::horario_del_dia($lector->dia_de_fecha($hoy));
                $de_manana = self::horario_del_dia($lector->dia_de_fecha($manana));

                if (!is_null($de_hoy)) {
                    $nota .= ' Horario de hoy: ' . $de_hoy . '.';
                }

                if (!is_null($de_manana)) {
                    $nota .= ' Horario de mañana: ' . $de_manana . '.';
                }
            }

            return $nota . ' Usá estas fechas para decir «hoy», «mañana» o el día de la semana; no los adivines.';

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('WhatsappContactoSinVentaHelper: no se pudo armar la nota de fecha y horario; el turno va sin ella.', ['error' => $e->getMessage()]);

            return '';
        }
    }
}
