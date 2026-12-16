<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\ArticleController;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * El stock por depósito que mueve el asistente (misión asistente-capacidades-y-hilos, 22/9/2026):
 * mover stock de un depósito a otro, y dejar el stock de UN depósito en un número.
 *
 * 🔴 DE DÓNDE SALE ESTA MISIÓN. El 22/9/2026, en demo3, el agente contestó dos veces que no podía:
 * "ese movimiento de stock entre sucursales no lo puedo hacer… solo llego a editar el stock total"
 * (mensaje #24) y "no puedo cargarle stock a Florida desde acá: el cambio que sí puedo proponerte es
 * sobre el total del artículo, no sobre un depósito puntual" (#42). Las dos cosas las hace la
 * pantalla del Listado, con dos endpoints que ya existen.
 *
 * 🔴 LAS DOS SE HACEN LLAMANDO AL MISMO CONTROLLER QUE USA LA PANTALLA, con el mismo payload:
 *   - mover → `POST api/stock-movement` (`Stock\StockMovementController@store`), el mismo que manda
 *     el modal "Movimiento de depósitos" (listado/modals/address-movement/Index.vue:266).
 *   - dejar el stock de un depósito → `PUT api/article-update-addresses`
 *     (`ArticleController@update_addresses_stock`), el mismo que manda la edición de stock por
 *     sucursal del Listado.
 * Nada entra por SQL ni por Eloquent directo: el stock tiene pivot, stock global, variantes, avisos
 * y sincronización a Tienda Nube y Mercado Libre colgando de `SetArticleStock`, y una segunda forma
 * de moverlo es una segunda verdad que envejece por su lado.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * 🔴 LAS DOS TRAMPAS DE ESTOS ENDPOINTS, QUE SON LO QUE JUSTIFICA QUE ESTE ARCHIVO EXISTA
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * 1. **`POST api/stock-movement` NO VALIDA NADA.** `store()` copia siete claves del request, llama a
 *    `crear()` y devuelve `response(null, 201)` — cuerpo vacío. `crear()` hace `Article::find()` y
 *    `if (!$article) return;`, así que un `model_id` que no existe devuelve **201 sin haber hecho
 *    nada**: un éxito silencioso. Y el signo del movimiento lo decide el NOMBRE DEL CONCEPTO:
 *    `CheckFromAddress::get_amount_for_from_address()` invierte el monto en el origen SOLO si el
 *    concepto se llama `Mov entre depositos` o `Mov manual entre depositos`. Con el nombre mal
 *    escrito, `SetConcepto` deja el concepto en null, `CheckFromAddress` no invierte y el stock se
 *    SUMA EN LOS DOS DEPÓSITOS en vez de moverse. Por eso acá el concepto es una constante, todo se
 *    valida antes de llamar, y el resultado se CONFIRMA LEYENDO EL PIVOT DESPUÉS.
 *
 * 2. **`pivot.amount` de `update_addresses_stock` es el stock FINAL del depósito, no un delta.**
 *    `UpdateAddressesStockHelper::update_addresses()` calcula `pivot.amount - lo que hay hoy` y
 *    manda esa diferencia como movimiento. O sea que "sumale 10 unidades" mandado como `amount: 10`
 *    PISA el stock del depósito y lo deja en 10. Acá se lee el actual y se manda la suma, y la
 *    herramienta tiene un `modo` explícito (sumar / restar / fijar) para que el modelo no tenga que
 *    adivinar cuál de las dos cosas le pidieron.
 *
 * ⚠️ Y UNA TERCERA, que es la que decide cuál de las dos herramientas va: **`CheckFromAddress` no
 * toca el origen si el artículo todavía no tiene NINGÚN depósito** (`count($article->addresses) >= 1`
 * es su guarda). Un "movimiento" sobre un artículo sin depósitos sumaría en el destino y no restaría
 * en ningún lado. Por eso `proponer_movimiento()` exige que el artículo YA tenga fila en el depósito
 * de origen, y manda a la otra herramienta cuando no la tiene: abrir el primer depósito es
 * exactamente lo que hace `update_addresses_stock` (sus conceptos `Creacion de deposito` y
 * `Actualizacion de deposito` están en `CheckToAddress::CONCEPTOS_QUE_REPARTEN`).
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * Misión alta-por-agente-margen-y-stock (29/9/2026, demo3, artículo 17320)
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * 🔴 EL "YA QUEDARON CARGADAS" QUE NO ERA CIERTO. En demo3 el dueño dictó el alta de la Cera Nic
 * "con un stock de 20 unidades". El alta no tenía dónde ponerlo; después del alta, en un negocio SIN
 * depósitos, proponer_stock_en_deposito contestaba "el stock se edita sobre el total del artículo"
 * y no había NINGUNA herramienta que editara ese total. El modelo leyó el error como "ya está" y le
 * dijo al dueño que las 20 unidades habían quedado cargadas. Esta misión agrega las dos cosas que
 * faltaban, las dos por el MISMO camino que el botón "Asignar Stock" del Listado
 * (stock-movement/Form.vue → `POST api/stock-movement` → `StockMovementController::crear()`):
 *
 *   - El stock INICIAL en el alta (resolver_stock_inicial() al proponer, cargar_stock_inicial()
 *     después del alta, desde AltaDeArticuloConFotoIaHelper::completar()).
 *   - El stock TOTAL de un artículo que ya existe en un negocio sin depósitos (la rama sin_depositos
 *     de proponer_stock_en_deposito / ejecutar_stock_en_deposito).
 *
 * PHP 7.4: sin enum, sin match, sin operador nullsafe.
 */
class PropuestaStockIaHelper
{
    /**
     * 🔴 El concepto del stock que entra por el asistente sin depósito de por medio: el mismo que usa
     * la actualización masiva del Listado (MasiveUpdateHelper::aplicar_stock_por_movimiento) y el que
     * toma el botón "Asignar Stock" cuando no manda concepto. Escrito de otra forma, SetConcepto lo
     * deja en null y el movimiento queda sin concepto en el historial.
     */
    const CONCEPTO_INGRESO = 'Ingreso manual';

    /** El principio de todo rechazo de stock de esta misión (ver MargenesPorListaIaHelper::NO_SE_CARGO). */
    const NO_SE_CARGO = MargenesPorListaIaHelper::NO_SE_CARGO;

    /** Lo que queda en las observaciones del movimiento del stock inicial. */
    const OBSERVACION_STOCK_INICIAL = 'Stock inicial cargado por el asistente';

    /** Lo que queda en las observaciones del ajuste del stock total de un artículo que ya existe. */
    const OBSERVACION_STOCK_TOTAL = 'Stock del artículo ajustado por el asistente';

    /**
     * Permiso para editar el stock: el input de stock del Listado se dibuja con
     * `can('article.edit_stock')` (src/components/listado/components/StockInput.vue:5) y el botón de
     * movimiento, igual (table-props/stock-btn/Index.vue:7).
     */
    const PERMISO = 'article.edit_stock';

    /**
     * El permiso acotado a la sucursal de la persona. La pantalla de stock por sucursal lo mira
     * ANTES que el general (table-props/address-stock/Index.vue:27-38): con él, la persona solo
     * puede tocar el depósito que tiene asignado en su ficha (`users.address_id`). Se espeja tal
     * cual, porque un empleado de una sucursal que pueda mover stock de otra es justo lo que ese
     * permiso existe para impedir.
     */
    const PERMISO_SOLO_SU_SUCURSAL = 'article.edit_stock_only_sucursal';

    /**
     * 🔴 EL NOMBRE EXACTO DEL CONCEPTO, Y NO SE TOCA. Es el string que
     * `CheckFromAddress::get_amount_for_from_address()` (`:99-104`) compara para invertir el signo en
     * el depósito de origen, y también el que `CheckToAddress::CONCEPTOS_QUE_REPARTEN` (`:22`) mira
     * para dejar que el movimiento abra un depósito. Escrito de cualquier otra forma —con tilde, con
     * mayúscula distinta, en plural— el movimiento queda SIN concepto y el stock se suma en los dos
     * depósitos. Es el mismo literal que manda el modal de la pantalla
     * (listado/modals/address-movement/Index.vue:273) y el que siembra
     * `ConceptoStockMovementSeeder` (13º del array).
     */
    const CONCEPTO_MOVIMIENTO = 'Mov manual entre depositos';

    /** Los tres modos de `proponer_stock_en_deposito`. */
    const MODO_SUMAR = 'sumar';

    const MODO_RESTAR = 'restar';

    const MODO_FIJAR = 'fijar';

    /**
     * Cuarto modo, sólo para consolidar (asistente-diario-20261213, M1): el depósito nombrado queda con la
     * SUMA de todos los depósitos del artículo y los demás en 0. No lleva cantidad.
     */
    const MODO_JUNTAR = 'juntar';

    /** Tope de candidatos que se ofrecen cuando un nombre es ambiguo. */
    const TOPE_CANDIDATOS = 10;

    /** T2, S4 (asistente-diario-20261216): hasta cuántos minutos atrás tiene que estar lo que dijo la persona para respaldar un negativo. */
    const MINUTOS_DEL_RESPALDO_DEL_NEGATIVO = 30;

    /** Lo que el modelo tiene que hacer cuando un stock quedaría en negativo y nadie lo pidió: preguntar. */
    const QUE_HACER_CON_EL_NEGATIVO = 'Si la persona quiere dejarlo en negativo, preguntáselo y, si lo confirma con sus palabras, volvé a llamar con permitir_negativo true; si no, decile cuánto hay y cuánto puede quitar.';

    /** Columnas del artículo que hacen falta: las mismas que usa PropuestaFotoArticuloIaHelper, más el stock. */
    const COLUMNAS = ['id', 'user_id', 'name', 'bar_code', 'provider_code', 'stock'];

    /**
     * Ruta de la SPA donde se ve el stock por depósito: el Listado de artículos.
     *
     * Es el `name` de la ruta en `router/index.js` de empresa-spa (`/listado-de-articulos`), que es
     * 'article'. Hasta el 10/10/2026 decía 'listado', que no existe en el router: "Ver en el
     * Listado" dejaba la pantalla en blanco (misión ver-en-del-asistente-refresca-destino). Las
     * tarjetas ya confirmadas con 'listado' las traduce la SPA (AccionCard.vue).
     */
    const RUTA_LISTADO = 'article';

    // =====================================================================================
    // (a) Mover stock entre depósitos
    // =====================================================================================

    /**
     * Herramienta proponer_movimiento_de_stock.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  articulo|articulo_id*, cantidad*, desde*, hacia*, observaciones, reemplaza_a
     * @return array
     */
    public static function proponer_movimiento(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input): array
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)
            && !PermisosIaHelper::puede($contexto->persona, self::PERMISO_SOLO_SU_SUCURSAL)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('movimientos de stock'));
        }

        $articulo = self::resolver_articulo($contexto, $input, 'de qué artículo querés mover stock');

        if (RespuestaDeCargaIa::es_negativa($articulo)) {

            return $articulo;
        }

        $depositos = self::depositos_del_dueno($contexto->owner_id);

        /*
         * 🔴 Con CERO depósitos el texto decía "tiene una sola sucursal", que es falso y además no
         * dice qué hacer (ronda de correcciones de la misión alta-por-agente-margen-y-stock,
         * 29/9/2026). En demo3 un error de stock sin salida se leyó como "ya está": este dice que no
         * se movió nada y manda a la herramienta que sí carga el stock total.
         */
        if (!count($depositos)) {

            return RespuestaDeCargaIa::error(
                'No se movió nada: este negocio no tiene depósitos ni sucursales cargadas, así que no hay entre cuáles mover stock. '
                . 'Para cargarle o sacarle stock al artículo, usá proponer_stock_en_deposito sin deposito (deja el stock total del artículo).'
            );
        }

        if (count($depositos) < 2) {

            return RespuestaDeCargaIa::error(
                'No se movió nada: este negocio tiene una sola sucursal cargada, así que no hay entre qué depósitos mover stock.'
            );
        }

        $desde = self::resolver_deposito($contexto, $depositos, EntradaDeCargaIa::texto($input, 'desde'), 'de qué depósito sale el stock');

        if (RespuestaDeCargaIa::es_negativa($desde)) {

            return $desde;
        }

        $hacia = self::resolver_deposito($contexto, $depositos, EntradaDeCargaIa::texto($input, 'hacia'), 'a qué depósito entra el stock');

        if (RespuestaDeCargaIa::es_negativa($hacia)) {

            return $hacia;
        }

        if ((int) $desde->id === (int) $hacia->id) {

            return RespuestaDeCargaIa::error('El depósito de origen y el de destino son el mismo: decime a cuál otro va.');
        }

        $cantidad = EntradaDeCargaIa::monto_positivo(
            EntradaDeCargaIa::valor($input, 'cantidad'),
            'La cantidad a mover tiene que ser un número mayor a 0.'
        );

        if (is_array($cantidad)) {

            return $cantidad;
        }

        $cantidad = round((float) $cantidad, 2);

        $pivots = self::pivots_del_articulo($articulo->id);

        /*
         * 🔴 LA GUARDA DE CheckFromAddress, DICHA COMO UNA RESPUESTA Y NO COMO UN MOVIMIENTO ROTO.
         * Sin fila en el depósito de origen, el movimiento sumaría en el destino y no restaría en
         * ningún lado (ver el 🔴 del docblock de la clase). La salida es la otra herramienta, que es
         * la única que puede abrir un depósito.
         */
        if (!array_key_exists((int) $desde->id, $pivots)) {

            return RespuestaDeCargaIa::error(
                'El artículo "' . self::nombre_de_articulo($articulo) . '" no tiene stock cargado en ' . self::nombre_de_deposito($desde)
                . ', así que no hay de dónde sacarlo. Si lo que querés es cargarle stock a ese depósito, usá proponer_stock_en_deposito.'
            );
        }

        $stock_origen = (float) $pivots[(int) $desde->id]['amount'];

        $aviso = null;

        if ($cantidad > $stock_origen) {

            $aviso = self::numero($stock_origen) . ' es todo lo que hay en ' . self::nombre_de_deposito($desde)
                . ': moviendo ' . self::numero($cantidad) . ' ese depósito queda en ' . self::numero($stock_origen - $cantidad) . '.';
        }

        $observaciones = EntradaDeCargaIa::texto($input, 'observaciones');

        $payload = self::payload_de_movimiento($articulo, $cantidad, $desde, $hacia, $observaciones);

        $renglones = [
            ['etiqueta' => 'Artículo', 'valor' => self::nombre_de_articulo($articulo)],
            ['etiqueta' => 'Cantidad', 'valor' => self::numero($cantidad)],
            ['etiqueta' => 'Desde', 'valor' => self::nombre_de_deposito($desde) . ' (hoy ' . self::numero($stock_origen) . ')'],
            ['etiqueta' => 'Hacia', 'valor' => self::nombre_de_deposito($hacia) . ' (hoy ' . self::numero(self::amount_de($pivots, $hacia->id)) . ')'],
        ];

        if ($observaciones !== '') {

            $renglones[] = ['etiqueta' => 'Observaciones', 'valor' => $observaciones];
        }

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_MOVIMIENTO_STOCK,
            self::clave_movimiento($articulo->id, $desde->id, $hacia->id),
            ['payload' => $payload, 'esperado' => [
                'article_id'      => (int) $articulo->id,
                'from_address_id' => (int) $desde->id,
                'to_address_id'   => (int) $hacia->id,
                'cantidad'        => $cantidad,
            ]],
            ['titulo' => 'Movimiento de stock', 'renglones' => $renglones, 'aviso' => $aviso],
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        $resumen = self::numero($cantidad) . ' de ' . self::nombre_de_articulo($articulo)
            . ' de ' . self::nombre_de_deposito($desde) . ' a ' . self::nombre_de_deposito($hacia);

        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen, self::extra_de_la_eleccion());
    }

    /**
     * Identidad del movimiento para el reemplazo: el mismo artículo entre los mismos dos depósitos.
     * Una corrección ("no, eran 5") pisa la tarjeta; otro artículo o el camino inverso, no.
     *
     * @param  int  $article_id
     * @param  int  $from_address_id
     * @param  int  $to_address_id
     * @return string
     */
    public static function clave_movimiento($article_id, $from_address_id, $to_address_id): string
    {
        return 'movimiento_stock:' . (int) $article_id . ':' . (int) $from_address_id . ':' . (int) $to_address_id;
    }

    /**
     * Registra el movimiento por `StockMovementController::store()`, con el payload guardado al
     * proponer, y CONFIRMA el resultado leyendo el pivot después.
     *
     * 🔴 POR QUÉ SE VUELVE A LEER EL STOCK. `store()` devuelve `response(null, 201)` pase lo que
     * pase: con el artículo borrado en el medio, con el concepto sin resolver, con el pivot que no
     * se pudo abrir. Un 201 de ese endpoint NO es la prueba de que algo se movió, y el defecto más
     * grave del diagnóstico de demo3 fue justamente el agente anunciando cargas que no existían. Lo
     * único que prueba que el movimiento pasó es el pivot: se lee antes, se llama, se lee después y
     * se compara contra lo esperado.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageAction  $accion
     * @return array  resultado {texto, ruta}
     *
     * @throws AccionIaException
     */
    public static function ejecutar_movimiento(ContextoDeCargaIa $contexto, AiMessageAction $accion): array
    {
        $datos = is_array($accion->datos) ? $accion->datos : [];

        $payload = isset($datos['payload']) && is_array($datos['payload']) ? $datos['payload'] : [];

        $esperado = isset($datos['esperado']) && is_array($datos['esperado']) ? $datos['esperado'] : [];

        $persona = self::persona_autenticada($contexto, 'El movimiento de stock');

        $articulo = self::articulo_de_la_tarjeta($contexto, isset($esperado['article_id']) ? $esperado['article_id'] : 0);

        self::verificar_permiso_de_ejecucion($contexto, [
            isset($esperado['from_address_id']) ? (int) $esperado['from_address_id'] : 0,
            isset($esperado['to_address_id']) ? (int) $esperado['to_address_id'] : 0,
        ]);

        $desde_id = isset($esperado['from_address_id']) ? (int) $esperado['from_address_id'] : 0;
        $hacia_id = isset($esperado['to_address_id']) ? (int) $esperado['to_address_id'] : 0;
        $cantidad = isset($esperado['cantidad']) ? (float) $esperado['cantidad'] : 0.0;

        if ($desde_id <= 0 || $hacia_id <= 0 || $cantidad <= 0) {

            throw new AccionIaException(422, 'La tarjeta del movimiento está incompleta. Pedímela de nuevo.');
        }

        self::verificar_depositos($contexto, [$desde_id, $hacia_id]);

        $antes = self::pivots_del_articulo($articulo->id);

        if (!array_key_exists($desde_id, $antes)) {

            throw new AccionIaException(422, 'El artículo ya no tiene stock cargado en el depósito de origen. Pedime el movimiento de nuevo.');
        }

        $request = Request::create('/api/stock-movement', 'POST', $payload);
        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(function () use ($persona) {
            return $persona;
        });

        app(StockMovementController::class)->store($request);

        $despues = self::pivots_del_articulo($articulo->id);

        $origen_antes = self::amount_de($antes, $desde_id);
        $origen_despues = self::amount_de($despues, $desde_id);
        $destino_antes = self::amount_de($antes, $hacia_id);
        $destino_despues = self::amount_de($despues, $hacia_id);

        /*
         * 🔴 Las dos comparaciones que denuncian la trampa 1: si el concepto no se hubiera resuelto,
         * el origen quedaría IGUAL o incluso más alto (se suma en los dos lados) en vez de bajar.
         * La tolerancia es de centavos, por el decimal(12,2) del pivot.
         */
        if (abs(($origen_antes - $cantidad) - $origen_despues) > 0.01
            || abs(($destino_antes + $cantidad) - $destino_despues) > 0.01) {

            throw new AccionIaException(
                422,
                'El sistema no registró el movimiento como corresponde: ' . self::nombre_de_deposito_por_id($desde_id)
                . ' quedó en ' . self::numero($origen_despues) . ' y el destino en ' . self::numero($destino_despues)
                . '. No lo doy por hecho: revisalo en el Listado antes de volver a pedírmelo.'
            );
        }

        return [
            'texto' => 'Movimiento de ' . self::numero($cantidad) . ' registrado: ' . self::nombre_de_deposito_por_id($desde_id)
                . ' quedó en ' . self::numero($origen_despues) . ' y ' . self::nombre_de_deposito_por_id($hacia_id)
                . ' en ' . self::numero($destino_despues),
            'ruta'  => [
                'name'   => self::RUTA_LISTADO,
                'params' => new \stdClass(),
                'texto'  => 'Ver en el Listado',
            ],
        ];
    }

    /**
     * El payload de `POST api/stock-movement`, clave por clave como lo manda el modal "Movimiento de
     * depósitos" de la pantalla (listado/modals/address-movement/Index.vue:266-274).
     *
     * `article_variant_id` va en 0 (que `getArticleVariantId()` lee como null) porque el asistente no
     * trabaja con variantes: el modal de la pantalla sí las ofrece, y ese es su camino.
     *
     * @param  \App\Models\Article  $articulo
     * @param  float  $cantidad
     * @param  \App\Models\Address  $desde
     * @param  \App\Models\Address  $hacia
     * @param  string  $observaciones
     * @return array<string, mixed>
     */
    public static function payload_de_movimiento(Article $articulo, $cantidad, Address $desde, Address $hacia, $observaciones): array
    {
        return [
            'model_id'                     => (int) $articulo->id,
            // 🔴 SIEMPRE POSITIVO: el signo del origen lo pone CheckFromAddress por el concepto.
            'amount'                       => (float) $cantidad,
            'observations'                 => $observaciones,
            'from_address_id'              => (int) $desde->id,
            'to_address_id'                => (int) $hacia->id,
            'article_variant_id'           => 0,
            'concepto_stock_movement_name' => self::CONCEPTO_MOVIMIENTO,
        ];
    }

    // =====================================================================================
    // (b) El stock de UN depósito
    // =====================================================================================

    /**
     * Herramienta proponer_stock_en_deposito.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje
     * @param  array  $input  articulo|articulo_id*, deposito*, cantidad*, modo, reemplaza_a
     * @return array
     */
    public static function proponer_stock_en_deposito(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input): array
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)
            && !PermisosIaHelper::puede($contexto->persona, self::PERMISO_SOLO_SU_SUCURSAL)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('el stock de los depósitos'));
        }

        $articulo = self::resolver_articulo($contexto, $input, 'de qué artículo querés cambiar el stock');

        if (RespuestaDeCargaIa::es_negativa($articulo)) {

            return $articulo;
        }

        $depositos = self::depositos_del_dueno($contexto->owner_id);

        /*
         * Misión asistente-diario-20261213 (M1): «juntar» es pasar todo a un depósito, así que necesita al menos
         * dos. Con cero o una sucursal no hay con quién juntar: se dice, en vez de caer en "modo inválido".
         * `los_demas_en_cero` con cero o un depósito sí se ignora (más abajo): no hay otros que poner en 0.
         */
        if (count($depositos) < 2 && EntradaDeCargaIa::texto($input, 'modo') === self::MODO_JUNTAR) {

            return self::rechazo(
                'este negocio no tiene más de una sucursal, así que no hay otros depósitos con quién juntar el stock. '
                . 'Si querés dejar el artículo en un número, usá modo "fijar" con la cantidad.'
            );
        }

        /*
         * 🔴 Misión alta-por-agente-margen-y-stock (29/9/2026): un negocio SIN depósitos ya no corta
         * con "el stock se edita sobre el total del artículo" —que el modelo leyó como "ya está" en
         * demo3 y le afirmó al dueño una carga que no existía—: arma la tarjeta del stock TOTAL.
         */
        if (!count($depositos)) {

            return self::proponer_stock_total($contexto, $mensaje, $input, $articulo);
        }

        /*
         * Misión sucursal-siempre (23/10/2026, D12): con UNA sola sucursal el dueño ve el stock como un
         * total (la interfaz de sucursales aparece desde la segunda, D1), así que no se le pregunta "¿a
         * qué depósito?": si no nombró ninguno, va la tarjeta del stock TOTAL, que al confirmar escribe
         * en la única sucursal si el artículo ya reparte (D3/D15) o en el total si todavía no.
         */
        if (count($depositos) === 1) {

            /*
             * 🔴 Misión asistente-truvari-pedidos-fallidos (13/11/2026, B2): con UNA sola sucursal va
             * al total AUNQUE llegue `deposito`. En Truvari el modelo mandó «Florida» —un nombre que
             * salió del ejemplo de la descripción de esta herramienta y que no existe en ese negocio—,
             * resolver_deposito() contestó «No encontré ningún depósito…» y el asistente le preguntó
             * al dueño a qué depósito iban los 6 que pidió. Con un solo depósito no hay nada que
             * elegir. Se saca `deposito` del input porque proponer_stock_total() lo rechaza (es su
             * guarda del negocio SIN depósitos).
             */
            unset($input['deposito']);

            return self::proponer_stock_total($contexto, $mensaje, $input, $articulo);
        }

        $deposito = self::resolver_deposito($contexto, $depositos, EntradaDeCargaIa::texto($input, 'deposito'), 'en qué depósito');

        if (RespuestaDeCargaIa::es_negativa($deposito)) {

            return $deposito;
        }

        /*
         * Misión asistente-diario-20261213 (M1): «dejá todo en X» / «pasá todo a X» es UNA tarjeta que deja el
         * depósito nombrado con su número y todos los demás del artículo en 0.
         */
        if (self::pide_consolidar($input)) {

            return self::proponer_stock_consolidado($contexto, $mensaje, $input, $articulo, $deposito);
        }

        // T2 (S4): un número negativo no se rechaza acá: lo resuelve negativo_pedido() con lo que ya se sabe del final.
        $modo_y_cantidad = self::modo_y_cantidad($input, '', true);

        if (RespuestaDeCargaIa::es_negativa($modo_y_cantidad)) {

            return $modo_y_cantidad;
        }

        list($modo, $cantidad) = $modo_y_cantidad;

        // P2 (V3): «4 cajas» de un artículo que se vende por caja son 4, no 24.
        list($cantidad, $aviso_de_cajas, $caja_de) = self::cajas_dichas($contexto, $mensaje, $articulo, $cantidad);

        $pivots = self::pivots_del_articulo($articulo->id);

        $actual = self::amount_de($pivots, $deposito->id);

        /*
         * 🔴 ACÁ SE TAPA LA TRAMPA 2. `pivot.amount` es el stock FINAL, no un delta: "sumale 10"
         * mandado como 10 deja el depósito EN 10. El modo lo dice la herramienta y la cuenta se hace
         * acá, con el número que hay hoy leído del pivot en esta misma vuelta.
         */
        if ($modo === self::MODO_SUMAR) {

            $final = $actual + $cantidad;

        } elseif ($modo === self::MODO_RESTAR) {

            $final = $actual - $cantidad;

        } else {

            $final = $cantidad;
        }

        $final = round($final, 2);

        // T2 (S4): el negativo se arma sólo si la persona lo pidió con sus palabras; si no, se dice la verdad y se pregunta.
        $negativo = self::negativo_pedido($contexto, $mensaje, $input, $modo, $cantidad, $actual, $final, 'el stock de ' . self::nombre_de_deposito($deposito));

        if (RespuestaDeCargaIa::es_negativa($negativo)) {

            return $negativo;
        }

        $abre_deposito = !array_key_exists((int) $deposito->id, $pivots);

        $payload = self::payload_de_stock_en_deposito($articulo, $depositos, $pivots, $deposito->id, $final);

        $renglones = [
            ['etiqueta' => 'Artículo', 'valor' => self::nombre_de_articulo($articulo)],
            ['etiqueta' => 'Depósito', 'valor' => self::nombre_de_deposito($deposito)],
            ['etiqueta' => 'Stock', 'valor' => self::numero($actual) . ' → ' . self::numero($final) . self::en_cajas($final, $caja_de)],
        ];

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_STOCK_DEPOSITO,
            self::clave_deposito($articulo->id, $deposito->id),
            /*
             * ⚠️ `payload` queda guardado como registro de lo que se propuso, pero al confirmar NO
             * se usa: se rearma con los números de ese momento. Ver el 🔴 de
             * ejecutar_stock_en_deposito(). Lo que manda al ejecutar es `esperado`.
             *
             * 🔴 Y `esperado` GUARDA EL PEDIDO, NO SOLO SU RESULTADO: el `modo` y la `cantidad` son
             * lo que la persona dijo ("sumale 10"), y con modo `sumar` o `restar` eso es un DELTA
             * que se vuelve a resolver al confirmar. `final` queda como lo que la tarjeta PROMETIÓ,
             * para poder contar la diferencia si el stock se movió en el medio.
             */
            ['payload' => $payload, 'esperado' => array_merge([
                'article_id' => (int) $articulo->id,
                'address_id' => (int) $deposito->id,
                'modo'       => $modo,
                'cantidad'   => $cantidad,
                'final'      => $final,
            ], $negativo['esperado'])],
            [
                'titulo'    => 'Stock en un depósito',
                'renglones' => $renglones,
                'aviso'     => self::juntar_avisos(self::juntar_avisos($negativo['aviso'], $abre_deposito
                    ? 'Este artículo todavía no tenía stock en ' . self::nombre_de_deposito($deposito) . ': el depósito se le abre con esta carga.'
                    : null), $aviso_de_cajas),
            ],
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        $resumen = self::nombre_de_articulo($articulo) . ' en ' . self::nombre_de_deposito($deposito)
            . ': ' . self::numero($actual) . ' → ' . self::numero($final) . self::en_cajas($final, $caja_de);

        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen, self::extra_de_la_eleccion(array_merge(self::extra_de_otros_depositos($depositos, $pivots, $deposito), $negativo['extra'])));
    }

    // =====================================================================================
    // (b bis) Todo el stock en UN depósito (asistente-diario-20261213, M1)
    // =====================================================================================

    /**
     * true si la persona pidió dejar todo en un depósito: modo `juntar` o `los_demas_en_cero` verdadero.
     *
     * @param  array  $input
     * @return bool
     */
    protected static function pide_consolidar(array $input): bool
    {
        if (EntradaDeCargaIa::texto($input, 'modo') === self::MODO_JUNTAR) {

            return true;
        }

        $valor = EntradaDeCargaIa::valor($input, 'los_demas_en_cero');

        // El modelo a veces manda "true" como texto: se acepta el booleano y esas formas explícitas.
        return $valor === true || in_array(strtolower(trim((string) $valor)), ['true', '1', 'si', 'sí'], true);
    }

    /**
     * La tarjeta que deja TODO el stock del artículo en un depósito: el nombrado queda con su número y
     * todos los demás depósitos del artículo en 0. Un renglón por depósito tocado y el total del artículo.
     *
     * Modos: `juntar` (el destino queda con la suma actual de todos), o sumar / restar / fijar sobre el
     * destino como siempre. Un depósito sin fila en el pivot no se abre; sólo se abre el destino.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje
     * @param  array  $input
     * @param  \App\Models\Article  $articulo
     * @param  \App\Models\Address  $deposito  El destino, ya resuelto y con permiso.
     * @return array
     */
    protected static function proponer_stock_consolidado(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input, Article $articulo, Address $deposito): array
    {
        $depositos = self::depositos_del_dueno($contexto->owner_id);

        $pivots = self::pivots_del_articulo($articulo->id);

        // Lo que se pidió: juntar no lleva cantidad; los demás modos sí y se validan como siempre.
        $modo = EntradaDeCargaIa::texto($input, 'modo');

        $cantidad = 0.0;

        $caja_de = null;

        $aviso_de_cajas = null;

        if ($modo !== self::MODO_JUNTAR) {

            $modo_y_cantidad = self::modo_y_cantidad($input, 'el stock de un depósito no puede quedar en un número negativo.');

            if (RespuestaDeCargaIa::es_negativa($modo_y_cantidad)) {

                return $modo_y_cantidad;
            }

            list($modo, $cantidad) = $modo_y_cantidad;

            list($cantidad, $aviso_de_cajas, $caja_de) = self::cajas_dichas($contexto, $mensaje, $articulo, $cantidad);
        }

        // Los depósitos que se tocan: el destino y todos los demás con fila en el pivot.
        $otros = self::otros_con_fila($depositos, $pivots, $deposito->id);

        // Con el permiso por sucursal, ninguno de los otros puede ser ajeno: se nombra el primero que no puede.
        foreach ($otros as $otro) {

            if (!self::puede_en_deposito($contexto->persona, $otro->id)) {

                return RespuestaDeCargaIa::error(
                    'Tu usuario solo puede tocar el stock de la sucursal que tiene asignada, y para dejar todo en '
                    . self::nombre_de_deposito($deposito) . ' habría que tocar ' . self::nombre_de_deposito($otro) . ', que no es esa.'
                );
            }
        }

        $actual = self::amount_de($pivots, $deposito->id);

        $total_antes = self::stock_de_los_pivots($pivots);

        $final = self::final_del_consolidado($modo, $cantidad, $actual, $total_antes);

        if ($final < 0) {

            return RespuestaDeCargaIa::error(
                $modo === self::MODO_JUNTAR
                    ? 'La suma del stock de todos los depósitos es ' . self::numero($total_antes) . ': no se puede juntar en un solo depósito un número negativo. Corregí primero los negativos.'
                    : 'En ' . self::nombre_de_deposito($deposito) . ' quedaría en ' . self::numero($final) . ', y el stock de un depósito no puede quedar negativo.'
            );
        }

        $abre_deposito = !array_key_exists((int) $deposito->id, $pivots);

        $payload = self::payload_de_stock_en_deposito($articulo, $depositos, $pivots, $deposito->id, $final, true);

        $renglones = [['etiqueta' => 'Artículo', 'valor' => self::nombre_de_articulo($articulo)]];

        $renglones[] = [
            'etiqueta' => self::nombre_de_deposito($deposito),
            'valor'    => self::numero($actual) . ' → ' . self::numero($final) . self::en_cajas($final, $caja_de),
        ];

        $otros_ids = [];

        foreach ($otros as $otro) {

            $otros_ids[(string) (int) $otro->id] = 0;

            $stock_otro = self::amount_de($pivots, $otro->id);

            // Un depósito que ya está en 0 no cambia: no ensucia la tarjeta.
            if (abs($stock_otro) > 0.0001) {

                $renglones[] = ['etiqueta' => self::nombre_de_deposito($otro), 'valor' => self::numero($stock_otro) . ' → 0'];
            }
        }

        $renglones[] = ['etiqueta' => 'Total del artículo', 'valor' => self::numero($total_antes) . ' → ' . self::numero($final)];

        $aviso_total = abs($total_antes - $final) > 0.0001
            ? 'El total del artículo pasa de ' . self::numero($total_antes) . ' a ' . self::numero($final) . '.'
            : null;

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_STOCK_DEPOSITO,
            self::clave_deposito($articulo->id, $deposito->id),
            /*
             * `esperado` guarda el PEDIDO (modo y cantidad) y la marca `los_demas_en_cero`: al confirmar se
             * relee todo y se recalcula (ver ejecutar_stock_consolidado). `otros` son los depósitos que la
             * tarjeta iba a dejar en 0, para poder decir si entre la tarjeta y el sí apareció otro.
             */
            ['payload' => $payload, 'esperado' => [
                'article_id'        => (int) $articulo->id,
                'address_id'        => (int) $deposito->id,
                'modo'              => $modo,
                'cantidad'          => $cantidad,
                'final'             => $final,
                'total_antes'       => round($total_antes, 2),
                'los_demas_en_cero' => true,
                'otros'             => $otros_ids,
            ]],
            [
                'titulo'    => 'Stock en un solo depósito',
                'renglones' => $renglones,
                'aviso'     => self::juntar_avisos(
                    self::juntar_avisos($abre_deposito
                        ? 'Este artículo todavía no tenía stock en ' . self::nombre_de_deposito($deposito) . ': el depósito se le abre con esta carga.'
                        : null, $aviso_total),
                    $aviso_de_cajas
                ),
            ],
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        $resumen = self::nombre_de_articulo($articulo) . ': todo el stock en ' . self::nombre_de_deposito($deposito)
            . ' (' . self::numero($actual) . ' → ' . self::numero($final) . '), los demás depósitos en 0. Total: '
            . self::numero($total_antes) . ' → ' . self::numero($final);

        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen, self::extra_de_la_eleccion());
    }

    /**
     * El stock que queda en el destino de una consolidación.
     *
     * @param  string  $modo  juntar | sumar | restar | fijar
     * @param  float  $cantidad
     * @param  float  $actual  Lo que el destino tiene ahora.
     * @param  float  $total  La suma de todos los depósitos del artículo ahora.
     * @return float
     */
    protected static function final_del_consolidado($modo, $cantidad, $actual, $total): float
    {
        if ($modo === self::MODO_JUNTAR) {

            return round((float) $total, 2);
        }

        if ($modo === self::MODO_SUMAR) {

            return round((float) $actual + (float) $cantidad, 2);
        }

        if ($modo === self::MODO_RESTAR) {

            return round((float) $actual - (float) $cantidad, 2);
        }

        return round((float) $cantidad, 2);
    }

    /**
     * Los depósitos del negocio, distintos del destino, en los que el artículo tiene fila en el pivot.
     *
     * @param  \Illuminate\Support\Collection|array  $depositos
     * @param  array  $pivots
     * @param  int  $destino_id
     * @return array<int,\App\Models\Address>
     */
    protected static function otros_con_fila($depositos, array $pivots, $destino_id): array
    {
        $otros = [];

        foreach ($depositos as $deposito) {

            if ((int) $deposito->id !== (int) $destino_id && array_key_exists((int) $deposito->id, $pivots)) {

                $otros[] = $deposito;
            }
        }

        return $otros;
    }

    /**
     * La suma del `amount` de todos los pivots.
     *
     * @param  array  $pivots
     * @return float
     */
    protected static function stock_de_los_pivots(array $pivots): float
    {
        $total = 0.0;

        foreach ($pivots as $pivot) {

            $total += (float) $pivot['amount'];
        }

        return round($total, 2);
    }

    /**
     * Lo que se le suma a la respuesta de la tarjeta de UN depósito cuando el artículo tiene stock distinto
     * de cero en otros: `otros_depositos` y la nota para el modelo. Vacío si no hay otros con stock.
     *
     * @param  \Illuminate\Support\Collection|array  $depositos
     * @param  array  $pivots
     * @param  \App\Models\Address  $deposito  El que la tarjeta cambia.
     * @return array
     */
    protected static function extra_de_otros_depositos($depositos, array $pivots, Address $deposito): array
    {
        $lista = [];

        $textos = [];

        foreach (self::otros_con_fila($depositos, $pivots, $deposito->id) as $otro) {

            $stock = self::amount_de($pivots, $otro->id);

            if (abs($stock) <= 0.0001) {

                continue;
            }

            $lista[] = ['deposito' => self::nombre_de_deposito($otro), 'stock' => $stock];

            $textos[] = self::nombre_de_deposito($otro) . ' (' . self::numero($stock) . ')';
        }

        if (!count($lista)) {

            return [];
        }

        return [
            'otros_depositos'      => $lista,
            'nota_otros_depositos' => 'Esta tarjeta cambia sólo ' . self::nombre_de_deposito($deposito) . '; ' . implode(', ', $textos)
                . ' quedan como están. Si la persona pidió dejar todo en un depósito, volvé a llamar con los_demas_en_cero true '
                . 'y reemplaza_a esta tarjeta. Si no, decile que los demás depósitos no cambian.',
        ];
    }

    /**
     * Identidad del cambio de stock para el reemplazo: el mismo artículo en el mismo depósito.
     *
     * @param  int  $article_id
     * @param  int  $address_id
     * @return string
     */
    public static function clave_deposito($article_id, $address_id): string
    {
        return 'stock_deposito:' . (int) $article_id . ':' . (int) $address_id;
    }

    /**
     * El `modo` y la `cantidad` de proponer_stock_en_deposito, validados: [modo, cantidad] o la
     * respuesta negativa. Es la misma validación para un depósito y para el stock total.
     *
     * @param  array  $input
     * @param  string  $motivo_si_negativo  El texto cuando "fijar" viene con un número negativo.
     * @param  bool  $deja_pasar_el_negativo  true (T2, S4): "fijar" con un negativo no se rechaza acá; lo resuelve negativo_pedido().
     * @return array
     */
    protected static function modo_y_cantidad(array $input, $motivo_si_negativo, $deja_pasar_el_negativo = false)
    {
        $modo = EntradaDeCargaIa::texto($input, 'modo');

        if ($modo === '') {

            $modo = self::MODO_FIJAR;
        }

        if (!in_array($modo, [self::MODO_SUMAR, self::MODO_RESTAR, self::MODO_FIJAR], true)) {

            return self::rechazo('el modo tiene que ser "sumar", "restar" o "fijar".');
        }

        $cantidad = EntradaDeCargaIa::valor($input, 'cantidad');

        if (EntradaDeCargaIa::vacio($cantidad)) {

            return RespuestaDeCargaIa::faltan(['cuántas unidades']);
        }

        /*
         * El mismo parser que el stock inicial (última ronda de correcciones, 29/9/2026): con
         * is_numeric/(float), "1.000" se leía como 1 y "15 unidades" no se entendía. Ver
         * cantidad_de_stock() y MargenesPorListaIaHelper::numero_escrito_a_punto().
         */
        $cantidad = self::cantidad_de_stock($cantidad);

        if (is_null($cantidad)) {

            return self::rechazo('la cantidad tiene que ser un número.');
        }

        if ($modo !== self::MODO_FIJAR && $cantidad <= 0) {

            return self::rechazo('la cantidad a ' . $modo . ' tiene que ser un número mayor a 0.');
        }

        if ($modo === self::MODO_FIJAR && $cantidad < 0 && !$deja_pasar_el_negativo) {

            return self::rechazo($motivo_si_negativo);
        }

        return [$modo, $cantidad];
    }

    // =====================================================================================
    // (b ter) Un stock que queda en NEGATIVO, sólo si la persona lo pidió (asistente-diario-20261216, T2, S4)
    // =====================================================================================

    /**
     * true si el modelo mandó `permitir_negativo` (el booleano, o «true», «1», «si», «sí» como texto).
     *
     * @param  array  $input
     * @return bool
     */
    protected static function pide_negativo(array $input): bool
    {
        $valor = EntradaDeCargaIa::valor($input, 'permitir_negativo');

        return $valor === true || in_array(strtolower(trim((string) $valor)), ['true', '1', 'si', 'sí'], true);
    }

    /**
     * Decide qué pasa cuando el stock FINAL (de un depósito o el total) queda por debajo de cero.
     *
     * 🔴 San Cayetano, conversación 118: Ernesto pidió «que queden en negativo 13» y el asistente se negó cinco veces diciendo
     * que «el sistema no lo permite». Es falso: es una regla del asistente (las ventas y el movimiento de la pantalla sí dejan
     * negativos). Sin `permitir_negativo` se rechaza diciendo cuánto quedaría; con él pero sin respaldo en las palabras de la
     * persona (respaldo_del_negativo()) es `faltan`, sin tarjeta; con respaldo, la tarjeta lleva el aviso, `permite_negativo`
     * (al confirmar no se corta) y `requiere_confirmacion` (espera el sí en todos los modos de confianza).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input
     * @param  string  $modo  sumar | restar | fijar
     * @param  float  $cantidad
     * @param  float  $actual  Lo que hay ahora.
     * @param  float  $final  Lo que quedaría.
     * @param  string  $donde  «el stock de Pje. Carmen Frías» / «el stock del artículo».
     * @return array  La respuesta negativa, o ['aviso' => ?string, 'esperado' => array, 'extra' => array] (vacíos si el final no es negativo).
     */
    protected static function negativo_pedido(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input, $modo, $cantidad, $actual, $final, $donde): array
    {
        if ($final >= 0) {
            return ['aviso' => null, 'esperado' => [], 'extra' => []];
        }

        if (!self::pide_negativo($input)) {
            return self::rechazo(
                $modo === self::MODO_RESTAR
                    ? ucfirst($donde) . ' está en ' . self::numero($actual) . ': restando ' . self::numero($cantidad) . ' quedaría en ' . self::numero($final) . ' (negativo). ' . self::QUE_HACER_CON_EL_NEGATIVO
                    : 'Dejar ' . $donde . ' en ' . self::numero($final) . ' es dejarlo en negativo. ' . self::QUE_HACER_CON_EL_NEGATIVO
            );
        }

        if (!self::respaldo_del_negativo($contexto, $mensaje, $final)) {
            return RespuestaDeCargaIa::faltan([
                'que la persona confirme con sus palabras que quiere dejar ' . $donde . ' en ' . self::numero($final) . ' (en negativo): preguntale si lo quiere en negativo y esperá su respuesta, sin volver a llamar antes',
            ]);
        }

        return [
            'aviso'    => '⚠ Queda en NEGATIVO: ' . self::numero($final) . '. Lo pediste así; confirmalo sólo si es lo que querés.',
            'esperado' => ['permite_negativo' => true],
            'extra'    => ['requiere_confirmacion' => true],
        ];
    }

    /**
     * true si LA PERSONA (nunca el asistente) respaldó ESTE negativo en esta conversación, en los últimos MINUTOS_DEL_RESPALDO_DEL_NEGATIVO minutos
     * (ronda 2, H3, más estricto): un mensaje suyo que lo pide con el MISMO número (dice_el_negativo()), o «negativo» sin número sólo si es su ÚLTIMO
     * mensaje y es un pedido; un mensaje posterior que se retracta o pide otra cosa lo anula (anula_el_negativo()); o un «sí» corto, que sea su ÚLTIMO
     * mensaje, a una pregunta del asistente sobre dejarlo en negativo. En la duda es false.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant del turno: sólo cuentan los mensajes anteriores.
     * @param  float  $final
     * @return bool
     */
    protected static function respaldo_del_negativo(ContextoDeCargaIa $contexto, AiMessage $mensaje, $final): bool
    {
        if (is_null($contexto->conversation) || empty($mensaje->id)) {
            return false;
        }

        try {
            $desde = Carbon::now()->subMinutes(self::MINUTOS_DEL_RESPALDO_DEL_NEGATIVO);

            $de_la_persona = AiMessage::where('ai_conversation_id', (int) $contexto->conversation->id)
                ->where('rol', 'user')->where('id', '<', (int) $mensaje->id)
                ->orderBy('id', 'DESC')->limit(10)->get(['id', 'contenido', 'created_at'])->values();

            foreach ($de_la_persona as $indice => $dicho) {
                if ($dicho->created_at < $desde || !self::dice_el_negativo($dicho->contenido, $final, $indice === 0)) {
                    continue;
                }

                $anulado = false;

                for ($posterior = 0; $posterior < $indice; $posterior++) {
                    $anulado = $anulado || self::anula_el_negativo($de_la_persona[$posterior]->contenido);
                }

                if (!$anulado) {
                    return true;
                }
            }

            $ultimo = $de_la_persona->first();

            if (is_null($ultimo) || $ultimo->created_at < $desde || !\App\Http\Controllers\Helpers\asistente_ia\ConfirmacionDeterministaIaHelper::es_afirmacion($ultimo->contenido)) {
                return false;
            }

            return self::pregunta_por_el_negativo(AiMessage::where('ai_conversation_id', (int) $contexto->conversation->id)
                ->where('rol', 'assistant')->where('id', '<', (int) $ultimo->id)->orderBy('id', 'DESC')->value('contenido'));

        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * true si un mensaje POSTERIOR al respaldo lo anula: se retracta («no, dejá», «mejor no lo dejes así») o pide otra cosa («ahora quitá…», «otro»).
     *
     * @param  string|null  $texto
     * @return bool
     */
    protected static function anula_el_negativo($texto): bool
    {
        $normalizado = \App\Http\Controllers\Helpers\asistente_ia\PedidosCortosIaHelper::normalizar((string) $texto);

        return preg_match('/\bno\b[ ,]+(?:deja|dejes|dejalo|dejemos|hagas)|mejor no|olvidate|olvida|cancel|sin pasarte|que no quede|no quiero|\b(?:ahora|otro|otra|tambien|ademas)\b/u', $normalizado) === 1;
    }

    /**
     * true si el texto de la persona pide ESTE negativo. Cada «negativo» sin una negación cerca (5 palabras antes o 2 después) cuenta así:
     *  - con un número pegado («en negativo 13», «13 negativo»), sólo si es igual al final;
     *  - sin número, sólo en el ÚLTIMO mensaje de la persona y si no es una queja o un saldo («me aparece en negativo», «saldo negativo», «está mal»).
     * «menos N» / «-N» con N igual al final también vale; un «-13» pegado a una letra o a un dígito (PERF-13, 2026-12-13) es un código o una fecha.
     * No cuenta lo que está dentro de una pregunta.
     *
     * @param  string|null  $texto
     * @param  float  $final
     * @param  bool  $es_el_ultimo  Si es el último mensaje de la persona.
     * @return bool
     */
    protected static function dice_el_negativo($texto, $final, $es_el_ultimo = false): bool
    {
        $texto = str_replace(['−', '–', '—'], '-', (string) $texto);

        // Lo que está entre ¿…? o termina en «?» pregunta: no es un pedido.
        $sin_preguntas = (string) preg_replace(['/¿[^?]*\??/u', '/[^.!?¿\n]*\?/u'], ' ', $texto);

        $normalizado = \App\Http\Controllers\Helpers\asistente_ia\PedidosCortosIaHelper::normalizar($sin_preguntas);

        $numero_igual = function ($dicho) use ($final) {
            $numero = self::cantidad_de_stock($dicho);

            return !is_null($numero) && abs(abs((float) $final) - $numero) < 0.01;
        };

        $negacion = '/^(?:no|nunca|jamas|sin|ni|tampoco|evita|evites|evitar|ningun|ninguno)$/u';

        foreach (preg_split('/[,.;:!\n]+/u', $normalizado) as $clausula) {
            $palabras = preg_split('/[^a-z0-9]+/u', $clausula, -1, PREG_SPLIT_NO_EMPTY);

            foreach ($palabras as $posicion => $palabra) {
                if (strpos($palabra, 'negativ') !== 0) {
                    continue;
                }

                $cerca = array_merge(array_slice($palabras, max(0, $posicion - 5), min(5, $posicion)), array_slice($palabras, $posicion + 1, 2));

                if (count(array_filter($cerca, function ($otra) use ($negacion) {
                    return preg_match($negacion, $otra) === 1;
                })) || strpos($clausula, 'nada de') !== false) {
                    continue;
                }

                // Un número pegado al «negativo»: tiene que ser el del final.
                $pegado = null;

                if ($posicion > 0 && preg_match('/^\d+(?:[.,]\d+)?$/', $palabras[$posicion - 1])) {
                    $pegado = $palabras[$posicion - 1];
                } elseif (isset($palabras[$posicion + 1]) && preg_match('/^\d+$/', $palabras[$posicion + 1])) {
                    $pegado = $palabras[$posicion + 1];
                }

                if (!is_null($pegado)) {
                    if ($numero_igual($pegado)) {
                        return true;
                    }

                    continue;
                }

                if ($es_el_ultimo && !preg_match('/\b(?:aparece|aparecen|figura|figuran|saldo|mal|error|esta en negativo|estan en negativo|me sale)\b/u', $clausula)) {
                    return true;
                }
            }
        }

        preg_match_all('/\bmenos\s+(\d+(?:[.,]\d+)?)(?!\d)/u', $normalizado, $con_menos);
        preg_match_all('/(?<![\w\-\/.,])-(\d+(?:[.,]\d+)?)(?![\w\-\/]|[.,]\d)/u', $normalizado, $con_signo);

        foreach (array_merge($con_menos[1], $con_signo[1]) as $dicho) {
            if ($numero_igual($dicho)) {
                return true;
            }
        }

        return false;
    }

    /**
     * true si el mensaje del asistente TERMINA con UNA pregunta que ofrece el negativo (sin alternativas «o», sin negación):
     * sólo entonces un «sí» es el permiso. «¿Querés que lo deje en 0 o que revise con soporte?» no lo es, aunque el mensaje
     * explique que no se puede dejar en negativo.
     *
     * @param  string|null  $texto
     * @return bool
     */
    protected static function pregunta_por_el_negativo($texto): bool
    {
        $texto = trim((string) $texto);

        if (!preg_match_all('/¿([^?]*)\?/u', $texto, $preguntas, PREG_OFFSET_CAPTURE) || !count($preguntas[1])) {

            return false;
        }

        $ultima = end($preguntas[0]);

        // Lo que hay después de la última pregunta tiene que ser, a lo sumo, un cierre corto.
        if (mb_strlen(trim(substr($texto, $ultima[1] + strlen($ultima[0])))) > 3) {

            return false;
        }

        $pregunta = \App\Http\Controllers\Helpers\asistente_ia\PedidosCortosIaHelper::normalizar(end($preguntas[1])[0]);

        return strpos($pregunta, 'negativ') !== false && !preg_match('/\b(o|u|no|sin|nunca|ni)\b/u', $pregunta);
    }

    // =====================================================================================
    // (c) El stock TOTAL de un artículo, en un negocio sin depósitos
    // =====================================================================================

    /**
     * La tarjeta del stock total de un artículo que ya existe, en un negocio SIN depósitos (misión
     * alta-por-agente-margen-y-stock, 29/9/2026). Es la misma TIPO_STOCK_DEPOSITO con
     * `address_id = 0` y `sin_depositos = true`, para que el ejecutor tome su camino.
     *
     * Por qué el mismo tipo y no uno nuevo: la persona pidió lo mismo ("cargale 15 unidades más"),
     * la tarjeta se ve igual y se confirma igual, y un tipo nuevo obligaría a tocar
     * AiMessageAction, los modos de confianza y la SPA para algo que es la misma operación con un
     * depósito menos. Las tarjetas viejas (`address_id > 0`, sin `sin_depositos`) siguen su camino.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje
     * @param  array  $input
     * @param  \App\Models\Article  $articulo
     * @return array
     */
    protected static function proponer_stock_total(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input, Article $articulo): array
    {
        /*
         * 🔴 "No se cargó nada:" al principio, y qué hacer (ronda de correcciones del 29/9/2026). El
         * error viejo de este mismo caso —"el stock se edita sobre el total del artículo"— lo leyó
         * DeepSeek en demo3 como "ya quedaron cargadas". Ningún rechazo de esta herramienta puede
         * leerse como un hecho cumplido.
         */
        if (EntradaDeCargaIa::texto($input, 'deposito') !== '') {

            return self::rechazo(
                'este negocio no tiene depósitos ni sucursales cargadas, así que el stock va al total del artículo. Volvé a llamar sin deposito.'
            );
        }

        /*
         * El stock total se toca con el permiso general: en la ficha el botón de stock se dibuja
         * con can('article.edit_stock') (StockInput.vue / stock-btn). El "solo su sucursal" no
         * alcanza: acá no hay ninguna sucursal que sea la suya. Con UNA sola sucursal (D12), en
         * cambio, el total ES el de esa sucursal: alcanza con poder tocarla.
         */
        if (!self::puede_tocar_el_total($contexto)) {

            return self::rechazo(
                'tu usuario solo puede tocar el stock de la sucursal que tiene asignada, y este negocio no tiene sucursales: el stock del artículo lo carga alguien con permiso para editar el stock.'
            );
        }

        $motivo = self::motivo_si_no_lleva_stock_total($articulo->id);

        if (!is_null($motivo)) {

            return self::rechazo($motivo);
        }

        $modo_y_cantidad = self::modo_y_cantidad($input, '', true);

        if (RespuestaDeCargaIa::es_negativa($modo_y_cantidad)) {

            return $modo_y_cantidad;
        }

        list($modo, $cantidad) = $modo_y_cantidad;

        // P2 (V3): «4 cajas» de un artículo que se vende por caja son 4, no 24.
        list($cantidad, $aviso_de_cajas, $caja_de) = self::cajas_dichas($contexto, $mensaje, $articulo, $cantidad);

        $crudo = DB::table('articles')->where('id', (int) $articulo->id)->value('stock');

        $actual = is_null($crudo) ? 0.0 : (float) $crudo;

        if ($modo === self::MODO_SUMAR) {

            $final = $actual + $cantidad;

        } elseif ($modo === self::MODO_RESTAR) {

            $final = $actual - $cantidad;

        } else {

            $final = $cantidad;
        }

        $final = round($final, 2);

        // T2 (S4): igual que en un depósito, el negativo sólo si la persona lo pidió con sus palabras.
        $negativo = self::negativo_pedido($contexto, $mensaje, $input, $modo, $cantidad, $actual, $final, 'el stock del artículo');

        if (RespuestaDeCargaIa::es_negativa($negativo)) {

            return $negativo;
        }

        /*
         * Sin cambio no hay tarjeta (ronda de correcciones del 29/9/2026): "5 → 5" es una carga que
         * no carga nada, y confirmarla le haría creer a la persona que algo se movió. Un artículo
         * que NO llevaba stock (null) y queda en 0 sí es un cambio: empieza a llevarlo.
         */
        if (!is_null($crudo) && abs($final - $actual) < 0.01) {

            return self::rechazo(
                'el stock de "' . self::nombre_de_articulo($articulo) . '" ya está en ' . self::numero($actual) . ', así que no hay nada para cambiar.'
            );
        }

        $unidades_individuales = DB::table('articles')->where('id', (int) $articulo->id)->value('unidades_individuales');

        $renglones = [
            ['etiqueta' => 'Artículo', 'valor' => self::nombre_de_articulo($articulo)],
            [
                'etiqueta' => 'Stock total',
                'valor'    => (is_null($crudo) ? 'sin stock cargado' : self::numero($actual)) . ' → ' . self::texto_de_cantidad($final, $unidades_individuales) . self::en_cajas($final, $caja_de),
            ],
        ];

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_STOCK_DEPOSITO,
            self::clave_deposito($articulo->id, 0),
            /*
             * Igual que la tarjeta de un depósito: `esperado` guarda el PEDIDO (modo y cantidad),
             * que con sumar o restar es un delta que se vuelve a resolver al confirmar, y `final` es
             * lo que la tarjeta prometió. Ver el 🔴 de ejecutar_stock_en_deposito().
             */
            ['esperado' => array_merge([
                'article_id'    => (int) $articulo->id,
                'address_id'    => 0,
                'sin_depositos' => true,
                'modo'          => $modo,
                'cantidad'      => $cantidad,
                'final'         => $final,
            ], $negativo['esperado'])],
            [
                'titulo'    => 'Stock del artículo',
                'renglones' => $renglones,
                'aviso'     => self::juntar_avisos(self::juntar_avisos($negativo['aviso'], is_null(Address::unica_sucursal_de($contexto->owner_id))
                    ? 'Este negocio no tiene sucursales: el stock se carga sobre el total del artículo.'
                    : null), $aviso_de_cajas),
            ],
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        $resumen = self::nombre_de_articulo($articulo) . ', stock total: ' . self::numero($actual) . ' → ' . self::texto_de_cantidad($final, $unidades_individuales) . self::en_cajas($final, $caja_de);

        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen, self::extra_de_la_eleccion($negativo['extra']));
    }

    /**
     * Deja el stock TOTAL del artículo en el número de la tarjeta, moviendo la DIFERENCIA con
     * `StockMovementController::crear()` —el mismo camino que la masiva del Listado y el botón
     * "Asignar Stock"—, y lo confirma releyendo `articles.stock`.
     *
     * 🔴 SE MUEVE LA DIFERENCIA Y NO SE ESCRIBE LA COLUMNA: el stock tiene historial
     * (`stock_movements`), avisos de reposición y sincronización a Tienda Nube y Mercado Libre
     * colgando del movimiento. Escribir `articles.stock` a mano sería un stock sin historia.
     *
     * 🔴 `sin_unidades_individuales` A PROPÓSITO: la persona dice unidades del Listado, no bultos.
     * Sin la marca, `check_unidades_individuales()` multiplica un "Ingreso manual" por las unidades
     * del bulto y "cargale 15" en un artículo de 12 por caja cargaría 180. Es el mismo criterio que
     * MasiveUpdateHelper::aplicar_stock_por_movimiento().
     *
     * 🔴 ATÓMICO SIN TRANSACCIÓN PROPIA, y a propósito (ronda de correcciones del 29/9/2026): el tipo
     * TIPO_STOCK_DEPOSITO NO es de dos etapas (EjecutorAccionesIaHelper::TIPOS_DE_DOS_ETAPAS), así que
     * esto corre adentro de la transacción con candado del ejecutor. Cualquier excepción —la de la
     * relectura de abajo, o una que lance crear() después de CheckGlobalStock— revierte el movimiento
     * y el stock sumado: un 422 acá es literalmente "no se cargó nada". Lo prueba
     * 62_Correcciones_de_alta_con_margen_y_stock_Test. Si este tipo pasara algún día a dos etapas,
     * esto necesita su propio DB::transaction, como cargar_stock_inicial().
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\User  $persona
     * @param  \App\Models\Article  $articulo
     * @param  array  $esperado
     * @return array
     *
     * @throws AccionIaException
     */
    protected static function ejecutar_stock_total(ContextoDeCargaIa $contexto, $persona, Article $articulo, array $esperado): array
    {
        if (!self::puede_tocar_el_total($contexto)) {

            throw new AccionIaException(422, self::NO_SE_CARGO . 'tu usuario no tiene permiso para editar el stock del artículo.');
        }

        $motivo = self::motivo_si_no_lleva_stock_total($articulo->id);

        if (!is_null($motivo)) {

            throw new AccionIaException(422, self::NO_SE_CARGO . $motivo);
        }

        $crudo = DB::table('articles')->where('id', (int) $articulo->id)->value('stock');

        $antes = is_null($crudo) ? 0.0 : (float) $crudo;

        $prometido = isset($esperado['final']) ? (float) $esperado['final'] : 0.0;

        $final = self::final_al_confirmar($esperado, $antes, $prometido, 0, 'el artículo');

        if (is_null($crudo) && abs($final) < 0.0001) {

            /*
             * Un artículo que no llevaba stock (null) y queda en 0 no necesita movimiento: se
             * escribe la columna, que es lo único que cambia. Mismo caso y misma salida que la
             * masiva del Listado.
             */
            DB::table('articles')->where('id', (int) $articulo->id)->update(['stock' => 0]);

        } else {

            $delta = round($final - $antes, 2);

            if (abs($delta) >= 0.01) {

                (new StockMovementController())->crear([
                    'model_id'                     => (int) $articulo->id,
                    'amount'                       => $delta,
                    'concepto_stock_movement_name' => self::CONCEPTO_INGRESO,
                    'observations'                 => self::OBSERVACION_STOCK_TOTAL,
                    'sin_unidades_individuales'    => true,
                ], false, $contexto->owner, (int) $persona->id);
            }
        }

        $despues = self::stock_total($articulo->id);

        if (abs($final - $despues) > 0.01) {

            throw new AccionIaException(
                422,
                self::NO_SE_CARGO . 'el sistema no dejó el stock donde corresponde (el artículo iba a quedar en ' . self::numero($despues)
                . ' y tenía que quedar en ' . self::numero($final) . '), así que no se guardó ningún movimiento. Revisalo en el Listado.'
            );
        }

        $texto = 'Stock de ' . self::nombre_de_articulo($articulo) . ' actualizado: ' . self::numero($antes) . ' → ' . self::numero($despues)
            . self::en_cajas_con_botellas($despues, self::caja_de_articulo($contexto, $articulo));

        // Mismo 🔴 que en un depósito: si el número no es el de la tarjeta, se dice por qué.
        if (abs($despues - $prometido) > 0.01) {

            $texto .= '. Ojo: la tarjeta decía que iba a quedar en ' . self::numero($prometido)
                . ', pero el stock del artículo cambió entre que te la mostré y que la confirmaste, '
                . 'así que apliqué lo que pediste sobre lo que había ahora. Contá los números de arriba, no el de la tarjeta';
        }

        return [
            'texto' => $texto,
            'ruta'  => [
                'name'   => self::RUTA_LISTADO,
                'params' => new \stdClass(),
                'texto'  => 'Ver en el Listado',
            ],
        ];
    }

    /**
     * El motivo por el que el stock de este artículo NO se puede llevar como un total, o null.
     *
     *   - Con variantes, el stock es la suma de las variantes (setArticleStockFromAddresses lo
     *     recalcula): un total escrito se pisaría en el próximo movimiento.
     *   - Con depósitos (un negocio que tuvo sucursales y las borró puede dejar alguno colgado), el
     *     movimiento sin depósito no toca nada: CheckGlobalStock solo actúa sin depósitos.
     *
     * @param  int  $article_id
     * @return string|null
     */
    protected static function motivo_si_no_lleva_stock_total($article_id)
    {
        $modelo = Article::find((int) $article_id);

        if (is_null($modelo)) {

            return 'el artículo ya no existe entre los tuyos.';
        }

        if ($modelo->article_variants()->count()) {

            return 'el stock de un artículo con variantes se carga variante por variante desde el Listado: por acá no lo toco.';
        }

        /*
         * Un solo criterio para "reparte" (misión sucursal-siempre, D12): el artículo tiene filas vivas.
         * Con UNA sola sucursal un artículo que reparte SÍ lleva el total: el total es lo que hay en esa
         * sucursal, y el movimiento sin depósito lo escribe ahí (la red del motor, D3). Con dos o más,
         * como siempre: se carga en su depósito.
         */
        if ($modelo->addresses()->count() && is_null(Address::unica_sucursal_de($modelo->user_id))) {

            return 'este artículo tiene el stock repartido por depósitos: se carga en su depósito, no sobre el total.';
        }

        return null;
    }

    /**
     * ¿La persona puede tocar el stock TOTAL de un artículo? Con el permiso general siempre. Con "solo su
     * sucursal", solo si el negocio tiene UNA sola sucursal y es la suya (D12 de la misión
     * sucursal-siempre: con una sola sucursal el total es el de esa sucursal).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @return bool
     */
    protected static function puede_tocar_el_total(ContextoDeCargaIa $contexto): bool
    {
        if (PermisosIaHelper::puede($contexto->persona, self::PERMISO)) {

            return true;
        }

        $unica = Address::unica_sucursal_de($contexto->owner_id);

        return !is_null($unica)
            && PermisosIaHelper::puede($contexto->persona, self::PERMISO_SOLO_SU_SUCURSAL)
            && self::puede_en_deposito($contexto->persona, $unica->id);
    }

    /**
     * `articles.stock` leído de la fila en este instante (null cuenta como 0).
     *
     * @param  int  $article_id
     * @return float
     */
    protected static function stock_total($article_id): float
    {
        $stock = DB::table('articles')->where('id', (int) $article_id)->value('stock');

        return is_null($stock) ? 0.0 : (float) $stock;
    }

    // =====================================================================================
    // (d) El stock INICIAL de un artículo que se da de alta
    // =====================================================================================

    /**
     * Resuelve el stock inicial que la persona dictó en el alta (misión alta-por-agente-margen-y-stock,
     * 29/9/2026): ['cantidad' => float, 'address_id' => int|null, 'deposito' => string|null] o la
     * respuesta negativa.
     *
     *   - Permiso: `article.edit_stock` o `article.edit_stock_only_sucursal` (y con el segundo, solo
     *     su propia sucursal: puede_en_deposito()).
     *   - Sin depósitos: va al total del artículo (`address_id` null). Nombrar un depósito es un
     *     error claro, no se ignora.
     *   - Con depósitos: el nombrado; si no, el de quien escribe (`users.address_id`), el marcado
     *     como `default_address`, o el único; si hay que elegir, `faltan` con las opciones.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $cantidad
     * @param  mixed  $deposito_texto
     * @return array
     */
    public static function resolver_stock_inicial(ContextoDeCargaIa $contexto, $cantidad, $deposito_texto)
    {
        $persona = $contexto->persona;

        if (!PermisosIaHelper::puede($persona, self::PERMISO) && !PermisosIaHelper::puede($persona, self::PERMISO_SOLO_SU_SUCURSAL)) {

            return self::rechazo('tu usuario no tiene permiso para cargar stock, así que el alta no puede llevar stock inicial. Volvé a proponerla sin stock_inicial si la persona quiere el artículo igual.');
        }

        $numero = self::cantidad_de_stock($cantidad);

        if (is_null($numero) || $numero <= 0) {

            return self::rechazo('el stock inicial tiene que ser un número de unidades mayor a 0 (por ejemplo 20).');
        }

        $deposito_texto = is_scalar($deposito_texto) ? trim((string) $deposito_texto) : '';

        $depositos = self::depositos_del_dueno($contexto->owner_id);

        if (!count($depositos)) {

            if ($deposito_texto !== '') {

                return self::rechazo('este negocio no tiene depósitos ni sucursales cargadas, así que el stock inicial va al total del artículo. Volvé a llamar sin deposito.');
            }

            // Ver proponer_stock_total(): el total se toca con el permiso general.
            if (!PermisosIaHelper::puede($persona, self::PERMISO)) {

                return self::rechazo(
                    'tu usuario solo puede tocar el stock de la sucursal que tiene asignada, y este negocio no tiene sucursales: el stock inicial lo carga alguien con permiso para editar el stock. Volvé a proponer el alta sin stock_inicial si la persona quiere el artículo igual.'
                );
            }

            return ['cantidad' => $numero, 'address_id' => null, 'deposito' => null];
        }

        if ($deposito_texto !== '') {

            $deposito = self::resolver_deposito($contexto, $depositos, $deposito_texto, 'en qué depósito entra el stock inicial');

            if (RespuestaDeCargaIa::es_negativa($deposito)) {

                /*
                 * resolver_deposito() es compartido con el movimiento y con el stock de un depósito, y
                 * sus textos ("No encontré ningún depósito…", "Tu usuario solo puede tocar…") no dicen
                 * si algo quedó. En el camino del stock inicial se les antepone "No se cargó nada:"
                 * (última ronda de correcciones, 29/9/2026); los otros dos caminos quedan como estaban.
                 */
                if (!empty($deposito['error']) && strpos((string) $deposito['error'], self::NO_SE_CARGO) !== 0) {

                    $deposito['error'] = self::NO_SE_CARGO . (string) $deposito['error'];
                }

                return $deposito;
            }

        } else {

            $deposito = self::deposito_por_defecto($contexto, $depositos);

            if (is_null($deposito)) {

                $opciones = [];

                foreach ($depositos as $uno) {

                    if (self::puede_en_deposito($persona, $uno->id)) {

                        $opciones[] = ['nombre' => self::nombre_de_deposito($uno)];
                    }
                }

                /*
                 * Un `faltan` sin opciones es una pregunta sin respuesta posible (ronda de correcciones
                 * del 29/9/2026): pasa con un empleado con "solo su sucursal" que no tiene ninguna
                 * asignada en su ficha. Eso no se resuelve preguntando: se dice.
                 */
                if (!count($opciones)) {

                    return self::rechazo(
                        'tu usuario solo puede tocar el stock de la sucursal que tiene asignada, y no tiene ninguna asignada en su ficha. '
                        . 'El stock inicial lo carga alguien con permiso para editar el stock; volvé a proponer el alta sin stock_inicial si la persona quiere el artículo igual.'
                    );
                }

                return RespuestaDeCargaIa::faltan(['en qué depósito entra el stock inicial (todavía no se cargó nada)'], ['depositos' => $opciones]);
            }
        }

        return ['cantidad' => $numero, 'address_id' => (int) $deposito->id, 'deposito' => self::nombre_de_deposito($deposito)];
    }

    /**
     * El depósito del stock inicial cuando la persona no nombró ninguno: el de su ficha
     * (`users.address_id`), el marcado como `default_address`, o el único que haya. Siempre uno que
     * la persona pueda tocar (puede_en_deposito). null si hay que preguntar.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \Illuminate\Support\Collection  $depositos
     * @return \App\Models\Address|null
     */
    protected static function deposito_por_defecto(ContextoDeCargaIa $contexto, $depositos)
    {
        $persona = $contexto->persona;

        if (!is_null($persona) && !empty($persona->address_id)) {

            foreach ($depositos as $deposito) {

                if ((int) $deposito->id === (int) $persona->address_id && self::puede_en_deposito($persona, $deposito->id)) {

                    return $deposito;
                }
            }
        }

        foreach ($depositos as $deposito) {

            if (!empty($deposito->default_address) && self::puede_en_deposito($persona, $deposito->id)) {

                return $deposito;
            }
        }

        if (count($depositos) === 1 && self::puede_en_deposito($persona, $depositos[0]->id)) {

            return $depositos[0];
        }

        return null;
    }

    /**
     * Carga el stock inicial de un artículo RECIÉN CREADO. Devuelve null si quedó, o el motivo.
     *
     * Por el camino del botón "Asignar Stock" del Listado (`POST api/stock-movement` →
     * `StockMovementController::crear()`): un "Ingreso manual" con el depósito (o sin él), el
     * proveedor del artículo y una observación que dice de dónde salió. En un artículo recién creado
     * `CheckToAddress::puede_abrir_el_primer_deposito()` le abre el depósito, porque no hay stock
     * global que perder.
     *
     * 🔴 `sin_unidades_individuales = true`: la persona dijo unidades del Listado, no bultos. Ver el
     * 🔴 de ejecutar_stock_total().
     *
     * 🔴 NUNCA LANZA, y si falla el artículo NO se deshace: el alta ya pasó por el controller de la
     * pantalla (mismo 🔴 que la foto en AltaDeArticuloConFotoIaHelper). El resultado del alta dice
     * "pero el stock inicial NO se cargó (<motivo>)".
     *
     * 🔴 Y ES ATÓMICO: "falla" = NO QUEDÓ NADA ESCRITO (ronda de correcciones del 29/9/2026). El alta
     * es de dos etapas, así que acá no hay ninguna transacción del ejecutor alrededor: si algo lanzaba
     * después de CheckGlobalStock, el stock ya estaba sumado y el resultado decía "falló"; reintentar
     * lo duplicaba. Y si la relectura no cerraba, el movimiento quedaba escrito igual. Ahora crear() y
     * las dos relecturas van en UNA transacción: si la relectura no cierra se lanza ADENTRO (y se
     * revierte el movimiento), y la excepción recién se convierte en el motivo afuera.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\Article  $articulo
     * @param  float  $cantidad
     * @param  int|null  $address_id
     * @return string|null
     */
    public static function cargar_stock_inicial(ContextoDeCargaIa $contexto, Article $articulo, $cantidad, $address_id)
    {
        try {

            $persona = $contexto->persona;

            $cantidad = round((float) $cantidad, 2);

            $address_id = is_null($address_id) || (int) $address_id <= 0 ? null : (int) $address_id;

            if ($cantidad <= 0) {

                return 'la cantidad de la tarjeta no es válida';
            }

            /*
             * El permiso otra vez, al ejecutar: quien confirma puede no ser quien pidió, y entre la
             * tarjeta y el clic el permiso se pudo sacar.
             */
            if (is_null($address_id)) {

                if (!PermisosIaHelper::puede($persona, self::PERMISO)) {

                    return 'tu usuario no tiene permiso para editar el stock';
                }

            } else {

                if (!self::puede_en_deposito($persona, $address_id)) {

                    return 'tu usuario no puede tocar el stock de ese depósito';
                }

                $existe = Address::where('user_id', $contexto->owner_id)
                                    ->whereNull('buyer_id')
                                    ->where('id', $address_id)
                                    ->exists();

                if (!$existe) {

                    return 'el depósito de la tarjeta ya no existe';
                }
            }

            DB::transaction(function () use ($contexto, $articulo, $cantidad, $address_id, $persona) {

                $antes = self::stock_total($articulo->id);

                $pivot_antes = is_null($address_id) ? 0.0 : self::amount_de(self::pivots_del_articulo($articulo->id), $address_id);

                (new StockMovementController())->crear([
                    'model_id'                     => (int) $articulo->id,
                    'amount'                       => $cantidad,
                    'concepto_stock_movement_name' => self::CONCEPTO_INGRESO,
                    'to_address_id'                => $address_id,
                    'provider_id'                  => $articulo->provider_id,
                    'observations'                 => self::OBSERVACION_STOCK_INICIAL,
                    'sin_unidades_individuales'    => true,
                ], false, $contexto->owner, is_null($persona) ? null : (int) $persona->id);

                /*
                 * 🔴 Se relee, no se confía en crear(): con un artículo que no existe devuelve sin
                 * hacer nada, y un depósito que no se pudo abrir manda el movimiento al stock global.
                 * Lo único que prueba que el stock quedó es la fila; y si no quedó como tenía que
                 * quedar, se lanza ACÁ ADENTRO para que la transacción se lleve el movimiento.
                 */
                $despues = self::stock_total($articulo->id);

                if (abs(($antes + $cantidad) - $despues) > 0.01) {

                    throw new AccionIaException(422, 'el sistema no lo registró como corresponde: el stock del artículo iba a quedar en ' . self::numero($despues));
                }

                if (!is_null($address_id)) {

                    $pivot_despues = self::amount_de(self::pivots_del_articulo($articulo->id), $address_id);

                    if (abs(($pivot_antes + $cantidad) - $pivot_despues) > 0.01) {

                        throw new AccionIaException(422, 'el sistema no lo dejó en ' . self::nombre_de_deposito_por_id($address_id) . ': ese depósito iba a quedar en ' . self::numero($pivot_despues));
                    }
                }
            });

        } catch (AccionIaException $e) {

            return $e->getMessage();

        } catch (\Throwable $e) {

            Log::warning('PropuestaStockIaHelper: no se pudo cargar el stock inicial del artículo recién creado', [
                'article_id' => (int) $articulo->id,
                'error'      => $e->getMessage(),
            ]);

            return 'falló el sistema al cargarlo y no quedó ningún movimiento';
        }

        return null;
    }

    /**
     * Una cantidad de stock a partir de lo que dijo la persona (20, "20", "20 unidades", "20,5",
     * "1.500 unidades"), o null si no se entiende. El punto de miles se lee como miles: ver
     * MargenesPorListaIaHelper::numero_escrito_a_punto().
     *
     * @param  mixed  $valor
     * @return float|null
     */
    public static function cantidad_de_stock($valor)
    {
        if (is_int($valor) || is_float($valor)) {

            return round((float) $valor, 2);
        }

        if (!is_string($valor)) {

            return null;
        }

        $texto = mb_strtolower(trim($valor));

        if (!preg_match('/^(-?\d+(?:[.,]\d+)*)\s*(unidades|unidad|uds\.?|u\.?|un\.?)?$/u', $texto, $partes)) {

            return null;
        }

        $numero = MargenesPorListaIaHelper::numero_escrito_a_punto($partes[1]);

        return is_numeric($numero) ? round((float) $numero, 2) : null;
    }

    /**
     * Lo que que_puedo_cargar de `article` le cuenta al modelo sobre los depósitos de ESTE negocio
     * (misión alta-por-agente-margen-y-stock, 29/9/2026): si tiene, cuáles, y dónde va el stock. Sin
     * esto el modelo no sabe, antes de proponer, si tiene que preguntar el depósito.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @return array
     */
    public static function para_que_puedo_cargar(ContextoDeCargaIa $contexto)
    {
        $nombres = [];

        foreach (self::depositos_del_dueno($contexto->owner_id) as $deposito) {

            $nombres[] = self::nombre_de_deposito($deposito);
        }

        if (!count($nombres)) {

            return [
                'tiene_depositos' => false,
                'el_stock_va'     => 'al total del artículo: stock_inicial en el alta, y para uno que ya existe proponer_stock_en_deposito SIN deposito.',
            ];
        }

        // Una sola sucursal (misión sucursal-siempre, D12): no hay que preguntar a cuál.
        if (count($nombres) === 1) {

            return [
                'tiene_depositos' => true,
                'depositos'       => $nombres,
                'el_stock_va'     => 'a su única sucursal (' . $nombres[0] . '), sin preguntar a cuál: stock_inicial en el alta y proponer_stock_en_deposito SIN deposito para uno que ya existe.',
            ];
        }

        return [
            'tiene_depositos' => true,
            'depositos'       => $nombres,
            'el_stock_va'     => 'a un depósito: stock_inicial (+ deposito si la persona lo dijo) en el alta, y proponer_stock_en_deposito con deposito para uno que ya existe.',
        ];
    }

    /**
     * Una cantidad de stock como texto para un renglón o un resultado ("20", "20,5").
     *
     * @param  float  $numero
     * @return string
     */
    public static function numero_legible($numero): string
    {
        return self::numero($numero);
    }

    /**
     * La cantidad del stock como la tiene que leer la persona ANTES de confirmar: "20", o "20 unidades
     * sueltas (no bultos de 12)" si el artículo se compra por bulto (ronda de correcciones del
     * 29/9/2026).
     *
     * 🔴 POR QUÉ SE DICE. El asistente NO multiplica por el bulto, a propósito (ver el 🔴 de
     * ejecutar_stock_total()): la persona dice unidades del Listado. Pero el botón "Asignar Stock" de
     * la ficha SÍ multiplica, así que alguien acostumbrado a la pantalla puede estar pensando en
     * cajas. La tarjeta lo dice con todas las letras y la persona decide antes del clic.
     *
     * @param  float  $cantidad
     * @param  mixed  $unidades_individuales  Unidades por bulto del artículo (o del alta), o null.
     * @return string
     */
    public static function texto_de_cantidad($cantidad, $unidades_individuales = null): string
    {
        $texto = self::numero($cantidad);

        if (is_numeric($unidades_individuales) && (float) $unidades_individuales > 1) {

            $texto .= ' unidades sueltas (no bultos de ' . self::numero($unidades_individuales) . ')';
        }

        return $texto;
    }

    /**
     * Un rechazo de las cargas de stock de esta misión: empieza SIEMPRE con "No se cargó nada:"
     * (ver MargenesPorListaIaHelper::NO_SE_CARGO: en demo3 un error de stock se leyó como un hecho).
     *
     * @param  string  $motivo
     * @param  array  $opciones
     * @return array
     */
    protected static function rechazo($motivo, array $opciones = [])
    {
        return RespuestaDeCargaIa::error(self::NO_SE_CARGO . $motivo, $opciones);
    }

    /**
     * Deja el stock del depósito en el número de la tarjeta, por
     * `ArticleController::update_addresses_stock()`, y lo confirma leyendo el pivot después.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageAction  $accion
     * @return array  resultado {texto, ruta}
     *
     * @throws AccionIaException
     */
    public static function ejecutar_stock_en_deposito(ContextoDeCargaIa $contexto, AiMessageAction $accion): array
    {
        $datos = is_array($accion->datos) ? $accion->datos : [];

        $esperado = isset($datos['esperado']) && is_array($datos['esperado']) ? $datos['esperado'] : [];

        $persona = self::persona_autenticada($contexto, 'El stock de un depósito');

        $articulo = self::articulo_de_la_tarjeta($contexto, isset($esperado['article_id']) ? $esperado['article_id'] : 0);

        /*
         * La tarjeta del stock TOTAL de un negocio sin depósitos (misión alta-por-agente-margen-y-stock,
         * 29/9/2026) va por su camino. Una tarjeta vieja no trae `sin_depositos` y sigue abajo, igual
         * que siempre.
         */
        if (!empty($esperado['sin_depositos'])) {

            return self::ejecutar_stock_total($contexto, $persona, $articulo, $esperado);
        }

        $address_id = isset($esperado['address_id']) ? (int) $esperado['address_id'] : 0;

        if ($address_id <= 0) {

            throw new AccionIaException(422, 'La tarjeta del stock está incompleta. Pedímela de nuevo.');
        }

        // M1 de asistente-diario-20261213: la tarjeta de «todo en un depósito» tiene su propio camino.
        if (!empty($esperado['los_demas_en_cero'])) {

            return self::ejecutar_stock_consolidado($contexto, $persona, $articulo, $esperado);
        }

        self::verificar_permiso_de_ejecucion($contexto, [$address_id]);

        self::verificar_depositos($contexto, [$address_id]);

        $prometido = isset($esperado['final']) ? (float) $esperado['final'] : 0.0;

        $pivots = self::pivots_del_articulo($articulo->id);

        $antes = self::amount_de($pivots, $address_id);

        /*
         * 🔴 EL PAYLOAD SE REARMA ACÁ, CON LOS NÚMEROS DE AHORA, Y NO SE USA EL QUE GUARDÓ LA
         * TARJETA. Es la otra cara de la trampa 2: el payload lleva TODOS los depósitos del
         * artículo, y `UpdateAddressesStockHelper` calcula, para cada uno, la diferencia contra lo
         * que hay. Entre proponer y confirmar pueden pasar horas: si en el medio se vendió algo de
         * OTRO depósito, el payload viejo lo "corregiría" a su número anterior — un ajuste de stock
         * que nadie pidió, en un depósito que la tarjeta ni nombra.
         *
         * 🔴 Y EL DEPÓSITO QUE SÍ CAMBIA TAMPOCO VA CON EL ABSOLUTO CONGELADO, CUANDO LO QUE LA
         * PERSONA PIDIÓ FUE UN DELTA. "Sumale 10" sobre Florida en 10 guarda `final = 20`; si en el
         * medio se venden 5 por Vender, confirmar con ese 20 le devuelve las 5 unidades vendidas y
         * la verificación de abajo daría OK, porque compararía 20 contra 20. El delta sigue siendo
         * válido —el dueño pidió "diez más", no "dejalo en veinte"—, así que con modo `sumar` o
         * `restar` el absoluto se RESUELVE ACÁ, sobre lo que hay ahora.
         *
         * Con modo `fijar` no: ahí el número que la persona confirmó ES el que quiere, y
         * recalcularlo no querría decir nada. Ese absoluto se respeta tal cual.
         */
        $final = self::final_al_confirmar($esperado, $antes, $prometido, $address_id);

        $payload = self::payload_de_stock_en_deposito(
            $articulo,
            self::depositos_del_dueno($contexto->owner_id),
            $pivots,
            $address_id,
            $final
        );

        $request = Request::create('/api/article-update-addresses', 'PUT', $payload);
        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(function () use ($persona) {
            return $persona;
        });

        app(ArticleController::class)->update_addresses_stock($request);

        $despues = self::amount_de(self::pivots_del_articulo($articulo->id), $address_id);

        if (abs($final - $despues) > 0.01) {

            throw new AccionIaException(
                422,
                'El sistema no dejó el stock donde corresponde: ' . self::nombre_de_deposito_por_id($address_id)
                . ' quedó en ' . self::numero($despues) . ' y tenía que quedar en ' . self::numero($final)
                . '. No lo doy por hecho: revisalo en el Listado.'
            );
        }

        $texto = 'Stock de ' . self::nombre_de_deposito_por_id($address_id) . ' actualizado: '
            . self::numero($antes) . ' → ' . self::numero($despues)
            . self::en_cajas_con_botellas($despues, self::caja_de_articulo($contexto, $articulo));

        // M1 de asistente-diario-20261213: lo que NO se tocó, dicho (si no, el modelo lo da por "todo en orden").
        $texto .= self::frase_de_los_demas_depositos($contexto, $articulo, $address_id);

        /*
         * 🔴 SI EL NÚMERO NO ES EL QUE DECÍA LA TARJETA, SE DICE. La persona leyó "10 → 20" y
         * terminó en 15 porque se vendieron 5 en el medio: el delta que pidió se respetó, pero el
         * renglón que ella miró quedó viejo. Callarlo sería dejar que el modelo repita el número de
         * la tarjeta, que es exactamente el defecto que esta misión vino a cerrar. El texto es lo
         * único que el modelo recibe, así que el motivo va acá.
         */
        if (abs($despues - $prometido) > 0.01) {

            $texto .= '. Ojo: la tarjeta decía que iba a quedar en ' . self::numero($prometido)
                . ', pero el stock de ese depósito cambió entre que te la mostré y que la confirmaste, '
                . 'así que apliqué lo que pediste sobre lo que había ahora. Contá los números de arriba, no el de la tarjeta';
        }

        return [
            'texto' => $texto,
            'ruta'  => [
                'name'   => self::RUTA_LISTADO,
                'params' => new \stdClass(),
                'texto'  => 'Ver en el Listado',
            ],
        ];
    }

    /**
     * «Los demás depósitos quedaron como estaban: A -60,25, B -2», o '' si los otros están en 0 o no hay.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\Article  $articulo
     * @param  int  $address_id  El depósito que la tarjeta cambió.
     * @return string  Con el punto y el espacio de adelante, listo para sumarlo al texto.
     */
    protected static function frase_de_los_demas_depositos(ContextoDeCargaIa $contexto, Article $articulo, $address_id): string
    {
        $pivots = self::pivots_del_articulo($articulo->id);

        $partes = [];

        foreach (self::otros_con_fila(self::depositos_del_dueno($contexto->owner_id), $pivots, $address_id) as $otro) {

            $stock = self::amount_de($pivots, $otro->id);

            if (abs($stock) > 0.0001) {

                $partes[] = self::nombre_de_deposito($otro) . ' ' . self::numero($stock);
            }
        }

        return count($partes) ? '. Los demás depósitos quedaron como estaban: ' . implode(', ', $partes) : '';
    }

    /**
     * Confirma la tarjeta de «todo el stock en un depósito»: relee los pivots de AHORA, arma UN payload con el
     * destino en su final y todos los demás en 0, hace UNA llamada a `update_addresses_stock` y VERIFICA cada
     * depósito. Si alguno no quedó donde corresponde corta con 422 y la transacción del ejecutor revierte todo.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\User  $persona
     * @param  \App\Models\Article  $articulo
     * @param  array  $esperado  Lo que guardó la tarjeta.
     * @return array  resultado {texto, ruta}
     *
     * @throws AccionIaException
     */
    protected static function ejecutar_stock_consolidado(ContextoDeCargaIa $contexto, $persona, Article $articulo, array $esperado): array
    {
        $address_id = (int) $esperado['address_id'];

        $depositos = self::depositos_del_dueno($contexto->owner_id);

        $pivots = self::pivots_del_articulo($articulo->id);

        // Los depósitos a tocar, con los pivots de AHORA (puede haber aparecido uno desde la tarjeta).
        $otros = self::otros_con_fila($depositos, $pivots, $address_id);

        $ids = [$address_id];

        foreach ($otros as $otro) {

            $ids[] = (int) $otro->id;
        }

        self::verificar_permiso_de_ejecucion($contexto, $ids);

        self::verificar_depositos($contexto, $ids);

        $prometido = isset($esperado['final']) ? (float) $esperado['final'] : 0.0;

        $modo = isset($esperado['modo']) ? (string) $esperado['modo'] : self::MODO_FIJAR;

        $total_antes = self::stock_de_los_pivots($pivots);

        $antes_destino = self::amount_de($pivots, $address_id);

        // juntar = la suma de ahora; sumar/restar = sobre lo de ahora; fijar = lo que se confirmó.
        $final = $modo === self::MODO_JUNTAR
            ? self::final_del_consolidado(self::MODO_JUNTAR, 0, $antes_destino, $total_antes)
            : self::final_al_confirmar($esperado, $antes_destino, $prometido, $address_id);

        if ($final < 0) {

            throw new AccionIaException(
                422,
                self::NO_SE_CARGO . 'la suma del stock cambió desde que armé la tarjeta y dejar todo en '
                . self::nombre_de_deposito_por_id($address_id) . ' lo dejaría en ' . self::numero($final) . '. Pedímelo de nuevo.'
            );
        }

        $payload = self::payload_de_stock_en_deposito($articulo, $depositos, $pivots, $address_id, $final, true);

        $request = Request::create('/api/article-update-addresses', 'PUT', $payload);
        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(function () use ($persona) {
            return $persona;
        });

        app(ArticleController::class)->update_addresses_stock($request);

        // Se verifica CADA depósito: el endpoint contesta 200 aunque no haya hecho nada.
        $pivots_despues = self::pivots_del_articulo($articulo->id);

        $despues_destino = self::amount_de($pivots_despues, $address_id);

        if (abs($final - $despues_destino) > 0.01) {

            throw new AccionIaException(
                422,
                'El sistema no dejó el stock donde corresponde: ' . self::nombre_de_deposito_por_id($address_id)
                . ' quedó en ' . self::numero($despues_destino) . ' y tenía que quedar en ' . self::numero($final)
                . '. No lo doy por hecho: revisalo en el Listado.'
            );
        }

        foreach ($otros as $otro) {

            $despues_otro = self::amount_de($pivots_despues, $otro->id);

            if (abs($despues_otro) > 0.01) {

                throw new AccionIaException(
                    422,
                    'El sistema no dejó el stock donde corresponde: ' . self::nombre_de_deposito($otro)
                    . ' quedó en ' . self::numero($despues_otro) . ' y tenía que quedar en 0. No lo doy por hecho: revisalo en el Listado.'
                );
            }
        }

        $partes = [self::nombre_de_deposito_por_id($address_id) . ' ' . self::numero($antes_destino) . ' → ' . self::numero($despues_destino)];

        foreach ($otros as $otro) {

            $partes[] = self::nombre_de_deposito($otro) . ' ' . self::numero(self::amount_de($pivots, $otro->id)) . ' → 0';
        }

        $total_despues = self::stock_de_los_pivots($pivots_despues);

        $texto = 'Todo el stock quedó en ' . self::nombre_de_deposito_por_id($address_id) . ': ' . implode('; ', $partes)
            . '. Total del artículo: ' . self::numero($total_antes) . ' → ' . self::numero($total_despues);

        /*
         * Si entre la tarjeta y el sí el stock se movió, se dice con las dos cifras: la persona leyó una
         * cuenta en la tarjeta y el resultado salió de los números de ahora.
         */
        $total_de_la_tarjeta = isset($esperado['total_antes']) ? (float) $esperado['total_antes'] : $total_antes;

        if (abs($total_antes - $total_de_la_tarjeta) > 0.01 || abs($final - $prometido) > 0.01) {

            $texto .= '. Ojo: el stock cambió entre que te mostré la tarjeta y que la confirmaste (el total era '
                . self::numero($total_de_la_tarjeta) . ' y era ' . self::numero($total_antes) . ' al confirmar; la tarjeta decía que '
                . self::nombre_de_deposito_por_id($address_id) . ' iba a quedar en ' . self::numero($prometido) . ' y quedó en '
                . self::numero($despues_destino) . '). Contá los números de arriba, no los de la tarjeta';
        }

        return [
            'texto' => $texto,
            'ruta'  => [
                'name'   => self::RUTA_LISTADO,
                'params' => new \stdClass(),
                'texto'  => 'Ver en el Listado',
            ],
        ];
    }

    /**
     * El stock FINAL que se va a escribir, resuelto en el momento de confirmar.
     *
     * Con modo `sumar` o `restar`, sobre lo que el depósito tiene AHORA: lo que la persona pidió es
     * un delta y el delta sigue valiendo aunque el stock se haya movido. Con modo `fijar`, el
     * absoluto que ella confirmó, tal cual.
     *
     * ⚠️ Una tarjeta vieja (de antes de este arreglo) no tiene `modo` ni `cantidad` guardados: ahí
     * se cae al absoluto prometido, que es exactamente lo que hacía antes. Es el único
     * comportamiento posible con esos datos, y deja de pasar en cuanto la tarjeta se pide de nuevo.
     *
     * @param  array  $esperado
     * @param  float  $antes  Lo que el depósito tiene ahora.
     * @param  float  $prometido  El absoluto que dijo la tarjeta.
     * @param  int  $address_id  Para el texto del rechazo.
     * @param  string|null  $donde  Para el texto del rechazo cuando no es un depósito ("el artículo",
     *                              el stock total de un negocio sin depósitos).
     * @return float
     *
     * @throws AccionIaException  422 si el delta dejaría el depósito en negativo.
     */
    protected static function final_al_confirmar(array $esperado, $antes, $prometido, $address_id, $donde = null): float
    {
        $modo = isset($esperado['modo']) ? (string) $esperado['modo'] : '';

        $cantidad = isset($esperado['cantidad']) ? (float) $esperado['cantidad'] : 0.0;

        if ($cantidad <= 0 || !in_array($modo, [self::MODO_SUMAR, self::MODO_RESTAR], true)) {

            return (float) $prometido;
        }

        $final = $modo === self::MODO_SUMAR
            ? (float) $antes + $cantidad
            : (float) $antes - $cantidad;

        $final = round($final, 2);

        /*
         * El mismo corte que al proponer, revisado de nuevo: entre la tarjeta y el clic el depósito
         * pudo bajar, y restar sobre ese número nuevo puede dejarlo negativo. Se corta con el
         * motivo en vez de escribir un stock imposible.
         */
        // T2 (S4): una tarjeta que la persona pidió en negativo (con sus palabras, al proponer) no se corta acá.
        if ($final < 0 && empty($esperado['permite_negativo'])) {

            throw new AccionIaException(
                422,
                self::NO_SE_CARGO . 'en ' . (is_null($donde) ? self::nombre_de_deposito_por_id($address_id) : $donde) . ' ahora hay ' . self::numero($antes)
                . ' (cambió desde que armé la tarjeta): restarle ' . self::numero($cantidad)
                . ' lo dejaría en negativo. Pedímelo de nuevo con el número que quieras.'
            );
        }

        return $final;
    }

    /**
     * El payload de `PUT api/article-update-addresses`, con la forma que manda la pantalla: el
     * objeto address COMPLETO de cada depósito, con su `pivot`.
     *
     * 🔴 VAN TODOS LOS DEPÓSITOS, NO SOLO EL QUE CAMBIA, y cada uno con el número que tiene HOY.
     * `UpdateAddressesStockHelper` recorre lo que le mandan y para cada uno calcula la diferencia
     * contra el pivot: un depósito que no viaja no se toca (bien), pero uno que viaja con un número
     * viejo se "corrige" a ese número viejo (mal). Mandar los actuales es lo mismo que hace la
     * pantalla, que manda el modelo entero.
     *
     * 🔴 Y `stock_min` / `stock_max` van con lo que hay hoy, incluidos los null.
     * `set_stock_min_max()` saltea el depósito cuando los DOS vienen en null, así que los que no
     * tienen mínimo ni máximo no se tocan; pero si mandáramos uno solo, el otro se escribiría en
     * null en silencio.
     *
     * @param  \App\Models\Article  $articulo
     * @param  \Illuminate\Support\Collection  $depositos
     * @param  array  $pivots  [address_id => ['amount' =>, 'stock_min' =>, 'stock_max' =>]]
     * @param  int  $address_id  El depósito que cambia.
     * @param  float  $final  Stock FINAL de ese depósito.
     * @param  bool  $otros_en_cero  true (consolidar, M1 de asistente-diario-20261213): todos los demás depósitos
     *                               con fila viajan con amount 0 en vez de su número de hoy.
     * @return array<string, mixed>
     */
    public static function payload_de_stock_en_deposito(Article $articulo, $depositos, array $pivots, $address_id, $final, $otros_en_cero = false): array
    {
        $addresses = [];

        foreach ($depositos as $deposito) {

            $id = (int) $deposito->id;

            $tiene_pivot = array_key_exists($id, $pivots);

            // Un depósito que el artículo todavía no tiene NO viaja, salvo que sea el que se abre:
            // mandarlo con amount 0 le abriría un pivot en cero a todos, de una.
            if (!$tiene_pivot && $id !== (int) $address_id) {

                continue;
            }

            $addresses[] = [
                'id'    => $id,
                'pivot' => [
                    'amount'    => $id === (int) $address_id ? (float) $final : ($otros_en_cero ? 0.0 : (float) $pivots[$id]['amount']),
                    'stock_min' => $tiene_pivot ? $pivots[$id]['stock_min'] : null,
                    'stock_max' => $tiene_pivot ? $pivots[$id]['stock_max'] : null,
                ],
            ];
        }

        return [
            'article_id' => (int) $articulo->id,
            'addresses'  => $addresses,
        ];
    }

    // =====================================================================================
    // Resolución y lecturas comunes
    // =====================================================================================

    /**
     * El artículo que nombró la persona (por nombre, código o id), o la respuesta de negocio. Misma
     * cascada que PropuestaFotoArticuloIaHelper::resolver_articulo(): id → LIKE por nombre y los dos
     * códigos → coincidencia exacta normalizada → `faltan` con los candidatos.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $input
     * @param  string  $que_falta
     * @return \App\Models\Article|array
     */
    protected static function resolver_articulo(ContextoDeCargaIa $contexto, array $input, $que_falta)
    {
        // P1: cada resolución arranca sin elección; sólo la deja el caso de varios parecidos de donde se tomó el normal.
        self::$eleccion = null;

        $base = Article::query()->where('user_id', $contexto->owner_id);

        $articulo_id = EntradaDeCargaIa::valor($input, 'articulo_id');

        if (!EntradaDeCargaIa::vacio($articulo_id) && is_numeric($articulo_id) && (int) $articulo_id > 0) {

            $articulo = (clone $base)->where('id', (int) $articulo_id)->first(self::COLUMNAS);

            if (is_null($articulo)) {

                return RespuestaDeCargaIa::error('Ese artículo no existe entre los tuyos. Buscalo por nombre.');
            }

            return $articulo;
        }

        $texto = EntradaDeCargaIa::texto($input, 'articulo');

        if ($texto === '') {

            return RespuestaDeCargaIa::faltan([$que_falta]);
        }

        $normalizado = ConsultasSistemaIaHelper::normalize_text($texto);

        /* El `%` y el `_` que escriba la persona son literales: los escapa BusquedaPorPalabrasIaHelper. */
        $candidatos = (clone $base)
            ->where(function ($sub) use ($texto) {
                // Por palabras sueltas (misión asistente-altas-y-conversacion): ver BusquedaPorPalabrasIaHelper.
                BusquedaPorPalabrasIaHelper::filtrar($sub, $texto, ['name', 'bar_code', 'provider_code']);
            });

        $candidatos = BusquedaPorPalabrasIaHelper::ordenar_por_frase($candidatos, $texto, ['name', 'bar_code', 'provider_code'])
            ->orderBy('name')
            ->limit(self::TOPE_CANDIDATOS + 1)
            ->get(self::COLUMNAS);

        if (count($candidatos) === 0) {

            return RespuestaDeCargaIa::error(
                'No encontré ningún artículo que se llame "' . $texto . '" ni con ese código. Buscalo con otra palabra o decime el código.'
            );
        }

        /*
         * 🔴 Lo que tiene la FRASE ENTERA manda, como antes de la búsqueda por palabras; si nada la
         * tiene, un artículo que encajó solo por palabras se toma sin preguntar únicamente si es
         * seguro (cada número del pedido es una medida entera de su nombre): "pintura blanca 4 litros"
         * no puede terminar en la de 1 litro. Si no, va como opción (chequeo independiente, 16/10/2026).
         */
        $con_la_frase = BusquedaPorPalabrasIaHelper::por_frase($candidatos, $texto, ['name', 'bar_code', 'provider_code']);

        if (count($con_la_frase)) {

            $candidatos = collect($con_la_frase);
        }

        if (count($candidatos) === 1
            && (count($con_la_frase) || BusquedaPorPalabrasIaHelper::es_seguro((string) $candidatos[0]->name, $texto))) {

            return $candidatos[0];
        }

        /*
         * P1 (asistente-diario-20261213, San Cayetano): «tornillos auto perforante 14 × 2 punta mecha» encajaba con el artículo normal
         * («TORN, AUTOP, P/M MET, VUL, 14X2 (BF)»), con su variante de oferta por bulto cerrado y con la de «14X2 1/2». Si el pedido no dijo
         * «oferta» ni «bulto» se descartan las ofertas; si siguen varios, los que tienen medidas de más (el «1/2» que nadie pidió); y si queda UNO
         * y es seguro se toma, avisando cuáles otros parecidos había. Sólo para lo que encajó por palabras (con la frase entera no se toca).
         */
        if (count($candidatos) > 1 && !count($con_la_frase)) {

            $elegido = self::elegir_el_normal($candidatos, $texto);

            if (!is_null($elegido)) {

                return $elegido;
            }

            // Si hay que preguntar, las opciones que no son oferta van primero (hoy «* OFERTA *» queda primera por el orden alfabético).
            if (!BusquedaPorPalabrasIaHelper::pide_oferta_o_bulto($texto)) {

                $candidatos = $candidatos->sortBy(function ($candidato) {
                    return BusquedaPorPalabrasIaHelper::es_variante_de_oferta((string) $candidato->name) ? 1 : 0;
                })->values();
            }
        }

        foreach ($candidatos as $candidato) {

            if (ConsultasSistemaIaHelper::normalize_text((string) $candidato->name) === $normalizado
                || (trim((string) $candidato->bar_code) !== '' && ConsultasSistemaIaHelper::normalize_text((string) $candidato->bar_code) === $normalizado)
                || (trim((string) $candidato->provider_code) !== '' && ConsultasSistemaIaHelper::normalize_text((string) $candidato->provider_code) === $normalizado)) {

                return $candidato;
            }
        }

        $opciones = [];

        foreach ($candidatos->take(self::TOPE_CANDIDATOS) as $candidato) {

            $opciones[] = [
                'articulo_id' => (int) $candidato->id,
                'nombre'      => self::nombre_de_articulo($candidato),
            ];
        }

        return RespuestaDeCargaIa::faltan(['a cuál de estos artículos'], ['articulos' => $opciones]);
    }

    /**
     * La elección que hizo el último resolver_articulo() entre varios artículos parecidos (P1), o null: {nombre, otros_parecidos, nota}.
     * Se limpia al empezar cada resolución y la leen las respuestas de propuesta con extra_de_la_eleccion().
     *
     * @var array|null
     */
    protected static $eleccion = null;

    /** Cuántos nombres de otros parecidos se le cuentan al modelo. */
    const TOPE_OTROS_PARECIDOS = 5;

    /**
     * Entre varios candidatos que encajaron por palabras, el artículo «normal» si es el único que queda sin las variantes de oferta (si el
     * pedido no las nombró) y sin medidas de más, y es seguro tomarlo (BusquedaPorPalabrasIaHelper::es_seguro). Deja la elección en
     * self::$eleccion. Con cualquier duda devuelve null (se pregunta, como siempre).
     *
     * @param  \Illuminate\Support\Collection  $candidatos
     * @param  string  $texto  Lo que dijo la persona.
     * @return \App\Models\Article|null
     */
    protected static function elegir_el_normal($candidatos, $texto)
    {
        $quedan = $candidatos->values()->all();

        // (a) Sin «oferta» ni «bulto» en el pedido, las variantes de oferta se descartan mientras quede alguna que no lo es.
        if (!BusquedaPorPalabrasIaHelper::pide_oferta_o_bulto($texto)) {

            $sin_ofertas = array_values(array_filter($quedan, function ($candidato) {
                return !BusquedaPorPalabrasIaHelper::es_variante_de_oferta((string) $candidato->name);
            }));

            if (count($sin_ofertas)) {

                $quedan = $sin_ofertas;
            }
        }

        // (b) Si siguen varios, se descartan los que tienen medidas de más mientras quede alguno sin.
        if (count($quedan) > 1) {

            $sin_de_mas = array_values(array_filter($quedan, function ($candidato) use ($texto) {
                return !count(BusquedaPorPalabrasIaHelper::numeros_de_mas((string) $candidato->name, $texto));
            }));

            if (count($sin_de_mas)) {

                $quedan = $sin_de_mas;
            }
        }

        // (c) UNO, seguro y SIN medidas de más: el que queda tiene que pasar todos los filtros (ronda 2, revisión 1: con la oferta descartada
        // quedaba sólo el «14X2 1/2» y se tomaba sin preguntar).
        if (count($quedan) !== 1
            || !BusquedaPorPalabrasIaHelper::es_seguro((string) $quedan[0]->name, $texto)
            || count(BusquedaPorPalabrasIaHelper::numeros_de_mas((string) $quedan[0]->name, $texto))) {

            return null;
        }

        $elegido = $quedan[0];

        $otros = [];

        foreach ($candidatos as $candidato) {

            if ((int) $candidato->id !== (int) $elegido->id) {

                $otros[] = (string) $candidato->name;
            }
        }

        $otros = array_slice($otros, 0, self::TOPE_OTROS_PARECIDOS);

        self::$eleccion = [
            'nombre'          => (string) $elegido->name,
            'otros_parecidos' => $otros,
            'nota'            => 'Tomé "' . $elegido->name . '"; también hay: ' . implode('; ', $otros) . '. Decíselo a la persona en una línea.',
        ];

        return $elegido;
    }

    /**
     * Suma `articulo_elegido` al extra de una respuesta de propuesta cuando el artículo salió de elegir entre parecidos (P1).
     *
     * @param  array  $extra  El extra que ya tenía la respuesta.
     * @return array
     */
    protected static function extra_de_la_eleccion(array $extra = []): array
    {
        if (is_null(self::$eleccion)) {

            return $extra;
        }

        return array_merge($extra, ['articulo_elegido' => self::$eleccion]);
    }

    /**
     * Las sucursales/depósitos del dueño.
     *
     * 🔴 CON `whereNull('buyer_id')`, que es la mitad del bug #38-#42 del diagnóstico de demo3: la
     * tabla `addresses` guarda también los domicilios de los compradores de la tienda (los escribe
     * `tienda-api`, que comparte la base) y esas filas llevan el `user_id` del dueño. Sin el filtro,
     * el asistente le ofrecería al dueño mover stock al domicilio particular de un comprador.
     *
     * @param  int  $owner_id
     * @return \Illuminate\Support\Collection
     */
    public static function depositos_del_dueno($owner_id)
    {
        return Address::where('user_id', (int) $owner_id)
            ->whereNull('buyer_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * El depósito que nombró la persona, o la respuesta de negocio con la lista para elegir.
     *
     * 🔴 Y ACÁ SE ESPEJA `article.edit_stock_only_sucursal`: la pantalla de stock por sucursal solo
     * le deja tocar a la persona el depósito de su propia ficha (`users.address_id`), así que un
     * depósito ajeno se rechaza con el motivo, no se ofrece.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \Illuminate\Support\Collection  $depositos
     * @param  string  $texto
     * @param  string  $que_falta
     * @return \App\Models\Address|array
     */
    protected static function resolver_deposito(ContextoDeCargaIa $contexto, $depositos, $texto, $que_falta)
    {
        $opciones = [];

        foreach ($depositos as $deposito) {

            $opciones[] = ['nombre' => self::nombre_de_deposito($deposito)];
        }

        if (trim((string) $texto) === '') {

            return RespuestaDeCargaIa::faltan([$que_falta], ['depositos' => $opciones]);
        }

        $normalizado = ConsultasSistemaIaHelper::normalize_text((string) $texto);

        $exactos = [];
        $parciales = [];

        foreach ($depositos as $deposito) {

            $nombre = ConsultasSistemaIaHelper::normalize_text(self::nombre_de_deposito($deposito));

            if ($nombre === $normalizado) {

                $exactos[] = $deposito;

            } elseif ($nombre !== '' && $normalizado !== '' && strpos($nombre, $normalizado) !== false) {

                $parciales[] = $deposito;
            }
        }

        $encontrados = count($exactos) ? $exactos : $parciales;

        if (!count($encontrados)) {

            return RespuestaDeCargaIa::error(
                'No encontré ningún depósito que se llame "' . trim((string) $texto) . '" entre los de este negocio.',
                ['depositos' => $opciones]
            );
        }

        if (count($encontrados) > 1) {

            $candidatos = [];

            foreach ($encontrados as $deposito) {

                $candidatos[] = ['nombre' => self::nombre_de_deposito($deposito)];
            }

            return RespuestaDeCargaIa::faltan(['cuál de estos depósitos'], ['depositos' => $candidatos]);
        }

        $elegido = $encontrados[0];

        if (!self::puede_en_deposito($contexto->persona, $elegido->id)) {

            return RespuestaDeCargaIa::error(
                'Tu usuario solo puede tocar el stock de la sucursal que tiene asignada, y ' . self::nombre_de_deposito($elegido) . ' no es esa.'
            );
        }

        return $elegido;
    }

    /**
     * Espejo de `puede_editar_stock` de la pantalla
     * (listado/components/table-props/address-stock/Index.vue:28-37): admin → sí; con
     * `article.edit_stock_only_sucursal` → solo su propia sucursal; si no, `article.edit_stock`.
     *
     * Desde la misión stock-sucursal-desde-listado (14/10/2026) la regla vive en un solo lugar,
     * `PermisoStockPorSucursalHelper`, que es la que usa también la edición de stock por sucursal
     * del Listado (`UpdateAddressesStockHelper`) para saltear las sucursales que la persona no puede
     * tocar. Mismo comportamiento que la copia que había acá.
     *
     * @param  \App\Models\User|null  $persona
     * @param  int  $address_id
     * @return bool
     */
    public static function puede_en_deposito($persona, $address_id): bool
    {
        return \App\Http\Controllers\Helpers\article\PermisoStockPorSucursalHelper::puede_editar($persona, $address_id);
    }

    /**
     * Los pivots de `address_article` del artículo, indexados por address_id.
     *
     * Se lee por query builder y no por la relación para que no quede cacheada en el modelo: entre
     * la lectura de antes y la de después hay una escritura de por medio, y una relación ya cargada
     * devolvería los mismos números las dos veces.
     *
     * @param  int  $article_id
     * @return array<int, array<string, mixed>>
     */
    public static function pivots_del_articulo($article_id): array
    {
        $filas = DB::table('address_article')
            ->where('article_id', (int) $article_id)
            ->get(['address_id', 'amount', 'stock_min', 'stock_max']);

        $pivots = [];

        foreach ($filas as $fila) {

            $pivots[(int) $fila->address_id] = [
                'amount'    => is_null($fila->amount) ? 0.0 : (float) $fila->amount,
                'stock_min' => is_null($fila->stock_min) ? null : (int) $fila->stock_min,
                'stock_max' => is_null($fila->stock_max) ? null : (int) $fila->stock_max,
            ];
        }

        return $pivots;
    }

    /**
     * El `amount` del pivot de ese depósito, o 0 si el artículo todavía no lo tiene.
     *
     * @param  array  $pivots
     * @param  int  $address_id
     * @return float
     */
    protected static function amount_de(array $pivots, $address_id): float
    {
        return array_key_exists((int) $address_id, $pivots) ? (float) $pivots[(int) $address_id]['amount'] : 0.0;
    }

    /**
     * La persona autenticada, que los dos controllers necesitan: `StockMovementController::crear()`
     * resuelve el dueño y el empleado con `UserHelper::userId()`, que sin sesión devuelve el
     * `USER_ID` de config, o sea OTRO comercio. Misma guarda que PropuestaVentaIaHelper.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $que
     * @return \App\Models\User
     *
     * @throws AccionIaException
     */
    protected static function persona_autenticada(ContextoDeCargaIa $contexto, $que)
    {
        $persona = $contexto->persona;

        if (is_null($persona) || is_null(Auth::id()) || (int) Auth::id() !== (int) $persona->id) {

            throw new AccionIaException(500, $que . ' no se puede registrar sin la persona autenticada.');
        }

        return $persona;
    }

    /**
     * El artículo de la tarjeta, revisado de nuevo al confirmar: entre la propuesta y el clic pueden
     * pasar horas y el artículo se pudo borrar.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $article_id
     * @return \App\Models\Article
     *
     * @throws AccionIaException
     */
    protected static function articulo_de_la_tarjeta(ContextoDeCargaIa $contexto, $article_id)
    {
        $articulo = Article::where('user_id', $contexto->owner_id)
            ->where('id', (int) $article_id)
            ->first(self::COLUMNAS);

        if (is_null($articulo)) {

            throw new AccionIaException(422, 'El artículo de la tarjeta ya no existe entre los tuyos. Pedímelo de nuevo.');
        }

        return $articulo;
    }

    /**
     * Los depósitos de la tarjeta siguen siendo del dueño y siguen sin ser domicilios de compradores.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array<int,int>  $ids
     * @return void
     *
     * @throws AccionIaException
     */
    protected static function verificar_depositos(ContextoDeCargaIa $contexto, array $ids)
    {
        foreach ($ids as $id) {

            $existe = Address::where('user_id', $contexto->owner_id)
                ->whereNull('buyer_id')
                ->where('id', (int) $id)
                ->exists();

            if (!$existe) {

                throw new AccionIaException(422, 'Uno de los depósitos de la tarjeta ya no existe entre los de este negocio. Pedímelo de nuevo.');
            }
        }
    }

    /**
     * El permiso, revisado de nuevo al confirmar y depósito por depósito (el `only_sucursal` se
     * puede haber sacado, o la persona pudo cambiar de sucursal entre la propuesta y el clic).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array<int,int>  $address_ids
     * @return void
     *
     * @throws AccionIaException
     */
    protected static function verificar_permiso_de_ejecucion(ContextoDeCargaIa $contexto, array $address_ids)
    {
        foreach ($address_ids as $address_id) {

            if (!self::puede_en_deposito($contexto->persona, $address_id)) {

                throw new AccionIaException(422, PermisosIaHelper::mensaje_sin_permiso('el stock de ese depósito'));
            }
        }
    }

    /**
     * El nombre visible de un depósito. 🔴 La columna se llama `street`: en `addresses` NO existe
     * ninguna columna `name`, y es la que muestra el ABM de Sucursales.
     *
     * @param  \App\Models\Address  $deposito
     * @return string
     */
    public static function nombre_de_deposito(Address $deposito): string
    {
        $nombre = trim((string) $deposito->street);

        return $nombre === '' ? 'Sucursal ' . $deposito->id : $nombre;
    }

    /**
     * El nombre de un depósito por su id, para los textos del resultado.
     *
     * @param  int  $address_id
     * @return string
     */
    protected static function nombre_de_deposito_por_id($address_id): string
    {
        $deposito = Address::find((int) $address_id);

        return is_null($deposito) ? 'Sucursal ' . (int) $address_id : self::nombre_de_deposito($deposito);
    }

    /** Los números que se dicen con letras al pedir cajas («cuatro cajas»). */
    const NUMEROS_CON_LETRAS = [
        'una' => 1, 'un' => 1, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6,
        'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'once' => 11, 'doce' => 12, 'quince' => 15, 'veinte' => 20,
    ];

    /**
     * De cuántas unidades es la caja del artículo, o null si no se vende por caja: presentación mayor a 1 en un
     * negocio donde la presentación multiplica el precio (módulo vinoteca y precio por cálculo). Es lo que la
     * tarjeta muestra como «→ 4 cajas (de 6)» y lo que el resultado de confirmar dice como «5 cajas (30 botellas)».
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  Article  $articulo
     * @return float|null
     */
    protected static function caja_de_articulo(ContextoDeCargaIa $contexto, Article $articulo)
    {
        $completo = Article::with('provider')->where('user_id', $contexto->owner_id)->where('id', (int) $articulo->id)->first();

        if (is_null($completo) || !is_numeric($completo->presentacion) || (float) $completo->presentacion <= 1
            || !ArticleHelper::presentacion_multiplica_el_precio($completo, $contexto->owner)) {

            return null;
        }

        return (float) $completo->presentacion;
    }

    /**
     * « cajas (30 botellas)» detrás del stock que quedó, o '' si el artículo no se vende por caja: la unidad que la
     * tarjeta ya mostraba, en el resultado de confirmar (singular si es una sola caja).
     *
     * 🔴 EL CASO REAL (Truvari, WhatsApp, mensaje 920): el resultado decía «Stock de … actualizado: 0 → 5» sin unidad
     * y el modelo lo contó como «pasó de 0 a 5 unidades» cuando eran 5 cajas de 6.
     *
     * @param  float  $cantidad  Stock que quedó, en cajas.
     * @param  float|null  $caja_de  De cuántas unidades es la caja, o null.
     * @return string
     */
    protected static function en_cajas_con_botellas($cantidad, $caja_de)
    {
        if (is_null($caja_de)) {
            return '';
        }

        return ' ' . (abs((float) $cantidad - 1) < 0.001 ? 'caja' : 'cajas') . ' (' . self::numero((float) $cantidad * $caja_de) . ' botellas)';
    }

    /**
     * «N cajas» de un artículo que se vende por caja (misión asistente-mejoras-4-dias, 16/11/2026, P2, V3).
     *
     * 🔴 EL CASO REAL (Truvari, 13/11/2026, conversación 23). «Agrégale cuatro unidades en stock» → «¿4 cajas o
     * 4 botellas?» → «Son cuatro cajas» → stock de Maria Codorniu Brut Nature 0 → 24. Con el módulo Vinoteca
     * y el precio por caja (ArticleHelper::presentacion_multiplica_el_precio(), la misma condición que la
     * tarjeta de la venta), la unidad del Listado ES la caja: «una caja es 1». El modelo multiplicó por las
     * 6 botellas.
     *
     * Devuelve [cantidad, aviso, caja_de]: `caja_de` es la presentación cuando el artículo se vende por caja
     * (la tarjeta dice «4 cajas (de 6)»), o null. Si la persona dijo «N cajas» en sus últimos mensajes y la
     * cantidad que llegó es exactamente N × la presentación, se toma N y la tarjeta lo avisa.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje
     * @param  \App\Models\Article  $articulo
     * @param  float  $cantidad
     * @return array{0: float, 1: string|null, 2: float|null}
     */
    protected static function cajas_dichas(ContextoDeCargaIa $contexto, AiMessage $mensaje, Article $articulo, $cantidad)
    {
        $caja_de = self::caja_de_articulo($contexto, $articulo);

        if (is_null($caja_de)) {

            return [$cantidad, null, null];
        }

        $dichas = self::cajas_que_dijo($contexto, $mensaje);

        foreach ($dichas as $n) {

            if ($n > 0 && abs($cantidad - $n * $caja_de) < 0.01) {

                return [
                    (float) $n,
                    'Tomé ' . self::numero($n) . ' ' . ($n == 1 ? 'caja' : 'cajas') . ' como ' . self::numero($n)
                        . ': en este artículo una unidad del stock es una caja de ' . self::numero($caja_de) . '.',
                    $caja_de,
                ];
            }
        }

        return [$cantidad, null, $caja_de];
    }

    /**
     * Las cantidades de cajas que nombró la persona en sus últimos mensajes de la conversación: «4 cajas»,
     * «cuatro cajas», «una caja».
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje
     * @return array<int, float>
     */
    protected static function cajas_que_dijo(ContextoDeCargaIa $contexto, AiMessage $mensaje)
    {
        if (is_null($contexto->conversation) || empty($mensaje->id)) {
            return [];
        }

        $textos = AiMessage::where('ai_conversation_id', (int) $contexto->conversation->id)
            ->where('rol', 'user')
            ->where('id', '<', (int) $mensaje->id)
            ->orderBy('id', 'DESC')
            ->limit(3)
            ->pluck('contenido')
            ->all();

        $texto = mb_strtolower(\Illuminate\Support\Str::ascii(implode(' ', $textos)));

        $numeros = [];

        if (preg_match_all('/\b(\d+(?:[.,]\d+)?|' . implode('|', array_keys(self::NUMEROS_CON_LETRAS)) . ')\s+cajas?\b/u', $texto, $m)) {

            foreach ($m[1] as $dicho) {
                $numeros[] = isset(self::NUMEROS_CON_LETRAS[$dicho]) ? (float) self::NUMEROS_CON_LETRAS[$dicho] : (float) str_replace(',', '.', $dicho);
            }
        }

        return array_values(array_unique($numeros));
    }

    /**
     * « (cajas de 6)» detrás de un stock, o '' si el artículo no se vende por caja.
     *
     * @param  float  $cantidad
     * @param  float|null  $caja_de
     * @return string
     */
    protected static function en_cajas($cantidad, $caja_de)
    {
        if (is_null($caja_de)) {
            return '';
        }

        return ' ' . (abs((float) $cantidad - 1) < 0.001 ? 'caja' : 'cajas') . ' (de ' . self::numero($caja_de) . ')';
    }

    /**
     * Dos avisos de tarjeta en uno (o null si no hay ninguno).
     *
     * @param  string|null  $uno
     * @param  string|null  $otro
     * @return string|null
     */
    protected static function juntar_avisos($uno, $otro)
    {
        $avisos = array_values(array_filter([$uno, $otro], function ($aviso) {
            return is_string($aviso) && $aviso !== '';
        }));

        return count($avisos) ? implode(' ', $avisos) : null;
    }

    /**
     * El nombre del artículo, con su código de respaldo: "Artículo 123" sin nada atrás no le dice a
     * nadie qué está por confirmar.
     *
     * @param  \App\Models\Article  $articulo
     * @return string
     */
    public static function nombre_de_articulo(Article $articulo): string
    {
        $nombre = trim((string) $articulo->name);

        if ($nombre !== '') {

            return $nombre;
        }

        $codigo = trim((string) $articulo->bar_code);

        if ($codigo === '') {

            $codigo = trim((string) $articulo->provider_code);
        }

        return $codigo === '' ? 'Artículo ' . $articulo->id : $codigo;
    }

    /**
     * Una cantidad de stock como la lee una persona: sin decimales si es entera.
     *
     * @param  float  $numero
     * @return string
     */
    protected static function numero($numero): string
    {
        $numero = round((float) $numero, 2);

        return $numero == (int) $numero
            ? (string) (int) $numero
            : rtrim(rtrim(number_format($numero, 2, ',', ''), '0'), ',');
    }
}
