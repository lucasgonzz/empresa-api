<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\BudgetController;
use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Models\Address;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * El presupuesto que propone el asistente (misión asistente-capacidades-y-hilos, 22/9/2026): el
 * mensaje #56 del 22/9 en demo3, *"no puedo armar presupuestos desde acá: no está entre las cargas
 * que puedo proponerte"*.
 *
 * 🔴 SE CREA POR `BudgetController::store()` CON EL MISMO PAYLOAD QUE ARMA
 * `mixins/vender_presupuestos.js::crear()`, que es el toggle "guardar como presupuesto" de VENDER.
 * Nada de `Budget::create` a mano: el alta tiene correlativo, lista de precios obligatoria,
 * renglones con su costo congelado, descuentos y la validación del total, y una segunda forma de
 * crearlo es una segunda verdad que envejece por su lado.
 *
 * 🔴 UN PRESUPUESTO ES EL HERMANO DE UNA VENTA HASTA EL MOMENTO DE COBRAR, así que los renglones,
 * el cliente, la lista de precios, el descuento y la sucursal se resuelven con los MISMOS métodos
 * de `PropuestaVentaIaHelper` (que por eso son públicos). Lo que no tiene es cobro: no hay método
 * de pago, no hay caja y no hay cuenta corriente.
 *
 * 🔴 Y NO TOCA NADA: `BudgetHelper::checkStatus()` solo crea la venta si el estado es "Confirmado",
 * y el alta nace con `budget_status_id = 1` (sin confirmar), igual que la pantalla. Stock, caja y
 * cuenta corriente se mueven recién en `POST api/budget/{id}/confirmar`, que el asistente NO llama.
 * Por eso la tarjeta entra en AUTO_CONFIRMABLES_DIRECTO: un presupuesto de más se borra.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * 🔴 LA TRAMPA DEL TOTAL, QUE ES UN 500 EN PRODUCCIÓN SI SE IGNORA
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * `BudgetController::store()` compara `(int) BudgetHelper::getTotal($model)` contra
 * `(int) $model->total` y, si difieren en más de 3, lanza una Exception: rollback y **500**. O sea
 * que el `total` del payload no es informativo, es una ASERCIÓN sobre los renglones. `getTotal()`
 * suma `pivot.price * pivot.amount` (menos el `bonus` de la línea), le aplica los descuentos del
 * presupuesto y le suma los recargos, así que el total que mandamos tiene que salir de la misma
 * cuenta — que es exactamente la que hace `PropuestaVentaIaHelper::totales()` para la venta
 * (`vender_set_total.js`). Se calcula con ella y no con una cuenta propia.
 *
 * ⚠️ Y por eso tampoco se mandan servicios, promociones de vinoteca ni combos: son cuatro buckets
 * que `getTotal()` suma y que el asistente no arma. Un bucket que entrara en el `total` y no en la
 * cuenta (o al revés) es el mismo 500.
 *
 * PHP 7.4: sin enum, sin match, sin operador nullsafe.
 */
class PropuestaPresupuestoIaHelper
{
    /**
     * Permiso para presupuestar: la ruta `/presupuestos` de la SPA pide `can: 'budget.index'`, pero
     * lo que este helper hace es el ALTA, y el botón "Nuevo" de una vista se dibuja con
     * `can(model_name + '.store')` (common-vue/components/view/header/Index.vue:262). Mismo origen
     * que `expense.store` de los gastos y `sale.store` de las ventas.
     */
    const PERMISO = 'budget.store';

    /**
     * La extensión que enciende el módulo: la ruta de la SPA pide
     * `if_has_extencion: ['budgets', 'comerciocity_interno']` y el toggle de VENDER se dibuja con
     * `hasExtencion('budgets') && client`.
     *
     * 🔴 EL BACKEND NO LA CHEQUEA EN NINGÚN LADO: `BudgetController::store()` no llama a
     * `hasExtencion('budgets')` (el único gate de extensión del controller es el de `duplicate()`,
     * y es por otro slug). El gate vive solo en la SPA, así que si el asistente no lo espeja, una
     * cuenta sin el módulo tendría presupuestos que no puede ver en ninguna pantalla.
     */
    const EXTENSION = 'budgets';

    /**
     * Estado "sin confirmar" (`budget_statuses`). Es el que manda la pantalla
     * (`vender_presupuestos.js:249`: *"Id 1 es el estado sin confirmar"*) y es lo que hace que
     * `BudgetHelper::checkStatus()` NO cree la venta.
     */
    const ESTADO_SIN_CONFIRMAR = 1;

    /** Ruta de la SPA donde ver el presupuesto (`src/router/routes.js`: `name: 'budget'`). */
    const RUTA_PRESUPUESTOS = 'budget';

    /**
     * Herramienta proponer_presupuesto.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  items*, cliente*, lista_de_precios, descuento_porcentaje,
     *                        observaciones, sucursal, reemplaza_a, presupuesto_origen (K8: el N° del presupuesto que se rehace)
     * @return array
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input): array
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('presupuestos'));
        }

        if (!PermisosIaHelper::tiene_extencion($contexto->owner, self::EXTENSION)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_extencion('Presupuestos'));
        }

        if (is_null($contexto->owner)) {

            return RespuestaDeCargaIa::error('No pude resolver el dueño de la cuenta. Probá de nuevo en unos segundos.');
        }

        /*
         * K8 (asistente-diario-20261211): rehacer un presupuesto vencido o viejo desde otro. Sus renglones se copian por id (sin volver a
         * buscar ni pedir nombres que ya estaban) y se fusionan con lo que se agrega o cambia; el cliente, si no vino, es el del viejo.
         */
        $origen = self::origen_del_presupuesto($contexto, $input);

        if (RespuestaDeCargaIa::es_negativa($origen)) {

            return $origen;
        }

        if (!is_null($origen)) {

            $input['items'] = $origen['items'];

            if (EntradaDeCargaIa::vacio(EntradaDeCargaIa::valor($input, 'cliente')) && $origen['client_id'] > 0) {

                $input['cliente'] = $origen['client_id'];
            }
        }

        /** Lo que falta para armar el presupuesto, para preguntarlo todo en un solo mensaje. */
        $faltan = [];

        /** Las opciones que acompañan a lo que falta. */
        $opciones = [];

        /*
         * 🔴 EL CLIENTE ES OBLIGATORIO, y no es una decisión nuestra: el toggle "guardar como
         * presupuesto" de VENDER solo se dibuja con un cliente elegido, `crear()` manda
         * `this.client.id` sin guarda, y `store()` resuelve la lista de precios desde ese cliente —
         * sin él, una cuenta con lista obligatoria se come un 422. Un presupuesto es para alguien.
         */
        $cliente = PropuestaVentaIaHelper::resolver_cliente($contexto, EntradaDeCargaIa::valor($input, 'cliente'));

        /*
         * «A nombre de <sucursal>» (misión asistente-diario-20261207, H12, San Cayetano): «Pje Carmen Frías» es una SUCURSAL, no un
         * cliente, y el «No encontré ningún cliente…» no le explicaba nada a la persona. Si el cliente no se resolvió, el texto
         * es la calle de UNA sucursal del dueño y el input no trae `sucursal`, se pide el cliente diciendo que se tomó como sucursal.
         * Si hay un cliente que se llama así, resolver_cliente() lo devolvió y esto no corre.
         */
        // Sólo cuando NINGÚN cliente coincide: ni la ambigüedad de varios clientes ni la lista de parecidos (traen `faltan`).
        $ningun_cliente = is_null($cliente) || (RespuestaDeCargaIa::es_negativa($cliente) && empty($cliente['faltan']));

        if ($ningun_cliente) {

            $a_nombre_de_una_sucursal = self::respuesta_si_es_una_sucursal($contexto, EntradaDeCargaIa::valor($input, 'cliente'), EntradaDeCargaIa::texto($input, 'sucursal'));

            if (!is_null($a_nombre_de_una_sucursal)) {

                return $a_nombre_de_una_sucursal;
            }
        }

        if (RespuestaDeCargaIa::es_negativa($cliente)) {

            return $cliente;
        }

        if (is_null($cliente)) {

            return RespuestaDeCargaIa::faltan(['para qué cliente es el presupuesto']);
        }

        $lista = PropuestaVentaIaHelper::resolver_lista_de_precios($contexto, $cliente, EntradaDeCargaIa::texto($input, 'lista_de_precios'));

        if (RespuestaDeCargaIa::es_negativa($lista)) {

            return $lista;
        }

        $items = EntradaDeCargaIa::valor($input, 'items');

        /*
         * Misión asistente-diario-20261119 (rama B, A6): «poné lo que interpretes y yo después lo reviso». Con
         * `con_lo_que_encuentres`, cada renglón se resuelve por separado: el ambiguo va con su mejor coincidencia y
         * el que no se encuentra queda afuera y se lista aparte. Ver interpretar_items().
         */
        $interpretacion = null;

        if (self::pide_lo_que_encuentres($input)) {

            $interpretacion = self::interpretar_items($contexto, $items, $lista);

            if (RespuestaDeCargaIa::es_negativa($interpretacion)) {

                return $interpretacion;
            }

            $items = $interpretacion['items'];
        }

        /*
         * 🔴 Misión asistente-diario-20261215 (U4, R3; San Cayetano, conv 110): con DOS o más renglones, uno sin resolver deja de cortar todo en el
         * primero. Se lee la lista entera y la respuesta dice, renglón por renglón, qué se entendió (`lectura`): seguro, dudoso (varios candidatos) o
         * no encontrado. Con `solo_lo_seguro` se arma la tarjeta con lo seguro y el resto queda afuera, listado; con `marca` los renglones sin id se
         * resuelven dentro de esa marca. Con un solo renglón, con `con_lo_que_encuentres` o rehaciendo un presupuesto, nada cambia.
         */
        $sin_incluir = [];

        if (is_null($interpretacion) && is_null($origen) && is_array($items) && count($items) >= 2) {

            $leida = self::leer_los_renglones($contexto, $items, $lista, EntradaDeCargaIa::texto($input, 'marca'));

            $solo_lo_seguro = self::pide_solo_lo_seguro($input);

            if ($leida['hay_sin_resolver'] && (!$solo_lo_seguro || !count($leida['items_seguros']))) {

                return self::respuesta_de_la_lectura($leida);
            }

            if ($leida['hay_sin_resolver']) {

                $sin_incluir = $leida['sin_incluir'];
                $items = $leida['items_seguros'];

            } elseif ($leida['uso_marca']) {

                // Todo se resolvió con la marca: se sigue por id (el nombre solo habría dado otro artículo).
                $items = $leida['items_seguros'];
            }
        }

        /* Sin cobro no hay descuento de método de pago: el tercer argumento va en null a propósito. */
        $renglones = PropuestaVentaIaHelper::resolver_renglones($contexto, $items, $lista, null, $faltan, $opciones);

        if (RespuestaDeCargaIa::es_negativa($renglones)) {

            return $renglones;
        }

        $descuento = PropuestaVentaIaHelper::resolver_descuento($contexto, $cliente, EntradaDeCargaIa::valor($input, 'descuento_porcentaje'));

        if (RespuestaDeCargaIa::es_negativa($descuento)) {

            return $descuento;
        }

        $sucursal = PropuestaVentaIaHelper::resolver_sucursal($contexto, EntradaDeCargaIa::texto($input, 'sucursal'), $faltan, $opciones);

        if (RespuestaDeCargaIa::es_negativa($sucursal)) {

            return $sucursal;
        }

        $observaciones = EntradaDeCargaIa::texto($input, 'observaciones');

        if (count($faltan)) {

            return self::con_lo_ya_resuelto(RespuestaDeCargaIa::faltan($faltan, $opciones), $contexto, $items, $lista);
        }

        // Revisión 1 (ronda 2): no se arma un segundo presupuesto con los mismos renglones de uno ya creado con solo_lo_seguro (salvo reemplaza_a explícito).
        $duplicado = self::aviso_si_repite_uno_de_lo_seguro($contexto, $cliente, $renglones, EntradaDeCargaIa::valor($input, 'reemplaza_a'), $origen);

        if (!is_null($duplicado)) {

            return $duplicado;
        }

        $totales = PropuestaVentaIaHelper::totales($renglones, $descuento);

        $payload = self::payload($renglones, $cliente, $lista, $descuento, $sucursal, $observaciones, $totales);

        $presentacion = self::presentacion($renglones, $cliente, $lista, $descuento, $sucursal, $observaciones, $totales);

        $anterior = self::presupuesto_anterior($contexto, $cliente);

        $extra = [];

        // Revisión 1 (ronda 2): el detalle de la tarjeta dice, en TODOS los modos, qué renglones quedaron afuera y por qué.
        if (count($sin_incluir)) {

            $afuera = [];

            foreach ($sin_incluir as $fuera) {

                $afuera[] = $fuera['pedido'] . ' (' . $fuera['motivo'] . ')';
            }

            $presentacion['aviso'] = trim((string) $presentacion['aviso'] . ' Quedaron afuera ' . count($sin_incluir) . ' renglones que no estaban seguros: ' . implode('; ', $afuera) . '.');
        }

        // K8: la tarjeta dice de dónde salieron los renglones (y que los precios son los de hoy).
        if (!is_null($origen)) {

            $presentacion['aviso'] = trim((string) $presentacion['aviso'] . ' ' . $origen['aviso']);
        }

        if (!is_null($interpretacion)) {

            $presentacion = self::con_lo_interpretado($presentacion, $interpretacion);
            $extra = array_merge($extra, self::extra_de_lo_interpretado($interpretacion));
        }

        if (!is_null($anterior)) {

            $aviso = 'Este es un presupuesto NUEVO: el N° ' . $anterior['numero'] . ' sigue existiendo. Si querías corregirlo, después podés borrar el anterior.';

            $presentacion['aviso'] = trim((string) $presentacion['aviso'] . ' ' . $aviso);

            $extra['presupuesto_anterior'] = [
                'numero'         => $anterior['numero'],
                'presupuesto_id' => $anterior['presupuesto_id'],
                'nota'           => 'Esta tarjeta crea un presupuesto NUEVO, con otro número: el N° ' . $anterior['numero'] . ' para este cliente sigue existiendo. '
                    . 'No digas que lo corregiste. Si la persona quería cambiar el anterior, ofrecé borrarlo con proponer_borrado_por_pantalla '
                    . '(ruta api/budget/{budget}, parametros {"numero": ' . $anterior['numero'] . '}).',
            ];
        }

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_PRESUPUESTO,
            self::clave($renglones, $cliente),
            ['payload' => $payload] + (count($sin_incluir) ? ['por_solo_lo_seguro' => true] : []),
            $presentacion,
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        $resumen = 'Presupuesto para ' . $cliente->name . ' · ' . count($renglones)
            . (count($renglones) === 1 ? ' artículo' : ' artículos')
            . ' · ' . FormatoIaHelper::monto($totales['total']);

        // P7 (asistente-diario-20261214): el precio unitario y el subtotal de cada renglón, ya formateados, para que el modelo los copie.
        // U4 de asistente-diario-20261215: lo que la persona pidió y NO entró a la tarjeta (con `solo_lo_seguro`), para que lo cuente.
        if (count($sin_incluir)) {

            $extra['sin_incluir'] = $sin_incluir;
            $extra['nota_sin_incluir'] = 'La tarjeta lleva sólo los renglones seguros. Contale a la persona cuáles quedaron afuera (sin_incluir) y por qué (cada uno trae su motivo), con sus candidatos, y preguntale por ésos. '
                . 'Lo que aclare se SUMA al mismo presupuesto con proponer_cambios_en_presupuesto (por su N°, agregando esos renglones): no armes otro presupuesto con proponer_presupuesto.';
        }

        $extra['renglones'] = PropuestaVentaIaHelper::renglones_para_la_ia($renglones);
        $extra['nota_de_importes'] = PropuestaVentaIaHelper::NOTA_DE_IMPORTES;

        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen, $extra);
    }

    /**
     * Los renglones del presupuesto que se rehace (K8, asistente-diario-20261211), fusionados con lo que el pedido agrega o cambia.
     *
     * 🔴 EL CASO REAL (San Blas, conversación 56, mensajes 542-544): rehacer un presupuesto vencido con artículos de más. El asistente volvió a
     * buscar cada artículo por nombre y pidió nombres que ya estaban: leer los renglones viejos exigía varias vueltas de `consultar_datos`.
     * Con `presupuesto_origen` (el N° del presupuesto) los renglones se copian por id con su cantidad; los precios son los de HOY (es el sentido de
     * rehacer uno vencido). En `items` el pedido manda sólo lo que se agrega o cambia: el mismo artículo (por id o por el nombre que tenía) se
     * queda con la cantidad del pedido, y lo nuevo va al final. Los artículos borrados del viejo no se copian y la tarjeta lo dice.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $input  El input de proponer_presupuesto.
     * @return array|null  null si no se pidió rehacer ninguno; la respuesta negativa si no existe;
     *                     o `{items, client_id, aviso}` con los renglones ya fusionados.
     */
    protected static function origen_del_presupuesto(ContextoDeCargaIa $contexto, array $input)
    {
        $numero = EntradaDeCargaIa::valor($input, 'presupuesto_origen');

        if (EntradaDeCargaIa::vacio($numero)) {

            return null;
        }

        $budget = is_numeric($numero)
            ? Budget::where('user_id', $contexto->owner_id)->where('num', (int) $numero)->with('articles')->first()
            : null;

        if (is_null($budget)) {

            return RespuestaDeCargaIa::error('No encontré el presupuesto N° ' . trim((string) $numero) . '. Decime el número tal cual figura en Presupuestos.');
        }

        /** Los renglones del viejo, en orden, con el nombre que tenían (para reconocer el mismo artículo dicho por nombre). */
        $renglones = [];

        /** Cuántos artículos del viejo ya no existen (borrados): no se copian. */
        $omitidos = 0;

        foreach ($budget->articles as $article) {

            if (!is_null($article->deleted_at)) {

                $omitidos++;

                continue;
            }

            $renglones[] = [
                'articulo_id' => (int) $article->id,
                'cantidad'    => (float) $article->pivot->amount,
                'nombre'      => ConsultasSistemaIaHelper::normalize_text((string) $article->name),
            ];
        }

        $del_pedido = EntradaDeCargaIa::valor($input, 'items');
        $del_pedido = is_array($del_pedido) ? array_values($del_pedido) : [];

        /** Los renglones nuevos o cambiados que no son de ningún artículo del viejo, al final. */
        $nuevos = [];

        foreach ($del_pedido as $item) {

            if (!is_array($item)) {

                continue;
            }

            $item_id = isset($item['articulo_id']) && is_numeric($item['articulo_id']) ? (int) $item['articulo_id'] : 0;
            $item_nombre = isset($item['articulo']) ? ConsultasSistemaIaHelper::normalize_text((string) $item['articulo']) : '';

            $indice_del_viejo = null;

            foreach ($renglones as $indice => $renglon) {

                if (($item_id > 0 && $renglon['articulo_id'] === $item_id) || ($item_id === 0 && $item_nombre !== '' && $renglon['nombre'] === $item_nombre)) {

                    $indice_del_viejo = $indice;

                    break;
                }
            }

            if (is_null($indice_del_viejo)) {

                $nuevos[] = $item;

                continue;
            }

            // El mismo artículo: gana lo que pidió ahora (la cantidad y, si vino, el precio dictado).
            $renglones[$indice_del_viejo]['cantidad'] = isset($item['cantidad']) && is_numeric($item['cantidad']) ? (float) $item['cantidad'] : $renglones[$indice_del_viejo]['cantidad'];

            if (isset($item['precio_unitario'])) {

                $renglones[$indice_del_viejo]['precio_unitario'] = $item['precio_unitario'];
            }
        }

        $items = [];

        foreach ($renglones as $renglon) {

            $item = ['articulo_id' => $renglon['articulo_id'], 'cantidad' => $renglon['cantidad']];

            if (isset($renglon['precio_unitario'])) {

                $item['precio_unitario'] = $renglon['precio_unitario'];
            }

            $items[] = $item;
        }

        foreach ($nuevos as $nuevo) {

            $items[] = $nuevo;
        }

        /*
         * Los renglones que no se copiaron se cuentan contra el PIVOTE y no contra la relación: un artículo borrado del todo (la fila ya no está en
         * `articles`) desaparece de `$budget->articles` y no sumaría a `$omitidos`.
         */
        $en_el_pivote = (int) DB::table('article_budget')->where('budget_id', (int) $budget->id)->count();
        $omitidos = max($omitidos, $en_el_pivote - count($renglones));

        $aviso = 'Copiado del presupuesto N° ' . (int) $budget->num . ' con precios de hoy.';

        if ($omitidos > 0) {

            $aviso .= ' No se copiaron ' . $omitidos . ($omitidos === 1 ? ' artículo que ya no existe.' : ' artículos que ya no existen.');
        }

        return ['items' => $items, 'client_id' => (int) $budget->client_id, 'aviso' => $aviso];
    }

    /**
     * Si lo que vino como «cliente» es en realidad la calle de UNA sucursal del dueño, la respuesta `faltan` que pide el cliente
     * de verdad y deja la sucursal ya resuelta en `opciones` (el modelo vuelve a llamar con sucursal y cliente).
     *
     * Coincide si el texto, normalizado (sin tildes ni mayúsculas), es igual o está contenido en la calle de una sucursal, y sólo si
     * es UNA. No elige «Consumidor Final» solo: eso lo decide el dueño. Con `sucursal` en el input no se intercepta (la persona ya
     * dijo cuál es la sucursal y el cliente simplemente no existe).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $texto_del_cliente  Lo que mandó el modelo en `cliente`.
     * @param  string  $sucursal_del_input  El `sucursal` del input, si vino.
     * @return array|null  La respuesta `faltan`, o null si no es una sucursal.
     */
    protected static function respuesta_si_es_una_sucursal(ContextoDeCargaIa $contexto, $texto_del_cliente, $sucursal_del_input): ?array
    {
        if (trim((string) $sucursal_del_input) !== '' || !is_scalar($texto_del_cliente)) {

            return null;
        }

        $buscado = ConsultasSistemaIaHelper::normalize_text(trim((string) $texto_del_cliente));

        if ($buscado === '') {

            return null;
        }

        $buscado_en_palabras = ' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $buscado)) . ' ';

        // Las sucursales del dueño cuya calle es igual o contiene lo que se dijo.
        $coinciden = [];

        foreach (Address::where('user_id', $contexto->owner_id)->orderBy('id')->get() as $sucursal) {

            // Por palabras completas: «Carm» no coincide con «Carmen»; la calle y el texto se comparan sin signos.
            $calle_en_palabras = ' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', ConsultasSistemaIaHelper::normalize_text((string) $sucursal->street))) . ' ';

            if (mb_strpos($calle_en_palabras, $buscado_en_palabras) !== false) {

                $coinciden[] = $sucursal;
            }
        }

        if (count($coinciden) !== 1) {

            return null;
        }

        $calle = (string) $coinciden[0]->street;

        return RespuestaDeCargaIa::faltan(
            ['para qué cliente es el presupuesto («' . trim((string) $texto_del_cliente) . '» es tu sucursal ' . $calle . ': la tomo como sucursal; volvé a llamar con sucursal "' . $calle . '" y el cliente, o "Consumidor Final" si es para un consumidor final)'],
            ['sucursal' => $calle]
        );
    }

    // -------------------------------------------------------------------------------------------
    // La lectura de una lista (misión asistente-diario-20261215, U4, R3)
    // -------------------------------------------------------------------------------------------

    /** Cuántos candidatos se cuentan por renglón dudoso o no encontrado. */
    const CANDIDATOS_POR_RENGLON = 3;

    /** Hasta cuántos renglones no encontrados se buscan «parecidos» en una misma llamada (cada búsqueda es una consulta). */
    const MAX_RENGLONES_CON_PARECIDOS = 15;

    /**
     * true si el modelo pidió armar la tarjeta sólo con los renglones seguros (`solo_lo_seguro`).
     *
     * @param  array  $input
     * @return bool
     */
    protected static function pide_solo_lo_seguro(array $input): bool
    {
        $valor = EntradaDeCargaIa::valor($input, 'solo_lo_seguro');

        return $valor === true || $valor === 1 || $valor === '1' || (is_string($valor) && in_array(mb_strtolower(trim($valor)), ['true', 'si', 'sí'], true));
    }

    /**
     * Lee la lista entera, un renglón por vez, SIN cortar en el primero que falla.
     *
     * 🔴 EL CASO REAL (San Cayetano, conv 110, msgs 287–300): la herramienta cortaba con «No encontré ningún artículo…» en el primer renglón
     * inexistente y no decía nada de los demás: Ernesto nunca supo qué se había leído de su foto. Cada renglón sale con su estado:
     *  - `seguro`: un único artículo (por id, por nombre exacto o por palabras sin dudas);
     *  - `dudoso`: varios artículos encajan (hasta 3 candidatos), o la marca pedida no se pudo aplicar y el renglón sólo encaja sin ella;
     *  - `no_encontrado`: ninguno encaja (hasta 3 «parecidos», sólo en los primeros 15 para no multiplicar consultas).
     *
     * Con `marca` (string), los renglones SIN `articulo_id` se resuelven: 1) buscando `texto + marca`; 2) si no, el texto entre los artículos de esa
     * marca; 3) si no, sin la marca, y entonces el renglón queda `dudoso` y NUNCA `seguro` (la persona dijo una marca y no se pudo respetar). Si
     * ningún artículo activo tiene esa marca, se avisa con `marca_sin_articulos` y se sigue con el paso 3. El renglón que ya trae `articulo_id` no cambia.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $items  Los renglones como los mandó el modelo.
     * @param  \App\Models\PriceType|null  $lista
     * @param  string  $marca  '' si no se pidió ninguna.
     * @return array{lectura: array, hay_sin_resolver: bool, items_seguros: array, sin_incluir: array, uso_marca: bool, marca_sin_articulos: bool}
     */
    protected static function leer_los_renglones(ContextoDeCargaIa $contexto, array $items, $lista, $marca): array
    {
        $marca = trim((string) $marca);

        // ¿Algún artículo activo del dueño tiene esa marca? Si no, ningún renglón se puede resolver «dentro» de ella.
        $ids_de_la_marca = $marca === '' ? [] : self::ids_de_la_marca($contexto, $marca);

        $marca_sin_articulos = $marca !== '' && !count($ids_de_la_marca);

        $lectura = [];
        $items_seguros = [];
        $sin_incluir = [];
        $uso_marca = false;
        $con_parecidos = 0;

        foreach (array_values($items) as $indice => $item) {

            $item = is_array($item) ? $item : [];

            $texto = EntradaDeCargaIa::texto($item, 'articulo');
            $cantidad = EntradaDeCargaIa::valor($item, 'cantidad');

            // Revisión 1 (ronda 2): una cantidad vacía o ilegible NO es un 1 callado: el renglón queda dudoso (la lista dice «sin cantidad»).
            $sin_cantidad = EntradaDeCargaIa::vacio($cantidad) || !is_numeric($cantidad) || (float) $cantidad <= 0;
            $cantidad = $sin_cantidad ? null : round((float) $cantidad, 2);

            $tiene_id = !EntradaDeCargaIa::vacio(EntradaDeCargaIa::valor($item, 'articulo_id')) && (int) EntradaDeCargaIa::valor($item, 'articulo_id') > 0;

            $renglon = [
                'n'         => $indice + 1,
                'pedido'    => $texto !== '' ? $texto : 'renglón ' . ($indice + 1),
                'cantidad'  => $cantidad,
                'estado'    => 'no_encontrado',
                'candidatos' => [],
            ];

            $resuelto = null;

            if ($marca !== '' && !$tiene_id && $texto !== '') {

                $resuelto = self::resolver_con_la_marca($contexto, $item, $texto, $marca, $ids_de_la_marca, $marca_sin_articulos, $lista);

                if (!is_null($resuelto) && $resuelto['estado'] === 'seguro') {

                    $uso_marca = true;
                }
            }

            if (is_null($resuelto)) {

                $resuelto = self::resolver_un_renglon($contexto, $item, $lista);

                // La marca no se pudo respetar: lo que sin ella encaja solo se confirma, nunca se da por seguro.
                if ($marca !== '' && !$tiene_id && $resuelto['estado'] === 'seguro') {

                    $resuelto = ['estado' => 'dudoso', 'motivo' => 'la marca ' . $marca . ' no se pudo aplicar a este renglón: confirmá si es este artículo', 'candidatos' => [['articulo_id' => $resuelto['articulo_id'], 'nombre' => $resuelto['articulo'], 'precio' => null]]];
                }
            }

            // Sin cantidad legible: lo que se encontró queda como candidato, nunca como seguro.
            if ($sin_cantidad && $resuelto['estado'] === 'seguro') {

                $resuelto = ['estado' => 'dudoso', 'motivo' => 'falta la cantidad (vacía o ilegible)', 'candidatos' => [['articulo_id' => $resuelto['articulo_id'], 'nombre' => $resuelto['articulo'], 'precio' => null]]];
            }

            $renglon['estado'] = $resuelto['estado'];

            if ($resuelto['estado'] === 'seguro') {

                $renglon['articulo_id'] = (int) $resuelto['articulo_id'];
                $renglon['articulo'] = (string) $resuelto['articulo'];

                $con_id = $item;
                $con_id['articulo_id'] = (int) $resuelto['articulo_id'];
                unset($con_id['articulo']);

                $items_seguros[] = $con_id;

            } else {

                $renglon['candidatos'] = array_slice($resuelto['candidatos'], 0, self::CANDIDATOS_POR_RENGLON);
                $renglon['motivo'] = isset($resuelto['motivo']) ? (string) $resuelto['motivo'] : 'hay varios artículos que encajan';

                // Ninguno encaja: los más parecidos (otro nombre, mal escrito o dictado), sólo en los primeros renglones.
                if ($resuelto['estado'] === 'no_encontrado' && $texto !== '' && $con_parecidos < self::MAX_RENGLONES_CON_PARECIDOS) {

                    $con_parecidos++;

                    foreach (BusquedaPorPalabrasIaHelper::parecidos_de_articulos((int) $contexto->owner_id, $texto, self::CANDIDATOS_POR_RENGLON) as $parecido) {

                        if (isset($parecido['tipo']) && $parecido['tipo'] === 'articulo') {

                            $renglon['candidatos'][] = ['articulo_id' => (int) $parecido['id'], 'nombre' => (string) $parecido['nombre'], 'precio' => null];
                        }
                    }
                }

                $sin_incluir[] = ['n' => $renglon['n'], 'pedido' => $renglon['pedido'], 'cantidad' => $cantidad, 'estado' => $renglon['estado'], 'motivo' => $renglon['motivo'], 'candidatos' => $renglon['candidatos']];
            }

            $lectura[] = $renglon;
        }

        return [
            'lectura'             => $lectura,
            'hay_sin_resolver'    => count($sin_incluir) > 0,
            'items_seguros'       => $items_seguros,
            'sin_incluir'         => $sin_incluir,
            'uso_marca'           => $uso_marca,
            'marca_sin_articulos' => $marca_sin_articulos,
        ];
    }

    /**
     * Los ids de los artículos activos del dueño cuya marca se llama (o contiene) el texto.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $marca
     * @return array<int, int>
     */
    protected static function ids_de_la_marca(ContextoDeCargaIa $contexto, $marca): array
    {
        $marcas = DB::table('brands')->where('user_id', (int) $contexto->owner_id)->get(['id', 'name']);

        $ids_de_marcas = [];

        foreach ($marcas as $fila) {

            // Revisión 1 (ronda 2): palabra completa, nunca subcadena (IPS no es PHILIPS; Ace no es Palace).
            if (self::tiene_las_palabras((string) $fila->name, $marca)) {

                $ids_de_marcas[] = (int) $fila->id;
            }
        }

        if (!count($ids_de_marcas)) {

            return [];
        }

        return Article::where('user_id', (int) $contexto->owner_id)->where('status', 'active')->whereIn('brand_id', $ids_de_marcas)->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
    }

    /**
     * Un renglón sin id con la marca pedida: 1) `texto + marca` por el camino de siempre; 2) el texto entre los artículos de esa marca.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $item
     * @param  string  $texto
     * @param  string  $marca
     * @param  array<int, int>  $ids_de_la_marca  Los artículos activos de esa marca.
     * @param  bool  $marca_sin_articulos
     * @param  \App\Models\PriceType|null  $lista
     * @return array|null  El resultado ({estado, ...}) o null si con la marca no se resolvió (sigue el paso sin marca).
     */
    protected static function resolver_con_la_marca(ContextoDeCargaIa $contexto, array $item, $texto, $marca, array $ids_de_la_marca, $marca_sin_articulos, $lista)
    {
        if ($marca_sin_articulos) {

            return null;
        }

        // 1) El texto con la marca pegada: si la marca está en el nombre o en el código, el camino de siempre la encuentra.
        $con_la_marca = $item;
        $con_la_marca['articulo'] = $texto . ' ' . $marca;

        $primero = self::resolver_un_renglon($contexto, $con_la_marca, $lista);

        if ($primero['estado'] === 'seguro') {

            // El camino de siempre busca por subcadena («IPS» está en «PHILIPS»): sólo vale si la marca está COMO PALABRA en el nombre o en la marca del artículo.
            $encontrado = Article::find((int) $primero['articulo_id']);
            $marca_del_articulo = is_null($encontrado) || is_null($encontrado->brand_id) ? '' : (string) DB::table('brands')->where('id', (int) $encontrado->brand_id)->value('name');

            if (self::tiene_las_palabras((string) $primero['articulo'], $marca) || self::tiene_las_palabras($marca_del_articulo, $marca)) {

                return $primero;
            }

            return ['estado' => 'dudoso', 'motivo' => 'la marca ' . $marca . ' no figura en este artículo: confirmá si es éste', 'candidatos' => [['articulo_id' => (int) $primero['articulo_id'], 'nombre' => (string) $primero['articulo'], 'precio' => null]]];
        }

        if ($primero['estado'] !== 'no_encontrado') {

            return $primero;
        }

        // 2) El texto entre los artículos de esa marca.
        $columnas = ['id', 'name', 'bar_code', 'provider_code'];

        $candidatos = Article::query()
            ->where('user_id', (int) $contexto->owner_id)
            ->where('status', 'active')
            ->whereIn('id', $ids_de_la_marca)
            ->where(function ($sub) use ($texto, $columnas) {
                BusquedaPorPalabrasIaHelper::filtrar($sub, $texto, $columnas);
            });

        $candidatos = BusquedaPorPalabrasIaHelper::ordenar_por_frase($candidatos, $texto, $columnas)->orderBy('name')->limit(self::CANDIDATOS_POR_RENGLON + 1)->get($columnas);

        if (!count($candidatos)) {

            return null;
        }

        $con_la_frase = BusquedaPorPalabrasIaHelper::por_frase($candidatos, $texto, $columnas);

        if (count($candidatos) === 1 && (count($con_la_frase) || BusquedaPorPalabrasIaHelper::es_seguro((string) $candidatos[0]->name, $texto))) {

            // Por id, para que salga el precio y el resto de las reglas del renglón.
            $por_id = $item;
            $por_id['articulo_id'] = (int) $candidatos[0]->id;
            unset($por_id['articulo']);

            $unico = self::resolver_un_renglon($contexto, $por_id, $lista);

            if ($unico['estado'] === 'seguro') {

                return $unico;
            }
        }

        $lista_de_candidatos = [];

        foreach ($candidatos as $candidato) {

            $lista_de_candidatos[] = ['articulo_id' => (int) $candidato->id, 'nombre' => (string) $candidato->name, 'precio' => null];
        }

        return ['estado' => 'dudoso', 'candidatos' => $lista_de_candidatos];
    }

    /**
     * Resuelve UN renglón por el camino de siempre (PropuestaVentaIaHelper::resolver_renglones) y dice en qué estado quedó.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $item
     * @param  \App\Models\PriceType|null  $lista
     * @return array{estado: string, articulo_id?: int, articulo?: string, candidatos?: array}
     */
    protected static function resolver_un_renglon(ContextoDeCargaIa $contexto, array $item, $lista): array
    {
        $faltan = [];
        $opciones = [];

        $resuelto = PropuestaVentaIaHelper::resolver_renglones($contexto, [$item], $lista, null, $faltan, $opciones);

        // El renglón no se pudo poner: cada motivo es el suyo (no encontrado, sin precio, cantidad, variante…); «no lo encontré» sólo cuando es eso.
        if (RespuestaDeCargaIa::es_negativa($resuelto)) {

            return self::problema_del_renglon((string) $resuelto['error']);
        }

        // Varios encajan: dudoso, con las opciones (la primera es la mejor coincidencia).
        if (count($faltan)) {

            $candidatos = [];

            foreach (self::articulos_de_las_opciones($opciones) as $opcion) {

                $candidatos[] = ['articulo_id' => (int) $opcion['articulo_id'], 'nombre' => (string) $opcion['nombre'], 'precio' => null];
            }

            return ['estado' => 'dudoso', 'motivo' => 'hay varios artículos que encajan', 'candidatos' => $candidatos];
        }

        if (count($resuelto) !== 1) {

            return ['estado' => 'no_encontrado', 'motivo' => 'no lo encontré entre los artículos activos', 'candidatos' => []];
        }

        return ['estado' => 'seguro', 'articulo_id' => (int) $resuelto[0]['article']->id, 'articulo' => (string) $resuelto[0]['article']->name];
    }

    /**
     * El estado y el motivo REAL de un renglón que no se pudo poner, según el error de la resolución (revisión 1, ronda 2).
     *
     * @param  string  $error
     * @return array{estado: string, motivo: string, candidatos: array}
     */
    protected static function problema_del_renglon(string $error): array
    {
        if (preg_match('/No encontré ningún artículo/u', $error)) {

            return ['estado' => 'no_encontrado', 'motivo' => 'no lo encontré entre los artículos activos', 'candidatos' => []];
        }

        if (preg_match('/no tiene precio de venta/u', $error)) {

            return ['estado' => 'con_problema', 'motivo' => 'el artículo no tiene precio de venta cargado', 'candidatos' => []];
        }

        if (preg_match('/cantidad/u', $error)) {

            return ['estado' => 'con_problema', 'motivo' => 'la cantidad no es válida (tiene que ser un número mayor a 0)', 'candidatos' => []];
        }

        if (preg_match('/variante/u', $error)) {

            return ['estado' => 'con_problema', 'motivo' => 'se vende por variante (talle, color): hay que elegir la variante desde Vender', 'candidatos' => []];
        }

        return ['estado' => 'con_problema', 'motivo' => mb_substr($error, 0, 200), 'candidatos' => []];
    }

    /**
     * true si todas las palabras de `$buscadas` están, COMO PALABRAS COMPLETAS y normalizadas, en `$texto` (nunca por subcadena).
     *
     * @param  string  $texto
     * @param  string  $buscadas
     * @return bool
     */
    protected static function tiene_las_palabras($texto, $buscadas): bool
    {
        $de_la_busqueda = preg_split('/[^a-z0-9]+/', ConsultasSistemaIaHelper::normalize_text((string) $buscadas), -1, PREG_SPLIT_NO_EMPTY);

        if (!is_array($de_la_busqueda) || !count($de_la_busqueda)) {

            return false;
        }

        $del_texto = preg_split('/[^a-z0-9]+/', ConsultasSistemaIaHelper::normalize_text((string) $texto), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($del_texto) && count(array_diff($de_la_busqueda, $del_texto)) === 0;
    }

    /**
     * El aviso (en vez de una tarjeta nueva) si la conversación ya tiene un presupuesto creado con `solo_lo_seguro` para el mismo cliente y los renglones
     * que se piden son esos mismos (revisión 1, ronda 2). Con `reemplaza_a`, `presupuesto_origen` o un cliente o renglones distintos, null.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\Client  $cliente
     * @param  array  $renglones  Los renglones resueltos de PropuestaVentaIaHelper::resolver_renglones().
     * @param  mixed  $reemplaza_a
     * @param  array|null  $origen
     * @return array|null
     */
    protected static function aviso_si_repite_uno_de_lo_seguro(ContextoDeCargaIa $contexto, $cliente, array $renglones, $reemplaza_a, $origen)
    {
        if (!EntradaDeCargaIa::vacio($reemplaza_a) || !is_null($origen)) {

            return null;
        }

        $ids_pedidos = [];

        foreach ($renglones as $renglon) {

            $ids_pedidos[] = (int) $renglon['article']->id;
        }

        $previas = AiMessageAction::where('ai_conversation_id', $contexto->conversation->id)
            ->where('tipo', AiMessageAction::TIPO_PRESUPUESTO)
            ->whereIn('estado', [AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::ESTADO_CONFIRMADA])
            ->orderBy('id', 'DESC')
            ->get();

        foreach ($previas as $previa) {

            $datos = is_array($previa->datos) ? $previa->datos : [];

            if (empty($datos['por_solo_lo_seguro']) || !isset($datos['payload']['client_id']) || (int) $datos['payload']['client_id'] !== (int) $cliente->id) {

                continue;
            }

            $ids_de_la_previa = [];

            foreach ((array) $datos['payload']['articles'] as $articulo) {

                $ids_de_la_previa[] = (int) $articulo['id'];
            }

            if (count($ids_pedidos) && count(array_diff($ids_pedidos, $ids_de_la_previa)) === 0) {

                $numero = is_object($previa->resultado) && isset($previa->resultado->numero) ? ' (N° ' . (int) $previa->resultado->numero . ')' : '';

                return RespuestaDeCargaIa::error(
                    'No armé otro presupuesto: en esta conversación ya hay uno' . $numero . ' para ' . $cliente->name . ' con esos mismos renglones (el que se armó con lo seguro). '
                    . 'Lo que la persona aclaró se SUMA a ése con proponer_cambios_en_presupuesto (agregando los renglones nuevos). Si de verdad pidió OTRO presupuesto distinto, '
                    . 'volvé a llamar con reemplaza_a (la tarjeta anterior) o contale que sigue existiendo el primero.'
                );
            }
        }

        return null;
    }

    /**
     * La respuesta `faltan` de una lista con renglones sin resolver: la lectura completa, lo ya resuelto y las opciones de los dudosos.
     *
     * Conserva lo de siempre (`ya_resueltos`, `opciones`) y suma `lectura`, `nota_de_lectura` y, si corresponde, `marca_sin_articulos`.
     *
     * @param  array  $leida  Lo que devuelve leer_los_renglones().
     * @return array
     */
    protected static function respuesta_de_la_lectura(array $leida): array
    {
        $faltan = [];
        $opciones_de_articulos = [];
        $ya_resueltos = [];

        foreach ($leida['lectura'] as $renglon) {

            if ($renglon['estado'] === 'seguro') {

                $ya_resueltos[] = [
                    'renglon'     => $renglon['pedido'],
                    'articulo_id' => $renglon['articulo_id'],
                    'articulo'    => $renglon['articulo'],
                    'cantidad'    => $renglon['cantidad'],
                ];

                continue;
            }

            if ($renglon['estado'] === 'dudoso') {

                $faltan[] = 'cuál de estos artículos es "' . $renglon['pedido'] . '" (' . $renglon['motivo'] . ')';

                foreach ($renglon['candidatos'] as $candidato) {

                    $opciones_de_articulos[] = $candidato;
                }

            } elseif ($renglon['estado'] === 'no_encontrado') {

                $faltan[] = 'qué artículo es "' . $renglon['pedido'] . '" (no lo encontré)';

            } else {

                // Revisión 1 (ronda 2): el motivo real (sin precio, cantidad, variante…), no un «no lo encontré».
                $faltan[] = 'qué hacer con "' . $renglon['pedido'] . '": ' . $renglon['motivo'];
            }
        }

        $respuesta = RespuestaDeCargaIa::faltan($faltan, count($opciones_de_articulos) ? ['articulos' => $opciones_de_articulos] : []);

        $respuesta['lectura'] = $leida['lectura'];
        $respuesta['nota_de_lectura'] = 'Mostrale a la persona lo que se leyó, renglón por renglón (el pedido, la cantidad y el artículo o los candidatos de cada uno), y preguntá SÓLO por los dudosos y los no encontrados: '
            . 'los seguros ya están resueltos y no se vuelven a preguntar. Si pide armarlo con lo que hay seguro, llamá de nuevo con solo_lo_seguro en true; si da una marca para todos, mandala en marca. '
            . 'Mandá los renglones seguros con su articulo_id. Una vez armado el presupuesto, lo que la persona aclare después se SUMA al mismo con proponer_cambios_en_presupuesto (por su N°): no armes uno nuevo.';

        if (count($ya_resueltos)) {

            $respuesta['ya_resueltos'] = $ya_resueltos;
            $respuesta['nota_ya_resueltos'] = 'Estos renglones ya están resueltos: en la próxima llamada mandá estos renglones con su articulo_id tal cual y no le vuelvas a preguntar por ellos.';
        }

        if ($leida['marca_sin_articulos']) {

            $respuesta['marca_sin_articulos'] = true;
        }

        return $respuesta;
    }

    /**
     * Suma a una respuesta `faltan` los renglones que SÍ se resolvieron (misión asistente-diario-20261205, U6, F5).
     *
     * Con `faltan` no hay tarjeta y el `tool_result` no viaja al historial: en el turno siguiente el modelo volvía a mandar
     * los renglones por nombre y repreguntaba (o cambiaba de artículo, si el nombre coincidía exacto con otro). Cada renglón
     * se resuelve por separado (sin repetir las consultas a quien ya falló): los que dan un único artículo van en
     * `ya_resueltos` con el texto que mandó el modelo, el `articulo_id`, el nombre y la cantidad.
     *
     * @param  array  $respuesta  La respuesta `faltan` de RespuestaDeCargaIa.
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $items  Los renglones tal como los mandó el modelo.
     * @param  \App\Models\PriceType|null  $lista  La lista de precios ya resuelta del presupuesto.
     * @return array  La misma respuesta con `ya_resueltos` (y su nota) si hay alguno.
     */
    protected static function con_lo_ya_resuelto(array $respuesta, ContextoDeCargaIa $contexto, $items, $lista): array
    {
        if (!is_array($items)) {

            return $respuesta;
        }

        $ya_resueltos = [];

        foreach (array_values($items) as $item) {

            if (!is_array($item)) {
                continue;
            }

            $sin_faltan = [];
            $sin_opciones = [];

            $unico = PropuestaVentaIaHelper::resolver_renglones($contexto, [$item], $lista, null, $sin_faltan, $sin_opciones);

            if (RespuestaDeCargaIa::es_negativa($unico) || count($sin_faltan) || count($unico) !== 1) {
                continue;
            }

            $texto = EntradaDeCargaIa::texto($item, 'articulo');

            $ya_resueltos[] = [
                'renglon'     => $texto !== '' ? $texto : (string) $unico[0]['article']->name,
                'articulo_id' => (int) $unico[0]['article']->id,
                'articulo'    => (string) $unico[0]['article']->name,
                'cantidad'    => $unico[0]['cantidad'],
            ];
        }

        if (count($ya_resueltos)) {

            $respuesta['ya_resueltos'] = $ya_resueltos;
            $respuesta['nota_ya_resueltos'] = 'Estos renglones ya están resueltos: en la próxima llamada mandá estos renglones con su articulo_id tal cual y no le vuelvas a preguntar por ellos.';
        }

        return $respuesta;
    }

    // -------------------------------------------------------------------------------------------
    // «Poné lo que interpretes» (misión asistente-diario-20261119, rama B, A6)
    // -------------------------------------------------------------------------------------------

    /**
     * Cuántas otras opciones se le cuentan al modelo por renglón interpretado (para que la persona sepa qué más
     * había).
     */
    const OTRAS_OPCIONES_POR_RENGLON = 3;

    /**
     * true si el modelo pidió armar el presupuesto con lo que se encuentre (`con_lo_que_encuentres`).
     *
     * @param  array  $input
     * @return bool
     */
    protected static function pide_lo_que_encuentres(array $input): bool
    {
        $valor = EntradaDeCargaIa::valor($input, 'con_lo_que_encuentres');

        return $valor === true || $valor === 1 || $valor === '1' || (is_string($valor) && in_array(mb_strtolower(trim($valor)), ['true', 'si', 'sí'], true));
    }

    /**
     * Los renglones de una lista larga resueltos de a uno, con la mejor coincidencia para los ambiguos y los no
     * encontrados aparte.
     *
     * 🔴 EL CASO REAL (Ferre Total, conv 62, 18/11/2026). Pablo mandó 37 renglones para un presupuesto de Fideicomiso
     * El Cantón, dijo «Buscalo por nombre» y después «Poné lo que interpretes y yo después lo reviso y corrijo lo que
     * haya que corregir». La herramienta cortaba con el PRIMER renglón que no existía («No encontré ningún artículo
     * activo que se llame…») y preguntaba cada ambiguo, así que con una lista así no había forma de armar nada: el
     * asistente pidió los códigos dos veces y el presupuesto nunca se armó, ni con lo que sí había.
     *
     * Con esta opción, cada renglón se resuelve por el MISMO camino que siempre (PropuestaVentaIaHelper::
     * resolver_renglones(), uno por vez):
     *   - el que se resuelve, queda tal cual;
     *   - el AMBIGUO (varios artículos encajan) va con la primera opción, que es la mejor coincidencia —la búsqueda
     *     ya ordena por la frase entera (BusquedaPorPalabrasIaHelper::ordenar_por_frase)— y queda anotado en
     *     `interpretados` con lo que se eligió y las otras opciones, para que la persona lo revise;
     *   - el que no se puede poner (no existe, no tiene precio, se vende por variante) queda AFUERA y anotado en
     *     `no_encontrados` con su texto y el motivo.
     *
     * No inventa precios ni artículos: el precio de cada renglón sale de la lista, como siempre, y la tarjeta espera
     * el sí como cualquier presupuesto (o se hace en el acto en "directo", que es lo de siempre para un presupuesto:
     * no toca stock, ni caja, ni cuenta corriente). Si no se encuentra NINGUNO, es un error que lo dice.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $items
     * @param  \App\Models\PriceType|null  $lista
     * @return array{items: array, interpretados: array, no_encontrados: array}|array  O la respuesta negativa.
     */
    protected static function interpretar_items(ContextoDeCargaIa $contexto, $items, $lista)
    {
        if (!is_array($items) || !count($items)) {

            return RespuestaDeCargaIa::faltan(['qué artículos lleva el presupuesto y cuántos de cada uno']);
        }

        $quedan = [];
        $interpretados = [];
        $no_encontrados = [];

        foreach (array_values($items) as $indice => $item) {

            $item = is_array($item) ? $item : [];
            $texto = EntradaDeCargaIa::texto($item, 'articulo');
            $pedido = $texto !== '' ? $texto : 'renglón ' . ($indice + 1);

            $faltan = [];
            $opciones = [];
            $resuelto = PropuestaVentaIaHelper::resolver_renglones($contexto, [$item], $lista, null, $faltan, $opciones);

            if (RespuestaDeCargaIa::es_negativa($resuelto)) {

                $no_encontrados[] = ['pedido' => $pedido, 'motivo' => self::motivo_de($resuelto)];
                continue;
            }

            if (!count($faltan)) {

                $quedan[] = $item;
                continue;
            }

            /* Ambiguo: la primera opción es la mejor coincidencia. Se vuelve a resolver por su id (precio incluido). */
            $candidatas = self::articulos_de_las_opciones($opciones);

            if (!count($candidatas)) {

                $no_encontrados[] = ['pedido' => $pedido, 'motivo' => 'no se pudo decidir a qué artículo corresponde'];
                continue;
            }

            $elegida = $candidatas[0];
            $con_id = $item;
            $con_id['articulo_id'] = (int) $elegida['articulo_id'];
            unset($con_id['articulo']);

            $faltan = [];
            $opciones = [];
            $verificado = PropuestaVentaIaHelper::resolver_renglones($contexto, [$con_id], $lista, null, $faltan, $opciones);

            if (RespuestaDeCargaIa::es_negativa($verificado) || count($faltan)) {

                $no_encontrados[] = ['pedido' => $pedido, 'motivo' => self::motivo_de($verificado)];
                continue;
            }

            $otras = [];

            foreach (array_slice($candidatas, 1, self::OTRAS_OPCIONES_POR_RENGLON) as $otra) {

                $otras[] = (string) $otra['nombre'];
            }

            $interpretados[] = ['pedido' => $pedido, 'elegido' => (string) $elegida['nombre'], 'otras_opciones' => $otras];
            $quedan[] = $con_id;
        }

        if (!count($quedan)) {

            $lista_de_pedidos = [];

            foreach ($no_encontrados as $no) {

                $lista_de_pedidos[] = '«' . $no['pedido'] . '»';
            }

            return RespuestaDeCargaIa::error(
                'No encontré ninguno de los artículos de la lista entre los artículos activos con precio (' . implode(', ', array_slice($lista_de_pedidos, 0, 10))
                    . (count($lista_de_pedidos) > 10 ? ' y ' . (count($lista_de_pedidos) - 10) . ' más' : '') . '), así que no hay presupuesto para armar. '
                    . 'Contáselo así y ofrecé buscarlos con otra palabra o que te pase los códigos.'
            );
        }

        return ['items' => $quedan, 'interpretados' => $interpretados, 'no_encontrados' => $no_encontrados];
    }

    /**
     * Las opciones de artículos que devolvió un renglón ambiguo, en orden (la primera es la mejor coincidencia).
     *
     * @param  array|\stdClass  $opciones
     * @return array<int, array{articulo_id: int, nombre: string}>
     */
    protected static function articulos_de_las_opciones($opciones): array
    {
        $opciones = is_object($opciones) ? (array) $opciones : $opciones;

        if (!is_array($opciones) || !isset($opciones['articulos']) || !is_array($opciones['articulos'])) {

            return [];
        }

        $articulos = [];

        foreach ($opciones['articulos'] as $opcion) {

            $opcion = is_object($opcion) ? (array) $opcion : $opcion;

            if (is_array($opcion) && isset($opcion['articulo_id']) && (int) $opcion['articulo_id'] > 0) {

                $articulos[] = ['articulo_id' => (int) $opcion['articulo_id'], 'nombre' => isset($opcion['nombre']) ? (string) $opcion['nombre'] : ''];
            }
        }

        return $articulos;
    }

    /**
     * El motivo legible de una respuesta negativa (el `error`, o lo primero que `faltan`).
     *
     * @param  mixed  $respuesta
     * @return string
     */
    protected static function motivo_de($respuesta): string
    {
        if (is_array($respuesta) && !empty($respuesta['error'])) {

            return (string) $respuesta['error'];
        }

        if (is_array($respuesta) && !empty($respuesta['faltan']) && is_array($respuesta['faltan'])) {

            return 'falta saber ' . (string) $respuesta['faltan'][0];
        }

        return 'no se encontró';
    }

    /**
     * La presentación de la tarjeta con dos renglones más: lo que se interpretó y lo que quedó afuera. Así la
     * persona lo ve en la tarjeta (o en el texto por WhatsApp) antes de confirmar.
     *
     * @param  array  $presentacion
     * @param  array  $interpretacion
     * @return array
     */
    protected static function con_lo_interpretado(array $presentacion, array $interpretacion): array
    {
        $renglones = isset($presentacion['renglones']) && is_array($presentacion['renglones']) ? $presentacion['renglones'] : [];

        if (count($interpretacion['interpretados'])) {

            $partes = [];

            foreach ($interpretacion['interpretados'] as $uno) {

                $partes[] = '«' . $uno['pedido'] . '» → ' . $uno['elegido'];
            }

            $renglones[] = ['etiqueta' => 'Interpretados (revisar)', 'valor' => implode('; ', $partes)];
        }

        if (count($interpretacion['no_encontrados'])) {

            $partes = [];

            foreach ($interpretacion['no_encontrados'] as $no) {

                $partes[] = '«' . $no['pedido'] . '»';
            }

            $renglones[] = ['etiqueta' => 'No encontrados (afuera)', 'valor' => implode('; ', $partes)];
        }

        $presentacion['renglones'] = $renglones;

        return $presentacion;
    }

    /**
     * Lo que viaja en la respuesta de la herramienta para que el modelo lo cuente.
     *
     * @param  array  $interpretacion
     * @return array
     */
    protected static function extra_de_lo_interpretado(array $interpretacion): array
    {
        return [
            'interpretados'  => $interpretacion['interpretados'],
            'no_encontrados' => $interpretacion['no_encontrados'],
            'nota_de_lo_interpretado' => 'Armaste el presupuesto con lo que encontraste, como pidió la persona. Contale en el mismo mensaje: '
                . 'cuántos renglones entraron, los interpretados (lo que pidió → lo que pusiste) para que los revise, y los no '
                . 'encontrados por su texto tal cual, que quedaron afuera. No le vuelvas a pedir los códigos: si quiere, los corrige él.',
        ];
    }

    /**
     * El último presupuesto que esta conversación ya CREÓ para el mismo cliente y que todavía existe,
     * o null (misión asistente-truvari-pedidos-fallidos, 13/11/2026, B7).
     *
     * 🔴 EL CASO REAL. Fernando pidió corregir las cantidades del presupuesto N° 25 y el asistente le
     * dijo «Corrijo el presupuesto 25»: la tarjeta creó el N° 26 y el 25 quedó vivo. Esta herramienta
     * no edita: crea. Se mira por CLIENTE y no por la clave de la tarjeta (artículos + cliente) a
     * propósito: una corrección que además suma o saca un artículo cambia la clave y es el mismo
     * malentendido. Que la tarjeta avise «el N° X sigue existiendo» es verdad en los dos casos.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\Client  $cliente
     * @return array{numero: int, presupuesto_id: int}|null
     */
    protected static function presupuesto_anterior(ContextoDeCargaIa $contexto, $cliente)
    {
        $creadas = AiMessageAction::where('ai_conversation_id', $contexto->conversation->id)
            ->where('tipo', AiMessageAction::TIPO_PRESUPUESTO)
            ->where('estado', AiMessageAction::ESTADO_CONFIRMADA)
            ->orderBy('id', 'DESC')
            ->get();

        foreach ($creadas as $creada) {

            $datos = is_array($creada->datos) ? $creada->datos : [];

            $client_id = isset($datos['payload']['client_id']) ? (int) $datos['payload']['client_id'] : 0;

            $resultado = $creada->resultado;

            $presupuesto_id = is_object($resultado) && isset($resultado->presupuesto_id) ? (int) $resultado->presupuesto_id : 0;

            if ($client_id !== (int) $cliente->id || $presupuesto_id <= 0) {
                continue;
            }

            $budget = Budget::where('user_id', $contexto->owner_id)->where('id', $presupuesto_id)->first(['id', 'num']);

            if (is_null($budget)) {
                continue;
            }

            return ['numero' => (int) $budget->num, 'presupuesto_id' => (int) $budget->id];
        }

        return null;
    }

    /**
     * Identidad del presupuesto para el reemplazo: la misma combinación de artículos para el mismo
     * cliente. Una corrección ("no, eran 5 palas") pisa la tarjeta; otro presupuesto con otros
     * artículos, no.
     *
     * @param  array  $renglones
     * @param  \App\Models\Client  $cliente
     * @return string
     */
    public static function clave(array $renglones, $cliente): string
    {
        $ids = [];

        foreach ($renglones as $renglon) {
            $ids[] = (int) $renglon['article']->id;
        }

        sort($ids);

        return 'presupuesto:' . substr(md5(implode(',', $ids) . '|' . (int) $cliente->id), 0, 16);
    }

    /**
     * Crea el presupuesto por `BudgetController::store()` con el payload guardado al proponer.
     *
     * 🔴 CORRE CON LA TRANSACCIÓN DEL EJECUTOR YA CERRADA (`TIPOS_DE_DOS_ETAPAS`), por el mismo
     * motivo que la venta y el ABM genérico: `store()` abre su PROPIA transacción con
     * `DB::beginTransaction()` y la cierra con `commit()`, que anidado adentro de otra solo
     * decrementa el contador; y emite la notificación de alta. Con la de afuera cerrada, el
     * controller corre en las mismas condiciones en las que corre cuando lo llama la pantalla.
     *
     * 🔴 EL 500 DEL TOTAL VUELVE COMO TEXTO DE LA TARJETA, no como una falla técnica muda: si la
     * validación de margen 3 rechaza el alta, la persona tiene que enterarse de que el presupuesto
     * NO se creó, y el modelo tiene que decir ese motivo y no inventar otro.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageAction  $accion
     * @return array  resultado {texto, ruta, presupuesto_id, numero, total}
     *
     * @throws AccionIaException
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion): array
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)) {

            throw new AccionIaException(422, PermisosIaHelper::mensaje_sin_permiso('presupuestos'));
        }

        if (!PermisosIaHelper::tiene_extencion($contexto->owner, self::EXTENSION)) {

            throw new AccionIaException(422, PermisosIaHelper::mensaje_sin_extencion('Presupuestos'));
        }

        $persona = $contexto->persona;

        /*
         * `store()` resuelve el dueño, el empleado y el correlativo con `UserHelper::userId()`, que
         * sin sesión devuelve el USER_ID de config, o sea OTRO comercio. Misma guarda que la venta.
         */
        if (is_null($persona) || is_null(Auth::id()) || (int) Auth::id() !== (int) $persona->id) {

            throw new AccionIaException(500, 'El presupuesto no se puede crear sin la persona autenticada.');
        }

        $datos = is_array($accion->datos) ? $accion->datos : [];

        $payload = isset($datos['payload']) && is_array($datos['payload']) ? $datos['payload'] : [];

        if (!isset($payload['articles']) || !is_array($payload['articles']) || !count($payload['articles'])) {

            throw new AccionIaException(422, 'La tarjeta no tiene artículos. Pedímela de nuevo.');
        }

        self::verificar_para_ejecutar($contexto, $payload);

        $request = Request::create('/api/budget', 'POST', $payload);
        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(function () use ($persona) {
            return $persona;
        });

        $respuesta = app(BudgetController::class)->store($request);

        $status = (int) $respuesta->getStatusCode();
        $body = json_decode((string) $respuesta->getContent(), true);

        if ($status === 201 && is_array($body) && isset($body['model']) && is_array($body['model'])) {

            $presupuesto = $body['model'];

            $numero = isset($presupuesto['num']) ? (int) $presupuesto['num'] : 0;

            return [
                'texto'          => 'Presupuesto N° ' . $numero . ' creado',
                'ruta'           => [
                    'name'   => self::RUTA_PRESUPUESTOS,
                    'params' => new \stdClass(),
                    'texto'  => 'Ver en Presupuestos',
                ],
                'presupuesto_id' => isset($presupuesto['id']) ? (int) $presupuesto['id'] : 0,
                'numero'         => $numero,
                'total'          => isset($presupuesto['total']) ? (float) $presupuesto['total'] : (float) $payload['total'],
            ];
        }

        $mensaje = is_array($body) && isset($body['message']) && trim((string) $body['message']) !== ''
            ? trim((string) $body['message'])
            : 'No se pudo crear el presupuesto.';

        if ($status >= 500) {
            $mensaje = 'No se pudo crear el presupuesto: ' . $mensaje;
        }

        throw new AccionIaException(422, mb_substr($mensaje, 0, 1000));
    }

    /**
     * Lo que pudo cambiar entre la propuesta y el clic: los artículos siguen siendo del dueño y el
     * cliente sigue existiendo. Mismo criterio que PropuestaVentaIaHelper::verificar_para_ejecutar,
     * sin la parte de la caja (un presupuesto no cobra).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $payload
     * @return void
     *
     * @throws AccionIaException
     */
    protected static function verificar_para_ejecutar(ContextoDeCargaIa $contexto, array $payload)
    {
        $ids = [];

        foreach ($payload['articles'] as $articulo) {
            if (is_array($articulo) && isset($articulo['id'])) {
                $ids[] = (int) $articulo['id'];
            }
        }

        $existen = Article::where('user_id', $contexto->owner_id)
            ->whereIn('id', $ids)
            ->count('id');

        if ($existen !== count(array_unique($ids))) {

            throw new AccionIaException(422, 'Alguno de los artículos de la tarjeta ya no existe entre los tuyos. Pedímela de nuevo.');
        }

        $client_id = isset($payload['client_id']) ? (int) $payload['client_id'] : 0;

        if (!Client::where('user_id', $contexto->owner_id)->where('id', $client_id)->exists()) {

            throw new AccionIaException(422, 'El cliente de la tarjeta ya no existe entre los tuyos. Pedímela de nuevo.');
        }
    }

    /**
     * El payload de `POST api/budget`, clave por clave como lo manda
     * `mixins/vender_presupuestos.js::crear()` (empresa-spa, develop del 22/9/2026).
     *
     * Lo que NO viaja y por qué:
     *   - `services`, `promocion_vinotecas` y `combos` van vacíos: son buckets que `getTotal()`
     *     suma y que el asistente no arma (ver el 🔴 del docblock de la clase).
     *   - `forzar_total_monto` y `valor_dolar` van en null: el asistente no fuerza totales ni
     *     presupuesta en dólares.
     *   - `omitir_en_cuenta_corriente` va en 0 SIEMPRE, y además `store()` lo fija en 0 pase lo que
     *     pase (decisión de Lucas del 18/9/2026: un presupuesto confirmado va siempre a la cuenta).
     *   - `aplicar_recargos_directo_a_items` en 0: sin recargos no hay nada que aplicar, y con el
     *     flag prendido `getTotal()` dejaría de sumarlos.
     *   - `aplicar_descuentos_directo_a_items` en 0 (misión descuentos-aplicar-al-precio-del-articulo,
     *     8/10/2026): el asistente SÍ puede agregar un descuento de venta, pero lo arma al pie —los
     *     renglones van con el precio de lista—, y con el flag prendido `getTotal()` dejaría de
     *     restarlo y el total del presupuesto no cerraría.
     *
     * Los artículos van PLANOS (sin `pivot`), que es la forma del alta: con `pivot` es la forma del
     * update, y `attachArticles()` lee una u otra según la clave (`:643`).
     *
     * @param  array  $renglones
     * @param  \App\Models\Client  $cliente
     * @param  \App\Models\PriceType|null  $lista
     * @param  \App\Models\Discount|null  $descuento
     * @param  \App\Models\Address|null  $sucursal
     * @param  string  $observaciones
     * @param  array  $totales
     * @return array<string, mixed>
     */
    public static function payload(array $renglones, $cliente, $lista, $descuento, $sucursal, $observaciones, array $totales): array
    {
        $articles = [];

        foreach ($renglones as $renglon) {

            $article = $renglon['article'];

            $articles[] = [
                'id'                          => (int) $article->id,
                'status'                      => (string) $article->status,
                'cost_in_dollars'             => $article->cost_in_dollars,
                'name'                        => (string) $article->name,
                'name_vender_personalizado'   => null,
                'amount'                      => (float) $renglon['cantidad'],
                'price'                       => (float) $renglon['precio'],
                'cost'                        => $article->cost,
                'costo_real'                  => $article->costo_real,
                'unidades_individuales'       => $article->unidades_individuales,
                'presentacion'                => $article->presentacion,
                'price_type_personalizado_id' => null,
                // El descuento POR LÍNEA, que la pantalla llama `discount`. El asistente no lo usa:
                // su descuento es el de venta, que va en `discounts` y `getTotal()` aplica aparte.
                'bonus'                       => null,
                'location'                    => null,
            ];
        }

        return [
            'client_id'                        => (int) $cliente->id,
            'price_type_id'                    => is_null($lista) ? null : (int) $lista->id,
            'start_at'                         => null,
            'finish_at'                        => null,
            'observations'                     => $observaciones,
            'total'                            => $totales['total'],
            'address_id'                       => is_null($sucursal) ? null : (int) $sucursal->id,
            'moneda_id'                        => 1,
            'surchages_in_services'            => 0,
            'discounts_in_services'            => 0,
            'aplicar_recargos_directo_a_items' => 0,
            'aplicar_descuentos_directo_a_items' => 0,
            'forzar_total_monto'               => null,
            'valor_dolar'                      => null,
            'omitir_en_cuenta_corriente'       => 0,
            'budget_status_id'                 => self::ESTADO_SIN_CONFIRMAR,
            'discounts'                        => is_null($descuento)
                ? []
                : [['id' => (int) $descuento->id, 'name' => (string) $descuento->name, 'percentage' => (float) $descuento->percentage]],
            'surchages'                        => [],
            'articles'                         => $articles,
            'services'                         => [],
            'promocion_vinotecas'              => [],
            'combos'                           => [],
            'discount_stock'                   => 1,
            'sale_status_id'                   => 0,
            'iva_aplicado'                     => 1,
        ];
    }

    /**
     * La tarjeta: un renglón por artículo, el cliente, el descuento, la lista, la sucursal, las
     * observaciones y el total. El aviso dice lo que el presupuesto NO hace, que es justo lo que
     * una persona puede dar por sentado que sí.
     *
     * @return array{titulo: string, renglones: array, aviso: string|null}
     */
    protected static function presentacion(array $renglones, $cliente, $lista, $descuento, $sucursal, $observaciones, array $totales): array
    {
        $filas = [];

        foreach ($renglones as $renglon) {

            $filas[] = ['etiqueta' => 'Artículo', 'valor' => PropuestaVentaIaHelper::renglon_de_articulo($renglon)];
        }

        $filas[] = ['etiqueta' => 'Cliente', 'valor' => (string) $cliente->name];

        if (!is_null($descuento)) {

            $filas[] = [
                'etiqueta' => 'Descuento',
                'valor'    => $descuento->name . ' ' . PropuestaVentaIaHelper::porcentaje((float) $descuento->percentage)
                    . ' % (−' . FormatoIaHelper::monto($totales['descuento_monto']) . ')',
            ];
        }

        if (!is_null($lista)) {

            $filas[] = ['etiqueta' => 'Lista de precios', 'valor' => (string) $lista->name];
        }

        if (!is_null($sucursal)) {

            $filas[] = ['etiqueta' => 'Sucursal', 'valor' => (string) $sucursal->street];
        }

        if ($observaciones !== '') {

            $filas[] = ['etiqueta' => 'Observaciones', 'valor' => $observaciones];
        }

        $filas[] = ['etiqueta' => 'Total', 'valor' => FormatoIaHelper::monto($totales['total'])];

        return [
            'titulo'    => 'Presupuesto',
            'renglones' => $filas,
            'aviso'     => 'Un presupuesto no descuenta stock, no mueve caja y no toca la cuenta corriente: '
                . 'eso pasa recién cuando lo confirmás desde la pantalla de Presupuestos.',
        ];
    }
}
