<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\Helpers\puntos\PuntosConfigHelper;
use App\Models\SistemaDePuntos;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ABM de la configuración del programa de puntos del comercio.
 *
 *   GET    api/sistema-de-puntos        -> los programas del comercio, con sus listas de precio
 *   POST   api/sistema-de-puntos        -> crea uno
 *   GET    api/sistema-de-puntos/{id}   -> uno solo
 *   PUT    api/sistema-de-puntos/{id}   -> lo edita
 *   DELETE api/sistema-de-puntos/{id}   -> lo borra (el histórico de movimientos NO se toca)
 *
 * Es un ABM genérico de la SPA (`src/models/sistema_de_puntos.js`), así que el contrato de las
 * respuestas es el del resto de los ABM: `{'models': [...]}` en el index y `{'model': {...}}` en
 * el resto. No es una elección de esta misión: `src/store/__base_store.js` lee esas claves y
 * `routeString('sistema_de_puntos')` arma la URL `sistema-de-puntos` sola.
 *
 * -------------------------------------------------------------------------------------------
 * 🔴 EL INVARIANTE "UN SOLO PROGRAMA ACTIVO POR COMERCIO" VIVE ACÁ, NO EN LA BASE
 * -------------------------------------------------------------------------------------------
 *
 * `sistemas_de_puntos` NO tiene unique en `user_id`: la tabla es plural a propósito, para poder
 * tener varios programas el día que se quieran sin un backfill sobre las bases de los ~40
 * clientes. Lo que el MVP necesita es que `PuntosConfigHelper::programa_activo()` tenga una sola
 * respuesta posible, y eso se consigue apagando los demás al guardar uno con `activo = 1`, en la
 * MISMA transacción que la escritura (`apagar_los_demas()` más abajo).
 *
 * Un unique acá rompería el día que se quieran varios; el apagado en código no.
 *
 * -------------------------------------------------------------------------------------------
 * 🔴 Y POR ESO TAMBIÉN SE LLAMA A PuntosConfigHelper::limpiar_memo()
 * -------------------------------------------------------------------------------------------
 *
 * Ese helper memoiza "¿hay programa activo?" en una `static` por `user_id` que dura todo el
 * proceso, porque el reconciliador de acumulación lo pregunta cientos de veces por request
 * (cuelga de `CurrentAcountHelper::checkPagos()`). Si se guarda la configuración y no se tira la
 * memoria, lo que quede de ESE request sigue decidiendo con la configuración vieja: se prende el
 * programa y la venta que se guarda a continuación no acumula, sin ningún error a la vista.
 *
 * PHP 7.4 estricto: ninguna sintaxis de PHP 8 en ningún camino de este archivo.
 */
class SistemaDePuntosController extends Controller
{
    /** Mensaje del 404 cuando el id pedido no es de este comercio. */
    const MENSAJE_NO_ENCONTRADO = 'No se encontró el sistema de puntos.';

    /**
     * Los meses de vencimiento que se aplican cuando el request NO trae la clave. Es el mismo
     * default de la migración y el que prellena el ABM de la SPA. Ver vencimiento_del_request().
     */
    const VENCIMIENTO_MESES_DEFAULT = 12;

    public function index()
    {
        $models = SistemaDePuntos::where('user_id', $this->userId())
                                    ->orderBy('created_at', 'DESC')
                                    ->withAll()
                                    ->get();

        return response()->json([
            'models' => $models,
            'filtrado_por_medio_de_pago_disponible' => SistemaDePuntos::soporta_filtro_por_medio_de_pago(),
        ], 200);
    }

    public function store(Request $request)
    {
        $error = $this->validar($request);

        if (!is_null($error)) {
            return response()->json($error, 422);
        }

        // La configuración del filtro por medio de pago se valida entera antes de escribir nada.
        $error_de_medios = $this->validar_medios_de_pago($request);

        if (!is_null($error_de_medios)) {
            return response()->json($error_de_medios, 422);
        }

        $user_id = $this->userId();
        $filtro_disponible = SistemaDePuntos::soporta_filtro_por_medio_de_pago();

        $model = null;

        /*
         * La creación, el pivot y el apagado de los demás van juntos o no van: si el apagado
         * quedara afuera de la transacción, un error en el medio dejaría dos programas activos
         * y `programa_activo()` empezaría a devolver el que no es.
         */
        DB::transaction(function () use ($request, $user_id, $filtro_disponible, &$model) {

            $atributos = [
                'user_id'           => $user_id,
                'nombre'            => $this->nombre_del_request($request),
                'activo'            => $this->activo_del_request($request),
                'puntos_cada'       => $this->decimal_del_request($request, 'puntos_cada', 1000),
                'puntos_por_tramo'  => $this->decimal_del_request($request, 'puntos_por_tramo', 1),
                'valor_punto'       => $this->decimal_del_request($request, 'valor_punto', 10),
                'vencimiento_meses' => $this->vencimiento_del_request($request),
                'minimo_canje'      => $this->decimal_del_request($request, 'minimo_canje', 500),
                'tope_porcentaje'   => $this->decimal_del_request($request, 'tope_porcentaje', 20),
            ];

            if ($filtro_disponible) {
                $atributos['filtrar_por_medio_de_pago'] = $this->filtro_del_request($request, 0);
                $atributos['filtro_medio_de_pago_desde'] = $atributos['filtrar_por_medio_de_pago']
                    ? Carbon::now()
                    : $this->fecha_de_regla_historica($user_id);
            }

            $model = SistemaDePuntos::create($atributos);

            $this->sincronizar_price_types($model, $request);

            $this->sincronizar_medios_de_pago($model, $request);

            $this->apagar_los_demas($model);
        });

        PuntosConfigHelper::limpiar_memo($user_id);

        return response()->json(['model' => $this->fullModel('sistema_de_puntos', $model->id)], 201);
    }

    public function show($id)
    {
        $model = $this->model_del_comercio($id);

        if (is_null($model)) {
            return response()->json(['message' => self::MENSAJE_NO_ENCONTRADO], 404);
        }

        return response()->json(['model' => $this->fullModel('sistema_de_puntos', $id)], 200);
    }

    public function update(Request $request, $id)
    {
        $model = $this->model_del_comercio($id);

        if (is_null($model)) {
            return response()->json(['message' => self::MENSAJE_NO_ENCONTRADO], 404);
        }

        $error = $this->validar($request);

        if (!is_null($error)) {
            return response()->json($error, 422);
        }

        // La configuración del filtro por medio de pago se valida entera antes de escribir nada.
        $error_de_medios = $this->validar_medios_de_pago($request);

        if (!is_null($error_de_medios)) {
            return response()->json($error_de_medios, 422);
        }

        $user_id = $this->userId();

        $filtro_disponible = SistemaDePuntos::soporta_filtro_por_medio_de_pago();
        $actualizado = DB::transaction(function () use ($request, $model, $filtro_disponible) {
            // Una edición que omite el filtro conserva los valores confirmados por la edición anterior.
            $model = SistemaDePuntos::whereKey($model->id)->lockForUpdate()->first();
            if ($model === null) {
                return false;
            }

            $model->nombre            = $this->nombre_del_request($request);
            $model->activo            = $this->activo_del_request($request);
            $model->puntos_cada       = $this->decimal_del_request($request, 'puntos_cada', 1000);
            $model->puntos_por_tramo  = $this->decimal_del_request($request, 'puntos_por_tramo', 1);
            $model->valor_punto       = $this->decimal_del_request($request, 'valor_punto', 10);
            $model->vencimiento_meses = $this->vencimiento_del_request($request);
            $model->minimo_canje      = $this->decimal_del_request($request, 'minimo_canje', 500);
            $model->tope_porcentaje   = $this->decimal_del_request($request, 'tope_porcentaje', 20);

            /*
             * Filtro por medio de pago: sin la clave se conserva lo guardado (la SPA anterior postea
             * el modelo entero sin ella). `filtro_medio_de_pago_desde` se reescribe sólo cuando el
             * filtro pasa de apagado a prendido y nunca se borra al apagarlo.
             */
            if ($filtro_disponible) {
                $estaba_prendido = (int) $model->filtrar_por_medio_de_pago;
                $model->filtrar_por_medio_de_pago = $this->filtro_del_request($request, $estaba_prendido);
                if ($model->filtrar_por_medio_de_pago && !$estaba_prendido) {
                    $model->filtro_medio_de_pago_desde = Carbon::now();
                } elseif (!$model->filtro_medio_de_pago_desde) {
                    $model->filtro_medio_de_pago_desde = $this->fecha_de_regla_historica($model->user_id);
                }
            }

            $model->save();

            $this->sincronizar_price_types($model, $request);

            $this->sincronizar_medios_de_pago($model, $request);

            $this->apagar_los_demas($model);
            return true;
        });

        if (!$actualizado) {
            return response()->json(['message' => self::MENSAJE_NO_ENCONTRADO], 404);
        }

        PuntosConfigHelper::limpiar_memo($user_id);

        return response()->json(['model' => $this->fullModel('sistema_de_puntos', $model->id)], 200);
    }

    public function destroy($id)
    {
        $model = $this->model_del_comercio($id);

        if (is_null($model)) {
            return response()->json(['message' => self::MENSAJE_NO_ENCONTRADO], 404);
        }

        $user_id = $model->user_id;

        DB::transaction(function () use ($model) {

            /*
             * Se sueltan las listas de precio del pivot y se borra la configuración. Los
             * `movimiento_puntos` NO se tocan: son el libro del negocio y siguen explicando el
             * saldo de cada cliente aunque el programa se dé de baja. Su
             * `sistema_de_puntos_id` queda apuntando a una fila que ya no está, que es
             * exactamente lo que se quiere: el histórico dice con qué configuración se otorgó.
             */
            $model->price_types()->detach();
            if (SistemaDePuntos::soporta_filtro_por_medio_de_pago()) {
                $model->current_acount_payment_methods()->detach();
                if ($model->filtro_medio_de_pago_desde) {
                    SistemaDePuntos::where('user_id', $model->user_id)
                        ->where('id', '<>', $model->id)
                        ->whereNull('filtro_medio_de_pago_desde')
                        ->update(['filtro_medio_de_pago_desde' => $model->filtro_medio_de_pago_desde]);
                }
            }

            $model->delete();
        });

        PuntosConfigHelper::limpiar_memo($user_id);

        return response(null);
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Privados
     * ---------------------------------------------------------------------------------------
     */

    /**
     * El programa pedido, si es de este comercio.
     *
     * 🔴 El filtro por `user_id` va en la query y no en un `if` después del `find()`: es la
     * única cosa que separa la configuración de un cliente de la de otro en una instancia
     * compartida.
     *
     * @param  int  $id
     * @return \App\Models\SistemaDePuntos|null
     */
    private function model_del_comercio($id)
    {
        return SistemaDePuntos::where('id', $id)
                                ->where('user_id', $this->userId())
                                ->first();
    }

    /**
     * Apaga todos los programas del comercio menos el que se acaba de guardar.
     *
     * Corre siempre, aun cuando el que se guardó quedó en `activo = 0`: en ese caso no hay nada
     * que apagar y el UPDATE no toca ninguna fila. Se prefiere una condición de menos a una
     * rama que solo se ejecuta a veces.
     *
     * @param  \App\Models\SistemaDePuntos  $model
     * @return void
     */
    private function apagar_los_demas($model)
    {
        if (!$model->activo) {
            return;
        }

        SistemaDePuntos::where('user_id', $model->user_id)
                        ->where('id', '!=', $model->id)
                        ->where('activo', 1)
                        ->update(['activo' => 0]);
    }

    /**
     * Sincroniza las listas de precio del programa con lo que mandó el ABM.
     *
     * Misma llamada que usa `CategoryController@store` para su pivot con listas: `detach()` +
     * `attach()` con el valor del pivot. El `multiplicador` viaja aunque la interfaz del MVP no
     * lo exponga (hedge de la decisión del 21/8/2026): si no viene en el pivot llega `null`, que
     * es "usá la tasa global".
     *
     * @param  \App\Models\SistemaDePuntos  $model
     * @param  \Illuminate\Http\Request     $request
     * @return void
     */
    private function sincronizar_price_types($model, Request $request)
    {
        $price_types = $request->price_types;

        if (!is_array($price_types)) {
            $price_types = [];
        }

        GeneralHelper::attachModels($model, 'price_types', $price_types, ['multiplicador']);
    }

    /**
     * El valor del interruptor `filtrar_por_medio_de_pago` del request, normalizado a 1 o 0.
     *
     * Es opcional: si la clave no viene se devuelve `$default` (0 en el alta; lo guardado en la
     * edición), de modo que una SPA anterior que no conoce el filtro no lo apague ni lo prenda.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int                        $default  Valor cuando la clave no viene.
     * @return int
     */
    private function filtro_del_request(Request $request, $default)
    {
        if (!$request->has('filtrar_por_medio_de_pago')) {
            return (int) $default;
        }

        return filter_var($request->input('filtrar_por_medio_de_pago'), FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }

    /**
     * Si se borró el programa original, su reemplazo todavía debe respetar las reglas de sus ventas.
     * La búsqueda se hace al configurar el programa y queda guardada para los cobros posteriores.
     */
    private function fecha_de_regla_historica($user_id)
    {
        return DB::table('puntos_reglas_de_venta')->where('user_id', $user_id)->min('created_at');
    }

    /**
     * La lista de medios del request si vino como array, o null si la clave no vino.
     *
     * Un array vacío reemplaza la lista guardada. Una clave ausente conserva los medios.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|null
     */
    private function medios_del_request(Request $request)
    {
        if (!$request->has('current_acount_payment_methods')) {
            return null;
        }

        $medios = $request->input('current_acount_payment_methods');

        return is_array($medios) ? $medios : null;
    }

    /**
     * La tasa propia de una fila de medio: `pivot.puntos_por_tramo`, o null si va vacía ("la tasa
     * del programa"). No valida: eso lo hace validar_medios_de_pago().
     *
     * @param  mixed  $fila  Una fila de `current_acount_payment_methods` del request.
     * @return mixed  Lo que vino (número, cadena) o null si no hay tasa propia.
     */
    private function tasa_de_la_fila($fila)
    {
        if (!is_array($fila) || !isset($fila['pivot']) || !is_array($fila['pivot'])) {
            return null;
        }

        $tasa = array_key_exists('puntos_por_tramo', $fila['pivot']) ? $fila['pivot']['puntos_por_tramo'] : null;

        return (is_null($tasa) || $tasa === '') ? null : $tasa;
    }

    /**
     * Valida la lista de medios del filtro por medio de pago. Devuelve null si está todo bien o el
     * cuerpo del 422 `{message, medios_de_pago_invalidos: true}`.
     *
     * 🔴 RAZÓN FUERTE PARA VALIDAR EN EL SERVIDOR (el repo prefiere validar en el front): esta
     * lista decide cuántos puntos —o sea plata— se regalan, y la puede llamar cualquier cliente del
     * endpoint, no sólo el ABM. Un id inexistente o repetido o una tasa en cero o no numérica
     * dejaría un programa que emite puntos de más, de menos o ninguno sin error visible. Con la
     * lista inválida no se escribe NADA (ni la fila del programa ni el pivot).
     *
     * Con la clave ausente no hay nada que validar. Un array vacío es válido (el filtro prendido
     * sin ningún medio no acumula para nadie).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|null
     */
    private function validar_medios_de_pago(Request $request)
    {
        if (!$request->hasAny(['filtrar_por_medio_de_pago', 'current_acount_payment_methods'])) {
            return null;
        }

        if (!SistemaDePuntos::soporta_filtro_por_medio_de_pago()) {
            return $this->error_de_medios('La configuración de puntos por medio de pago aún no está disponible.');
        }

        $medios = $this->medios_del_request($request);

        if (is_null($medios)) {
            return $request->has('current_acount_payment_methods')
                ? $this->error_de_medios('Los medios de pago elegidos tienen que enviarse como una lista.')
                : null;
        }

        // Ids ya vistos, para detectar repetidos.
        $vistos = [];

        foreach ($medios as $fila) {

            $id = is_array($fila) ? filter_var($fila['id'] ?? null, FILTER_VALIDATE_INT) : false;
            if ($id === false || $id <= 0) {
                return $this->error_de_medios('Hay un medio de pago sin identificar en la configuración de puntos.');
            }

            if (in_array($id, $vistos, true)) {
                return $this->error_de_medios('Un medio de pago no puede estar dos veces en la configuración de puntos.');
            }

            $vistos[] = $id;

            $tasa = $this->tasa_de_la_fila($fila);

            if ($tasa !== null && (!is_numeric($tasa) || round((float) $tasa, 2) <= 0 || (float) $tasa >= 1e18)) {
                return $this->error_de_medios('Ingresá una cantidad de puntos por tramo válida, de al menos 0,01, o dejala vacía para usar la del programa.');
            }
        }

        if (count($vistos)) {

            $existentes = DB::table('current_acount_payment_methods')->whereIn('id', $vistos)->count();

            if ($existentes !== count($vistos)) {
                return $this->error_de_medios('Alguno de los medios de pago elegidos no existe.');
            }
        }

        return null;
    }

    /**
     * El cuerpo del 422 de la configuración de medios de pago.
     *
     * @param  string  $mensaje
     * @return array
     */
    private function error_de_medios($mensaje)
    {
        return ['message' => $mensaje, 'medios_de_pago_invalidos' => true];
    }

    /**
     * Reemplaza los medios elegidos del programa por los del request (detach + attach con la tasa
     * propia). Sin la clave en el request no toca nada. Ya validada por validar_medios_de_pago().
     *
     * @param  \App\Models\SistemaDePuntos  $model
     * @param  \Illuminate\Http\Request     $request
     * @return void
     */
    private function sincronizar_medios_de_pago($model, Request $request)
    {
        $medios = $this->medios_del_request($request);

        if (is_null($medios)) {
            return;
        }

        $tasas_por_medio = [];
        foreach ($medios as $fila) {
            $tasa = $this->tasa_de_la_fila($fila);
            $tasas_por_medio[(int) $fila['id']] = [
                'puntos_por_tramo' => is_null($tasa) ? null : round((float) $tasa, 2),
            ];
        }

        $model->current_acount_payment_methods()->sync($tasas_por_medio);
    }

    /**
     * Los chequeos que hacen falta antes de escribir. Devuelve null si está todo bien, o el
     * cuerpo del 422.
     *
     * Es el mismo criterio de `LimiteCreditoHelper`: la validación devuelve un array y el que
     * llama decide el código, en vez de tirar una excepción que después hay que atrapar.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|null
     */
    private function validar(Request $request)
    {
        /*
         * 🔴 `puntos_cada` en 0 no es un error de tipeo cualquiera: es el divisor del cálculo
         * (`PuntosBaseHelper::puntos_de_la_base()`), que se defiende devolviendo 0 puntos. O sea
         * que un 0 acá deja el programa prendido y emitiendo nada, sin un solo error a la vista.
         * Se corta en la puerta.
         */
        if ($this->decimal_del_request($request, 'puntos_cada', 1000) <= 0) {
            return ['message' => 'Cada cuántos pesos se dan puntos tiene que ser mayor a cero.'];
        }

        if ($this->decimal_del_request($request, 'puntos_por_tramo', 1) <= 0) {
            return ['message' => 'Los puntos por tramo tienen que ser mayores a cero.'];
        }

        if ($this->decimal_del_request($request, 'valor_punto', 10) <= 0) {
            return ['message' => 'El valor del punto tiene que ser mayor a cero.'];
        }

        if ($this->decimal_del_request($request, 'minimo_canje', 500) < 0) {
            return ['message' => 'El mínimo de canje no puede ser negativo.'];
        }

        $tope = $this->decimal_del_request($request, 'tope_porcentaje', 20);

        if ($tope < 0 || $tope > 100) {
            return ['message' => 'El tope de pago con puntos tiene que estar entre 0 y 100 por ciento.'];
        }

        $vencimiento = $this->vencimiento_del_request($request);

        if (!is_null($vencimiento) && $vencimiento <= 0) {
            return ['message' => 'Los meses de vencimiento tienen que ser mayores a cero, o quedar vacíos para que los puntos no venzan.'];
        }

        return null;
    }

    /**
     * @param  \Illuminate\Http\Request  $request
     * @return string
     */
    private function nombre_del_request(Request $request)
    {
        $nombre = trim((string) $request->nombre);

        return $nombre === '' ? 'Programa de puntos' : $nombre;
    }

    /**
     * El `activo` del request, normalizado a 1 o 0.
     *
     * El ABM manda un checkbox, que puede llegar como `true`, `1`, `'1'` o directamente no
     * llegar. `filter_var` con FILTER_VALIDATE_BOOLEAN es el mismo criterio que usan los otros
     * controllers del repo para los checkbox del ABM.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return int
     */
    private function activo_del_request(Request $request)
    {
        return filter_var($request->activo, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }

    /**
     * @param  \Illuminate\Http\Request  $request
     * @param  string                    $key
     * @param  float                     $default
     * @return float
     */
    private function decimal_del_request(Request $request, $key, $default)
    {
        $valor = $request->input($key);

        if (is_null($valor) || $valor === '') {
            return (float) $default;
        }

        return (float) $valor;
    }

    /**
     * Los meses de vencimiento, o null si los puntos no vencen.
     *
     * ─────────────────────────────────────────────────────────────────────────────
     *  🔴 SON TRES INTENCIONES, NO DOS, Y HAY QUE PODER EXPRESAR LAS TRES.
     *
     *    | el request NO trae la clave        | el dueño no dijo nada  | 12 meses (el default) |
     *    | la clave llega vacía ('' o null)   | "que no venzan nunca"  | null                  |
     *    | la clave llega con un número       | lo que pidió           | ese número            |
     *
     *  Hasta el 22/8/2026 las dos primeras filas caían en la misma respuesta (`null`), y ése
     *  era el bug: era el ÚNICO de los seis campos del programa sin default —los otros cinco
     *  tienen 1000 / 1 / 10 / 500 / 20—, así que un POST que no mandara `vencimiento_meses`
     *  dejaba el programa emitiendo puntos QUE NO VENCEN NUNCA, que es exactamente el pasivo
     *  que el vencimiento existe para cerrar. Por la pantalla no se veía porque la SPA
     *  prellena 12; se veía desde cualquier otro cliente del endpoint.
     *
     *  "Sin vencimiento" SIGUE SIENDO una configuración legítima, y por eso no alcanza con
     *  ponerle un default a secas: hay que separar "no mandó nada" de "mandó vacío a
     *  propósito". La separación es `has()`, que pregunta si la CLAVE está en el request y no
     *  qué valor trae — es lo único que distingue el silencio de la decisión.
     * ─────────────────────────────────────────────────────────────────────────────
     *
     * @param  \Illuminate\Http\Request  $request
     * @return int|null
     */
    private function vencimiento_del_request(Request $request)
    {
        if (!$request->has('vencimiento_meses')) {
            return self::VENCIMIENTO_MESES_DEFAULT;
        }

        $valor = $request->input('vencimiento_meses');

        if (is_null($valor) || $valor === '') {
            return null;
        }

        return (int) $valor;
    }
}
