<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\Order\ComboEsquemaHelper;
use App\Http\Controllers\Helpers\OrderHelper;
use App\Models\AiAvisoDelAsistente;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\ConceptoStockMovement;
use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * LOS AVISOS QUE EL DUEÑO LE PIDE A SU ASISTENTE (misión asistente-truvari-pedidos-fallidos, C2, 13/11/2026).
 *
 * 🔴 EL CASO REAL (Truvari, conversación 7). Fernando le pidió a su asistente por WhatsApp «avisame cuando
 * entre un pedido nuevo en la tienda online», después «a las 8, a las 12, a las 16 y a las 22 revisá si hay un
 * pedido nuevo y avisame» y «cuando un producto llegue a stock cero avisame por este medio». El asistente armó
 * una tarea de agenda con recordatorio a las 08:00, que no revisa nada, y lo del stock no lo pudo hacer.
 *
 * 🔴 SALEN POR EL CANAL DE RECORDATORIOS, SIN TOCAR EL ADMIN. El admin ya consulta a todos los clientes cada
 * 5 minutos GET admin-sync/asistente/recordatorios-pendientes y, con la ventana de 24 h cerrada, manda la
 * plantilla aprobada `cc_recordatorio_asistente` con el `detalle` como variable (AsistenteRecordatoriosService,
 * master). Para él el `id` es opaco: lo reclama, lo manda y lo devuelve en recordatorios/avisado. Así que estos
 * avisos son ítems más de RecordatoriosDelAsistenteHelper::pendientes(), con la misma forma (id, fecha, hora,
 * detalle, texto, ai_conversation_id, ruta) y un id propio que marcar_avisado() reconoce por el prefijo:
 *
 *   recordatorio:pedido_tienda:{order_id}-{created_at unix}              un pedido nuevo, «al toque»
 *   recordatorio:pedidos_tienda:{desde unix}:{Y-m-d}:{HHMM}              el resumen de una hora fija
 *   recordatorio:stock_cero:{id del último movimiento incluido}          los artículos que se quedaron sin stock
 *
 * 🔴 APAGADOS POR DEFECTO Y CON CURSOR POR ID (revisión independiente del bloque C, D3/D4). Las preferencias
 * viven en `users` del dueño (migración 2026_11_13_100000) y las cambia la tarjeta de proponer_avisos_por_whatsapp
 * (PropuestaAvisosDelDuenoIaHelper). Al prender un aviso se guarda el cursor: el id más alto de `orders` o de
 * `stock_movements` en ese momento. Esta consulta corre cada 5 minutos en bases de millones de movimientos en
 * hosting compartido, y `stock_movements` no tiene índice por user_id ni por created_at: TODA lectura va por
 * `id > cursor` (la clave primaria) con LIMIT. El cursor avanza al sellar lo que salió y al saltear lo que venció.
 *
 * 🔴 STOCK CERO ES LA TRANSICIÓN, Y COMO MUCHO UN AVISO POR CONSULTA (D1, D2, D5). Cuenta solo el movimiento que
 * pasó un artículo de tener stock a no tenerlo (`stock_resultante <= 0` y `stock_resultante - amount > 0`), que no
 * sea de una importación de Excel ni de la actualización masiva del listado. Todos los que haya van en UN solo
 * ítem («Se quedaron sin stock: A, B, C y N más»): fuera de las 24 h cada ítem es una plantilla paga de Meta. El
 * ítem se congela al ofrecerlo (su id es el del último movimiento incluido) hasta que se sella o vence, así un
 * reintento del admin ve siempre el mismo id y el mismo texto.
 *
 * 🔴 LO QUE YA SALIÓ QUEDA SELLADO EN `ai_avisos_del_asistente` (una fila por aviso, nacida con
 * `avisado_por_whatsapp_at`): el camino de avisos nunca la ofrece y acá no se vuelve a ofrecer. El sello es
 * idempotente: un reintento del admin no deja dos mensajes en la conversación.
 *
 * 🔴 Y VENCEN COMO LOS RECORDATORIOS (HORAS_DE_GRACIA): si en tres horas no salieron (ventana cerrada sin
 * plantilla, admin caído), ya no se ofrecen. «Entró un pedido» de ayer no es un aviso.
 *
 * 🔴 MISIÓN whatsapp-aviso-pedido (25/11/2026): EL AVISO DE PEDIDO NUEVO AHORA SE PRENDE DESDE LA TIENDA. La casilla
 * `online_configurations.notificar_pedido_por_whatsapp` (default 1, «Recibir por WhatsApp el aviso de pedido nuevo de
 * tu asistente personal») prende el modo `al_toque` sin pasar por el chat, SÓLO con la extensión Agentes de IA
 * (modo efectivo en preferencias(): sin extensión o casilla en 0 → apagado; el modo que el dueño eligió por chat
 * —al_toque / horas— gana sobre el default de la casilla; casilla en 1 → al_toque; sin fila o sin columna →
 * apagado, como antes). El mensaje trae número, comprador, total, entrega, pago y los primeros 3 artículos, y el
 * ítem pide la plantilla de tareas del admin (`plantilla` + `resumen`) cuando la ventana de 24 h está cerrada. El
 * empuje inmediato (AvisoInmediatoDePedidoIaHelper) sólo adelanta la consulta del admin: el ítem, el reclamo y el
 * sello son los de siempre, así que sale un solo mensaje por pedido. La consulta de 5 minutos del admin queda como
 * respaldo (no se agrega ninguna consulta periódica).
 *
 * Todo en la zona de la app (America/Argentina/Buenos_Aires). Nunca lanza hacia el admin: si algo falla, los
 * recordatorios de la Agenda siguen saliendo.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains.
 */
class AvisosDelDuenoIaHelper
{
    const PEDIDOS_APAGADO = 'apagado';

    const PEDIDOS_AL_TOQUE = 'al_toque';

    const PEDIDOS_HORAS = 'horas';

    const MODOS_DE_PEDIDOS = [self::PEDIDOS_APAGADO, self::PEDIDOS_AL_TOQUE, self::PEDIDOS_HORAS];

    const PREFIJO_PEDIDO = 'recordatorio:pedido_tienda:';

    const PREFIJO_HORA = 'recordatorio:pedidos_tienda:';

    const PREFIJO_STOCK = 'recordatorio:stock_cero:';

    /**
     * Misión asistente-diario-20261221: lo que se suma al texto del límite de IA cuando el dueño contesta un aviso de
     * pedido de la tienda. Esos avisos no usan IA y siguen saliendo, y el límite solo se lee como «se cortó todo».
     */
    const ACLARACION_PEDIDOS_SIN_SALDO = 'Los avisos de pedidos de la tienda no usan ese saldo: te siguen llegando igual.';

    /** Como los recordatorios: pasadas estas horas el aviso ya no sirve y no se ofrece más. */
    const HORAS_DE_GRACIA = RecordatoriosDelAsistenteHelper::HORAS_DE_GRACIA;

    /** Cuántos pedidos «al toque» viajan por consulta como mucho. */
    const TOPE_DE_PEDIDOS = 10;

    /** Cuántas filas se leen por consulta después del cursor (clave primaria + LIMIT). */
    const FILAS_POR_LECTURA = 500;

    /** Cuántos artículos se nombran en el aviso de stock (el resto va en «y N más»). */
    const ARTICULOS_NOMBRADOS = 10;

    /** Cuántos pedidos se nombran en el resumen de una hora fija (el resto va en «y N más»). */
    const PEDIDOS_EN_EL_RESUMEN = 8;

    /** Cuántas horas fijas puede tener el dueño. */
    const MAX_HORAS = 12;

    /** Los movimientos de stock que no son una venta ni un uso: la importación de Excel. */
    const CONCEPTOS_EXCLUIDOS = ['Importacion de excel'];

    /** La observación con la que la actualización masiva del listado deja sus movimientos (MasiveUpdateHelper). */
    const OBSERVACION_DE_LA_MASIVA = 'Actualizacion masiva del listado%';

    /** El texto que se le ofreció al admin por id (lo que queda en la conversación es lo que salió). */
    const CLAVE_TEXTO_OFRECIDO = 'asistente_ia:aviso_del_dueno_ofrecido:';

    /** El ítem de stock cero ya ofrecido, por dueño (congelado hasta que se sella o vence). */
    const CLAVE_STOCK_OFRECIDO = 'asistente_ia:stock_cero_ofrecido:';

    /** La parte de la tienda en la SPA. */
    const RUTA_DE_LA_TIENDA = '/online';

    /** @var bool|null Si `users` ya tiene las columnas (se pregunta una vez por proceso). */
    protected static $hay_columnas = null;

    /**
     * Misión asistente-diario-20261220 (Y3): si existen las columnas de los informes diarios (se resuelve una vez por proceso).
     *
     * @var bool|null
     */
    protected static $hay_columna_de_informes = null;

    /** @var bool|null Si `online_configurations` ya tiene la casilla del aviso de pedido (una vez por proceso). */
    protected static $hay_casilla = null;

    /** Largo máximo del `resumen` que viaja como variable de la plantilla (el parámetro de Meta admite más). */
    const LARGO_MAXIMO_DEL_RESUMEN = 400;

    /** Cuántos renglones del pedido lista el aviso (el resto va en «… y K artículos más»). */
    const RENGLONES_DEL_AVISO = 15;

    /** Largo máximo del texto del aviso de un pedido (WhatsApp corta a 4.096 caracteres: se deja margen). */
    const LARGO_MAXIMO_DEL_AVISO = 3500;

    /**
     * Misión asistente-diario-20261218 (X2): resultado de sin_saldo_de_ia() por dueño, válido durante UNA llamada a
     * pendientes() (que lo reinicia). Evita repetir las consultas del estado del plan en cada aviso del mismo sondeo.
     *
     * @var array<int, bool>
     */
    protected static $memo_sin_saldo = [];

    /**
     * true si la base ya tiene las columnas de las preferencias (un upgrade a medio correr no rompe nada).
     *
     * @return bool
     */
    public static function hay_columnas(): bool
    {
        if (is_null(self::$hay_columnas)) {

            try {
                self::$hay_columnas = Schema::hasColumn('users', 'agente_aviso_pedidos')
                    && Schema::hasColumn('users', 'agente_aviso_stock_cursor')
                    && AvisosDeTurnosIaHelper::hay_tabla();
            } catch (\Throwable $e) {
                self::$hay_columnas = false;
            }
        }

        return self::$hay_columnas;
    }

    /**
     * Las preferencias del dueño, ya normalizadas.
     *
     * @param  \App\Models\User  $dueno
     * @return array{pedidos: string, horas: array<int, string>, pedidos_desde: \Carbon\Carbon|null, pedidos_cursor: int|null, stock_cero: bool, stock_desde: \Carbon\Carbon|null, stock_cursor: int|null}
     */
    public static function preferencias(User $dueno): array
    {
        $vacias = [
            'pedidos' => self::PEDIDOS_APAGADO, 'horas' => [], 'pedidos_desde' => null, 'pedidos_cursor' => null,
            'stock_cero' => false, 'stock_desde' => null, 'stock_cursor' => null,
        ];

        // Misión asistente-diario-20261220 (Y3): los informes diarios del mostrador (true y sin «desde» sin la columna: el comportamiento de siempre).
        $informes = self::informes_por_whatsapp($dueno);
        $vacias['informes_diarios'] = $informes['activo'];
        $vacias['informes_desde'] = $informes['desde'];

        if (!self::hay_columnas()) {

            return $vacias;
        }

        $fila = DB::table('users')->where('id', (int) $dueno->id)->first([
            'agente_aviso_pedidos', 'agente_aviso_pedidos_horas', 'agente_aviso_pedidos_desde', 'agente_aviso_pedidos_cursor',
            'agente_aviso_stock_cero', 'agente_aviso_stock_desde', 'agente_aviso_stock_cursor',
        ]);

        if (is_null($fila)) {

            return $vacias;
        }

        $modo = in_array((string) $fila->agente_aviso_pedidos, self::MODOS_DE_PEDIDOS, true) ? (string) $fila->agente_aviso_pedidos : self::PEDIDOS_APAGADO;
        $horas = self::normalizar_horas((string) $fila->agente_aviso_pedidos_horas);

        if ($modo === self::PEDIDOS_HORAS && !count($horas)) {

            $modo = self::PEDIDOS_APAGADO;
        }

        /*
         * Modo EFECTIVO de los pedidos (misión whatsapp-aviso-pedido): lo leen el gate de recordatorios-pendientes,
         * la tarjeta del chat y el empuje inmediato, así que los tres dicen lo mismo.
         *   1. Sin la extensión Agentes de IA → apagado.
         *   2. Casilla de la tienda en 0 → apagado (gana sobre lo que haya quedado por chat).
         *   3. Modo elegido por chat (al_toque / horas) → ese modo.
         *   4. Casilla en 1 → al_toque.
         *   5. Sin fila o sin columna de la casilla → apagado (como antes de la casilla).
         */
        $interruptor = self::interruptor_de_la_tienda($dueno);

        if (!AsistenteCanalHelper::tiene_extension($dueno) || $interruptor === false) {

            $modo = self::PEDIDOS_APAGADO;

        } elseif ($modo === self::PEDIDOS_APAGADO && $interruptor === true) {

            $modo = self::PEDIDOS_AL_TOQUE;
        }

        return [
            'pedidos'        => $modo,
            'horas'          => $horas,
            'pedidos_desde'  => empty($fila->agente_aviso_pedidos_desde) ? null : Carbon::parse($fila->agente_aviso_pedidos_desde),
            'pedidos_cursor' => is_null($fila->agente_aviso_pedidos_cursor) ? null : (int) $fila->agente_aviso_pedidos_cursor,
            'stock_cero'     => (bool) $fila->agente_aviso_stock_cero,
            'stock_desde'    => empty($fila->agente_aviso_stock_desde) ? null : Carbon::parse($fila->agente_aviso_stock_desde),
            'stock_cursor'   => is_null($fila->agente_aviso_stock_cursor) ? null : (int) $fila->agente_aviso_stock_cursor,
            'informes_diarios' => $informes['activo'],
            'informes_desde'   => $informes['desde'],
        ];
    }

    /**
     * La preferencia del dueño sobre los informes diarios del mostrador por WhatsApp (misión asistente-diario-20261220, Y3).
     *
     * 🔴 EL CASO REAL (Ferre Total, conversación 206). El dueño dijo «No me mandes más» y el asistente prometió «No te mando nada hasta que me lo
     * pidas»: anotarlo en la memoria no frena nada, `informes-pendientes` no consultaba ninguna preferencia y el informe seguía saliendo a las 8:30.
     * Ahora `users.agente_informes_por_whatsapp` (default 1 = como siempre) lo decide, y `agente_informes_desde` evita que al retomar salgan de golpe
     * los informes de los últimos días.
     *
     * @param  \App\Models\User  $dueno
     * @return array{activo: bool, desde: \Carbon\Carbon|null}  Sin la columna (base a medio actualizar): activo y sin «desde». Nunca lanza.
     */
    public static function informes_por_whatsapp(User $dueno): array
    {
        $como_siempre = ['activo' => true, 'desde' => null];

        try {

            if (!self::hay_columna_de_informes()) {

                return $como_siempre;
            }

            $fila = DB::table('users')->where('id', (int) $dueno->id)->first(['agente_informes_por_whatsapp', 'agente_informes_desde']);

            if (is_null($fila)) {

                return $como_siempre;
            }

            return [
                'activo' => (bool) $fila->agente_informes_por_whatsapp,
                'desde'  => empty($fila->agente_informes_desde) ? null : Carbon::parse($fila->agente_informes_desde),
            ];

        } catch (\Throwable $e) {

            return $como_siempre;
        }
    }

    /**
     * true si la base ya tiene las columnas de los informes diarios (la migración 2026_12_20_100000).
     *
     * @return bool
     */
    public static function hay_columna_de_informes(): bool
    {
        if (is_null(self::$hay_columna_de_informes)) {

            try {
                self::$hay_columna_de_informes = Schema::hasColumn('users', 'agente_informes_por_whatsapp')
                    && Schema::hasColumn('users', 'agente_informes_desde');
            } catch (\Throwable $e) {
                self::$hay_columna_de_informes = false;
            }
        }

        return (bool) self::$hay_columna_de_informes;
    }

    /**
     * El id más alto de la tabla ahora (el cursor con el que arranca un aviso recién prendido). Por la clave
     * primaria: no recorre la tabla.
     *
     * @param  string  $tabla  orders | stock_movements
     * @return int
     */
    public static function ultimo_id($tabla): int
    {
        return (int) DB::table((string) $tabla)->max('id');
    }

    /**
     * El valor de la casilla de la tienda del dueño (`online_configurations.notificar_pedido_por_whatsapp`).
     *
     * @param  \App\Models\User  $dueno
     * @return bool|null  true / false según la casilla; null si no hay columna (base a medio actualizar) o el dueño no
     *                    tiene fila de configuración de la tienda. Nunca lanza.
     */
    public static function interruptor_de_la_tienda(User $dueno)
    {
        try {

            if (!self::hay_casilla()) {

                return null;
            }

            $valor = DB::table('online_configurations')->where('user_id', (int) $dueno->id)->value('notificar_pedido_por_whatsapp');

            return is_null($valor) ? null : (bool) $valor;

        } catch (\Throwable $e) {

            return null;
        }
    }

    /**
     * true si la base ya tiene la columna de la casilla (se pregunta una vez por proceso).
     *
     * @return bool
     */
    public static function hay_casilla(): bool
    {
        if (is_null(self::$hay_casilla)) {

            try {
                self::$hay_casilla = Schema::hasColumn('online_configurations', 'notificar_pedido_por_whatsapp');
            } catch (\Throwable $e) {
                self::$hay_casilla = false;
            }
        }

        return self::$hay_casilla;
    }

    /**
     * Lo que corre al pasar la casilla de la tienda de apagada a prendida: el aviso arranca desde ese momento
     * (cursor en el último pedido, `desde` ahora), así que un pedido que entró mientras estaba apagada no se avisa.
     * Si el dueño tenía el resumen por horas, se conserva su modo y sólo se reinicia el tramo. Nunca lanza.
     *
     * @param  int  $dueno_id
     * @return void
     */
    public static function al_prender_desde_la_configuracion($dueno_id)
    {
        try {

            if (!self::hay_columnas()) {

                return;
            }

            DB::table('users')->where('id', (int) $dueno_id)->update([
                'agente_aviso_pedidos_cursor' => self::ultimo_id('orders'),
                'agente_aviso_pedidos_desde'  => Carbon::now()->format('Y-m-d H:i:s'),
            ]);

        } catch (\Throwable $e) {

            Log::warning('AvisosDelDuenoIaHelper: no se pudo reiniciar el cursor al prender la casilla', [
                'owner_id' => (int) $dueno_id,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * Deja el cursor de pedidos en `order_id - 1` si todavía no tiene (dueño que nunca prendió nada y recibe el
     * aviso por la casilla por defecto): así el pedido que disparó el empuje entra en `pendientes()` y no queda
     * salteado por `cursor_o_desde_ahora()`. No toca un cursor que ya existe.
     *
     * @param  \App\Models\User  $dueno
     * @param  int  $order_id
     * @return void
     */
    public static function cursor_para_el_pedido(User $dueno, $order_id)
    {
        try {

            DB::table('users')
                ->where('id', (int) $dueno->id)
                ->whereNull('agente_aviso_pedidos_cursor')
                ->update(['agente_aviso_pedidos_cursor' => max(0, (int) $order_id - 1)]);

        } catch (\Throwable $e) {

            Log::warning('AvisosDelDuenoIaHelper: no se pudo fijar el cursor del pedido', [
                'owner_id' => (int) $dueno->id,
                'order_id' => (int) $order_id,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * true si el aviso de este pedido ya salió (está sellado en `ai_avisos_del_asistente`).
     *
     * @param  \App\Models\User  $dueno
     * @param  \App\Models\Order  $pedido
     * @return bool
     */
    public static function pedido_ya_sellado(User $dueno, Order $pedido): bool
    {
        if (!self::hay_columnas()) {

            return false;
        }

        return count(self::sellados($dueno, AiAvisoDelAsistente::TIPO_PEDIDO_TIENDA, [self::clave_de_pedido($pedido)])) > 0;
    }

    /**
     * Las horas fijas en "HH:MM", ordenadas y sin repetir, a partir de una lista o de un texto («8, 12, 16 y 22»,
     * «08:00,12:00», «8 hs»). Lo que no es una hora del día se descarta. Como mucho MAX_HORAS.
     *
     * @param  mixed  $valor
     * @return array<int, string>
     */
    public static function normalizar_horas($valor): array
    {
        if (is_array($valor)) {

            $partes = $valor;

        } else {

            $partes = preg_split('/\s*(?:,|;|\by\b|\s)\s*/u', trim((string) $valor));
        }

        $horas = [];

        foreach (is_array($partes) ? $partes : [] as $parte) {

            if (!is_scalar($parte)) {
                continue;
            }

            $parte = strtolower(trim((string) $parte));

            if (!preg_match('/^(\d{1,2})(?:[:.h](\d{2}))?\s*(?:hs?|horas?)?$/u', $parte, $m)) {
                continue;
            }

            $hora = (int) $m[1];
            $minuto = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;

            if ($hora > 23 || $minuto > 59) {
                continue;
            }

            $horas[sprintf('%02d:%02d', $hora, $minuto)] = true;
        }

        $horas = array_keys($horas);
        sort($horas);

        return array_slice($horas, 0, self::MAX_HORAS);
    }

    /**
     * Misión asistente-diario-20261218 (X2): true si al dueño ya no le contesta el asistente porque superó algún tope del plan
     * de IA. Es la MISMA condición con la que se corta la respuesta del chat (AdminSync\AsistenteController: `estado()['supero']`):
     * tope de gasto o de tokens del mes, o de interacciones del día. Sirve para que un aviso automático no ofrezca una ayuda
     * («te ayudo», «preguntame») que no va a llegar. No consume IA: sólo lee consumos. Ante cualquier error devuelve false
     * (se conserva el texto de siempre). El resultado se guarda por dueño durante una llamada a pendientes().
     *
     * @param  \App\Models\User  $dueno
     * @return bool
     */
    protected static function sin_saldo_de_ia(User $dueno): bool
    {
        $id = (int) $dueno->id;

        if (!isset(self::$memo_sin_saldo[$id])) {

            try {

                $estado = TopeDeTokensHelper::estado($dueno);

                self::$memo_sin_saldo[$id] = !empty($estado['supero']);

            } catch (\Throwable $e) {

                self::$memo_sin_saldo[$id] = false;
            }
        }

        return self::$memo_sin_saldo[$id];
    }

    /**
     * Los avisos del dueño que tocan ahora, con el momento de cada uno para ordenarlos con los recordatorios.
     * Vacío si no prendió ninguno. Nunca lanza.
     *
     * @param  \App\Models\User  $dueno
     * @param  \App\Models\AiConversation|null  $conversacion  La de WhatsApp vigente (va en ai_conversation_id).
     * @return array<int, array{momento: \Carbon\Carbon, item: array}>
     */
    public static function pendientes(User $dueno, $conversacion = null): array
    {
        try {

            $preferencias = self::preferencias($dueno);

            if ($preferencias['pedidos'] === self::PEDIDOS_APAGADO && !$preferencias['stock_cero']) {

                return [];
            }

            $ahora = Carbon::now();
            $conversacion_id = $conversacion instanceof AiConversation ? (int) $conversacion->id : null;

            // Misión asistente-diario-20261218 (X2): el estado del plan de IA se mira una sola vez por llamada, y sólo si hay un aviso para armar.
            self::$memo_sin_saldo = [];

            $avisos = [];

            if ($preferencias['pedidos'] === self::PEDIDOS_AL_TOQUE) {
                $avisos = array_merge($avisos, self::pedidos_al_toque($dueno, $preferencias, $ahora));
            }

            if ($preferencias['pedidos'] === self::PEDIDOS_HORAS && !is_null($preferencias['pedidos_desde'])) {
                $avisos = array_merge($avisos, self::pedidos_por_hora($dueno, $preferencias, $ahora));
            }

            if ($preferencias['stock_cero']) {
                $avisos = array_merge($avisos, self::stock_cero($dueno, $preferencias, $ahora));
            }

            foreach ($avisos as $i => $aviso) {

                $avisos[$i]['item']['ai_conversation_id'] = $conversacion_id;

                /* Lo que se ofrece primero es lo que queda: el admin manda ESTE texto (como los envíos fallidos). */
                $clave = self::CLAVE_TEXTO_OFRECIDO . (int) $dueno->id . ':' . $aviso['item']['id'];
                Cache::add($clave, $aviso['item']['texto'], Carbon::now()->addDays(2));
                $ofrecido = Cache::get($clave);

                if (is_string($ofrecido) && trim($ofrecido) !== '') {
                    $avisos[$i]['item']['texto'] = $ofrecido;
                }
            }

            return $avisos;

        } catch (\Throwable $e) {

            Log::warning('AvisosDelDuenoIaHelper: no se pudieron armar los avisos del dueño', [
                'owner_id' => (int) $dueno->id,
                'error'    => $e->getMessage(),
            ]);

            return [];
        }
    }

    /* ─────────────────────────────── los cursores ─────────────────────────────── */

    /**
     * Avanza un cursor (nunca lo retrocede). Por la tabla, sin tocar `updated_at` del dueño.
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $columna  agente_aviso_pedidos_cursor | agente_aviso_stock_cursor
     * @param  int  $hasta
     * @return void
     */
    protected static function avanzar_cursor(User $dueno, $columna, $hasta)
    {
        DB::table('users')
            ->where('id', (int) $dueno->id)
            ->where(function ($q) use ($columna, $hasta) {
                $q->whereNull($columna)->orWhere($columna, '<', (int) $hasta);
            })
            ->update([$columna => (int) $hasta]);
    }

    /**
     * El cursor de un aviso prendido sin cursor (no debería pasar: la tarjeta lo deja). Arranca desde ahora.
     *
     * @return int
     */
    protected static function cursor_o_desde_ahora(User $dueno, $cursor, $columna, $tabla): int
    {
        if (!is_null($cursor)) {

            return (int) $cursor;
        }

        $desde_ahora = self::ultimo_id($tabla);
        self::avanzar_cursor($dueno, $columna, $desde_ahora);

        return $desde_ahora;
    }

    /* ─────────────────────────────── pedidos al toque ─────────────────────────────── */

    /**
     * Un ítem por pedido nuevo de la tienda, después del cursor y adentro de la gracia. Los vencidos del
     * principio se saltean avanzando el cursor (D4: lo que queda después del cursor siempre es lo nuevo).
     *
     * @return array<int, array{momento: \Carbon\Carbon, item: array}>
     */
    protected static function pedidos_al_toque(User $dueno, array $preferencias, Carbon $ahora): array
    {
        $cursor = self::cursor_o_desde_ahora($dueno, $preferencias['pedidos_cursor'], 'agente_aviso_pedidos_cursor', 'orders');
        $limite = $ahora->copy()->subHours(self::HORAS_DE_GRACIA);

        $pedidos = Order::where('id', '>', $cursor)
                        ->where('user_id', (int) $dueno->id)
                        ->orderBy('id')
                        ->limit(self::TOPE_DE_PEDIDOS * 3)
                        ->get();

        $vencidos_hasta = null;
        $avisos = [];
        $claves = [];

        foreach ($pedidos as $pedido) {
            $claves[] = self::clave_de_pedido($pedido);
        }

        $sellados = self::sellados($dueno, AiAvisoDelAsistente::TIPO_PEDIDO_TIENDA, $claves);

        foreach ($pedidos as $pedido) {

            $momento = Carbon::parse($pedido->created_at);

            if ($momento->lt($limite)) {

                /* Vencido: si todo lo anterior también venció, el cursor lo puede dejar atrás. */
                if (!count($avisos)) {
                    $vencidos_hasta = (int) $pedido->id;
                }

                continue;
            }

            if ($momento->gt($ahora) || isset($sellados[self::clave_de_pedido($pedido)]) || count($avisos) >= self::TOPE_DE_PEDIDOS) {
                continue;
            }

            $avisos[] = [
                'momento' => $momento,
                'item'    => self::item(
                    self::PREFIJO_PEDIDO . (int) $pedido->id . '-' . $momento->timestamp,
                    $momento,
                    self::detalle_del_pedido($pedido),
                    self::texto_del_pedido($pedido, self::sin_saldo_de_ia($dueno))
                ) + [
                    /* Ventana de 24 h cerrada: el admin manda la plantilla de tareas con este resumen como variable. */
                    'plantilla' => 'tarea_del_asistente',
                    'resumen'   => self::resumen_del_pedido($pedido),
                ],
            ];
        }

        if (!is_null($vencidos_hasta)) {
            self::avanzar_cursor($dueno, 'agente_aviso_pedidos_cursor', $vencidos_hasta);
        }

        return $avisos;
    }

    /** La clave del sello de un pedido (entra en los 36 caracteres del uuid de la tabla). */
    protected static function clave_de_pedido(Order $pedido): string
    {
        return 'o' . (int) $pedido->id . '-' . Carbon::parse($pedido->created_at)->timestamp;
    }

    /** «Pedido N° 78 de la tienda: Gabriel Domínguez, $188.000». */
    public static function detalle_del_pedido(Order $pedido): string
    {
        return 'Pedido N° ' . self::numero_del_pedido($pedido) . ' de la tienda: ' . self::comprador($pedido) . ', ' . self::pesos(OrderHelper::get_total($pedido));
    }

    /**
     * El mensaje completo del pedido (ventana de 24 h abierta): comprador con su contacto, entrega con dirección y
     * fecha, un renglón por artículo con precio unitario y subtotal, total, pago y observaciones del comprador.
     * Es lo que necesita el dueño para despachar sin abrir el sistema. Queda tal cual en la conversación del
     * dueño, así que si contesta el asistente sabe de qué pedido habla.
     *
     * Las líneas sin dato se omiten (dirección, fecha, observaciones). Lista hasta RENGLONES_DEL_AVISO renglones y
     * el texto no pasa de LARGO_MAXIMO_DEL_AVISO caracteres: si pasa, se sacan renglones del final y se suman al
     * «… y K artículos más».
     *
     * @param  \App\Models\Order  $pedido
     * @param  bool  $sin_saldo  true si el plan de IA está agotado: el resto de los renglones se ve en el sistema (X2).
     * @return string
     */
    protected static function texto_del_pedido(Order $pedido, bool $sin_saldo = false): string
    {
        $renglones = self::renglones_del_pedido($pedido);

        // Cuántos renglones se muestran: arranca en el tope y baja de a uno hasta que el texto entra.
        $visibles = min(count($renglones), self::RENGLONES_DEL_AVISO);
        $texto = self::armar_texto_del_pedido($pedido, $renglones, $visibles, $sin_saldo);

        while ($visibles > 0 && mb_strlen($texto) > self::LARGO_MAXIMO_DEL_AVISO) {

            $visibles--;
            $texto = self::armar_texto_del_pedido($pedido, $renglones, $visibles, $sin_saldo);
        }

        // Último recurso (datos enormes aun sin renglones): se corta para no pasar el límite de WhatsApp.
        if (mb_strlen($texto) > self::LARGO_MAXIMO_DEL_AVISO) {

            $texto = rtrim(mb_substr($texto, 0, self::LARGO_MAXIMO_DEL_AVISO - 1)) . '…';
        }

        return $texto;
    }

    /**
     * Arma el texto del aviso mostrando sólo los primeros `$visibles` renglones.
     *
     * @param  \App\Models\Order  $pedido
     * @param  array<int, array{0: string, 1: mixed, 2: mixed}>  $renglones  [nombre, cantidad, precio unitario].
     * @param  int  $visibles  Cuántos renglones se listan.
     * @param  bool  $sin_saldo  true si el plan de IA está agotado: no se ofrece contestar desde el chat (X2).
     * @return string
     */
    protected static function armar_texto_del_pedido(Order $pedido, array $renglones, int $visibles, bool $sin_saldo = false): string
    {
        $telefono = DatosDelCompradorIaHelper::telefono($pedido);
        $email = DatosDelCompradorIaHelper::email($pedido);

        // Las líneas del aviso en orden; las que no tienen dato no se agregan.
        $lineas = [];

        $lineas[] = '🛒 Entró un pedido nuevo en la tienda: *N° ' . self::numero_del_pedido($pedido) . '*';
        $lineas[] = 'Comprador: ' . DatosDelCompradorIaHelper::nombre($pedido) . ' · Tel. ' . (is_null($telefono) ? 'sin cargar' : $telefono)
            . (is_null($email) ? '' : ' · ' . $email);
        $lineas[] = 'Entrega: ' . self::entrega_del_pedido($pedido);

        $direccion = DatosDelCompradorIaHelper::direccion_de_entrega($pedido);

        if ((int) $pedido->deliver === 1) {

            $lineas[] = 'Dirección: ' . (is_null($direccion) ? 'sin cargar' : $direccion);
        }

        $fecha = DatosDelCompradorIaHelper::fecha_de_entrega($pedido);

        if (!is_null($fecha)) {

            $lineas[] = 'Fecha de entrega: ' . $fecha;
        }

        $lineas[] = 'Artículos:';

        foreach (array_slice($renglones, 0, $visibles) as $renglon) {

            $subtotal = (float) $renglon[1] * (float) $renglon[2];

            $lineas[] = '• ' . $renglon[0] . ' x' . self::cantidad($renglon[1]) . ' · ' . self::pesos($renglon[2]) . ' c/u = ' . self::pesos($subtotal);
        }

        $faltan = count($renglones) - $visibles;

        if ($faltan > 0) {

            $lineas[] = '… y ' . $faltan . ' ' . ($faltan === 1 ? 'artículo' : 'artículos') . ' más ' . ($sin_saldo ? '(los ves en el sistema).' : '(respondeme y te paso el resto).');
        }

        $lineas[] = 'Total: *' . self::pesos(OrderHelper::get_total($pedido)) . '*';
        $lineas[] = 'Pago: ' . self::pago_del_pedido($pedido);

        $observaciones = DatosDelCompradorIaHelper::observaciones($pedido);

        if (!is_null($observaciones)) {

            $lineas[] = 'Observaciones del comprador: «' . $observaciones . '»';
        }

        return implode("\n", $lineas);
    }

    /**
     * El texto que viaja como variable de la plantilla de tareas (ventana cerrada), en una sola línea y de a lo
     * sumo LARGO_MAXIMO_DEL_RESUMEN caracteres. Se completa en la plantilla: «Ya tengo listo lo que me encargaste:
     * {resumen}. Respondeme por acá y te lo paso.»
     *
     * @param  \App\Models\Order  $pedido
     * @return string
     */
    protected static function resumen_del_pedido(Order $pedido): string
    {
        // La entrega con la primera letra en minúscula (queda adentro de una frase): «retiro por local».
        $entrega = self::entrega_del_pedido($pedido);
        $entrega = mb_strtolower(mb_substr($entrega, 0, 1)) . mb_substr($entrega, 1);

        $metodo = self::metodo_de_pago_del_pedido($pedido);

        $resumen = 'el aviso del pedido N° ' . self::numero_del_pedido($pedido) . ' de la tienda: '
            . self::nombre_corto(self::comprador($pedido)) . ', ' . self::pesos(OrderHelper::get_total($pedido))
            . ', ' . $entrega . ', ' . (is_null($metodo) ? 'pago no indicado' : 'pago con ' . $metodo)
            . ', ' . self::cantidad_de_renglones($pedido) . ' ' . (self::cantidad_de_renglones($pedido) === 1 ? 'artículo' : 'artículos');

        return mb_substr($resumen, 0, self::LARGO_MAXIMO_DEL_RESUMEN);
    }

    /**
     * Cómo le llega el pedido al comprador: «Envío por Andreani» (Andreani directo), «Envío por correo» (Zipnova), «Envío propio: <zona>», «Envío a
     * domicilio» (sin zona) o «Retiro por local».
     *
     * @param  \App\Models\Order  $pedido
     * @return string
     */
    protected static function entrega_del_pedido(Order $pedido): string
    {
        // Andreani directo (misión envios-andreani, 25/11/2026): va antes que `deliver` para que no salga como «Envío a domicilio».
        if ($pedido->envio_va_por_andreani()) {

            return 'Envío por Andreani';
        }

        if ($pedido->envio_va_por_zipnova()) {

            return 'Envío por correo';
        }

        if ((int) $pedido->deliver === 1) {

            $zona = is_null($pedido->delivery_zone) ? '' : self::nombre_corto((string) $pedido->delivery_zone->name);

            return $zona === '' ? 'Envío a domicilio' : 'Envío propio: ' . $zona;
        }

        return 'Retiro por local';
    }

    /** El nombre del método de pago del pedido, o null si no tiene. */
    protected static function metodo_de_pago_del_pedido(Order $pedido)
    {
        $metodo = is_null($pedido->payment_method) ? '' : self::nombre_corto((string) $pedido->payment_method->name);

        return $metodo === '' ? null : $metodo;
    }

    /** «Mercado Pago» o «no indicado». */
    protected static function pago_del_pedido(Order $pedido): string
    {
        $metodo = self::metodo_de_pago_del_pedido($pedido);

        return is_null($metodo) ? 'no indicado' : $metodo;
    }

    /**
     * Los renglones del pedido (artículos en el orden del pivot, combos y promos de vinoteca) como ternas
     * [nombre, cantidad, precio unitario].
     *
     * @param  \App\Models\Order  $pedido
     * @return array<int, array{0: string, 1: mixed, 2: mixed}>
     */
    protected static function renglones_del_pedido(Order $pedido): array
    {
        $renglones = [];

        foreach ($pedido->articles as $articulo) {
            $renglones[] = [self::nombre_corto((string) $articulo->name), $articulo->pivot->amount, $articulo->pivot->price];
        }

        foreach (ComboEsquemaHelper::combos_del_pedido($pedido) as $combo) {
            $renglones[] = [self::nombre_corto((string) $combo->name), $combo->pivot->amount, $combo->pivot->price];
        }

        foreach ($pedido->promocion_vinotecas as $promocion) {
            $renglones[] = [self::nombre_corto((string) $promocion->name), $promocion->pivot->amount, $promocion->pivot->price];
        }

        return $renglones;
    }

    /** Cuántos renglones tiene el pedido. */
    protected static function cantidad_de_renglones(Order $pedido): int
    {
        return count(self::renglones_del_pedido($pedido));
    }

    /* ─────────────────────────────── pedidos por hora fija ─────────────────────────────── */

    /**
     * Un resumen por cada hora fija que pasó adentro de la gracia, con los pedidos que entraron desde la hora
     * fija anterior. Sin pedidos, no hay aviso: se avisa lo que hay. El sello se mira ANTES de armar el resumen.
     *
     * @return array<int, array{momento: \Carbon\Carbon, item: array}>
     */
    protected static function pedidos_por_hora(User $dueno, array $preferencias, Carbon $ahora): array
    {
        $horas = $preferencias['horas'];
        $desde = $preferencias['pedidos_desde'];

        if (!count($horas)) {

            return [];
        }

        $cursor = self::cursor_o_desde_ahora($dueno, $preferencias['pedidos_cursor'], 'agente_aviso_pedidos_cursor', 'orders');
        $limite = $ahora->copy()->subHours(self::HORAS_DE_GRACIA);
        $hoy = $ahora->copy()->startOfDay();
        $dias = $limite->lt($hoy) ? [$hoy->copy()->subDay(), $hoy] : [$hoy];

        $cursor = self::saltear_pedidos_que_ya_no_avisan($dueno, $horas, $desde, $limite, $ahora, $cursor);

        $avisos = [];

        foreach ($dias as $dia) {

            foreach ($horas as $hora) {

                $momento = $dia->copy()->setTimeFromTimeString($hora . ':00');

                if ($momento->lt($limite) || $momento->gt($ahora) || !$momento->gt($desde)) {
                    continue;
                }

                if (count(self::sellados($dueno, AiAvisoDelAsistente::TIPO_PEDIDOS_HORA, [self::clave_de_hora($desde, $momento)]))) {
                    continue;
                }

                $resumen = self::resumen_de_la_hora($dueno, $horas, $desde, $momento, $cursor, self::sin_saldo_de_ia($dueno));

                if (is_null($resumen)) {
                    continue;
                }

                $avisos[] = [
                    'momento' => $momento,
                    'item'    => self::item(
                        self::PREFIJO_HORA . $desde->timestamp . ':' . $momento->format('Y-m-d') . ':' . $momento->format('Hi'),
                        $momento,
                        $resumen['detalle'],
                        $resumen['texto']
                    ),
                ];
            }
        }

        return $avisos;
    }

    /**
     * 🔴 EN HORAS FIJAS EL CURSOR TAMBIÉN AVANZA SOBRE LO QUE YA NO PUEDE AVISAR (re-revisión del bloque C). Si
     * los resúmenes no salen (ventana cerrada sin plantilla) y se juntan más pedidos que FILAS_POR_LECTURA, los
     * resúmenes siguientes salían vacíos y el aviso moría en silencio. Un pedido ya no puede avisar si su hora
     * fija venció o ya se selló: se calcula hasta qué momento todas las horas fijas desde el cursor están
     * vencidas o selladas, y se avanza sobre el tramo inicial de pedidos creados hasta ese momento. Nunca más
     * allá de un pedido que todavía puede entrar en un resumen pendiente.
     *
     * @param  array<int, string>  $horas
     * @return int  El cursor con que sigue la consulta.
     */
    protected static function saltear_pedidos_que_ya_no_avisan(User $dueno, array $horas, Carbon $desde, Carbon $limite, Carbon $ahora, $cursor): int
    {
        $momentos = [];
        $dia = $limite->copy()->startOfDay()->subDay();

        while (!$dia->gt($ahora)) {
            foreach ($horas as $hora) {
                $momento = $dia->copy()->setTimeFromTimeString($hora . ':00');
                if ($momento->gt($desde) && !$momento->gt($ahora)) {
                    $momentos[] = $momento;
                }
            }
            $dia->addDay();
        }

        usort($momentos, function ($a, $b) {
            return $a->lt($b) ? -1 : ($a->eq($b) ? 0 : 1);
        });

        $muerto = null;

        foreach ($momentos as $momento) {

            if ($momento->lt($limite) || count(self::sellados($dueno, AiAvisoDelAsistente::TIPO_PEDIDOS_HORA, [self::clave_de_hora($desde, $momento)]))) {
                $muerto = $momento;
                continue;
            }

            break;
        }

        if (is_null($muerto)) {

            return (int) $cursor;
        }

        $muertos_hasta = null;

        foreach (Order::where('id', '>', (int) $cursor)
                        ->where('user_id', (int) $dueno->id)
                        ->orderBy('id')
                        ->limit(self::FILAS_POR_LECTURA)
                        ->get(['id', 'created_at']) as $pedido) {

            if (Carbon::parse($pedido->created_at)->gt($muerto)) {
                break;
            }

            $muertos_hasta = (int) $pedido->id;
        }

        if (is_null($muertos_hasta)) {

            return (int) $cursor;
        }

        self::avanzar_cursor($dueno, 'agente_aviso_pedidos_cursor', $muertos_hasta);

        return $muertos_hasta;
    }

    protected static function clave_de_hora(Carbon $desde, Carbon $momento): string
    {
        return 'h' . $desde->timestamp . '-' . $momento->format('YmdHi');
    }

    /**
     * Los pedidos de una hora fija: después del cursor, con LIMIT, entre la hora fija anterior y esta.
     *
     * @return \Illuminate\Support\Collection
     */
    protected static function pedidos_de_la_hora(User $dueno, Carbon $inicio, Carbon $momento, $cursor)
    {
        return Order::where('id', '>', (int) $cursor)
                    ->where('user_id', (int) $dueno->id)
                    ->orderBy('id')
                    ->limit(self::FILAS_POR_LECTURA)
                    ->get()
                    ->filter(function ($pedido) use ($inicio, $momento) {
                        $creado = Carbon::parse($pedido->created_at);

                        return $creado->gt($inicio) && !$creado->gt($momento);
                    })
                    ->values();
    }

    /**
     * El detalle y el texto del resumen de una hora fija, o null si no entró ningún pedido.
     *
     * @param  array<int, string>  $horas
     * @param  bool  $sin_saldo  true si el plan de IA está agotado: el cierre manda al sistema en vez de ofrecer el detalle por chat (X2).
     * @return array{detalle: string, texto: string, hasta_id: int}|null
     */
    protected static function resumen_de_la_hora(User $dueno, array $horas, Carbon $desde, Carbon $momento, $cursor, bool $sin_saldo = false)
    {
        $inicio = self::hora_fija_anterior($horas, $momento);

        if ($inicio->lt($desde)) {
            $inicio = $desde->copy();
        }

        $pedidos = self::pedidos_de_la_hora($dueno, $inicio, $momento, $cursor);

        $cuantos = $pedidos->count();

        if (!$cuantos) {

            return null;
        }

        $total = 0;
        $renglones = [];

        foreach ($pedidos as $i => $pedido) {

            $importe = OrderHelper::get_total($pedido);
            $total += $importe;

            if ($i < self::PEDIDOS_EN_EL_RESUMEN) {
                $renglones[] = '- N° ' . self::numero_del_pedido($pedido) . ' de ' . self::comprador($pedido) . ', ' . self::pesos($importe);
            }
        }

        if ($cuantos > self::PEDIDOS_EN_EL_RESUMEN) {
            $renglones[] = '- y ' . ($cuantos - self::PEDIDOS_EN_EL_RESUMEN) . ' más';
        }

        $desde_las = $inicio->isSameDay($momento) ? 'desde las ' . $inicio->format('H:i') : 'desde ayer a las ' . $inicio->format('H:i');
        $hasta_id = (int) $pedidos->last()->id;

        if ($cuantos === 1) {

            $pedido = $pedidos->first();

            return [
                'detalle'  => 'Pedido N° ' . self::numero_del_pedido($pedido) . ' de la tienda: ' . self::comprador($pedido) . ', ' . self::pesos($total),
                'texto'    => '🛒 Revisé la tienda a las ' . $momento->format('H:i') . ': entró *1 pedido nuevo* ' . $desde_las . ":\n"
                    . implode("\n", $renglones) . "\n" . ($sin_saldo ? 'El detalle lo ves en el sistema.' : 'Si querés el detalle, preguntame.'),
                'hasta_id' => $hasta_id,
            ];
        }

        return [
            'detalle'  => $cuantos . ' pedidos nuevos en la tienda ' . $desde_las . ', ' . self::pesos($total) . ' en total',
            'texto'    => '🛒 Revisé la tienda a las ' . $momento->format('H:i') . ': entraron *' . $cuantos . ' pedidos nuevos* ' . $desde_las
                . ' (' . self::pesos($total) . " en total):\n" . implode("\n", $renglones)
                . "\n" . ($sin_saldo ? 'El detalle de cada uno lo ves en el sistema.' : 'Si querés el detalle de alguno, preguntame.'),
            'hasta_id' => $hasta_id,
        ];
    }

    /**
     * La hora fija anterior a ese momento: la de antes del mismo día o, si es la primera, la última de ayer.
     *
     * @param  array<int, string>  $horas  Ordenadas.
     * @param  \Carbon\Carbon  $momento
     * @return \Carbon\Carbon
     */
    protected static function hora_fija_anterior(array $horas, Carbon $momento): Carbon
    {
        $actual = $momento->format('H:i');
        $anterior = null;

        foreach ($horas as $hora) {
            if ($hora < $actual) {
                $anterior = $hora;
            }
        }

        if (!is_null($anterior)) {

            return $momento->copy()->startOfDay()->setTimeFromTimeString($anterior . ':00');
        }

        return $momento->copy()->subDay()->startOfDay()->setTimeFromTimeString(end($horas) . ':00');
    }

    /* ─────────────────────────────── stock cero ─────────────────────────────── */

    /**
     * UN solo ítem con los artículos (sin variantes) que un movimiento pasó de tener stock a no tenerlo,
     * después del cursor y adentro de la gracia, que siguen sin stock. Se congela al ofrecerlo (ver el 🔴 del
     * docblock de la clase). Los movimientos vencidos del principio se saltean avanzando el cursor.
     *
     * @return array<int, array{momento: \Carbon\Carbon, item: array}>
     */
    protected static function stock_cero(User $dueno, array $preferencias, Carbon $ahora): array
    {
        $cursor = self::cursor_o_desde_ahora($dueno, $preferencias['stock_cursor'], 'agente_aviso_stock_cursor', 'stock_movements');
        $limite = $ahora->copy()->subHours(self::HORAS_DE_GRACIA);

        $clave_ofrecido = self::CLAVE_STOCK_OFRECIDO . (int) $dueno->id;
        $ofrecido = Cache::get($clave_ofrecido);

        if (is_array($ofrecido) && isset($ofrecido['hasta_id'], $ofrecido['item'], $ofrecido['momento']) && (int) $ofrecido['hasta_id'] > $cursor) {

            $momento = Carbon::parse($ofrecido['momento']);

            if (!$momento->lt($limite)) {

                return [['momento' => $momento, 'item' => $ofrecido['item']]];
            }

            /* Venció sin salir: se deja atrás y se arma lo que venga después. */
            self::avanzar_cursor($dueno, 'agente_aviso_stock_cursor', (int) $ofrecido['hasta_id']);
            Cache::forget($clave_ofrecido);
            $cursor = (int) $ofrecido['hasta_id'];
        }

        $movimientos = self::movimientos_despues_del_cursor($dueno, $cursor);

        if (!count($movimientos)) {

            return [];
        }

        /*
         * 🔴 EL CURSOR AVANZA SOBRE TODO LO QUE YA NO PUEDE AVISAR (re-revisión del bloque C). Un comercio que
         * vende mucho y casi nunca llega a cero recorría cada 5 minutos todos sus movimientos desde que prendió
         * el aviso, y eso crecía día a día. Se avanza hasta el último id de lo leído que no es una transición a
         * cero o ya venció, pero nunca más allá de la primera transición vigente: esa queda para el aviso.
         */
        $excluidos = self::conceptos_excluidos();
        $muertos_hasta = null;
        $vigentes = [];

        foreach ($movimientos as $movimiento) {

            if (!self::es_transicion_a_cero($movimiento, $excluidos) || Carbon::parse($movimiento->created_at)->lt($limite)) {

                if (!count($vigentes)) {
                    $muertos_hasta = (int) $movimiento->id;
                }

                continue;
            }

            $vigentes[] = $movimiento;
        }

        if (!is_null($muertos_hasta)) {
            self::avanzar_cursor($dueno, 'agente_aviso_stock_cursor', $muertos_hasta);
        }

        if (!count($vigentes)) {

            return [];
        }

        $hasta_id = (int) end($vigentes)->id;
        $momento = null;

        $ultimo_por_articulo = [];

        foreach ($vigentes as $movimiento) {
            $ultimo_por_articulo[(int) $movimiento->article_id] = true;
            $creado = Carbon::parse($movimiento->created_at);
            $momento = is_null($momento) || $creado->gt($momento) ? $creado : $momento;
        }

        $articulos = Article::where('user_id', (int) $dueno->id)
                            ->whereIn('id', array_keys($ultimo_por_articulo))
                            ->whereNotNull('stock')
                            ->where('stock', '<=', 0)
                            ->whereDoesntHave('article_variants')
                            ->orderBy('name')
                            ->get(['id', 'name', 'stock'])
                            ->all();

        if (!count($articulos)) {

            /* Los que se quedaron en cero ya se repusieron: no hay nada que avisar de este tramo. */
            self::avanzar_cursor($dueno, 'agente_aviso_stock_cursor', $hasta_id);

            return [];
        }

        $item = self::item(
            self::PREFIJO_STOCK . $hasta_id,
            $momento,
            self::detalle_de_stock($articulos),
            self::texto_de_stock($articulos, self::sin_saldo_de_ia($dueno))
        );

        Cache::put($clave_ofrecido, ['hasta_id' => $hasta_id, 'momento' => $momento->format('Y-m-d H:i:s'), 'item' => $item], Carbon::now()->addDay());

        return [['momento' => $momento, 'item' => $item]];
    }

    /**
     * TODOS los movimientos de stock del dueño después del cursor, por la clave primaria y con LIMIT (D3: la
     * tabla no tiene índice por user_id ni por created_at). Se filtran en PHP (es_transicion_a_cero()) para que
     * el cursor pueda avanzar también sobre los que no avisan.
     *
     * @param  \App\Models\User  $dueno
     * @param  int  $cursor
     * @return array<int, object>
     */
    protected static function movimientos_despues_del_cursor(User $dueno, $cursor): array
    {
        return DB::table('stock_movements')
                    ->where('id', '>', (int) $cursor)
                    ->where('user_id', (int) $dueno->id)
                    ->orderBy('id')
                    ->limit(self::FILAS_POR_LECTURA)
                    ->get(['id', 'article_id', 'article_variant_id', 'amount', 'stock_resultante', 'concepto_stock_movement_id', 'observations', 'created_at'])
                    ->all();
    }

    /**
     * true si el movimiento dejó un artículo sin variantes sin stock habiendo tenido antes, y no es de la
     * importación de Excel ni de la actualización masiva.
     *
     * @param  object  $movimiento
     * @param  array<int, int>  $excluidos  Los ids de conceptos que no cuentan.
     * @return bool
     */
    protected static function es_transicion_a_cero($movimiento, array $excluidos): bool
    {
        if (!is_null($movimiento->article_variant_id) || is_null($movimiento->article_id) || is_null($movimiento->stock_resultante)) {

            return false;
        }

        $cantidad = (float) $movimiento->amount;
        $resultante = (float) $movimiento->stock_resultante;

        if ($cantidad >= 0 || $resultante > 0 || ($resultante - $cantidad) <= 0) {

            return false;
        }

        if (!is_null($movimiento->concepto_stock_movement_id) && in_array((int) $movimiento->concepto_stock_movement_id, $excluidos, true)) {

            return false;
        }

        $masiva = rtrim(self::OBSERVACION_DE_LA_MASIVA, '%');

        return !(is_string($movimiento->observations) && strpos($movimiento->observations, $masiva) === 0);
    }

    /**
     * Los ids de los conceptos de stock que no cuentan (la importación de Excel).
     *
     * @return array<int, int>
     */
    protected static function conceptos_excluidos(): array
    {
        return ConceptoStockMovement::whereIn('name', self::CONCEPTOS_EXCLUIDOS)->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
    }

    /**
     * @param  array<int, \App\Models\Article>  $articulos
     * @return string
     */
    protected static function detalle_de_stock(array $articulos): string
    {
        if (count($articulos) === 1) {

            return 'Sin stock: ' . self::nombre_corto((string) $articulos[0]->name);
        }

        return count($articulos) . ' artículos sin stock: ' . self::lista_de_nombres($articulos);
    }

    /**
     * @param  array<int, \App\Models\Article>  $articulos
     * @param  bool  $sin_saldo  true si el plan de IA está agotado: se dice que se repone desde el sistema en vez de ofrecer ayuda (X2).
     * @return string
     */
    protected static function texto_de_stock(array $articulos, bool $sin_saldo = false): string
    {
        if (count($articulos) === 1) {

            return '📦 Se quedó sin stock *' . self::nombre_corto((string) $articulos[0]->name) . '* (stock ' . self::cantidad($articulos[0]->stock) . ').'
                . "\n" . ($sin_saldo ? 'Podés reponerlo desde el sistema.' : 'Si querés, te ayudo a reponerlo.');
        }

        return '📦 Se quedaron sin stock: ' . self::lista_de_nombres($articulos) . ".\n" . ($sin_saldo ? 'Podés reponerlos desde el sistema.' : 'Si querés, te ayudo a reponerlos.');
    }

    /** «A, B, C y N más» con ARTICULOS_NOMBRADOS nombres como mucho. */
    protected static function lista_de_nombres(array $articulos): string
    {
        $nombres = [];

        foreach (array_slice($articulos, 0, self::ARTICULOS_NOMBRADOS) as $articulo) {
            $nombres[] = self::nombre_corto((string) $articulo->name);
        }

        $resto = count($articulos) - count($nombres);

        if ($resto > 0) {
            $nombres[] = $resto . ' más';
        }

        return self::enumerar($nombres);
    }

    /* ─────────────────────────────── la aclaración sin saldo ─────────────────────────────── */

    /**
     * La aclaración que va después del texto del límite de IA cuando el dueño contesta un aviso de pedido de la tienda
     * (misión asistente-diario-20261221). No llama a la IA y nunca lanza: ante cualquier error devuelve null y el límite
     * sale solo, como siempre.
     *
     * Sólo la devuelve si: (1) la conversación es del dueño (user_id y auth_user_id), (2) la última respuesta del
     * asistente anterior a la de este turno es un aviso de pedido sellado de este dueño y esta conversación (por wamid
     * o, sin wamid, por texto idéntico) y (3) los avisos de pedidos no están apagados.
     *
     * @param  \App\Models\User  $dueno
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  La respuesta de este turno (la que se está armando).
     * @return string|null
     */
    public static function aclaracion_sin_saldo(User $dueno, AiConversation $conversation, AiMessage $assistant)
    {
        try {

            /* 1. Sólo la conversación del propio dueño (no la de un empleado ni la de otro negocio). */
            if ((int) $conversation->user_id !== (int) $dueno->id || (int) $conversation->auth_user_id !== (int) $dueno->id) {

                return null;
            }

            /* 3. Con los avisos de pedidos apagados la aclaración sería mentira. */
            if (self::preferencias($dueno)['pedidos'] === self::PEDIDOS_APAGADO) {

                return null;
            }

            /* 2. Lo último que dijo el asistente antes de este turno. */
            $anterior = AiMessage::where('ai_conversation_id', (int) $conversation->id)
                ->where('rol', 'assistant')
                ->where('id', '<', (int) $assistant->id)
                ->orderBy('id', 'DESC')
                ->first();

            if (is_null($anterior)) {

                return null;
            }

            $wamid = trim((string) $anterior->whatsapp_message_id);
            $contenido = trim((string) $anterior->contenido);

            $avisos = AiAvisoDelAsistente::where('owner_id', (int) $dueno->id)
                ->where('ai_conversation_id', (int) $conversation->id)
                ->whereIn('tipo', [AiAvisoDelAsistente::TIPO_PEDIDO_TIENDA, AiAvisoDelAsistente::TIPO_PEDIDOS_HORA])
                ->whereNotNull('avisado_por_whatsapp_at')
                ->get(['whatsapp_message_id', 'texto']);

            foreach ($avisos as $aviso) {

                $wamid_del_aviso = trim((string) $aviso->whatsapp_message_id);

                /* Con wamid se reconoce por wamid; sin wamid, por el texto idéntico. */
                $es_el_aviso = $wamid_del_aviso !== ''
                    ? ($wamid !== '' && $wamid === $wamid_del_aviso)
                    : ($contenido !== '' && $contenido === trim((string) $aviso->texto));

                if ($es_el_aviso) {

                    return self::ACLARACION_PEDIDOS_SIN_SALDO;
                }
            }

            return null;

        } catch (\Throwable $e) {

            Log::warning('AvisosDelDuenoIaHelper: no se pudo armar la aclaración sin saldo', [
                'owner_id' => (int) $dueno->id,
                'error'    => $e->getMessage(),
            ]);

            return null;
        }
    }

    /* ─────────────────────────────── el sello ─────────────────────────────── */

    /**
     * true si el id es de uno de estos avisos (lo mira primero RecordatoriosDelAsistenteHelper::marcar_avisado()).
     *
     * @param  mixed  $id
     * @return bool
     */
    public static function es_id_propio($id): bool
    {
        if (!is_scalar($id)) {

            return false;
        }

        $id = trim((string) $id);

        foreach ([self::PREFIJO_PEDIDO, self::PREFIJO_HORA, self::PREFIJO_STOCK] as $prefijo) {
            if (strpos($id, $prefijo) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sella el aviso como mandado, avanza su cursor y lo deja en la conversación de WhatsApp del dueño, UNA
     * sola vez. false (el 404 del contrato) si el id no parsea o lo que nombra no es de este dueño.
     *
     * @param  \App\Models\User  $dueno
     * @param  mixed  $id
     * @param  mixed  $whatsapp_message_id
     * @return bool
     */
    public static function marcar(User $dueno, $id, $whatsapp_message_id = null): bool
    {
        if (!self::hay_columnas()) {

            return false;
        }

        $partes = self::partes_del_id($dueno, $id);

        if (is_null($partes)) {

            return false;
        }

        return DB::transaction(function () use ($dueno, $id, $partes, $whatsapp_message_id) {

            /* El dueño bloqueado serializa dos sellos casi juntos del mismo aviso (un reintento del admin). */
            User::where('id', (int) $dueno->id)->lockForUpdate()->first();

            if (count(self::sellados($dueno, $partes['tipo'], [$partes['clave']]))) {

                return true;
            }

            $ofrecido = Cache::get(self::CLAVE_TEXTO_OFRECIDO . (int) $dueno->id . ':' . trim((string) $id));
            $texto = is_string($ofrecido) && trim($ofrecido) !== '' ? $ofrecido : $partes['texto'];

            $conversacion = self::conversacion_para_dejarlo($dueno, $partes['titulo']);
            $wamid = trim((string) $whatsapp_message_id);
            $wamid = $wamid === '' ? null : mb_substr($wamid, 0, 128);
            $ahora = Carbon::now();

            AiAvisoDelAsistente::create([
                'uuid'                    => $partes['clave'],
                'owner_id'                => (int) $dueno->id,
                'ai_conversation_id'      => is_null($conversacion) ? null : (int) $conversacion->id,
                'tipo'                    => $partes['tipo'],
                'texto'                   => $texto,
                'avisado_por_whatsapp_at' => $ahora,
                'whatsapp_message_id'     => $wamid,
            ]);

            if (!is_null($partes['cursor'])) {
                self::avanzar_cursor($dueno, $partes['cursor'][0], $partes['cursor'][1]);
            }

            if ($partes['tipo'] === AiAvisoDelAsistente::TIPO_STOCK_CERO) {
                Cache::forget(self::CLAVE_STOCK_OFRECIDO . (int) $dueno->id);
            }

            if (!is_null($conversacion)) {

                AiMessage::create([
                    'ai_conversation_id'  => $conversacion->id,
                    'rol'                 => 'assistant',
                    'contenido'           => $texto,
                    'estado'              => 'listo',
                    'canal'               => AiMessage::CANAL_WHATSAPP,
                    'whatsapp_message_id' => $wamid,
                ]);

                $conversacion->last_message_at = $ahora;
                $conversacion->save();
            }

            return true;
        });
    }

    /**
     * Las partes de un id propio: el tipo y la clave del sello, el cursor que avanza, un texto de repuesto y el
     * título de una conversación nueva; o null si no tiene la forma o no es de este dueño.
     *
     * @param  \App\Models\User  $dueno
     * @param  mixed  $id
     * @return array{tipo: string, clave: string, cursor: array|null, texto: string, titulo: string}|null
     */
    protected static function partes_del_id(User $dueno, $id)
    {
        if (!self::es_id_propio($id)) {

            return null;
        }

        $id = trim((string) $id);

        if (preg_match('/^' . preg_quote(self::PREFIJO_PEDIDO, '/') . '(\d{1,12})-(\d{1,12})$/', $id, $m)) {

            $pedido = Order::where('user_id', (int) $dueno->id)->where('id', (int) $m[1])->first();

            if (is_null($pedido) || Carbon::parse($pedido->created_at)->timestamp !== (int) $m[2]) {

                return null;
            }

            return [
                'tipo'   => AiAvisoDelAsistente::TIPO_PEDIDO_TIENDA,
                'clave'  => self::clave_de_pedido($pedido),
                'cursor' => ['agente_aviso_pedidos_cursor', (int) $pedido->id],
                'texto'  => self::texto_del_pedido($pedido),
                'titulo' => 'Pedido N° ' . self::numero_del_pedido($pedido) . ' de la tienda',
            ];
        }

        if (preg_match('/^' . preg_quote(self::PREFIJO_HORA, '/') . '(\d{1,12}):(\d{4}-\d{2}-\d{2}):(\d{2})(\d{2})$/', $id, $m)) {

            $dia = \App\Http\Controllers\Helpers\agenda\AgendaTareaHelper::parsear_fecha($m[2]);

            if (is_null($dia) || (int) $m[3] > 23 || (int) $m[4] > 59 || $dia->gt(Carbon::today())) {

                return null;
            }

            $desde = Carbon::createFromTimestamp((int) $m[1]);
            $momento = $dia->copy()->setTime((int) $m[3], (int) $m[4]);
            $preferencias = self::preferencias($dueno);

            /* La hora anterior sale de las horas del dueño (con la de este aviso, por si la cambió). */
            $horas = array_values(array_unique(array_merge([$momento->format('H:i')], $preferencias['horas'])));
            sort($horas);
            $cursor = is_null($preferencias['pedidos_cursor']) ? 0 : $preferencias['pedidos_cursor'];
            $resumen = self::resumen_de_la_hora($dueno, $horas, $desde, $momento, $cursor);

            return [
                'tipo'   => AiAvisoDelAsistente::TIPO_PEDIDOS_HORA,
                'clave'  => self::clave_de_hora($desde, $momento),
                'cursor' => is_null($resumen) ? null : ['agente_aviso_pedidos_cursor', $resumen['hasta_id']],
                'texto'  => is_null($resumen) ? '🛒 Revisé la tienda a las ' . $momento->format('H:i') . '.' : $resumen['texto'],
                'titulo' => 'Pedidos de la tienda',
            ];
        }

        if (preg_match('/^' . preg_quote(self::PREFIJO_STOCK, '/') . '(\d{1,15})$/', $id, $m)) {

            $movimiento = DB::table('stock_movements')->where('id', (int) $m[1])->where('user_id', (int) $dueno->id)->first(['id']);

            if (is_null($movimiento)) {

                return null;
            }

            return [
                'tipo'   => AiAvisoDelAsistente::TIPO_STOCK_CERO,
                'clave'  => 's' . (int) $movimiento->id,
                'cursor' => ['agente_aviso_stock_cursor', (int) $movimiento->id],
                'texto'  => '📦 Se quedaron artículos sin stock.',
                'titulo' => 'Artículos sin stock',
            ];
        }

        return null;
    }

    /**
     * Las claves ya selladas de ese tipo, indexadas.
     *
     * @param  array<int, string>  $claves
     * @return array<string, bool>
     */
    protected static function sellados(User $dueno, $tipo, array $claves): array
    {
        if (!count($claves)) {

            return [];
        }

        $sellados = [];

        foreach (AiAvisoDelAsistente::where('owner_id', (int) $dueno->id)
                                    ->where('tipo', (string) $tipo)
                                    ->whereIn('uuid', $claves)
                                    ->whereNotNull('avisado_por_whatsapp_at')
                                    ->pluck('uuid') as $clave) {
            $sellados[(string) $clave] = true;
        }

        return $sellados;
    }

    /**
     * La conversación de WhatsApp vigente del dueño (bloqueada) o una nueva con título, como los recordatorios.
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $titulo
     * @return \App\Models\AiConversation|null
     */
    protected static function conversacion_para_dejarlo(User $dueno, $titulo)
    {
        $conversacion = AsistenteCanalHelper::conversacion_vigente($dueno, true);

        if (!is_null($conversacion)) {

            return $conversacion;
        }

        return AiConversation::create([
            'user_id'      => $dueno->id,
            'auth_user_id' => $dueno->id,
            'origen'       => AiConversation::ORIGEN_WHATSAPP,
            'titulo'       => mb_substr((string) $titulo, 0, 150),
        ]);
    }

    /* ─────────────────────────────── formato ─────────────────────────────── */

    /** Un ítem con la forma de los recordatorios (RecordatoriosDelAsistenteHelper::pendientes()). */
    protected static function item($id, Carbon $momento, $detalle, $texto): array
    {
        return [
            'id'                 => (string) $id,
            'tarea_id'           => null,
            'fecha'              => $momento->format('Y-m-d'),
            'hora'               => $momento->format('H:i'),
            'detalle'            => (string) $detalle,
            'texto'              => (string) $texto,
            'ai_conversation_id' => null,
            'ruta'               => self::RUTA_DE_LA_TIENDA,
        ];
    }

    protected static function numero_del_pedido(Order $pedido): string
    {
        return (string) (empty($pedido->num) ? $pedido->id : $pedido->num);
    }

    protected static function comprador(Order $pedido): string
    {
        $buyer = $pedido->buyer;

        $nombre = is_null($buyer) ? '' : trim(trim((string) $buyer->name) . ' ' . trim((string) $buyer->surname));

        return $nombre === '' ? 'un comprador' : str_replace('*', '', $nombre);
    }

    /** $188.000 o $188.000,50. */
    public static function pesos($monto): string
    {
        $monto = round((float) $monto, 2);

        return '$' . number_format($monto, floor($monto) == $monto ? 0 : 2, ',', '.');
    }

    protected static function cantidad($stock): string
    {
        $stock = (float) $stock;

        return floor($stock) == $stock ? (string) (int) $stock : number_format($stock, 2, ',', '.');
    }

    protected static function nombre_corto($nombre): string
    {
        $nombre = trim(str_replace('*', '', (string) $nombre));

        return mb_strlen($nombre) > 60 ? rtrim(mb_substr($nombre, 0, 59)) . '…' : $nombre;
    }

    /**
     * «A, B y C».
     *
     * @param  array<int, string>  $partes
     * @return string
     */
    protected static function enumerar(array $partes): string
    {
        if (count($partes) <= 1) {

            return implode('', $partes);
        }

        $ultima = array_pop($partes);

        return implode(', ', $partes) . ' y ' . $ultima;
    }
}
