<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\BudgetController;
use App\Http\Controllers\Helpers\BudgetHelper;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Client;
use App\Models\PriceType;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CAMBIOS EN UN PRESUPUESTO QUE YA EXISTE: bonificación, cantidades y observaciones (misión asistente-diario-20261204,
 * U4, problema D2).
 *
 * 🔴 EL CASO REAL (Truvari, conversación 93, mensajes 1025-1027). La dueña pidió «sacale la bonificación al presupuesto»
 * y el asistente no tenía una herramienta para editar un presupuesto (`PropuestaPresupuestoIaHelper` sólo CREA). Armó
 * el `PUT api/budget/{budget}` a mano por `accion_pantalla`, con el cuerpo «tal cual lo armó el modelo»: sin `id` en los
 * renglones, sin `pivot.location`, con listas en null → «Undefined index: id/location» e «Invalid argument supplied
 * for foreach()»; y con un id equivocado (el del pivot, el de una bodega) salieron renglones con nombres de bodega.
 *
 * Esta herramienta arma el PUT DESDE EL PRESUPUESTO COMPLETO tal como lo carga la pantalla (`Budget::withAll()`) y cambia
 * SÓLO lo pedido. El modelo nunca manda ids ni cuerpo: dice el número del presupuesto y qué renglón (por su nombre) cambia
 * de cantidad o de bonificación. El total NO lo calcula el modelo ni esta clase: lo calcula `BudgetHelper::getTotal()`, la
 * misma cuenta que valida el alta, aplicando los cambios dentro de una transacción que se deshace (nada se guarda hasta
 * que la persona confirma).
 *
 * Misión asistente-diario-20261205 (U9, F8): también AGREGA renglones de artículos a un presupuesto que ya existe
 * (`agregar`). Los artículos se resuelven con el mismo resolvedor del alta (`PropuestaVentaIaHelper::resolver_renglones`):
 * ambiguo pregunta, inexistente es error. Las filas nuevas viajan en `datos.nuevos` (nunca en `renglones`, que son las filas
 * ya guardadas) y se suman al total y al PUT.
 *
 * Lo que NO cambia (a propósito): el cliente, los precios, los servicios, las promociones y los combos, los descuentos y
 * recargos, la lista de precios, el cobro y el estado. Eso se cambia desde la pantalla del presupuesto. Un presupuesto
 * confirmado no se edita (BudgetController::update() lo rechaza): primero hay que anularlo.
 *
 * La tarjeta es del tipo `TIPO_PRESUPUESTO` con `datos.operacion = 'edicion'` (así no hace falta un tipo de acción nuevo
 * ni tocar los lugares que enumeran los tipos). Guarda el `updated_at` del presupuesto: si alguien lo edita entre la
 * tarjeta y el clic, confirmar da 409 y la tarjeta queda vencida.
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 */
class EdicionDePresupuestoIaHelper
{
    /** Valor de `datos.operacion` que distingue esta tarjeta de la de un presupuesto nuevo. */
    const OPERACION = 'edicion';

    /** Permiso de la pantalla para editar presupuestos (PermisosCatalogoHelper: «Editar presupuestos»). */
    const PERMISO = 'budget.update';

    /** Ruta de la SPA donde ver el presupuesto (`src/router/routes.js`: `name: 'budget'`, la misma que el alta). Literal: 64_Rutas_de_ver_en_Test la lee del código. */
    const RUTA_PRESUPUESTOS = 'budget';

    /** Estado «confirmado» de `budget_statuses`: ya generó la venta y no se edita. */
    const ESTADO_CONFIRMADO = 2;

    /** Cuántos artículos se pueden agregar de una vez a un presupuesto existente (U9). */
    const MAX_AGREGADOS = 30;

    /**
     * Herramienta proponer_cambios_en_presupuesto: arma la tarjeta con lo que cambia y el total nuevo.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  numero (o presupuesto_id), bonificacion_todos, renglones[{renglon, cantidad, bonificacion, quitar}],
     *                        observaciones, reemplaza_a, agregar[{articulo, articulo_id, cantidad, bonificacion}].
     * @return array
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input): array
    {
        $rechazo = self::rechazo_de_permiso_o_modulo($contexto);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $presupuesto = self::ubicar($contexto, $input);

        if (RespuestaDeCargaIa::es_negativa($presupuesto)) {

            return $presupuesto;
        }

        if ((int) $presupuesto->budget_status_id === self::ESTADO_CONFIRMADO) {

            return RespuestaDeCargaIa::error('El presupuesto N° ' . $presupuesto->num . ' está confirmado: para cambiarlo primero hay que anularlo (desde la pantalla de Presupuestos). No armé ninguna tarjeta.');
        }

        // Los renglones reales del presupuesto, tal como están guardados hoy.
        $filas = self::filas_del_presupuesto($presupuesto);

        if (!count($filas)) {

            return RespuestaDeCargaIa::error('El presupuesto N° ' . $presupuesto->num . ' no tiene renglones de artículos para cambiar.');
        }

        // Lo que se pide, resuelto contra los renglones reales: [fila_id => [cantidad?, bonificacion?, quitar?]].
        $pedido = self::resolver_pedido($filas, $input);

        if (RespuestaDeCargaIa::es_negativa($pedido)) {

            return $pedido;
        }

        $cambios = $pedido['cambios'];

        // U9: los artículos que se AGREGAN (resueltos contra el catálogo del dueño y con su precio de lista).
        $agregados = self::resolver_agregados($contexto, $presupuesto, $input);

        if (RespuestaDeCargaIa::es_negativa($agregados)) {

            return $agregados;
        }

        $nuevas = $agregados['nuevas'];

        $observaciones_nuevas = self::observaciones_nuevas($presupuesto, $input);

        if (!count($cambios) && is_null($observaciones_nuevas) && !count($nuevas)) {

            return RespuestaDeCargaIa::error('El presupuesto N° ' . $presupuesto->num . ' ya está así: no hay nada distinto para cambiar.');
        }

        $total_antes = (float) $presupuesto->total;

        $total_despues = self::total_con_los_cambios((int) $presupuesto->id, $cambios, $nuevas);

        if (is_null($total_despues)) {

            return RespuestaDeCargaIa::error('No pude calcular el total del presupuesto N° ' . $presupuesto->num . ' con esos cambios. No armé ninguna tarjeta.');
        }

        $quedan = count($filas) + count($nuevas);

        foreach ($cambios as $cambio) {

            if (!empty($cambio['quitar'])) {

                $quedan--;
            }
        }

        if ($quedan < 1) {

            return RespuestaDeCargaIa::error('Con esos cambios el presupuesto N° ' . $presupuesto->num . ' se quedaría sin renglones. Si querés borrarlo, pedímelo como un borrado.');
        }

        $referencia = is_null($presupuesto->updated_at) ? null : $presupuesto->updated_at->format('Y-m-d H:i:s');

        $datos = [
            'operacion'      => self::OPERACION,
            'presupuesto_id' => (int) $presupuesto->id,
            'numero'         => (int) $presupuesto->num,
            'renglones'      => $cambios,
        ];

        if (!is_null($observaciones_nuevas)) {

            $datos['observaciones'] = $observaciones_nuevas;
        }

        // U9: los renglones nuevos van aparte de `renglones` (que son filas ya guardadas del pivote).
        if (count($nuevas)) {

            $datos['nuevos'] = $nuevas;
        }

        $presentacion = [
            'titulo'    => 'Cambios en el presupuesto N° ' . $presupuesto->num,
            'renglones' => self::renglones_de_la_tarjeta($filas, $cambios, $presupuesto, $observaciones_nuevas, $total_antes, $total_despues, $nuevas),
            'aviso'     => 'Sólo cambia lo que dice la tarjeta; el cliente, los precios y el estado quedan como están. El total lo calcula el sistema.',
        ];

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_PRESUPUESTO,
            'edicion_presupuesto:' . (int) $presupuesto->id,
            $datos,
            $presentacion,
            EntradaDeCargaIa::valor($input, 'reemplaza_a'),
            $referencia
        );

        $resumen = 'Cambios en el presupuesto N° ' . $presupuesto->num . ' · total ' . FormatoIaHelper::monto($total_antes) . ' → ' . FormatoIaHelper::monto($total_despues);

        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen);
    }

    /**
     * Aplica la tarjeta: arma el PUT desde el presupuesto completo y lo manda por `BudgetController::update()`.
     *
     * 🔴 CORRE CON LA TRANSACCIÓN DEL EJECUTOR YA CERRADA (Presupuesto está en `TIPOS_DE_DOS_ETAPAS`): `update()` abre su
     * PROPIA transacción, igual que `store()` en la creación.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessageAction  $accion
     * @return array  resultado {texto, ruta, presupuesto_id, numero, total}
     *
     * @throws AccionIaException
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion): array
    {
        $rechazo = self::rechazo_de_permiso_o_modulo($contexto);

        if (!is_null($rechazo)) {

            throw new AccionIaException(422, (string) $rechazo['error']);
        }

        $persona = $contexto->persona;

        // `update()` resuelve el dueño con UserHelper (la sesión): sin la persona autenticada sería OTRO comercio.
        if (is_null($persona) || is_null(Auth::id()) || (int) Auth::id() !== (int) $persona->id) {

            throw new AccionIaException(500, 'El presupuesto no se puede cambiar sin la persona autenticada.');
        }

        $datos = is_array($accion->datos) ? $accion->datos : [];

        $presupuesto = Budget::where('user_id', $contexto->owner_id)
            ->where('id', isset($datos['presupuesto_id']) ? (int) $datos['presupuesto_id'] : 0)
            ->first();

        if (is_null($presupuesto)) {

            throw new AccionIaException(422, 'El presupuesto de la tarjeta ya no existe entre los tuyos. Pedímela de nuevo.');
        }

        // Si alguien lo editó desde la tarjeta hasta el clic, confirmar pisaría ese cambio con valores viejos: 409.
        $referencia = is_null($accion->referencia_updated_at) ? null : Carbon::parse($accion->referencia_updated_at)->format('Y-m-d H:i:s');
        $actual     = is_null($presupuesto->updated_at) ? null : Carbon::parse($presupuesto->updated_at)->format('Y-m-d H:i:s');

        if ($referencia !== $actual) {

            throw new AccionIaException(
                409,
                'El presupuesto N° ' . $presupuesto->num . ' cambió después de que armé la tarjeta, así que lo que decía puede haber quedado viejo. Pedímelo de nuevo y te la armo con lo que tiene ahora.',
                AiMessageAction::ESTADO_VENCIDA
            );
        }

        if ((int) $presupuesto->budget_status_id === self::ESTADO_CONFIRMADO) {

            throw new AccionIaException(422, 'El presupuesto N° ' . $presupuesto->num . ' está confirmado: para cambiarlo primero hay que anularlo.');
        }

        $cambios = isset($datos['renglones']) && is_array($datos['renglones']) ? $datos['renglones'] : [];

        // Lo que la tarjeta guardó apunta a filas del pivote que tienen que seguir siendo las del presupuesto.
        $ids_de_filas = DB::table('article_budget')->where('budget_id', $presupuesto->id)->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        foreach (array_keys($cambios) as $fila_id) {

            if (!in_array((int) $fila_id, $ids_de_filas, true)) {

                throw new AccionIaException(409, 'Los renglones del presupuesto N° ' . $presupuesto->num . ' ya no son los de la tarjeta. Pedímela de nuevo.', AiMessageAction::ESTADO_VENCIDA);
            }
        }

        // U9: los renglones nuevos de la tarjeta siguen siendo artículos activos del dueño y siguen sin estar en el presupuesto.
        $nuevas = self::verificar_nuevas_para_ejecutar($contexto, $presupuesto, isset($datos['nuevos']) && is_array($datos['nuevos']) ? $datos['nuevos'] : []);

        $total = self::total_con_los_cambios((int) $presupuesto->id, $cambios, $nuevas);

        if (is_null($total)) {

            throw new AccionIaException(422, 'No pude calcular el total del presupuesto con los cambios de la tarjeta. Pedímela de nuevo.');
        }

        $observaciones = array_key_exists('observaciones', $datos) ? (string) $datos['observaciones'] : null;

        $payload = self::payload_del_put($presupuesto, $cambios, $observaciones, $total, $nuevas);

        $request = Request::create('/api/budget/' . $presupuesto->id, 'PUT', $payload);
        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(function () use ($persona) {
            return $persona;
        });

        $respuesta = app(BudgetController::class)->update($request, $presupuesto->id);

        $status = (int) $respuesta->getStatusCode();
        $body   = json_decode((string) $respuesta->getContent(), true);

        if ($status === 200 && is_array($body) && isset($body['model']) && is_array($body['model'])) {

            self::nombrar_los_renglones_nuevos((int) $presupuesto->id, $nuevas);

            return [
                'texto'          => 'Presupuesto N° ' . (int) $presupuesto->num . ' actualizado',
                'ruta'           => [
                    'name'   => self::RUTA_PRESUPUESTOS,
                    'params' => new \stdClass(),
                    'texto'  => 'Ver en Presupuestos',
                ],
                'presupuesto_id' => (int) $presupuesto->id,
                'numero'         => (int) $presupuesto->num,
                'total'          => isset($body['model']['total']) ? (float) $body['model']['total'] : (float) $total,
            ];
        }

        $mensaje = is_array($body) && isset($body['message']) && trim((string) $body['message']) !== ''
            ? trim((string) $body['message'])
            : 'No se pudo cambiar el presupuesto.';

        throw new AccionIaException(422, mb_substr($mensaje, 0, 1000));
    }

    // -------------------------------------------------------------------------------------------
    // Internos
    // -------------------------------------------------------------------------------------------

    /**
     * El rechazo (formato de respuesta negativa) si la persona no puede editar presupuestos o el negocio no tiene el módulo;
     * null si puede.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @return array|null
     */
    protected static function rechazo_de_permiso_o_modulo(ContextoDeCargaIa $contexto)
    {
        if (is_null($contexto->owner)) {

            return RespuestaDeCargaIa::error('No pude resolver el dueño de la cuenta. Probá de nuevo en unos segundos.');
        }

        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('presupuestos'));
        }

        if (!PermisosIaHelper::tiene_extencion($contexto->owner, PropuestaPresupuestoIaHelper::EXTENSION)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_extencion('Presupuestos'));
        }

        return null;
    }

    /**
     * El presupuesto del dueño por su número (`num`) o por su id. Nunca uno de otro negocio.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $input
     * @return Budget|array  El presupuesto, o la respuesta negativa.
     */
    protected static function ubicar(ContextoDeCargaIa $contexto, array $input)
    {
        $numero = EntradaDeCargaIa::valor($input, 'numero');
        $id     = EntradaDeCargaIa::valor($input, 'presupuesto_id');

        if (!is_numeric($numero) && !is_numeric($id)) {

            return RespuestaDeCargaIa::faltan(['el número del presupuesto que hay que cambiar']);
        }

        $consulta = Budget::where('user_id', $contexto->owner_id);

        if (is_numeric($numero)) {

            $consulta->where('num', (int) $numero);

        } else {

            $consulta->where('id', (int) $id);
        }

        $presupuesto = $consulta->first();

        if (is_null($presupuesto)) {

            return RespuestaDeCargaIa::error('No encontré el presupuesto ' . (is_numeric($numero) ? 'N° ' . (int) $numero : 'con id ' . (int) $id) . ' en este negocio.');
        }

        return $presupuesto;
    }

    /**
     * Los renglones de artículos del presupuesto en la base, uno por fila del pivote: [fila_id => {nombre, cantidad, bonificacion}].
     *
     * @param  Budget  $presupuesto
     * @return array<int, array{nombre: string, cantidad: float, bonificacion: float}>
     */
    protected static function filas_del_presupuesto(Budget $presupuesto): array
    {
        $filas = [];

        $registros = DB::table('article_budget')
            ->leftJoin('articles', 'articles.id', '=', 'article_budget.article_id')
            ->where('article_budget.budget_id', $presupuesto->id)
            ->orderBy('article_budget.id')
            ->get(['article_budget.id as fila_id', 'article_budget.name as nombre_del_renglon', 'articles.name as nombre_del_articulo', 'article_budget.amount', 'article_budget.bonus']);

        foreach ($registros as $registro) {

            $nombre = trim((string) $registro->nombre_del_renglon) !== '' ? (string) $registro->nombre_del_renglon : (string) $registro->nombre_del_articulo;

            $filas[(int) $registro->fila_id] = [
                'nombre'       => $nombre,
                'cantidad'     => (float) $registro->amount,
                'bonificacion' => is_null($registro->bonus) ? 0.0 : (float) $registro->bonus,
            ];
        }

        return $filas;
    }

    /**
     * Traduce lo que pidió el modelo a cambios sobre los renglones REALES: `bonificacion_todos` y, por renglón (nombre o parte
     * del nombre), `cantidad`, `bonificacion` o `quitar`. Un renglón que no se encuentra, o que encaja con varios, devuelve
     * `faltan` con las opciones: nunca se adivina.
     *
     * @param  array  $filas  filas_del_presupuesto().
     * @param  array  $input
     * @return array{cambios: array}|array  `cambios` = [fila_id => {amount?, bonus?, quitar?}] (sólo lo que de verdad cambia), o la respuesta negativa.
     */
    protected static function resolver_pedido(array $filas, array $input)
    {
        $cambios = [];

        $a_todos = EntradaDeCargaIa::valor($input, 'bonificacion_todos');

        if (!is_null($a_todos) && $a_todos !== '') {

            $bonificacion = self::bonificacion_valida($a_todos);

            if (is_null($bonificacion)) {

                return RespuestaDeCargaIa::error('bonificacion_todos tiene que ser un porcentaje de 0 a 100 (0 saca la bonificación).');
            }

            foreach ($filas as $fila_id => $fila) {

                if (abs($fila['bonificacion'] - $bonificacion) > 0.0001) {

                    $cambios[$fila_id]['bonus'] = $bonificacion;
                }
            }
        }

        $renglones = EntradaDeCargaIa::valor($input, 'renglones');

        if (!is_null($renglones) && !is_array($renglones)) {

            return RespuestaDeCargaIa::error('renglones tiene que ser una lista de {renglon, cantidad, bonificacion, quitar}.');
        }

        foreach ((is_array($renglones) ? $renglones : []) as $pedido) {

            $pedido = is_array($pedido) ? $pedido : [];

            $texto = EntradaDeCargaIa::texto($pedido, 'renglon');

            if ($texto === '') {

                return RespuestaDeCargaIa::faltan(['qué renglón del presupuesto cambia (su nombre o parte del nombre)']);
            }

            $elegida = self::renglon_por_nombre($filas, $texto);

            if (RespuestaDeCargaIa::es_negativa($elegida)) {

                return $elegida;
            }

            $fila_id = (int) $elegida;
            $fila    = $filas[$fila_id];

            $cantidad = EntradaDeCargaIa::valor($pedido, 'cantidad');

            if (!is_null($cantidad) && $cantidad !== '') {

                if (!is_numeric($cantidad) || (float) $cantidad <= 0) {

                    return RespuestaDeCargaIa::error('La cantidad de "' . $fila['nombre'] . '" tiene que ser un número mayor a 0 (para sacar el renglón usá quitar: true).');
                }

                if (abs($fila['cantidad'] - (float) $cantidad) > 0.0001) {

                    $cambios[$fila_id]['amount'] = (float) $cantidad;
                }
            }

            $propia = EntradaDeCargaIa::valor($pedido, 'bonificacion');

            if (!is_null($propia) && $propia !== '') {

                $bonificacion = self::bonificacion_valida($propia);

                if (is_null($bonificacion)) {

                    return RespuestaDeCargaIa::error('La bonificación de "' . $fila['nombre'] . '" tiene que ser un porcentaje de 0 a 100.');
                }

                // La del renglón gana sobre bonificacion_todos; si deja el valor que ya tenía, no es un cambio.
                if (abs($fila['bonificacion'] - $bonificacion) > 0.0001) {

                    $cambios[$fila_id]['bonus'] = $bonificacion;

                } else {

                    unset($cambios[$fila_id]['bonus']);
                }
            }

            $quitar = EntradaDeCargaIa::valor($pedido, 'quitar');

            if ($quitar === true || $quitar === 1 || $quitar === '1' || (is_string($quitar) && in_array(mb_strtolower(trim($quitar)), ['true', 'si', 'sí'], true))) {

                $cambios[$fila_id]['quitar'] = true;
            }
        }

        // Una fila sin ningún cambio real no entra.
        foreach ($cambios as $fila_id => $cambio) {

            if (!count($cambio)) {

                unset($cambios[$fila_id]);
            }
        }

        return ['cambios' => $cambios];
    }

    /**
     * Un porcentaje de bonificación válido (0 a 100), o null.
     *
     * @param  mixed  $valor
     * @return float|null
     */
    protected static function bonificacion_valida($valor)
    {
        if (!is_numeric($valor) || (float) $valor < 0 || (float) $valor > 100) {

            return null;
        }

        return (float) $valor;
    }

    /**
     * El renglón real que corresponde a un texto: el que se llama exactamente así o, si no, el único que lo contiene (o que
     * contiene todas sus palabras). Con varios que encajan, `faltan` con sus nombres; con ninguno, error con los renglones.
     *
     * @param  array  $filas  filas_del_presupuesto().
     * @param  string  $texto
     * @return int|array  El id de la fila del pivote, o la respuesta negativa.
     */
    protected static function renglon_por_nombre(array $filas, string $texto)
    {
        $buscado = self::normalizar($texto);

        $exactos   = [];
        $contienen = [];
        $con_todas = [];

        $palabras = array_values(array_filter(explode(' ', $buscado), function ($palabra) {
            return $palabra !== '';
        }));

        foreach ($filas as $fila_id => $fila) {

            $nombre = self::normalizar($fila['nombre']);

            if ($nombre === $buscado) {

                $exactos[] = $fila_id;
            }

            if ($buscado !== '' && mb_strpos($nombre, $buscado) !== false) {

                $contienen[] = $fila_id;
            }

            $todas = count($palabras) > 0;

            foreach ($palabras as $palabra) {

                if (mb_strpos($nombre, $palabra) === false) {

                    $todas = false;
                }
            }

            if ($todas) {

                $con_todas[] = $fila_id;
            }
        }

        $elegidas = count($exactos) ? $exactos : (count($contienen) ? $contienen : $con_todas);

        if (count($elegidas) === 1) {

            return (int) $elegidas[0];
        }

        $opciones = [];

        foreach (count($elegidas) ? $elegidas : array_keys($filas) as $fila_id) {

            $opciones[] = $filas[$fila_id]['nombre'];
        }

        if (!count($elegidas)) {

            return RespuestaDeCargaIa::error('Ningún renglón del presupuesto se llama "' . $texto . '". Los renglones son: ' . implode(', ', $opciones) . '.', ['renglones' => $opciones]);
        }

        return RespuestaDeCargaIa::faltan(['cuál renglón: "' . $texto . '" encaja con varios (' . implode(', ', $opciones) . ')'], ['renglones' => $opciones]);
    }

    /**
     * Minúsculas, sin tildes y con los espacios colapsados.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function normalizar(string $texto): string
    {
        $texto = strtr(mb_strtolower(trim($texto)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }

    /**
     * Las observaciones nuevas si el modelo las mandó y son distintas de las guardadas; null si no cambian.
     *
     * @param  Budget  $presupuesto
     * @param  array  $input
     * @return string|null
     */
    protected static function observaciones_nuevas(Budget $presupuesto, array $input)
    {
        $valor = EntradaDeCargaIa::valor($input, 'observaciones');

        if (is_null($valor) || !is_string($valor)) {

            return null;
        }

        $nuevas = trim($valor);

        return $nuevas === trim((string) $presupuesto->observations) ? null : $nuevas;
    }

    /**
     * El total del presupuesto con los cambios aplicados, calculado por `BudgetHelper::getTotal()` (la cuenta del sistema)
     * DENTRO de una transacción que se deshace: nada queda escrito.
     *
     * @param  int  $presupuesto_id
     * @param  array  $cambios  [fila_id => {amount?, bonus?, quitar?}]
     * @param  array  $nuevas  U9: los renglones que se agregan [{id, nombre, cantidad, precio, bonificacion}]; se insertan en la
     *                         misma transacción que se deshace.
     * @return float|null  null si no se pudo calcular.
     */
    protected static function total_con_los_cambios(int $presupuesto_id, array $cambios, array $nuevas = [])
    {
        $total = null;

        DB::beginTransaction();

        try {

            foreach ($cambios as $fila_id => $cambio) {

                $consulta = DB::table('article_budget')->where('budget_id', $presupuesto_id)->where('id', (int) $fila_id);

                if (!empty($cambio['quitar'])) {

                    $consulta->delete();

                    continue;
                }

                $campos = [];

                if (isset($cambio['amount'])) {

                    $campos['amount'] = $cambio['amount'];
                }

                if (isset($cambio['bonus'])) {

                    $campos['bonus'] = $cambio['bonus'];
                }

                if (count($campos)) {

                    $consulta->update($campos);
                }
            }

            // U9: las filas nuevas entran con el mismo cálculo que las guardadas (cantidad, precio y bonificación).
            foreach ($nuevas as $nueva) {

                DB::table('article_budget')->insert([
                    'budget_id'  => $presupuesto_id,
                    'article_id' => (int) $nueva['id'],
                    'amount'     => $nueva['cantidad'],
                    'price'      => $nueva['precio'],
                    'bonus'      => $nueva['bonificacion'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $total = round((float) BudgetHelper::getTotal(Budget::find($presupuesto_id)), 2);

        } catch (\Throwable $e) {

            $total = null;
        }

        DB::rollBack();

        return $total;
    }

    /**
     * Los renglones de la tarjeta: «<artículo>: bonif. 10 % → 0 %», «<artículo>: cantidad 1 → 3», las observaciones y el total.
     *
     * @param  array  $filas
     * @param  array  $cambios
     * @param  Budget  $presupuesto
     * @param  string|null  $observaciones_nuevas
     * @param  float  $total_antes
     * @param  float  $total_despues
     * @param  array  $nuevas  U9: los renglones que se agregan.
     * @return array<int, array{etiqueta: string, valor: string}>
     */
    protected static function renglones_de_la_tarjeta(array $filas, array $cambios, Budget $presupuesto, $observaciones_nuevas, float $total_antes, float $total_despues, array $nuevas = []): array
    {
        $renglones = [];

        foreach ($cambios as $fila_id => $cambio) {

            $fila = $filas[$fila_id];

            if (!empty($cambio['quitar'])) {

                $renglones[] = ['etiqueta' => $fila['nombre'], 'valor' => 'se saca del presupuesto'];

                continue;
            }

            if (isset($cambio['amount'])) {

                $renglones[] = [
                    'etiqueta' => $fila['nombre'],
                    'valor'    => 'cantidad ' . PropuestaVentaIaHelper::porcentaje($fila['cantidad']) . ' → ' . PropuestaVentaIaHelper::porcentaje($cambio['amount']),
                ];
            }

            if (isset($cambio['bonus'])) {

                $renglones[] = [
                    'etiqueta' => $fila['nombre'],
                    'valor'    => 'bonif. ' . PropuestaVentaIaHelper::porcentaje($fila['bonificacion']) . ' % → ' . PropuestaVentaIaHelper::porcentaje($cambio['bonus']) . ' %',
                ];
            }
        }

        // U9: un renglón por artículo que se agrega, con su cantidad y su precio de lista.
        foreach ($nuevas as $nueva) {

            $renglones[] = [
                'etiqueta' => 'Agregar',
                'valor'    => $nueva['nombre'] . ' × ' . PropuestaVentaIaHelper::porcentaje($nueva['cantidad']) . ' a ' . FormatoIaHelper::monto($nueva['precio'])
                    . (is_null($nueva['bonificacion']) ? '' : ' (bonif. ' . PropuestaVentaIaHelper::porcentaje($nueva['bonificacion']) . ' %)'),
            ];
        }

        if (!is_null($observaciones_nuevas)) {

            $renglones[] = [
                'etiqueta' => 'Observaciones',
                'valor'    => (trim((string) $presupuesto->observations) === '' ? '(vacías)' : trim((string) $presupuesto->observations)) . ' → ' . ($observaciones_nuevas === '' ? '(vacías)' : $observaciones_nuevas),
            ];
        }

        $renglones[] = ['etiqueta' => 'Total', 'valor' => FormatoIaHelper::monto($total_antes) . ' → ' . FormatoIaHelper::monto($total_despues)];

        return $renglones;
    }

    /**
     * El cuerpo del `PUT api/budget/{id}`: el presupuesto completo tal como lo carga la pantalla (`Budget::withAll()`) con lo
     * pedido cambiado y el total del sistema. Los campos escalares van tal como están en la base (los guardados, sin
     * reformatear fechas) y SÓLO se mandan los que `update()` preserva cuando no vienen o los que necesita para no pisar nada;
     * el cobro, la lista de precios y la cotización quedan ausentes a propósito: clave ausente = se conserva lo guardado.
     *
     * @param  Budget  $presupuesto
     * @param  array  $cambios  [fila_id => {amount?, bonus?, quitar?}]
     * @param  string|null  $observaciones  Las nuevas, o null para conservar las guardadas.
     * @param  float  $total  El total del sistema con los cambios.
     * @param  array  $nuevas  U9: los renglones que se agregan (ya verificados por verificar_nuevas_para_ejecutar()).
     * @return array
     */
    protected static function payload_del_put(Budget $presupuesto, array $cambios, $observaciones, float $total, array $nuevas = []): array
    {
        $completo = Budget::withAll()->find($presupuesto->id);

        $crudo = $completo->getAttributes();

        $arreglo = $completo->toArray();

        // Los renglones de artículos con su pivote completo; los cambios van por el id de la fila del pivote.
        $articulos = [];

        foreach ((isset($arreglo['articles']) && is_array($arreglo['articles']) ? $arreglo['articles'] : []) as $articulo) {

            $fila_id = isset($articulo['pivot']['id']) ? (int) $articulo['pivot']['id'] : 0;

            if (isset($cambios[$fila_id])) {

                if (!empty($cambios[$fila_id]['quitar'])) {

                    continue;
                }

                if (isset($cambios[$fila_id]['amount'])) {

                    $articulo['pivot']['amount'] = $cambios[$fila_id]['amount'];
                }

                if (isset($cambios[$fila_id]['bonus'])) {

                    $articulo['pivot']['bonus'] = $cambios[$fila_id]['bonus'];
                }
            }

            $articulos[] = $articulo;
        }

        // U9: los renglones nuevos van PLANOS (la forma del alta: attachArticles() lee cada fila por separado, con o sin pivote).
        foreach ($nuevas as $nueva) {

            $articulos[] = self::fila_plana_de_un_articulo_nuevo($nueva);
        }

        // Descuentos y recargos del presupuesto: GeneralHelper::attachModels() los lee planos ({id, percentage}).
        $descuentos = self::planos_con_porcentaje(isset($arreglo['discounts']) && is_array($arreglo['discounts']) ? $arreglo['discounts'] : []);
        $recargos   = self::planos_con_porcentaje(isset($arreglo['surchages']) && is_array($arreglo['surchages']) ? $arreglo['surchages'] : []);

        $payload = [
            'client_id'                   => $crudo['client_id'],
            'start_at'                    => isset($crudo['start_at']) ? $crudo['start_at'] : null,
            'finish_at'                   => isset($crudo['finish_at']) ? $crudo['finish_at'] : null,
            'observations'                => is_null($observaciones) ? (isset($crudo['observations']) ? $crudo['observations'] : null) : $observaciones,
            'total'                       => $total,
            'budget_status_id'            => $crudo['budget_status_id'],
            'address_id'                  => isset($crudo['address_id']) ? $crudo['address_id'] : null,
            'sale_status_id'              => isset($crudo['sale_status_id']) ? $crudo['sale_status_id'] : null,
            'surchages_in_services'       => isset($crudo['surchages_in_services']) ? $crudo['surchages_in_services'] : null,
            'discounts_in_services'       => isset($crudo['discounts_in_services']) ? $crudo['discounts_in_services'] : null,
            'articles'                    => $articulos,
            'services'                    => isset($arreglo['services']) && is_array($arreglo['services']) ? $arreglo['services'] : [],
            'promocion_vinotecas'         => isset($arreglo['promocion_vinotecas']) && is_array($arreglo['promocion_vinotecas']) ? $arreglo['promocion_vinotecas'] : [],
            'combos'                      => isset($arreglo['combos']) && is_array($arreglo['combos']) ? $arreglo['combos'] : [],
            'discounts'                   => $descuentos,
            'surchages'                   => $recargos,
        ];

        // El monto del total forzado va pegado a `total` (update() lo asigna pelado): se conserva el guardado.
        if (array_key_exists('forzar_total_monto', $crudo)) {

            $payload['forzar_total_monto'] = $crudo['forzar_total_monto'];
        }

        // Las que `update()` preserva si no vienen (o vienen en null): se mandan sólo cuando hay un valor guardado.
        foreach (['aplicar_recargos_directo_a_items', 'aplicar_descuentos_directo_a_items', 'moneda_id', 'discount_stock', 'iva_aplicado', 'iva_en_articulos_sin_iva'] as $columna) {

            if (array_key_exists($columna, $crudo) && !is_null($crudo[$columna])) {

                $payload[$columna] = $crudo[$columna];
            }
        }

        return $payload;
    }

    /**
     * Resuelve los artículos que la persona quiere AGREGAR al presupuesto (`agregar`), con el precio de la lista del presupuesto
     * (U9, misión asistente-diario-20261205, F8).
     *
     * Cada artículo se resuelve por separado con `PropuestaVentaIaHelper::resolver_renglones()` (el mismo resolvedor del alta):
     * un nombre ambiguo devuelve `faltan` con las opciones, uno que no existe devuelve `error`. Un artículo que ya es un renglón
     * del presupuesto no se agrega dos veces: se pide cambiarle la cantidad. La lista de precios es la del presupuesto
     * (`budgets.price_type_id`); si no tiene, la que resuelve el sistema para su cliente. La bonificación de la fila nueva es la
     * suya, o la de `bonificacion_todos`, o ninguna.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  Budget  $presupuesto
     * @param  array  $input
     * @return array{nuevas: array<int, array{id: int, nombre: string, cantidad: float, precio: float, bonificacion: float|null}>}|array  La lista (vacía si no pidió agregar nada) o la respuesta negativa.
     */
    protected static function resolver_agregados(ContextoDeCargaIa $contexto, Budget $presupuesto, array $input)
    {
        $agregar = EntradaDeCargaIa::valor($input, 'agregar');

        if (is_null($agregar) || $agregar === [] || $agregar === '') {

            return ['nuevas' => []];
        }

        if (!is_array($agregar)) {

            return RespuestaDeCargaIa::error('agregar tiene que ser una lista de {articulo, cantidad, bonificacion}.');
        }

        if (count($agregar) > self::MAX_AGREGADOS) {

            return RespuestaDeCargaIa::error('Se pueden agregar hasta ' . self::MAX_AGREGADOS . ' artículos por vez. Pedímelo en dos partes.');
        }

        // La lista de precios del presupuesto: la guardada, o la que le toca a su cliente.
        $lista = null;

        if (!empty($presupuesto->price_type_id)) {

            $lista = PriceType::where('user_id', $contexto->owner_id)->where('id', (int) $presupuesto->price_type_id)->first();

        } else {

            $cliente = Client::where('user_id', $contexto->owner_id)->where('id', (int) $presupuesto->client_id)->first();

            if (!is_null($cliente)) {

                $lista = PropuestaVentaIaHelper::resolver_lista_de_precios($contexto, $cliente, '');

                if (RespuestaDeCargaIa::es_negativa($lista)) {

                    return $lista;
                }
            }
        }

        // Bonificación que se le aplica a toda fila nueva que no traiga la suya (la de bonificacion_todos, si vino).
        $a_todos = EntradaDeCargaIa::valor($input, 'bonificacion_todos');
        $bonificacion_a_todos = (!is_null($a_todos) && $a_todos !== '') ? self::bonificacion_valida($a_todos) : null;

        // Artículos que el presupuesto ya tiene como renglón.
        $ya_estan = DB::table('article_budget')->where('budget_id', $presupuesto->id)->pluck('article_id')->map(function ($id) {
            return (int) $id;
        })->all();

        $faltan  = [];
        $opciones = [];
        $nuevas  = [];

        foreach (array_values($agregar) as $item) {

            $item = is_array($item) ? $item : [];

            $resuelto = PropuestaVentaIaHelper::resolver_renglones($contexto, [$item], $lista, null, $faltan, $opciones);

            if (RespuestaDeCargaIa::es_negativa($resuelto)) {

                return $resuelto;
            }

            // Pendiente (ambiguo): ya quedó anotado en $faltan; se sigue con el resto para preguntar todo junto.
            if (count($resuelto) !== 1) {

                continue;
            }

            $renglon = $resuelto[0];
            $id = (int) $renglon['article']->id;

            if (in_array($id, $ya_estan, true) || isset($nuevas[$id])) {

                return RespuestaDeCargaIa::error(
                    $renglon['article']->name . ' ya es un renglón del presupuesto N° ' . $presupuesto->num . ': para cambiarle la cantidad usá renglones (renglon y cantidad), no agregar.'
                );
            }

            $propia = EntradaDeCargaIa::valor($item, 'bonificacion');
            $bonificacion = (!is_null($propia) && $propia !== '') ? self::bonificacion_valida($propia) : $bonificacion_a_todos;

            if (!is_null($propia) && $propia !== '' && is_null($bonificacion)) {

                return RespuestaDeCargaIa::error('La bonificación de "' . $renglon['article']->name . '" tiene que ser un porcentaje de 0 a 100.');
            }

            $nuevas[$id] = [
                'id'           => $id,
                'nombre'       => (string) $renglon['article']->name,
                'cantidad'     => (float) $renglon['cantidad'],
                'precio'       => (float) $renglon['precio'],
                'bonificacion' => $bonificacion,
            ];
        }

        if (count($faltan)) {

            return RespuestaDeCargaIa::faltan($faltan, $opciones);
        }

        return ['nuevas' => array_values($nuevas)];
    }

    /**
     * Al confirmar: los renglones nuevos de la tarjeta siguen siendo artículos activos del dueño y ninguno entró mientras tanto
     * al presupuesto (U9). Devuelve la lista normalizada.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  Budget  $presupuesto
     * @param  array  $nuevas  `datos.nuevos` de la tarjeta.
     * @return array<int, array{id: int, nombre: string, cantidad: float, precio: float, bonificacion: float|null}>
     *
     * @throws AccionIaException
     */
    protected static function verificar_nuevas_para_ejecutar(ContextoDeCargaIa $contexto, Budget $presupuesto, array $nuevas): array
    {
        if (!count($nuevas)) {

            return [];
        }

        $ids = [];

        foreach ($nuevas as $nueva) {

            $ids[] = is_array($nueva) && isset($nueva['id']) ? (int) $nueva['id'] : 0;
        }

        $existen = Article::where('user_id', $contexto->owner_id)->where('status', 'active')->whereIn('id', $ids)->count('id');

        if ($existen !== count(array_unique($ids))) {

            throw new AccionIaException(422, 'Alguno de los artículos que había que agregar ya no existe entre tus artículos activos. Pedímelo de nuevo.');
        }

        $ya_estan = DB::table('article_budget')->where('budget_id', $presupuesto->id)->whereIn('article_id', $ids)->exists();

        if ($ya_estan) {

            throw new AccionIaException(409, 'Alguno de los artículos que había que agregar ya está en el presupuesto N° ' . $presupuesto->num . '. Pedímelo de nuevo.', AiMessageAction::ESTADO_VENCIDA);
        }

        $normalizadas = [];

        foreach ($nuevas as $nueva) {

            $normalizadas[] = [
                'id'           => (int) $nueva['id'],
                'nombre'       => isset($nueva['nombre']) ? (string) $nueva['nombre'] : '',
                'cantidad'     => (float) $nueva['cantidad'],
                'precio'       => (float) $nueva['precio'],
                'bonificacion' => (isset($nueva['bonificacion']) && !is_null($nueva['bonificacion'])) ? (float) $nueva['bonificacion'] : null,
            ];
        }

        return $normalizadas;
    }

    /**
     * Deja el nombre del artículo en `article_budget.name` de las filas que se agregaron (U9).
     *
     * El PUT guarda el nombre del pivote sólo si es distinto del del artículo (`SaleHelper::get_custom_name_for_pivot`), así
     * que una fila nueva queda con `name` null. Las filas que guarda la pantalla de Vender llevan el nombre con el que se
     * presupuestó; se completa para que el renglón agregado no se distinga de los demás. Nunca pisa un nombre ya cargado.
     *
     * @param  int  $presupuesto_id
     * @param  array  $nuevas  Los renglones agregados.
     * @return void
     */
    protected static function nombrar_los_renglones_nuevos(int $presupuesto_id, array $nuevas): void
    {
        // Sin la columna (ventana del deploy) no hay nada que completar.
        if (!count($nuevas) || !Schema::hasColumn('article_budget', 'name')) {

            return;
        }

        foreach ($nuevas as $nueva) {

            $nombre = Article::where('id', (int) $nueva['id'])->value('name');

            if (is_null($nombre) || trim((string) $nombre) === '') {
                continue;
            }

            DB::table('article_budget')
                ->where('budget_id', $presupuesto_id)
                ->where('article_id', (int) $nueva['id'])
                ->whereNull('name')
                ->update(['name' => (string) $nombre]);
        }
    }

    /**
     * La fila PLANA de un artículo que se agrega, como la espera `BudgetHelper::attachArticles()` (la misma forma que arma el
     * alta, `PropuestaPresupuestoIaHelper::payload()`): los datos del artículo salen de la base, no de la tarjeta, salvo la
     * cantidad, el precio y la bonificación que la persona vio.
     *
     * @param  array  $nueva  {id, nombre, cantidad, precio, bonificacion}.
     * @return array<string, mixed>
     */
    protected static function fila_plana_de_un_articulo_nuevo(array $nueva): array
    {
        $article = Article::find((int) $nueva['id']);

        return [
            'id'                          => (int) $nueva['id'],
            'status'                      => is_null($article) ? 'active' : (string) $article->status,
            'cost_in_dollars'             => is_null($article) ? null : $article->cost_in_dollars,
            'name'                        => is_null($article) ? (string) $nueva['nombre'] : (string) $article->name,
            'name_vender_personalizado'   => null,
            'amount'                      => (float) $nueva['cantidad'],
            'price'                       => (float) $nueva['precio'],
            'cost'                        => is_null($article) ? null : $article->cost,
            'costo_real'                  => is_null($article) ? null : $article->costo_real,
            'unidades_individuales'       => is_null($article) ? null : $article->unidades_individuales,
            'presentacion'                => is_null($article) ? null : $article->presentacion,
            'price_type_personalizado_id' => null,
            'bonus'                       => $nueva['bonificacion'],
            'location'                    => null,
        ];
    }

    /**
     * Los descuentos o recargos del presupuesto como los espera `GeneralHelper::attachModels()`: `{id, percentage}` planos
     * (en el modelo, el porcentaje viene dentro de `pivot`).
     *
     * @param  array  $items  La relación tal como sale de `toArray()`.
     * @return array<int, array{id: mixed, percentage: mixed}>
     */
    protected static function planos_con_porcentaje(array $items): array
    {
        $planos = [];

        foreach ($items as $item) {

            $planos[] = ['id' => $item['id'], 'percentage' => isset($item['pivot']['percentage']) ? $item['pivot']['percentage'] : 0];
        }

        return $planos;
    }
}
