<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\PdfLinkHelper;
use App\Models\Budget;
use App\Models\CurrentAcount;
use App\Models\PdfColumnProfile;
use App\Models\Sale;
use App\Models\User;

/**
 * El link del PDF de una venta o de un presupuesto (misión asistente-capacidades-y-hilos,
 * 22/9/2026): los mensajes #72 y #74 del 22/9 en demo3, *"el PDF de la venta se genera desde la
 * pantalla de Ventas"* y *"no tengo un link para pasarte"*.
 *
 * Pedido textual de Lucas: *"Cuando le pido el pdf de un presupuesto o de una venta, quiero que me
 * pase el link del pdf, el mismo que se comparte por whatsapp"*.
 *
 * 🔴 ES UNA HERRAMIENTA DE LECTURA, NO DE CARGA. Devuelve la URL como texto en la respuesta; no
 * adjunta nada, no genera nada y no deja tarjeta. El PDF lo arma el servidor cuando alguien abre
 * ese link, igual que hoy.
 *
 * Las dos rutas son las MISMAS que ya comparte la pantalla por WhatsApp:
 *   - venta → `{api_url}/sale/pdf/{id}` (ruta `sale/pdf/{id}` de `routes/web.php`), que es lo que arma
 *     `SaleWhatsappSenderService::build_pdf_url()`.
 *   - presupuesto → `{api_url}/budget/pdf/{id}/1/0` (ruta `budget/pdf/{id}/{with_prices}/{with_images}` de `routes/web.php`), con los dos flags
 *     obligatorios de la ruta; `1/0` (con precios, sin imágenes) es el combo que usa el botón de
 *     WhatsApp de la SPA (`common-vue/sale-print-buttons/WhatsappBtn.vue:186`).
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * 🔴 LAS TRES COSAS QUE ESTE HELPER TIENE QUE HACER BIEN Y NADIE MÁS HACE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * 1. **`sale/ticket-pdf/{id}` ES UNA RUTA MUERTA.** `SaleController@ticketPdf` no existe en ningún
 *    lado del repo (el único hit de ese nombre es la propia línea de `sale/ticket-pdf/{id}` en `routes/web.php`), así que
 *    esa URL da 500. `sale/ticket-raw` son bytes de impresora, y `sale/afip-ticket-a4-pdf/{id}`
 *    toma el **afip_ticket_id**, no el de la venta. Para "pasame el PDF" va `sale/pdf/{id}` y nada
 *    más: por eso acá hay una constante y no un parámetro.
 *
 * 2. **`users.api_url` ES NULLABLE Y TIENE HISTORIA DE VALORES CORRUPTOS** (`/public/public`;
 *    existe el comando `normalizar_api_url` justamente para eso). `build_pdf_url()` hace un
 *    `rtrim()` crudo: con la columna vacía devuelve `/sale/pdf/123`, un link sin dominio que nadie
 *    detecta hasta que el cliente dice que no le abre. Acá se limpia con
 *    `ApiUrlHelper::canonical_public_url()` (que saca los `/public` repetidos y vuelve a poner UNO
 *    si la instalación lo necesita) y, si no queda nada, se cae a `ApiUrlHelper::public_base()`.
 *    🔴 Y SI AUN ASÍ NO HAY URL, SE DICE — nunca se devuelve un link a medias.
 *
 * 3. **EL LINK LLEVA EL TOKEN, Y LA PERTENENCIA SE CHEQUEA ANTES DE EMITIRLO.** Desde la misión
 *    pdf-de-venta-publico (10/10/2026) las dos rutas dejaron de ser públicas: se sirven con la
 *    sesión del comercio o con un `?t=` válido para ESE comprobante (`PdfLinkHelper`). El link del
 *    asistente se lo pasan al cliente final, que no tiene sesión, así que sale con su token. Y como
 *    el token abre el PDF sin sesión, el asistente sigue sin poder ser el que lo emita para un
 *    comprobante ajeno: acá la pertenencia se chequea SIEMPRE antes de armar la URL, y un número de
 *    otro comercio se contesta como "no encontré", nunca con un link que funciona.
 *
 * PHP 7.4: sin enum, sin match, sin operador nullsafe.
 */
class LinkDePdfIaHelper
{
    /** Los dos comprobantes que esta herramienta sabe linkear. */
    const TIPO_VENTA = 'venta';

    const TIPO_PRESUPUESTO = 'presupuesto';

    /** El recibo de un pago de cuenta corriente de un cliente (P3, asistente-diario-20261213-b: «pasame el comprobante en PDF» del Pago N° 2871). */
    const TIPO_RECIBO = 'recibo';

    /** Ver los pagos de clientes es el permiso de ver los clientes (PermisosIaHelper::PAGOS_DE_CLIENTES): el mismo del envío del recibo. */
    const PERMISO_RECIBO = PermisosIaHelper::PAGOS_DE_CLIENTES;

    /**
     * Permiso para pasar el link del PDF de una venta: es el de ver el listado de Ventas, que es
     * desde donde la pantalla lo comparte (`src/router/routes.js`, ruta `/ventas`).
     */
    const PERMISO_VENTA = 'sale.index';

    /** Ídem para presupuestos: la ruta `/presupuestos` pide `can: 'budget.index'`. */
    const PERMISO_PRESUPUESTO = 'budget.index';

    /**
     * Los dos flags obligatorios de `budget/pdf/{id}/{with_prices}/{with_images}`: con precios y sin
     * imágenes, que es el combo que la SPA usa para compartir por WhatsApp.
     */
    const FLAGS_PRESUPUESTO = '1/0';

    /**
     * Devuelve el link público del PDF, o el motivo por el que no lo hay.
     *
     * @param  int  $owner_id
     * @param  \App\Models\AiConversation|null  $conversation  Para resolver quién pregunta (permisos).
     * @param  string  $tipo  'venta' o 'presupuesto'.
     * @param  mixed  $numero  El número del comprobante, como lo dice la persona.
     * @param  mixed  $cliente_id  Sólo con `recibo` y un N° repetido en varios clientes: elige el de ese cliente (P3).
     * @return array<string, mixed>
     */
    public static function link($owner_id, $conversation, $tipo, $numero, $cliente_id = null): array
    {
        $tipo = trim((string) $tipo);

        if (!in_array($tipo, [self::TIPO_VENTA, self::TIPO_PRESUPUESTO, self::TIPO_RECIBO], true)) {

            return self::no_se_puede('Decime si el PDF es de una venta, de un presupuesto o de un recibo de pago.');
        }

        if (!is_numeric($numero) || (int) $numero <= 0) {

            return self::no_se_puede('Necesito el número de ' . $tipo . ' para armar el link.');
        }

        $numero = (int) $numero;

        $persona = is_null($conversation) ? null : ContextoDeCargaIa::de_la_conversacion($conversation)->persona;

        $permiso = $tipo === self::TIPO_VENTA ? self::PERMISO_VENTA : ($tipo === self::TIPO_RECIBO ? self::PERMISO_RECIBO : self::PERMISO_PRESUPUESTO);

        if (!PermisosIaHelper::puede($persona, $permiso)) {

            return self::no_se_puede('No tenés permiso para ver ' . ($tipo === self::TIPO_VENTA ? 'las ventas' : ($tipo === self::TIPO_RECIBO ? 'los pagos de clientes' : 'los presupuestos')) . ' desde tu usuario.');
        }

        // P3: el recibo de un pago tiene su propia búsqueda (por N° de recibo, con la pregunta si se repite).
        if ($tipo === self::TIPO_RECIBO) {

            return self::link_del_recibo($owner_id, $numero, $cliente_id);
        }

        /*
         * 🔴 LA PERTENENCIA, ANTES DE ARMAR NADA. Las rutas del PDF son públicas: un id de otro
         * comercio devolvería su comprobante con precios. Se busca SIEMPRE dentro del dueño de esta
         * conversación, y por `num` (el número que la persona ve), nunca por el id de la base.
         */
        if ($tipo === self::TIPO_VENTA) {

            $modelo = Sale::where('user_id', (int) $owner_id)->where('num', $numero)->first(['id', 'num', 'total', 'user_id']);

        } else {

            $modelo = Budget::where('user_id', (int) $owner_id)->where('num', $numero)->first(['id', 'num', 'total', 'user_id']);
        }

        if (is_null($modelo)) {

            return self::no_se_puede(
                'No encontré ' . ($tipo === self::TIPO_VENTA ? 'ninguna venta' : 'ningún presupuesto') . ' N° ' . $numero . ' en este negocio.'
            );
        }

        $base = self::base_publica($owner_id);

        if ($base === '') {

            return self::no_se_puede(
                'Este sistema no tiene cargada la dirección pública de su API, así que el link saldría sin dominio y no le abriría a nadie. '
                . 'Decíle al dueño que lo avise a ComercioCity: se corrige con el comando normalizar_api_url.'
            );
        }

        $ruta = $tipo === self::TIPO_VENTA
            ? '/sale/pdf/' . (int) $modelo->id
            : '/budget/pdf/' . (int) $modelo->id . '/' . self::FLAGS_PRESUPUESTO . self::query_del_diseno_del_presupuesto($owner_id);

        // Venta con factura autorizada: el link pide ESA (afip_ticket_id) y no el comprobante X (error #172).
        if ($tipo === self::TIPO_VENTA) {
            $afip_ticket_id = $modelo->id_de_factura_autorizada();
            if (! is_null($afip_ticket_id)) {
                $ruta .= '?afip_ticket_id=' . $afip_ticket_id;
            }
        }

        // El token va al final, después del `?pdf_column_profile_id=` si lo hay (con_token elige `?` o `&`).
        $link = PdfLinkHelper::con_token(
            $base . $ruta,
            $tipo === self::TIPO_VENTA ? 'sale' : 'budget',
            (int) $modelo->id,
            (int) $modelo->user_id
        );

        return [
            'ok'         => true,
            'tipo'       => $tipo,
            'numero'     => (int) $modelo->num,
            'total'      => is_null($modelo->total) ? null : (float) $modelo->total,
            'link'       => $link,
            'nota'       => 'Es el mismo link que comparte el botón de WhatsApp de la pantalla. Pasáselo tal cual, sin acortarlo ni cambiarlo.',
        ];
    }

    /**
     * El link del PDF del recibo de un pago de cuenta corriente de un cliente (P3, asistente-diario-20261213-b).
     *
     * Misma ruta que ya comparte el envío del recibo (`PropuestaEnvioComprobanteIaHelper`): `{api_url}/current-acount/pdf/{id}` con su
     * token. El pago se busca por el N° de recibo que ve la persona (`num_receipt`), SIEMPRE dentro del dueño, sólo entre pagos de clientes
     * (`status = pago_from_client` y `client_id`). Si el número se repite en varios clientes no se adivina: se lista cada uno (cliente, fecha,
     * importe) y la persona elige con `cliente_id`. Un pago de otro comercio se contesta como «no encontré».
     *
     * @param  int  $owner_id
     * @param  mixed  $numero  El N° de recibo.
     * @param  mixed  $cliente_id  Opcional: el cliente, si el N° está repetido.
     * @return array<string, mixed>
     */
    protected static function link_del_recibo($owner_id, $numero, $cliente_id): array
    {
        $consulta = CurrentAcount::where('user_id', (int) $owner_id)
            ->where('status', 'pago_from_client')
            ->whereNotNull('client_id')
            ->where('num_receipt', (int) $numero);

        if (is_numeric($cliente_id) && (int) $cliente_id > 0) {

            $consulta->where('client_id', (int) $cliente_id);
        }

        $encontrados = $consulta->with('client')->orderBy('id', 'DESC')->limit(6)->get();

        if (!count($encontrados)) {

            return self::no_se_puede('No encontré ningún pago N° ' . (int) $numero . ' en este negocio.');
        }

        if (count($encontrados) > 1) {

            $renglones = [];
            $opciones = [];

            foreach ($encontrados as $pago) {

                $nombre = is_null($pago->client) ? 'sin cliente' : (string) $pago->client->name;
                $fecha = is_null($pago->created_at) ? '' : $pago->created_at->format('d/m/Y');
                $importe = FormatoIaHelper::monto(is_null($pago->haber) ? 0.0 : (float) $pago->haber, is_null($pago->moneda_id) ? null : (int) $pago->moneda_id);

                $renglones[] = $nombre . ' (cliente_id ' . (int) $pago->client_id . '), ' . $fecha . ', ' . $importe;

                $opciones[] = ['cliente_id' => (int) $pago->client_id, 'cliente' => $nombre, 'fecha' => $fecha, 'importe' => $importe];
            }

            $respuesta = self::no_se_puede(
                'Hay más de un pago N° ' . (int) $numero . ': ' . implode('; ', $renglones) . '. Preguntale a la persona de cuál es y volvé a llamar con cliente_id.'
            );

            $respuesta['opciones'] = $opciones;

            return $respuesta;
        }

        $pago = $encontrados[0];

        $base = self::base_publica($owner_id);

        if ($base === '') {

            return self::no_se_puede(
                'Este sistema no tiene cargada la dirección pública de su API, así que el link saldría sin dominio y no le abriría a nadie. '
                . 'Decíle al dueño que lo avise a ComercioCity: se corrige con el comando normalizar_api_url.'
            );
        }

        return [
            'ok'      => true,
            'tipo'    => self::TIPO_RECIBO,
            'numero'  => (int) $numero,
            'cliente' => is_null($pago->client) ? null : (string) $pago->client->name,
            'importe' => FormatoIaHelper::monto(is_null($pago->haber) ? 0.0 : (float) $pago->haber, is_null($pago->moneda_id) ? null : (int) $pago->moneda_id),
            'link'    => PdfLinkHelper::con_token($base . '/current-acount/pdf/' . (int) $pago->id, 'current_acount', (int) $pago->id, (int) $pago->user_id),
            'nota'    => 'Es el recibo en PDF del pago. Pasáselo tal cual, sin acortarlo ni cambiarlo.',
        ];
    }

    /**
     * El `?pdf_column_profile_id=<id>` del diseño de presupuesto marcado por defecto del dueño, o
     * cadena vacía si no tiene ninguno.
     *
     * Existe para que el link sea REALMENTE el mismo que comparte el botón de WhatsApp: desde la
     * misión pdf-presupuestos-y-pedidos-personalizables ese botón lleva el diseño por defecto
     * (`WhatsappBtn.vue::build_budget_pdf_url()`), y sin este parámetro la API imprime el PDF de
     * siempre, que ignora lo que el dueño personalizó. Solo el marcado como por defecto, igual que
     * la SPA: sin él, el link queda como antes y la API lo atiende con el PDF de siempre.
     *
     * Se busca con el dueño de la conversación y el modelo `budget`: el default de una venta o de
     * otro comercio nunca sale acá.
     *
     * Es público desde la misión asistente-envios-a-clientes (16/10/2026): el presupuesto que el
     * asistente le MANDA al cliente lleva el mismo link que el que le pasa al dueño.
     *
     * @param  int  $owner_id
     * @return string  '' o '?pdf_column_profile_id=<id>'.
     */
    public static function query_del_diseno_del_presupuesto($owner_id): string
    {
        $perfil_id = PdfColumnProfile::where('user_id', (int) $owner_id)
            ->where('model_name', 'budget')
            ->where('is_default', true)
            ->orderBy('id')
            ->value('id');

        return is_null($perfil_id) ? '' : '?pdf_column_profile_id=' . (int) $perfil_id;
    }

    /**
     * La base pública de la API de ESTE comercio, ya limpia.
     *
     * Orden: `users.api_url` normalizada (saca los `/public` repetidos y vuelve a poner uno si la
     * instalación lo necesita) → `ApiUrlHelper::public_base()` (la de la config) → cadena vacía.
     *
     * @param  int  $owner_id
     * @return string
     */
    public static function base_publica($owner_id): string
    {
        $owner = User::find((int) $owner_id);

        $guardada = is_null($owner) ? '' : (string) $owner->api_url;

        $base = ApiUrlHelper::canonical_public_url($guardada);

        if (trim($base) === '') {

            $base = ApiUrlHelper::public_base();
        }

        return rtrim(trim((string) $base), '/');
    }

    /**
     * La respuesta cuando no hay link. Lleva `link` en null a propósito: el modelo tiene que poder
     * distinguir "no hay" de "está vacío", y la regla del prompt es contar el `error` tal cual.
     *
     * @param  string  $motivo
     * @return array<string, mixed>
     */
    protected static function no_se_puede($motivo): array
    {
        return [
            'ok'    => false,
            'link'  => null,
            'error' => (string) $motivo,
        ];
    }
}
