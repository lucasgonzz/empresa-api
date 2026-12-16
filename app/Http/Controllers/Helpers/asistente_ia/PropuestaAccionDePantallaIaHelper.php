<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\BudgetController;
use App\Http\Controllers\Helpers\Afip\FacturaDeVentaHelper;
use App\Http\Controllers\Helpers\EdicionPromocionVinotecaHelper as EdicionPromo;
use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeAccionesDePantallaIaHelper as Catalogo;
use App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionDePantallaIaHelper as Ejecutor;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Budget;
use App\Models\Client;
use App\Models\Sale;
use App\Http\Controllers\Helpers\sale\CambioDeClienteDeVentaCobradaHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Models\Order;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderStatus;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Las tres herramientas de acciones de pantalla del asistente (misión asistente-mcp, 22/9/2026,
 * constructor B): leer lo que una pantalla ve (GET, en el acto), proponer una acción (POST/PUT, con
 * tarjeta) y proponer un borrado (DELETE, con tarjeta SIEMPRE).
 *
 * Tienen la misma forma que las demás propuestas: validan contra el catálogo
 * (CatalogoDeAccionesDePantallaIaHelper), devuelven `faltan` / `error` como respuesta de negocio
 * (RespuestaDeCargaIa) y arman la tarjeta con AccionesIaHelper::crear() guardando en `datos`
 * exactamente lo que EjecutorAccionDePantallaIaHelper necesita para llamar a la pantalla.
 *
 * Lo que valida cada una, y por qué:
 *
 *   - La ruta tiene que estar en el catálogo con ESE método. Si existe pero está excluida, el error
 *     lleva el motivo de la exclusión: el modelo tiene que poder contarle a la persona por qué no
 *     ("esa acción manda mensajes a terceros"), no inventarlo.
 *   - La extensión, sobre el dueño (la misma pregunta que `check_extencion_empresa`).
 *   - 🔴 La persona tiene que ser el dueño o un administrador (PermisosIaHelper::es_admin). El chat
 *     ya es solo del dueño (solo_el_dueno_ia), pero una acción de pantalla puede ser CUALQUIER
 *     ruta y no hay un permiso por slug que espejar como en las demás propuestas: el espejo de la
 *     pantalla acá es "puede todo lo que puede el dueño".
 *   - Ningún {param} obligatorio puede faltar, y la `descripcion` es obligatoria: es el título de
 *     la tarjeta, lo único que la persona lee antes de confirmar.
 *   - 🔴 La ruta se RESUELVE con el router (EjecutorAccionDePantallaIaHelper::resolver()) y todo lo
 *     demás sale de la ruta resuelta: la fila del catálogo, la extensión y la tenencia de los ids
 *     que el router LIGA (verificar_tenencia_de_la_llamada()) y de los del cuerpo. Un id ajeno o
 *     inexistente contesta `error` en el acto, sin tarjeta, lo haya escrito el modelo en
 *     `parametros`, metido en la ruta o con otro nombre de {param}.
 *   - 🔴 La tarjeta guarda la ruta RESUELTA con sus {param} y los valores LIGADOS, no lo que
 *     escribió el modelo: una propuesta con el id metido en la ruta (`api/abrir-caja/12`) queda
 *     ejecutable y su renglón dice `PUT api/abrir-caja/12`, no `{caja_id}` literal.
 *   - 🔴 Lo que está en Catalogo::SIEMPRE_CONFIRMAN (AFIP, editar una venta, las masivas) deja
 *     tarjeta en los tres modos: la respuesta lleva `requiere_confirmacion`, que
 *     quizas_auto_confirmar() respeta.
 *
 * 🔴 El GET corre en el acto SIN tarjeta, así que tiene que autenticar a la persona igual que la
 * confirmación por texto (ver autenticado_como()), y 🔴 corre adentro de una transacción que se
 * deshace siempre: una consulta no puede dejar nada escrito (ver consultar()).
 */
class PropuestaAccionDePantallaIaHelper
{
    /** Cuántas claves del cuerpo se muestran como renglones de la tarjeta. */
    const MAX_RENGLONES_DEL_CUERPO = 12;

    /** Largo máximo de un valor en un renglón (más allá se corta con "…"). */
    const LARGO_VALOR = 120;

    /** Largo máximo del título de la tarjeta. */
    const LARGO_TITULO = 160;

    /** El aviso fijo de toda tarjeta de borrado por pantalla. */
    const AVISO_BORRADO = 'Esto borra un registro por la pantalla. Si el sistema no lo manda a la papelera, no se deshace.';

    const MENSAJE_METODO_DE_ACCION = 'El método tiene que ser POST o PUT. Para borrar está proponer_borrado_por_pantalla y para leer, consultar_por_pantalla.';

    const MENSAJE_SIN_PERSONA = 'No pude identificar tu usuario para ejecutar la acción.';

    // -------------------------------------------------------------------------------------------
    // Lectura: consultar_por_pantalla
    // -------------------------------------------------------------------------------------------

    /**
     * Herramienta consultar_por_pantalla: llama a una ruta GET del catálogo en el acto y devuelve
     * lo que la pantalla ve.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $ruta  La ruta del catálogo, con sus {param} (o ya con valores).
     * @param  array  $parametros  Los valores de los {param}, por nombre.
     * @param  array  $consulta  La query string de la pantalla (filtros, per_page...).
     * @return array
     */
    public static function consultar(ContextoDeCargaIa $contexto, $ruta, array $parametros, array $consulta)
    {
        $ruta = trim((string) $ruta);

        if ($ruta === '') {

            return RespuestaDeCargaIa::faltan(['la ruta de la acción, como la devuelve que_acciones_de_pantalla_hay']);
        }

        // Una query string pegada a la ruta ("api/x?desde=...") se lee como parte de `consulta`.
        $consulta = array_merge(self::query_de($ruta), $consulta);

        $persona = $contexto->persona;

        if (is_null($persona)) {

            return RespuestaDeCargaIa::error(self::MENSAJE_SIN_PERSONA);
        }

        if (!PermisosIaHelper::es_admin($persona)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('acciones de pantalla'));
        }

        // El id del pedido leído (si la consulta es de un pedido): al final se le suma el contacto del comprador.
        $id_del_pedido_leido = null;

        // Un pedido de la tienda se lee por el N° que ve el dueño, no por su id (A3, ver pedido_resuelto()).
        if (preg_match(self::RUTA_DE_PEDIDO, Catalogo::normalizar_ruta($ruta), $m_pedido)) {

            $pedido = self::pedido_resuelto($contexto, $m_pedido[1], $parametros, 'No consulté nada.');

            if (RespuestaDeCargaIa::es_negativa($pedido)) {

                return $pedido;
            }

            $ruta = 'api/order/{order}';
            $parametros = ['order' => $pedido['id']];
            $id_del_pedido_leido = (int) $pedido['id'];
        }

        $resuelta = self::resolver_para($contexto, 'GET', $ruta, $parametros, $consulta);

        if (RespuestaDeCargaIa::es_negativa($resuelta)) {

            return $resuelta;
        }

        // Se llama a la ruta RESUELTA con los valores que el router ligó, no a la que escribió el
        // modelo (llamar() igual la vuelve a resolver y a verificar).
        $ruta_resuelta = $resuelta['declaracion']['ruta'];

        $parametros_ligados = Ejecutor::parametros_para_guardar($resuelta['parametros']);

        /*
         * 🔴 UNA CONSULTA NO PUEDE DEJAR NADA ESCRITO: lo que un GET escriba se deshace
         * (verificador de la misión, segunda vuelta, 23/9/2026). Con el dueño en "cauteloso",
         * `GET api/article/final-price-description/{id}` le recalculó y le guardó el precio a un
         * artículo y `GET company-performance` sin fechas borró y regeneró el informe del día. Salir
         * a buscar los GET que escriben de a uno no cierra nada —aparece el próximo—, así que el
         * controller corre adentro de una transacción que se revierte SIEMPRE, haya salido bien o
         * mal. Lo que esto no deshace es lo que no vive en la base (un mail, un HTTP, un job en
         * Redis), y lo que un controller cierre con un commit implícito de MySQL (TRUNCATE, DDL):
         * ningún GET del catálogo hace eso hoy (company-performance tampoco; revisado el 23/9).
         */
        $nivel = DB::transactionLevel();

        DB::beginTransaction();

        try {

            $llamada = self::autenticado_como($persona, function () use ($contexto, $ruta_resuelta, $parametros_ligados, $consulta) {

                return Ejecutor::llamar($contexto, 'GET', $ruta_resuelta, $parametros_ligados, $consulta);
            });

        } catch (AccionIaException $e) {

            return RespuestaDeCargaIa::error($e->getMessage());

        } finally {

            self::deshacer_lo_escrito($nivel);
        }

        $devuelve = [
            'ok'        => true,
            'metodo'    => 'GET',
            'ruta'      => $llamada['uri'],
            'status'    => $llamada['status'],
            'respuesta' => $llamada['cuerpo'],
            'recortado' => $llamada['recortado'],
        ];

        // Misión asistente-diario-20261128 (P2): el contacto del pedido va AL LADO de `respuesta` (no adentro) para
        // que sobreviva al recorte del cuerpo, y aclara que es el del comprador de la tienda y no el de un cliente.
        if (!is_null($id_del_pedido_leido) && (int) $llamada['status'] < 400) {

            $devuelve = array_merge($devuelve, self::contacto_del_comprador($contexto, $id_del_pedido_leido));
        }

        return $devuelve;
    }

    /**
     * El bloque `comprador_del_pedido` (nombre, teléfono, mail, dirección de entrega y cliente vinculado) y la nota
     * que le dice al modelo que ese contacto es el del comprador de la tienda. Vacío si el pedido no se encuentra.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  int  $id_del_pedido  El id del pedido leído.
     * @return array
     */
    protected static function contacto_del_comprador(ContextoDeCargaIa $contexto, $id_del_pedido)
    {
        $pedido = Order::with('buyer', 'buyer.comercio_city_client')
            ->where('user_id', $contexto->owner_id)
            ->find($id_del_pedido);

        if (is_null($pedido)) {

            return [];
        }

        return [
            'comprador_del_pedido' => [
                'nombre'               => DatosDelCompradorIaHelper::nombre($pedido),
                'telefono'             => DatosDelCompradorIaHelper::telefono($pedido),
                'email'                => DatosDelCompradorIaHelper::email($pedido),
                'direccion_de_entrega' => DatosDelCompradorIaHelper::direccion_de_entrega($pedido),
                'cliente_del_sistema'  => DatosDelCompradorIaHelper::cliente_vinculado($pedido),
            ],
            'nota_del_comprador'   => self::NOTA_DEL_COMPRADOR,
        ];
    }

    // -------------------------------------------------------------------------------------------
    // Escritura: proponer_accion_de_pantalla y proponer_borrado_por_pantalla
    // -------------------------------------------------------------------------------------------

    /**
     * Herramienta proponer_accion_de_pantalla: la tarjeta de una acción POST o PUT.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  string  $metodo  POST | PUT (PATCH se pliega en PUT).
     * @param  string  $ruta
     * @param  array  $parametros
     * @param  array  $cuerpo
     * @param  string  $descripcion  Qué hace la acción, en una línea: el título de la tarjeta.
     * @param  mixed  $reemplaza_a
     * @return array
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, $metodo, $ruta, array $parametros, array $cuerpo, $descripcion, $reemplaza_a = null)
    {
        $metodo = Catalogo::normalizar_metodo($metodo);

        if (!in_array($metodo, ['POST', 'PUT'], true)) {

            return RespuestaDeCargaIa::error(self::MENSAJE_METODO_DE_ACCION);
        }

        return self::armar_tarjeta($contexto, $mensaje, $metodo, $ruta, $parametros, $cuerpo, $descripcion, $reemplaza_a, AiMessageAction::TIPO_ACCION_PANTALLA, null);
    }

    /**
     * Herramienta proponer_borrado_por_pantalla: la tarjeta de un DELETE, con su aviso. Su `case`
     * en HerramientasDeCarga NO pasa por quizas_auto_confirmar() y su tipo está en
     * NUNCA_AUTO_CONFIRMABLES: deja tarjeta en los tres modos.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje
     * @param  string  $ruta
     * @param  array  $parametros
     * @param  string  $descripcion
     * @param  mixed  $reemplaza_a
     * @return array
     */
    public static function proponer_borrado(ContextoDeCargaIa $contexto, AiMessage $mensaje, $ruta, array $parametros, $descripcion, $reemplaza_a = null)
    {
        // Un presupuesto se resuelve por su N° y la tarjeta dice cuál es (B8, ver borrado_de_presupuesto()).
        if (preg_match(self::RUTA_BORRADO_DE_PRESUPUESTO, Catalogo::normalizar_ruta($ruta), $m)) {

            $resuelto = self::borrado_de_presupuesto($contexto, $m[1], $parametros);

            if (RespuestaDeCargaIa::es_negativa($resuelto)) {

                return $resuelto;
            }

            $ruta = 'api/budget/{budget}';
            $parametros = ['budget' => $resuelto['id']];
            $descripcion = $resuelto['descripcion'];
        }

        // Un pedido de la tienda se resuelve por el N° que ve el dueño y la tarjeta muestra N° e id (A3, ver pedido_resuelto()).
        if (preg_match(self::RUTA_DE_PEDIDO, Catalogo::normalizar_ruta($ruta), $m)) {

            $resuelto = self::pedido_resuelto($contexto, $m[1], $parametros, 'No se borró nada.');

            if (RespuestaDeCargaIa::es_negativa($resuelto)) {

                return $resuelto;
            }

            $ruta = 'api/order/{order}';
            $parametros = ['order' => $resuelto['id']];
            $descripcion = 'Borrar ' . $resuelto['descripcion'];
        }

        // El aviso de la tarjeta viaja también en la respuesta (armar_tarjeta lo suma como `aviso`).
        return self::armar_tarjeta($contexto, $mensaje, 'DELETE', $ruta, $parametros, [], $descripcion, $reemplaza_a, AiMessageAction::TIPO_BORRADO_PANTALLA, self::AVISO_BORRADO);
    }

    /**
     * El cuerpo de la factura de una venta con el `sale_id` resuelto desde el N° de venta, o la respuesta
     * negativa (misión asistente-mejoras-4-dias, 16/11/2026, P11 — hallazgo V18).
     *
     * 🔴 EL CASO REAL (Truvari, 13/11/2026, conversación 27). «Por ejemplo, la venta treinta y uno cero dos» →
     * «Si facturala» → «Necesito el id interno de la venta para emitir el comprobante y no lo tengo: me
     * diste el número, no el id». La persona ve el N° (`sales.num`), no el id. Igual que el borrado de
     * presupuestos por N° (borrado_de_presupuesto()): `numero` va SOLO por número y `sale_id` SOLO por id.
     * Con `sale_id` el cuerpo queda como vino. La emisión no cambia: esto solo dice de qué venta.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $cuerpo
     * @param  array  $parametros
     * @return array  El cuerpo (sin `numero`) o la respuesta negativa.
     */
    protected static function venta_por_numero(ContextoDeCargaIa $contexto, array $cuerpo, array $parametros)
    {
        $numero = null;

        foreach ([$cuerpo, $parametros] as $origen) {

            if (isset($origen['numero']) && is_numeric($origen['numero']) && (int) $origen['numero'] > 0) {
                $numero = (int) $origen['numero'];
                break;
            }
        }

        unset($cuerpo['numero']);

        $tiene_id = isset($cuerpo['sale_id']) && FacturaDeVentaHelper::es_id($cuerpo['sale_id']);

        /*
         * Revisión independiente (importante 4): con `numero` Y `sale_id`, el id tiene que ser el de la venta
         * con ese N°. Si no coincide (el modelo puso el N° en sale_id, o un id de otra venta), manda el N°
         * —es lo que dijo la persona—: nunca se factura por un sale_id a ciegas.
         */
        if ($tiene_id && !is_null($numero)) {

            $num_del_id = \App\Models\Sale::where('user_id', $contexto->owner_id)->where('id', (int) $cuerpo['sale_id'])->value('num');

            if (!is_null($num_del_id) && (int) $num_del_id === $numero) {
                return $cuerpo;
            }

            unset($cuerpo['sale_id']);
            $tiene_id = false;
        }

        if ($tiene_id) {
            return $cuerpo;
        }

        if (is_null($numero)) {
            return RespuestaDeCargaIa::faltan(['el N° de la venta que hay que facturar (va en cuerpo como {"numero": N}; el id solo si una consulta te lo devolvió, como sale_id)']);
        }

        $ventas = \App\Models\Sale::where('user_id', $contexto->owner_id)->where('num', $numero)->orderBy('id', 'DESC')->limit(3)->get(['id', 'num', 'client_id', 'total', 'created_at']);

        if (!count($ventas)) {
            return RespuestaDeCargaIa::error('No encontré la venta N° ' . $numero . ' entre las de este negocio. No se facturó nada.');
        }

        if (count($ventas) > 1) {

            $opciones = [];

            foreach ($ventas as $venta) {
                $opciones[] = [
                    'sale_id' => (int) $venta->id,
                    'numero'  => (int) $venta->num,
                    'cliente' => (string) Client::where('id', (int) $venta->client_id)->value('name'),
                    'total'   => round((float) $venta->total, 2),
                    'fecha'   => is_null($venta->created_at) ? null : $venta->created_at->format('d/m/Y'),
                ];
            }

            return RespuestaDeCargaIa::faltan(['cuál de estas ventas con el N° ' . $numero . ' es (mandá su sale_id)'], ['ventas' => $opciones]);
        }

        $cuerpo['sale_id'] = (int) $ventas[0]->id;

        return $cuerpo;
    }

    /**
     * `DELETE api/budget/{budget}`, con el {param} literal o con el número metido en la ruta.
     */
    const RUTA_BORRADO_DE_PRESUPUESTO = '#^api/budget/(\{[A-Za-z_]+\}|\d+)$#';

    /**
     * El presupuesto que se quiere borrar, resuelto del dueño, o la respuesta negativa (misión
     * asistente-truvari-pedidos-fallidos, 13/11/2026, B8).
     *
     * 🔴 EL CASO REAL. «Borrá los presupuestos 25 y 26» → «no tengo una ruta de borrado». Y el 25 que
     * dice el dueño es el N° (`budgets.num`), no el id: en Truvari el N° 25 era el id 28. Por eso:
     *
     *  - `parametros.numero` va SOLO por número y `parametros.id` SOLO por id.
     *  - `parametros.budget` (o el número metido en la ruta) puede ser cualquiera de los dos: si es
     *    el N° de uno y el id de OTRO, se pregunta; nunca se adivina cuál se borra.
     *  - Un confirmado no se borra (ya movió stock, caja o cuenta corriente): el error dice que se
     *    anula, y BudgetController::destroy() también lo frena si cambia entre la tarjeta y el clic.
     *  - La descripción de la tarjeta la arma el sistema: «Borrar el presupuesto N° 25 de <cliente>
     *    ($ total)», que es lo que la persona tiene que ver antes de confirmar.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $de_la_ruta  El {param} literal o el número que vino en la ruta.
     * @param  array  $parametros
     * @return array{id: int, descripcion: string}|array
     */
    protected static function borrado_de_presupuesto(ContextoDeCargaIa $contexto, $de_la_ruta, array $parametros)
    {
        $por_numero = null;
        $por_id = null;
        $cualquiera = null;

        if (isset($parametros['numero']) && is_numeric($parametros['numero'])) {

            $por_numero = (int) $parametros['numero'];

        } elseif (isset($parametros['id']) && is_numeric($parametros['id'])) {

            $por_id = (int) $parametros['id'];

        } elseif (isset($parametros['budget']) && is_numeric($parametros['budget'])) {

            $cualquiera = (int) $parametros['budget'];

        } elseif (ctype_digit((string) $de_la_ruta)) {

            $cualquiera = (int) $de_la_ruta;
        }

        if (is_null($por_numero) && is_null($por_id) && is_null($cualquiera)) {

            return RespuestaDeCargaIa::faltan(['el N° del presupuesto que hay que borrar (va en parametros como {"numero": N})']);
        }

        $base = function () use ($contexto) {
            return Budget::where('user_id', $contexto->owner_id);
        };

        if (!is_null($por_numero)) {

            $presupuesto = $base()->where('num', $por_numero)->first();

        } elseif (!is_null($por_id)) {

            $presupuesto = $base()->where('id', $por_id)->first();

        } else {

            $con_ese_numero = $base()->where('num', $cualquiera)->first();
            $con_ese_id = $base()->where('id', $cualquiera)->first();

            if (!is_null($con_ese_numero) && !is_null($con_ese_id) && (int) $con_ese_numero->id !== (int) $con_ese_id->id) {

                return RespuestaDeCargaIa::error(
                    'El ' . $cualquiera . ' puede ser dos presupuestos distintos: el N° ' . $cualquiera . ' (de ' . self::cliente_del_presupuesto($con_ese_numero)
                    . ') o el que tiene id ' . $cualquiera . ', que es el N° ' . (int) $con_ese_id->num . ' (de ' . self::cliente_del_presupuesto($con_ese_id) . '). '
                    . 'No se borró nada: volvé a llamar con parametros {"numero": N} si es el número que ve la persona, o {"id": N} si es el id que devolvió una consulta.'
                );
            }

            $presupuesto = !is_null($con_ese_numero) ? $con_ese_numero : $con_ese_id;
        }

        if (is_null($presupuesto)) {

            $buscado = !is_null($por_numero) ? $por_numero : (!is_null($por_id) ? $por_id : $cualquiera);

            return RespuestaDeCargaIa::error('No encontré el presupuesto ' . $buscado . ' entre los de este negocio. No se borró nada.');
        }

        if ((int) $presupuesto->budget_status_id === BudgetController::ESTADO_CONFIRMADO) {

            return RespuestaDeCargaIa::error(
                'El presupuesto N° ' . (int) $presupuesto->num . ' está confirmado (ya movió stock, caja o cuenta corriente), así que no se borra: se anula, desde Presupuestos '
                . 'o con proponer_accion_de_pantalla (POST api/budget/{id}/anular). No se borró nada.'
            );
        }

        return [
            'id'          => (int) $presupuesto->id,
            'descripcion' => 'Borrar el presupuesto N° ' . (int) $presupuesto->num . ' de ' . self::cliente_del_presupuesto($presupuesto)
                . ' (' . FormatoIaHelper::monto((float) $presupuesto->total) . ')',
        ];
    }

    /**
     * El nombre del cliente de un presupuesto, o "sin cliente".
     *
     * @param  \App\Models\Budget  $presupuesto
     * @return string
     */
    protected static function cliente_del_presupuesto($presupuesto)
    {
        $nombre = Client::where('id', (int) $presupuesto->client_id)->value('name');

        return is_null($nombre) || trim((string) $nombre) === '' ? 'sin cliente' : trim((string) $nombre);
    }

    /** Lo que se le aclara al modelo junto al contacto del comprador de un pedido (misión asistente-diario-20261128, P2). */
    const NOTA_DEL_COMPRADOR = 'Los datos de contacto de este pedido son los del comprador de la tienda (comprador_del_pedido). Informalos de acá; no los busques en la ficha de clientes, que es otra cosa.';

    /**
     * `DELETE|GET api/order/{order}`, con el {param} literal o con el número metido en la ruta.
     */
    const RUTA_DE_PEDIDO = '#^api/order/(\{[A-Za-z_]+\}|\d+)$#';

    /**
     * El pedido de la tienda que se quiere leer o borrar, resuelto del dueño, o la respuesta negativa (misión
     * asistente-diario-recuperacion-20261127, CA2, A3 del informe de la semana).
     *
     * 🔴 EL CASO REAL (Truvari, msgs 831-836). «Dame el detalle del pedido N° 78» devolvió el pedido N° 77 y
     * «borralo» ejecutó `DELETE api/order/78` anunciando «el pedido N° 77»: el dueño ve el N° (`orders.num`, el
     * que dice el aviso de pedido nuevo) y el asistente pasaba ese número al router como si fuera el id. Es el
     * mismo patrón que el presupuesto (borrado_de_presupuesto(), B8):
     *
     *  - `parametros.numero` va SOLO por el N° que ve la persona y `parametros.id` SOLO por id.
     *  - `parametros.order` (o el número metido en la ruta) puede ser cualquiera de los dos: si es el N° de uno
     *    y el id de OTRO, se pregunta, nombrando los dos; nunca se adivina cuál se toca.
     *  - El N° visible es `num` y, si el pedido no lo tiene, su id (igual que el aviso de pedido nuevo).
     *  - Sólo pedidos del dueño: uno de otro negocio no existe para esta herramienta.
     *  - La descripción la arma el sistema: «el pedido N° 78 (id 79) de <comprador> ($ total)», lo que la persona
     *    tiene que leer antes de confirmar.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $de_la_ruta  El {param} literal o el número que vino en la ruta.
     * @param  array  $parametros
     * @param  string  $cierre  Lo que se aclara al final de un error («No se borró nada.»).
     * @return array{id: int, numero: int, descripcion: string}|array
     */
    protected static function pedido_resuelto(ContextoDeCargaIa $contexto, $de_la_ruta, array $parametros, $cierre)
    {
        // Lo que dijo la persona, según de dónde viene: sólo uno de los tres se usa.
        $por_numero = null;
        $por_id = null;
        $cualquiera = null;

        if (isset($parametros['numero']) && is_numeric($parametros['numero'])) {

            $por_numero = (int) $parametros['numero'];

        } elseif (isset($parametros['id']) && is_numeric($parametros['id'])) {

            $por_id = (int) $parametros['id'];

        } elseif (isset($parametros['order']) && is_numeric($parametros['order'])) {

            $cualquiera = (int) $parametros['order'];

        } elseif (ctype_digit((string) $de_la_ruta)) {

            $cualquiera = (int) $de_la_ruta;
        }

        if (is_null($por_numero) && is_null($por_id) && is_null($cualquiera)) {

            return RespuestaDeCargaIa::faltan(['el N° del pedido de la tienda (va en parametros como {"numero": N}; el id sólo si una consulta te lo devolvió, como {"id": N})']);
        }

        // Los pedidos del dueño: nunca los de otro negocio.
        $del_dueno = function () use ($contexto) {
            return Order::where('user_id', $contexto->owner_id);
        };

        // El pedido cuyo N° VISIBLE es $numero: su `num` o, si no tiene, su id (como el aviso de pedido nuevo).
        $con_numero_visible = function ($numero) use ($del_dueno) {

            $pedido = $del_dueno()->where('num', $numero)->orderBy('id', 'DESC')->first();

            if (is_null($pedido)) {

                $pedido = $del_dueno()->where('id', $numero)->where(function ($sin_num) {
                    $sin_num->whereNull('num')->orWhere('num', 0);
                })->first();
            }

            return $pedido;
        };

        if (!is_null($por_numero)) {

            $pedido = $con_numero_visible($por_numero);

        } elseif (!is_null($por_id)) {

            $pedido = $del_dueno()->where('id', $por_id)->first();

        } else {

            $con_ese_numero = $con_numero_visible($cualquiera);
            $con_ese_id = $del_dueno()->where('id', $cualquiera)->first();

            if (!is_null($con_ese_numero) && !is_null($con_ese_id) && (int) $con_ese_numero->id !== (int) $con_ese_id->id) {

                return RespuestaDeCargaIa::error(
                    'El ' . $cualquiera . ' puede ser dos pedidos distintos: el N° ' . $cualquiera . ' (id ' . (int) $con_ese_numero->id . ', de ' . self::comprador_del_pedido($con_ese_numero)
                    . ') o el que tiene id ' . $cualquiera . ', que es el N° ' . self::numero_visible_del_pedido($con_ese_id) . ' (de ' . self::comprador_del_pedido($con_ese_id) . '). '
                    . $cierre . ' Volvé a llamar con parametros {"numero": N} si es el número que ve la persona, o {"id": N} si es el id que devolvió una consulta.'
                );
            }

            $pedido = !is_null($con_ese_numero) ? $con_ese_numero : $con_ese_id;
        }

        if (is_null($pedido)) {

            $buscado = !is_null($por_numero) ? $por_numero : (!is_null($por_id) ? $por_id : $cualquiera);

            return RespuestaDeCargaIa::error('No encontré el pedido N° ' . $buscado . ' entre los de este negocio. ' . $cierre);
        }

        return [
            'id'          => (int) $pedido->id,
            'numero'      => self::numero_visible_del_pedido($pedido),
            'descripcion' => 'el pedido N° ' . self::numero_visible_del_pedido($pedido) . ' (id ' . (int) $pedido->id . ') de ' . self::comprador_del_pedido($pedido)
                . ' (' . FormatoIaHelper::monto((float) $pedido->total) . ')',
        ];
    }

    /**
     * El N° de un pedido como lo ve el dueño: su `num` o, si no tiene, su id (igual que AvisosDelDuenoIaHelper).
     *
     * @param  \App\Models\Order  $pedido
     * @return int
     */
    protected static function numero_visible_del_pedido($pedido)
    {
        return empty($pedido->num) ? (int) $pedido->id : (int) $pedido->num;
    }

    /**
     * El comprador de un pedido de la tienda (nombre y apellido), o «un comprador» si no se lo conoce.
     *
     * @param  \App\Models\Order  $pedido
     * @return string
     */
    protected static function comprador_del_pedido($pedido)
    {
        $comprador = $pedido->buyer;

        $nombre = is_null($comprador) ? '' : trim(trim((string) $comprador->name) . ' ' . trim((string) $comprador->surname));

        return $nombre === '' ? 'un comprador' : $nombre;
    }

    /**
     * El freno de «pasar a Recibido» una compra que no tiene artículos (misión
     * asistente-diario-recuperacion-20261127, CA3, A4 del informe de la semana).
     *
     * 🔴 EL CASO REAL (Pescamayorista, msgs 373-405). Una compra con escaneo quedó SIN renglones (confirmar un
     * escaneo saltea los renglones sin artículo asociado ni alta) y el asistente le indicó al dueño pasarla a
     * «Recibido»: una compra recibida sin artículos no carga stock y nadie se entera. Acá sólo se frena el
     * PASO a Recibido (la compra todavía no estaba Recibida) de una compra del dueño sin ningún artículo: el
     * resto de las ediciones de una compra no se toca. El estado se busca por NOMBRE, nunca por id.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $parametros_ligados  Los {param} que ligó el router (el id de la compra).
     * @param  array  $cuerpo
     * @return array|null  La respuesta negativa si hay que frenar; null si sigue.
     */
    protected static function compra_vacia_a_recibido(ContextoDeCargaIa $contexto, array $parametros_ligados, array $cuerpo)
    {
        if (!isset($cuerpo['provider_order_status_id']) || !is_numeric($cuerpo['provider_order_status_id'])) {

            return null;
        }

        $id_de_recibido = ProviderOrderStatus::where('name', 'Recibido')->value('id');

        if (is_null($id_de_recibido) || (int) $cuerpo['provider_order_status_id'] !== (int) $id_de_recibido) {

            return null;
        }

        $ligado = reset($parametros_ligados);
        $compra_id = is_object($ligado) ? (int) $ligado->id : (int) $ligado;

        $compra = ProviderOrder::where('user_id', $contexto->owner_id)->where('id', $compra_id)->first();

        // La tenencia ya la miró el router/verificador; una compra que no se encuentra no se frena acá.
        if (is_null($compra) || (int) $compra->provider_order_status_id === (int) $id_de_recibido) {

            return null;
        }

        if ($compra->articles()->count() > 0) {

            return null;
        }

        return RespuestaDeCargaIa::error(
            'La compra N° ' . $compra->num . ' no tiene artículos: pasarla a Recibido no carga stock. No se cambió nada. '
            . 'Primero hay que cargarle los artículos (desde la revisión del escaneo en Compras o con las herramientas de stock).'
        );
    }

    /**
     * El freno de guardar una compra INCOMPLETA por la pantalla (asistente-diario-20261216, T2, S10).
     *
     * 🔴 Ferre Total, conversación 189: el asistente ofreció «activarle la cuenta corriente» a una compra, y la única forma que
     * tiene es `PUT api/provider-order/{id}`, que guarda el FORMULARIO ENTERO: sin `provider_id` deja la compra sin proveedor y
     * sin `articles` corre `sync([])`, que le saca TODOS los artículos. Se frena un PUT sin `provider_id` válido, o sin `articles`
     * (ausente, null, vacío o que no es una lista) o con menos artículos que los que la compra ya tiene (sacar uno se hace desde Compras). Lo mira proponer() y otra vez ejecutar(): una
     * tarjeta vieja no daña. El id se lee de lo que el router LIGÓ, venga como venga escrito.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $parametros_ligados  Los {param} que ligó el router (el id de la compra).
     * @param  array  $cuerpo
     * @return array|null  La respuesta negativa si hay que frenar; null si sigue.
     */
    public static function compra_incompleta(ContextoDeCargaIa $contexto, array $parametros_ligados, array $cuerpo)
    {
        $ligado = reset($parametros_ligados);

        // Una compra que no es del dueño o no existe no se frena acá: lo dicen la tenencia y el router.
        $compra = ProviderOrder::where('user_id', $contexto->owner_id)->where('id', is_object($ligado) ? (int) $ligado->id : (int) $ligado)->first();

        if (is_null($compra)) {

            return null;
        }

        $sin_proveedor = !isset($cuerpo['provider_id']) || !is_numeric($cuerpo['provider_id']) || (int) $cuerpo['provider_id'] <= 0;

        $sin_articulos = $compra->articles()->count() > 0
            && (!isset($cuerpo['articles']) || !is_array($cuerpo['articles']) || !count($cuerpo['articles']));

        // Ronda 2 (H2): con parte de los artículos, `sync` borra el resto (2 → 1). Cada artículo que la compra ya tiene (y cada renglón, si está dos veces) tiene que venir.
        $guardados = DB::table('article_provider_order')->where('provider_order_id', $compra->id)->selectRaw('article_id, COUNT(*) as renglones')->groupBy('article_id')->pluck('renglones', 'article_id')->all();

        $enviados = [];

        foreach (isset($cuerpo['articles']) && is_array($cuerpo['articles']) ? $cuerpo['articles'] : [] as $renglon) {
            $id = is_array($renglon) ? (int) ($renglon['id'] ?? ($renglon['article_id'] ?? 0)) : 0;
            $enviados[$id] = (isset($enviados[$id]) ? $enviados[$id] : 0) + 1;
        }

        $faltan_articulos = false;

        foreach ($guardados as $article_id => $renglones) {
            $faltan_articulos = $faltan_articulos || (isset($enviados[(int) $article_id]) ? $enviados[(int) $article_id] : 0) < (int) $renglones;
        }

        if (!$sin_proveedor && !$sin_articulos && !$faltan_articulos) {

            return null;
        }

        return RespuestaDeCargaIa::error(
            'No cambié nada: esa edición guardaría la compra N° ' . $compra->num . ' incompleta (sin proveedor o sin sus artículos). '
            . 'Se hace desde Compras: abrir la compra, cambiar el dato y Guardar.'
        );
    }

    /**
     * La venta del dueño a la que apunta el primer parámetro ligado del router (id o modelo), o null.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $parametros_ligados  Los {param} que ligó el router.
     * @return \App\Models\Sale|null
     */
    protected static function venta_del_dueno(ContextoDeCargaIa $contexto, array $parametros_ligados)
    {
        $ligado = reset($parametros_ligados);
        $venta_id = is_object($ligado) ? (int) $ligado->id : (int) $ligado;

        return Sale::where('user_id', $contexto->owner_id)->where('id', $venta_id)->first();
    }

    /**
     * Chequeo previo de `PUT api/sale/{sale_id}/client`: si la venta o el cliente no sirven, el error se
     * dice ahora y no queda tarjeta. Sólo lee. Si todo sirve devuelve la descripción de la tarjeta.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $parametros_ligados
     * @param  array  $cuerpo
     * @return array|string|null  Respuesta negativa, la descripción de la tarjeta, o null (no se encontró la venta: lo dice el router al confirmar).
     */
    protected static function cambio_de_cliente_de_venta(ContextoDeCargaIa $contexto, array $parametros_ligados, array $cuerpo)
    {
        $venta = self::venta_del_dueno($contexto, $parametros_ligados);

        if (is_null($venta)) {

            return null;
        }

        $client_id = $cuerpo['client_id'] ?? null;

        $rechazo = CambioDeClienteDeVentaCobradaHelper::motivo($venta, $client_id);

        if (!is_null($rechazo)) {

            return RespuestaDeCargaIa::error($rechazo['body']['message'].' No se cambió nada.');
        }

        $anterior = !is_null($venta->client_id) ? Client::find($venta->client_id) : null;
        $nuevo = Client::find((int) $client_id);

        return 'Cambiar el cliente de la venta N° '.(!is_null($venta->num) ? $venta->num : $venta->id)
            .': de '.(!is_null($anterior) ? $anterior->name : 'sin cliente').' a '.$nuevo->name;
    }

    /**
     * Chequeo previo de `PUT api/sale/{sale}`: si la venta no se puede editar (por ejemplo ya movió una
     * caja), se frena antes de dejar tarjeta. Si el cuerpo trae un `client_id` y ése sí se puede cambiar
     * por el camino acotado, el error le indica ese camino al modelo.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $parametros_ligados
     * @param  array  $cuerpo
     * @return array|null  La respuesta negativa si hay que frenar; null si sigue.
     */
    protected static function venta_que_no_se_puede_editar(ContextoDeCargaIa $contexto, array $parametros_ligados, array $cuerpo)
    {
        $venta = self::venta_del_dueno($contexto, $parametros_ligados);

        if (is_null($venta)) {

            return null;
        }

        $motivo = SaleHelper::motivo_por_el_que_no_se_puede_editar($venta);

        if (is_null($motivo)) {

            return null;
        }

        $mensaje = $motivo;

        if (!empty($cuerpo['client_id']) && (int) $cuerpo['client_id'] !== (int) $venta->client_id) {

            $rechazo = CambioDeClienteDeVentaCobradaHelper::motivo($venta, $cuerpo['client_id']);

            if (is_null($rechazo)) {

                $mensaje .= ' Pero sí se le puede cambiar sólo el cliente: proponé la acción PUT api/sale/{sale_id}/client con client_id '.(int) $cuerpo['client_id'].'.';

            } else {

                $mensaje .= ' Tampoco se le puede cambiar sólo el cliente: '.$rechazo['body']['message'];
            }
        }

        return RespuestaDeCargaIa::error($mensaje.' No se cambió nada.');
    }

    /**
     * Lo común a las dos propuestas: las validaciones, la tarjeta y la respuesta.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje
     * @param  string  $metodo  Ya normalizado.
     * @param  string  $ruta
     * @param  array  $parametros
     * @param  array  $cuerpo
     * @param  string  $descripcion
     * @param  mixed  $reemplaza_a
     * @param  string  $tipo  AiMessageAction::TIPO_ACCION_PANTALLA | TIPO_BORRADO_PANTALLA
     * @param  string|null  $aviso
     * @return array
     */
    protected static function armar_tarjeta(ContextoDeCargaIa $contexto, AiMessage $mensaje, $metodo, $ruta, array $parametros, array $cuerpo, $descripcion, $reemplaza_a, $tipo, $aviso)
    {
        $ruta = trim((string) $ruta);
        $descripcion = trim((string) $descripcion);

        $faltan = [];

        if ($ruta === '') {

            $faltan[] = 'la ruta de la acción, como la devuelve que_acciones_de_pantalla_hay';
        }

        if ($descripcion === '') {

            $faltan[] = 'la descripción en una línea de qué hace esta acción (es lo que la persona lee en la tarjeta)';
        }

        if (count($faltan)) {

            return RespuestaDeCargaIa::faltan($faltan);
        }

        if (is_null($contexto->persona)) {

            return RespuestaDeCargaIa::error(self::MENSAJE_SIN_PERSONA);
        }

        if (!PermisosIaHelper::es_admin($contexto->persona)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('acciones de pantalla'));
        }

        $resuelta = self::resolver_para($contexto, $metodo, $ruta, $parametros, $cuerpo);

        if (RespuestaDeCargaIa::es_negativa($resuelta)) {

            return $resuelta;
        }

        $declaracion = $resuelta['declaracion'];

        $edicion_promo = null;
        if ($declaracion['accion'] === 'PromocionVinotecaController@update') {
            try {
                $id = reset($resuelta['parametros']);
                $promo = EdicionPromo::promo($id, $contexto->owner_id);
                // El asistente conserva solo el delta pedido: nunca completa el formulario
                // con una copia vieja que pueda pisar el precio, la publicación o el stock.
                $cuerpo = EdicionPromo::validar($promo, $cuerpo, $contexto->owner_id, true);
                $edicion_promo = [
                    'referencia' => EdicionPromo::referencia($promo, $cuerpo),
                    'resumen' => EdicionPromo::resumen($promo, $cuerpo),
                ];
                $descripcion = 'Editar promo '.$promo->name.' (ID '.$promo->id.')';
            } catch (ValidationException $e) {
                $errores = $e->errors();
                return RespuestaDeCargaIa::error(reset($errores)[0]);
            }
        }

        // J4 (asistente-diario-20261209): el alta de una promo de vinoteca se valida y se resume antes de dejar la tarjeta.
        $alta_promo = null;
        if ($declaracion['accion'] === AltaPromocionVinotecaIaHelper::ACCION) {

            $validada = AltaPromocionVinotecaIaHelper::validar($contexto->owner_id, $cuerpo);

            if (RespuestaDeCargaIa::es_negativa($validada)) {
                return $validada;
            }

            $alta_promo = ['resumen' => AltaPromocionVinotecaIaHelper::resumen($validada)];
            $descripcion = 'Crear promo '.$validada['nombre'];
        }

        // Pasar a «Recibido» una compra sin artículos no carga stock: se frena antes de dejar tarjeta (A4, CA3).
        if ($declaracion['accion'] === 'ProviderOrderController@update') {

            $compra_vacia = self::compra_vacia_a_recibido($contexto, $resuelta['parametros'], $cuerpo);

            if (RespuestaDeCargaIa::es_negativa($compra_vacia)) {
                return $compra_vacia;
            }

            // T2 (S10): ni una compra con artículos se guarda sin proveedor o sin sus artículos.
            $compra_incompleta = self::compra_incompleta($contexto, $resuelta['parametros'], $cuerpo);

            if (!is_null($compra_incompleta)) {
                return $compra_incompleta;
            }
        }

        // Cambiar sólo el cliente de una venta cobrada, o editarla entera: se explica ANTES de dejar tarjeta
        // (misión venta-cobrada-cambiar-cliente; el caso 66040 fallaba recién al confirmar).
        if ($declaracion['accion'] === 'SaleController@update_client') {

            $cambio_de_cliente = self::cambio_de_cliente_de_venta($contexto, $resuelta['parametros'], $cuerpo);

            if (RespuestaDeCargaIa::es_negativa($cambio_de_cliente)) {
                return $cambio_de_cliente;
            }

            if (is_string($cambio_de_cliente)) {
                $descripcion = $cambio_de_cliente;
            }
        }

        if ($declaracion['accion'] === 'SaleController@update') {

            $edicion_de_venta = self::venta_que_no_se_puede_editar($contexto, $resuelta['parametros'], $cuerpo);

            if (RespuestaDeCargaIa::es_negativa($edicion_de_venta)) {
                return $edicion_de_venta;
            }
        }

        $fiscal = null;
        if ($declaracion['accion'] === 'SaleController@makeAfipTicket') {

            // P11 (V18): la venta por el N° que ve la persona, además del id.
            $por_numero = self::venta_por_numero($contexto, $cuerpo, $parametros);

            if (RespuestaDeCargaIa::es_negativa($por_numero)) {
                return $por_numero;
            }

            $cuerpo = $por_numero;

            try {
                // No se ofrece ninguna configuración antes de comprobar la venta y el negocio.
                FacturaDeVentaHelper::venta($cuerpo['sale_id'] ?? null, $contexto->owner_id, $contexto->persona);
                $faltantes_fiscales = [];
                if (!FacturaDeVentaHelper::es_id($cuerpo['ventas_afip_information_id'] ?? null)) {
                    $faltantes_fiscales[] = 'el emisor y el punto de venta para esta factura (no elijas uno por tu cuenta)';
                }
                if (!FacturaDeVentaHelper::es_id($cuerpo['afip_tipo_comprobante_id'] ?? null)) {
                    $faltantes_fiscales[] = 'el tipo de comprobante que querés emitir';
                }
                if ($faltantes_fiscales) {
                    $emisores = FacturaDeVentaHelper::opciones_emisor($contexto->owner_id);
                    if (!$emisores) {
                        return RespuestaDeCargaIa::error('No hay un emisor con configuración fiscal completa en este negocio. Revisá sus datos de facturación antes de pedir la factura.');
                    }
                    return RespuestaDeCargaIa::faltan($faltantes_fiscales, [
                        'ventas_afip_information_id' => $emisores,
                        'afip_tipo_comprobante_id' => FacturaDeVentaHelper::opciones_tipo(),
                    ]);
                }
                $fiscal = FacturaDeVentaHelper::preparar(FacturaDeVentaHelper::datos_del_cuerpo($cuerpo), $contexto->owner_id, $contexto->persona);
                $cuerpo['afip_fecha_emision'] = $fiscal['data']['afip_fecha_emision'];
                $descripcion = 'Emitir '.$fiscal['tipo']->name.' de la venta N° '.($fiscal['venta']->num ?? $fiscal['venta']->id);
            } catch (ValidationException $e) {
                $errores = $e->errors();
                return RespuestaDeCargaIa::error($errores['facturacion'][0] ?? $e->getMessage());
            }
        }

        /*
         * 🔴 La tarjeta guarda la ruta RESUELTA (con sus {param}) y los valores que el router LIGÓ,
         * no lo que escribió el modelo. Antes guardaba la ruta del catálogo con los `parametros`
         * del modelo: una propuesta con el id metido en la ruta (`api/abrir-caja/12`) quedaba con
         * `{caja_id}` y sin valor —no se podía ejecutar y su renglón mostraba `{caja_id}` literal—,
         * y una con otro nombre de {param} guardaba un nombre que la ruta no tiene.
         */
        $parametros_ligados = Ejecutor::parametros_para_guardar($resuelta['parametros']);

        $uri_concreta = Catalogo::uri_concreta($declaracion['ruta'], $parametros_ligados);

        $accion_legible = $metodo.' '.$uri_concreta;

        /*
         * 🔴 Lo que SIEMPRE se confirma (Catalogo::SIEMPRE_CONFIRMAN, hoy todo lo de AFIP): la
         * respuesta lleva `requiere_confirmacion`, que es lo que quizas_auto_confirmar() respeta
         * antes de mirar el modo del dueño, y la tarjeta lo dice en su aviso. Así una factura no
         * sale sola ni con la confianza en "directo", sin que HerramientasDeCarga sepa de AFIP.
         */
        $extra = [];

        if (!empty($declaracion['siempre_confirma'])) {

            $texto_confirmacion = 'Esta acción siempre se confirma, también con la confianza en "directo": '.$declaracion['motivo_confirmacion'].'.';

            $aviso = is_null($aviso) ? $texto_confirmacion : $aviso.' '.$texto_confirmacion;

            $extra['requiere_confirmacion'] = true;
            $extra['motivo_confirmacion'] = $texto_confirmacion;
        }

        if (!is_null($aviso)) {

            $extra['aviso'] = $aviso;
        }

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            $tipo,
            'pantalla:'.md5($metodo.'|'.$uri_concreta.'|'.json_encode($cuerpo)),
            array_merge([
                'metodo'     => $metodo,
                'ruta'       => $declaracion['ruta'],
                'parametros' => $parametros_ligados,
                'cuerpo'     => $cuerpo,
            ], $fiscal ? ['firma_fiscal_ia' => $fiscal['huella']] : [],
                $edicion_promo ? ['referencia_edicion_promo' => $edicion_promo['referencia']] : []),
            [
                'titulo'    => mb_substr($descripcion, 0, self::LARGO_TITULO),
                'renglones' => $fiscal ? $fiscal['resumen'] : ($edicion_promo ? $edicion_promo['resumen'] : ($alta_promo ? $alta_promo['resumen'] : self::renglones($accion_legible, $cuerpo))),
                'aviso'     => $aviso,
            ],
            $reemplaza_a
        );

        $resumen = $descripcion.' ('.$accion_legible.')';
        if ($edicion_promo) {
            $extra['cambios'] = $edicion_promo['resumen'];
            foreach (array_slice($edicion_promo['resumen'], 1) as $renglon) {
                $resumen .= '. '.$renglon['etiqueta'].': '.$renglon['valor'];
            }
        }
        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen, $extra);
    }

    // -------------------------------------------------------------------------------------------
    // Validaciones compartidas
    // -------------------------------------------------------------------------------------------

    /**
     * La acción pedida, RESUELTA por el router (EjecutorAccionDePantallaIaHelper::resolver(): la
     * ruta, la fila del catálogo y los valores ligados), o la respuesta negativa si no se puede
     * pedir: le faltan {param}, ninguna ruta del catálogo la atiende (con el motivo si está
     * excluida), exige una extensión que el dueño no tiene, o toca un registro de otro dueño.
     *
     * La extensión y la tenencia se chequean acá, al proponer, y también en el ejecutor al
     * confirmar: el error tiene que salir en el acto para que el modelo lo cuente, no recién cuando
     * la persona toca Confirmar.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $metodo  Ya normalizado.
     * @param  string  $ruta
     * @param  array  $parametros
     * @param  array  $cuerpo  El cuerpo (o la query, si es GET): sus ids también se verifican.
     * @return array  Lo de resolver() ({ruta, request, declaracion, parametros, uri}), o
     *                RespuestaDeCargaIa::faltan() / ::error().
     */
    protected static function resolver_para(ContextoDeCargaIa $contexto, $metodo, $ruta, array $parametros, array $cuerpo)
    {
        $faltan = Catalogo::parametros_que_faltan(Catalogo::normalizar_ruta($ruta), $parametros);

        if (count($faltan)) {

            return RespuestaDeCargaIa::faltan(array_map(function ($nombre) {
                return 'el valor de {'.$nombre.'} de la ruta (va en parametros)';
            }, $faltan));
        }

        $resuelta = Ejecutor::resolver($metodo, $ruta, $parametros, $cuerpo);

        if (is_null($resuelta)) {

            $motivo = Catalogo::motivo_de_exclusion($metodo, $ruta);

            if (is_null($motivo)) {

                $motivo = Catalogo::motivo_de_exclusion($metodo, Catalogo::uri_concreta($ruta, $parametros));
            }

            if (!is_null($motivo)) {

                return RespuestaDeCargaIa::error(Ejecutor::MENSAJE_NO_DISPONIBLE.' Motivo: '.$motivo.'.');
            }

            return RespuestaDeCargaIa::error(Ejecutor::MENSAJE_NO_DISPONIBLE.' No hay ninguna ruta '.$metodo.' '.Catalogo::normalizar_ruta($ruta).' en el sistema (o existe con otro método): buscala con que_acciones_de_pantalla_hay y pasá la ruta tal cual.');
        }

        // La extensión de la ruta RESUELTA, no la de la que escribió el modelo.
        $declaracion = $resuelta['declaracion'];

        if (!is_null($declaracion['extension']) && !PermisosIaHelper::tiene_extencion($contexto->owner, $declaracion['extension'])) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_extencion(str_replace('_', ' ', $declaracion['extension'])));
        }

        /*
         * La tenencia de los ids que el router LIGÓ y de los del cuerpo, también al proponer: un id
         * ajeno o inexistente se rechaza en el acto y no deja tarjeta. El ejecutor la vuelve a
         * mirar al confirmar.
         */
        try {

            if ($declaracion['accion'] === 'PromocionVinotecaController@update') {
                $promo = EdicionPromo::promo(reset($resuelta['parametros']), $contexto->owner_id);
                EdicionPromo::validar($promo, $cuerpo, $contexto->owner_id, true);
            }
            Ejecutor::verificar_tenencia_de_la_llamada($contexto, $resuelta, $parametros, $cuerpo);

        } catch (ValidationException $e) {
            $errores = $e->errors();
            return RespuestaDeCargaIa::error(reset($errores)[0]);
        } catch (AccionIaException $e) {

            return RespuestaDeCargaIa::error($e->getMessage());
        }

        return $resuelta;
    }

    /**
     * Deshace todo lo que se escribió desde que consultar() abrió su transacción, aunque el
     * controller haya dejado transacciones propias abiertas: se vuelve exactamente al nivel de
     * antes (en un test, el savepoint del test; en el job, el ROLLBACK de verdad). DB::rollBack()
     * sin nivel volvería uno solo, y una transacción que el controller dejó abierta dejaría a la
     * nuestra abierta también, con todo lo que siga en el job adentro y sin commit.
     *
     * @param  int  $nivel  DB::transactionLevel() de antes de abrirla.
     * @return void
     */
    protected static function deshacer_lo_escrito($nivel)
    {
        try {

            if (DB::transactionLevel() > (int) $nivel) {

                DB::rollBack((int) $nivel);

                return;
            }

            // Un controller que hace commit de más cierra también la transacción de la consulta:
            // ahí ya no hay qué deshacer, y queda escrito en el log para encontrarlo.
            Log::warning('PropuestaAccionDePantallaIaHelper: una consulta cerró su propia transacción; lo que haya escrito quedó', [
                'nivel' => $nivel,
            ]);

        } catch (\Throwable $e) {

            Log::error('PropuestaAccionDePantallaIaHelper: no se pudo deshacer lo que escribió una consulta -- '.$e->getMessage());
        }
    }

    // -------------------------------------------------------------------------------------------
    // Presentación
    // -------------------------------------------------------------------------------------------

    /**
     * Los renglones de la tarjeta: la acción ("PUT api/caja/12/cerrar") y hasta
     * MAX_RENGLONES_DEL_CUERPO claves del cuerpo con su valor.
     *
     * @param  string  $accion_legible
     * @param  array  $cuerpo
     * @return array<int, array{etiqueta: string, valor: string}>
     */
    protected static function renglones($accion_legible, array $cuerpo): array
    {
        $renglones = [['etiqueta' => 'Acción', 'valor' => $accion_legible]];

        $mostrados = 0;

        foreach ($cuerpo as $clave => $valor) {

            if ($mostrados >= self::MAX_RENGLONES_DEL_CUERPO) {

                $renglones[] = ['etiqueta' => '…', 'valor' => 'y '.(count($cuerpo) - $mostrados).' claves más'];

                break;
            }

            $renglones[] = ['etiqueta' => (string) $clave, 'valor' => self::valor_legible($valor)];

            $mostrados++;
        }

        return $renglones;
    }

    /**
     * Un valor del cuerpo como texto corto: los escalares tal cual (sí/no para los booleanos), los
     * arrays y objetos como JSON recortado.
     *
     * @param  mixed  $valor
     * @return string
     */
    protected static function valor_legible($valor): string
    {
        if (is_null($valor)) {

            return '(vacío)';
        }

        if (is_bool($valor)) {

            return $valor ? 'sí' : 'no';
        }

        $texto = is_scalar($valor) ? (string) $valor : (string) json_encode($valor, JSON_UNESCAPED_UNICODE);

        if (mb_strlen($texto) > self::LARGO_VALOR) {

            return mb_substr($texto, 0, self::LARGO_VALOR - 1).'…';
        }

        return $texto;
    }

    /**
     * La query string pegada a una ruta ("api/x?desde=2026-01-01"), como array; [] si no trae.
     *
     * @param  string  $ruta
     * @return array
     */
    protected static function query_de($ruta): array
    {
        // El `?` de un {param?} opcional va seguido de `}` y no es una query string.
        if (!preg_match('/\?(?!\})(.*)$/', (string) $ruta, $m)) {

            return [];
        }

        $query = [];

        parse_str($m[1], $query);

        return is_array($query) ? $query : [];
    }

    // -------------------------------------------------------------------------------------------
    // Autenticación
    // -------------------------------------------------------------------------------------------

    /**
     * Corre la llamada con la persona autenticada y deja la autenticación como estaba.
     *
     * Es una copia de ConfirmacionPorTextoIaHelper::autenticado_como(), que ahí es privado, y está
     * acá por el mismo motivo que allá: consultar_por_pantalla corre adentro de
     * ResponderMensajeChatIaJob, sin request y sin sesión, y los controllers de pantalla leen la
     * persona de Auth (`$this->userId()`, UserHelper::user()). Sin esto, `Auth::id()` en el job es
     * null y el ejecutor corta con MENSAJE_SIN_AUTENTICAR.
     *
     * El `finally` es la parte que importa: si la llamada lanza, el worker sigue vivo y atiende el
     * próximo job — con el usuario de este dueño todavía puesto, si no se lo saca. En un worker
     * compartido eso es el peor error posible: una consulta del próximo cliente firmada por la
     * persona equivocada.
     *
     * @param  \App\Models\User  $persona
     * @param  callable  $accion
     * @return mixed
     */
    protected static function autenticado_como($persona, $accion)
    {
        $previo = null;

        try {

            $previo = Auth::user();

        } catch (\Throwable $e) {

            /* Sin sesión de la que leer (el caso normal en un worker): no había nadie. */
            Log::info('PropuestaAccionDePantallaIaHelper: no se pudo leer el usuario previo -- '.$e->getMessage());
        }

        Auth::setUser($persona);

        try {

            return call_user_func($accion);

        } finally {

            if (is_null($previo)) {

                Auth::forgetGuards();

            } else {

                Auth::setUser($previo);
            }
        }
    }
}
