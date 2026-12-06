<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\Article;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Herramienta de lectura `consultar_historial_de_articulo` (misión asistente-diario-20261206, U1: G1 + G5).
 *
 * 🔴 EL PROBLEMA: el sistema guarda el antes→después de lo que le pasó a un artículo, pero el asistente no lo podía leer.
 *  - G1 (Pesca Mayorista, conv. 71): tres actualizaciones masivas sobre una caña (precio final +8 %, costo +8 %, margen en 0).
 *    El costo se subió UNA vez y el asistente dijo «está incrementado dos veces» y «no tengo el costo original»: las dos cosas
 *    falsas. `masive_update_article.changes_json` guarda el valor de antes y de después de cada masiva.
 *  - G5 (Ferre Total, conv. 125): una compra con «Actualizar precios» cambió el proveedor y el código de proveedor de la
 *    ficha (regla deliberada) y el asistente se contradijo. `audit_logs` guarda esa modificación con su valor viejo y nuevo.
 *
 * Qué devuelve: el estado actual (`actual`) y hasta 30 cambios (`cambios`), del más nuevo al más viejo, de dos fuentes:
 *  1. las actualizaciones masivas del dueño que tocaron el artículo (`masive_update_article`);
 *  2. el registro de auditoría de la ficha (`audit_logs`): compras, ficha, pantallas y procesos.
 *
 * Reglas:
 *  - Sólo artículos del dueño (tenencia), también los inactivos. Sólo lectura.
 *  - Sin el permiso `article.cost` no sale ni el costo ni el margen, en ninguna parte de la respuesta.
 *  - Nunca devuelve la IP ni el lote (`batch_uuid`) del registro de auditoría.
 *
 * PHP 7.4: sin match, nullsafe ni funciones de PHP 8.
 */
class HistorialDeArticuloIaHelper
{
    /** Cuántos días hacia atrás se mira si no se pide otra cosa. */
    const DIAS_POR_DEFECTO = 90;

    /** Tope de días hacia atrás. */
    const DIAS_MAXIMOS = 365;

    /** Cuántos cambios devuelve como máximo. */
    const MAX_CAMBIOS = 30;

    /** Cuántas opciones se ofrecen cuando el texto encaja con varios artículos. */
    const MAX_OPCIONES = 10;

    /** Permiso de ver costos (el mismo que usa el resto de las herramientas de lectura). */
    const PERMISO_COSTO = 'article.cost';

    /**
     * Los campos del artículo que se muestran, con su etiqueta, su tipo y si dependen del permiso de costo.
     * El orden importa: es el orden en que salen los renglones de un cambio.
     * Tipos: texto, numero, proveedor (id → nombre), si_no.
     *
     * @var array<string, array{0: string, 1: string, 2: bool}>
     */
    const CAMPOS = [
        'provider_id'                   => ['proveedor', 'proveedor', false],
        'provider_code'                 => ['código de proveedor', 'texto', false],
        'name'                          => ['nombre', 'texto', false],
        'bar_code'                      => ['código de barras', 'texto', false],
        'price'                         => ['precio manual', 'numero', false],
        'final_price'                   => ['precio final', 'numero', false],
        'status'                        => ['estado', 'texto', false],
        'cost'                          => ['costo', 'numero', true],
        'percentage_gain'               => ['margen', 'numero', true],
        'apply_provider_percentage_gain' => ['usa el margen del proveedor', 'si_no', true],
        'cost_in_dollars'               => ['costo en dólares', 'si_no', true],
    ];

    /** Lo que dice la nota fija de la respuesta. */
    const NOTA = 'Los valores de antes salen del registro del sistema; el precio final que recalcula una masiva no queda en su registro: está en actual.';

    /**
     * La herramienta: el estado actual de un artículo y lo que le cambió.
     *
     * @param  int  $owner_id  Dueño (nunca Auth).
     * @param  User|null  $persona  Quien pregunta (para el permiso de costo).
     * @param  array  $input  articulo_id | articulo (nombre o código), dias.
     * @return array<string, mixed>
     */
    public static function consultar($owner_id, $persona, array $input): array
    {
        $owner_id = (int) $owner_id;

        $ve_costo = PermisosIaHelper::puede($persona, self::PERMISO_COSTO);

        $dias = isset($input['dias']) ? (int) $input['dias'] : self::DIAS_POR_DEFECTO;
        $dias = max(1, min(self::DIAS_MAXIMOS, $dias > 0 ? $dias : self::DIAS_POR_DEFECTO));

        $resolucion = self::resolver_articulo($owner_id, $input);

        if (!($resolucion instanceof Article)) {

            return $resolucion;
        }

        $articulo = $resolucion;

        $desde = Carbon::now()->subDays($dias)->format('Y-m-d H:i:s');

        // Cada fuente trae como mucho MAX_CAMBIOS: alcanza para armar los más nuevos de las dos juntas.
        $crudos = array_merge(
            self::cambios_de_masivas($owner_id, $articulo, $desde),
            self::cambios_de_auditoria($owner_id, $articulo, $desde)
        );

        usort($crudos, function ($a, $b) {

            $por_fecha = strcmp($b['momento'], $a['momento']);

            return $por_fecha !== 0 ? $por_fecha : $b['orden'] <=> $a['orden'];
        });

        $nombres_de_proveedores = self::nombres_de_proveedores($owner_id, $crudos, $articulo);

        $cambios = [];

        foreach ($crudos as $crudo) {

            $campos = self::campos_legibles($crudo['antes'], $crudo['despues'], $ve_costo, $nombres_de_proveedores);

            if (!count($campos)) {

                continue;
            }

            $cambios[] = [
                'fecha'  => substr($crudo['momento'], 0, 16),
                'desde'  => $crudo['desde'],
                'quien'  => $crudo['quien'],
                'campos' => $campos,
            ];

            if (count($cambios) >= self::MAX_CAMBIOS) {

                break;
            }
        }

        return [
            'ok'              => true,
            'articulo'        => ['id' => (int) $articulo->id, 'nombre' => (string) $articulo->name],
            'actual'          => self::estado_actual($articulo, $ve_costo, $nombres_de_proveedores),
            'dias_revisados'  => $dias,
            'cambios'         => $cambios,
            'masivas_en_cola' => self::masivas_en_cola($owner_id),
            'nota'            => self::NOTA,
        ];
    }

    /**
     * Encuentra el artículo del dueño pedido por id o por texto. Devuelve el artículo, o la respuesta de error / de «cuál de
     * estos» lista para devolver.
     *
     * @param  int  $owner_id
     * @param  array  $input
     * @return Article|array
     */
    protected static function resolver_articulo($owner_id, array $input)
    {
        if (!empty($input['articulo_id'])) {

            $articulo = Article::where('user_id', $owner_id)->where('id', (int) $input['articulo_id'])->first();

            if (is_null($articulo)) {

                return RespuestaDeCargaIa::error('No encontré ese artículo en tu negocio.');
            }

            return $articulo;
        }

        $texto = isset($input['articulo']) ? trim((string) $input['articulo']) : '';

        if ($texto === '') {

            return RespuestaDeCargaIa::error('Decime de qué artículo querés ver el historial (articulo_id, o su nombre o código).');
        }

        // El código exacto (de barras o de proveedor) manda sobre las palabras.
        $por_codigo = Article::where('user_id', $owner_id)
            ->where(function ($query) use ($texto) {
                $query->where('bar_code', $texto)->orWhere('provider_code', $texto);
            })
            ->orderBy('id')
            ->limit(self::MAX_OPCIONES + 1)
            ->get(['id', 'name', 'bar_code']);

        $candidatos = $por_codigo;

        if (!$candidatos->count()) {

            $consulta = Article::where('user_id', $owner_id);

            BusquedaPorPalabrasIaHelper::filtrar($consulta, $texto, ['name']);
            BusquedaPorPalabrasIaHelper::ordenar_por_frase($consulta, $texto, ['name']);

            $candidatos = $consulta->orderBy('name')->limit(self::MAX_OPCIONES + 1)->get(['id', 'name', 'bar_code']);
        }

        if (!$candidatos->count()) {

            return RespuestaDeCargaIa::error('No encontré ningún artículo que se llame «' . $texto . '».');
        }

        // Uno solo, o uno cuyo nombre es exactamente lo pedido.
        $elegido = null;

        if ($candidatos->count() === 1) {

            $elegido = $candidatos->first();

        } else {

            $exactos = $candidatos->filter(function ($candidato) use ($texto) {
                return mb_strtolower(trim((string) $candidato->name)) === mb_strtolower($texto);
            });

            if ($exactos->count() === 1) {

                $elegido = $exactos->first();
            }
        }

        if (!is_null($elegido)) {

            return Article::where('user_id', $owner_id)->where('id', $elegido->id)->first();
        }

        $opciones = [];

        foreach ($candidatos->take(self::MAX_OPCIONES) as $candidato) {

            $opciones[] = [
                'id'     => (int) $candidato->id,
                'nombre' => (string) $candidato->name,
                'codigo' => is_null($candidato->bar_code) ? '' : (string) $candidato->bar_code,
            ];
        }

        return [
            'ok'       => false,
            'faltan'   => [
                'mensaje'  => 'Hay varios artículos que encajan con «' . $texto . '»: preguntale a la persona cuál es y volvé a consultar con su articulo_id.',
                'opciones' => $opciones,
            ],
            'opciones' => (object) [],
            'error'    => null,
        ];
    }

    /**
     * El estado de hoy: proveedor, código de proveedor, precios y, con permiso de costo, costo y margen.
     *
     * @param  Article  $articulo
     * @param  bool  $ve_costo
     * @param  array<int, string>  $nombres_de_proveedores  id → nombre.
     * @return array<string, mixed>
     */
    protected static function estado_actual(Article $articulo, $ve_costo, array $nombres_de_proveedores)
    {
        $actual = [
            'proveedor'           => self::nombre_de_proveedor($articulo->provider_id, $nombres_de_proveedores),
            'codigo_de_proveedor' => is_null($articulo->provider_code) ? '' : (string) $articulo->provider_code,
            'precio_final'        => is_null($articulo->final_price) ? null : round((float) $articulo->final_price, 2),
            'precio_manual'       => (is_null($articulo->price) || (float) $articulo->price == 0.0) ? null : round((float) $articulo->price, 2),
        ];

        if ($ve_costo) {

            $actual['costo']  = is_null($articulo->cost) ? null : round((float) $articulo->cost, 2);
            $actual['margen'] = is_null($articulo->percentage_gain) ? null : round((float) $articulo->percentage_gain, 2);
        }

        return $actual;
    }

    /**
     * Cuántas actualizaciones masivas del dueño están por correr o corriendo: su detalle por artículo aparece al terminar.
     *
     * @param  int  $owner_id
     * @return int
     */
    protected static function masivas_en_cola($owner_id)
    {
        if (!Schema::hasTable('masive_updates')) {

            return 0;
        }

        return (int) DB::table('masive_updates')
            ->where('user_id', $owner_id)
            ->whereIn('status', ['pending', 'processing'])
            ->count();
    }

    /**
     * Los cambios que las actualizaciones masivas del dueño le hicieron al artículo (una consulta, más una por los nombres
     * de quienes las hicieron).
     *
     * @param  int  $owner_id
     * @param  Article  $articulo
     * @param  string  $desde  Fecha mínima (Y-m-d H:i:s).
     * @return array<int, array<string, mixed>>
     */
    protected static function cambios_de_masivas($owner_id, Article $articulo, $desde)
    {
        if (!Schema::hasTable('masive_update_article')) {

            return [];
        }

        $filas = DB::table('masive_update_article as mua')
            ->join('masive_updates as mu', 'mu.id', '=', 'mua.masive_update_id')
            ->where('mu.user_id', $owner_id)
            ->where('mua.article_id', $articulo->id)
            ->where('mua.created_at', '>=', $desde)
            ->orderBy('mua.created_at', 'DESC')
            ->orderBy('mua.id', 'DESC')
            ->limit(self::MAX_CAMBIOS)
            ->get(['mua.id as fila_id', 'mua.created_at as momento', 'mua.changes_json', 'mu.id as masiva_id', 'mu.employee_id', 'mu.reverted_at']);

        $empleados = [];

        $ids_de_empleados = $filas->pluck('employee_id')->filter()->unique()->values()->all();

        if (count($ids_de_empleados)) {

            $empleados = DB::table('users')->whereIn('id', $ids_de_empleados)->pluck('name', 'id')->all();
        }

        $cambios = [];

        foreach ($filas as $fila) {

            $json = json_decode((string) $fila->changes_json, true);

            if (!is_array($json)) {

                continue;
            }

            $antes   = [];
            $despues = [];

            foreach ($json as $prop_key => $cambio) {

                if (is_array($cambio) && array_key_exists('old', $cambio) && array_key_exists('new', $cambio)) {

                    $antes[$prop_key]   = $cambio['old'];
                    $despues[$prop_key] = $cambio['new'];
                }
            }

            $cambios[] = [
                'momento' => (string) $fila->momento,
                'orden'   => (int) $fila->fila_id,
                'desde'   => 'actualización masiva #' . $fila->masiva_id . (empty($fila->reverted_at) ? '' : ' (revertida)'),
                'quien'   => isset($empleados[$fila->employee_id]) ? (string) $empleados[$fila->employee_id] : 'el sistema',
                'antes'   => $antes,
                'despues' => $despues,
            ];
        }

        return $cambios;
    }

    /**
     * Las modificaciones de la ficha que quedaron en el registro de auditoría, con de dónde salió cada una.
     *
     * @param  int  $owner_id
     * @param  Article  $articulo
     * @param  string  $desde  Fecha mínima (Y-m-d H:i:s).
     * @return array<int, array<string, mixed>>
     */
    protected static function cambios_de_auditoria($owner_id, Article $articulo, $desde)
    {
        if (!Schema::hasTable('audit_logs')) {

            return [];
        }

        $filas = DB::table('audit_logs')
            ->where('auditable_type', Article::class)
            ->where('auditable_id', $articulo->id)
            ->where('event', 'updated')
            ->where('created_at', '>=', $desde)
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(self::MAX_CAMBIOS)
            ->get(['id', 'created_at', 'actor_name', 'source', 'origin', 'batch_uuid', 'old_values', 'new_values']);

        $numeros_de_compras = self::numeros_de_compras($owner_id, $filas);

        $cambios = [];

        foreach ($filas as $fila) {

            $antes   = json_decode((string) $fila->old_values, true);
            $despues = json_decode((string) $fila->new_values, true);

            $cambios[] = [
                'momento' => (string) $fila->created_at,
                'orden'   => (int) $fila->id,
                'desde'   => self::desde_legible($fila, $numeros_de_compras),
                'quien'   => empty($fila->actor_name) ? 'el sistema' : (string) $fila->actor_name,
                'antes'   => is_array($antes) ? $antes : [],
                'despues' => is_array($despues) ? $despues : [],
            ];
        }

        return $cambios;
    }

    /**
     * El número de la compra de cada fila de auditoría que salió de `api/provider-order`. El id de la compra sale de la ruta
     * (PUT api/provider-order/{id}) o, si la ruta no lo trae (el alta es POST api/provider-order), de la fila de auditoría de
     * la propia compra en el mismo lote. El lote se usa sólo para ubicarla: nunca se devuelve.
     *
     * @param  int  $owner_id
     * @param  \Illuminate\Support\Collection  $filas  Filas de audit_logs.
     * @return array<int, string>  id de la fila de auditoría → número de la compra.
     */
    protected static function numeros_de_compras($owner_id, $filas)
    {
        $id_de_compra_por_fila = [];
        $lotes_a_buscar        = [];

        foreach ($filas as $fila) {

            if (!self::es_de_una_compra($fila)) {

                continue;
            }

            if (preg_match('#api/provider-order/(\d+)#', (string) $fila->origin, $coincidencia)) {

                $id_de_compra_por_fila[(int) $fila->id] = (int) $coincidencia[1];

            } elseif (!empty($fila->batch_uuid)) {

                $lotes_a_buscar[(int) $fila->id] = (string) $fila->batch_uuid;
            }
        }

        if (count($lotes_a_buscar)) {

            $de_los_lotes = DB::table('audit_logs')
                ->where('auditable_type', \App\Models\ProviderOrder::class)
                ->whereIn('batch_uuid', array_values(array_unique($lotes_a_buscar)))
                ->orderBy('id')
                ->get(['batch_uuid', 'auditable_id']);

            $compra_por_lote = [];

            foreach ($de_los_lotes as $fila_de_compra) {

                if (!isset($compra_por_lote[$fila_de_compra->batch_uuid])) {

                    $compra_por_lote[$fila_de_compra->batch_uuid] = (int) $fila_de_compra->auditable_id;
                }
            }

            foreach ($lotes_a_buscar as $id_de_fila => $lote) {

                if (isset($compra_por_lote[$lote])) {

                    $id_de_compra_por_fila[$id_de_fila] = $compra_por_lote[$lote];
                }
            }
        }

        if (!count($id_de_compra_por_fila)) {

            return [];
        }

        // Sólo compras del dueño: el número de otra no se lee.
        $numeros_por_compra = DB::table('provider_orders')
            ->where('user_id', $owner_id)
            ->whereIn('id', array_values(array_unique($id_de_compra_por_fila)))
            ->pluck('num', 'id')
            ->all();

        $numeros = [];

        foreach ($id_de_compra_por_fila as $id_de_fila => $id_de_compra) {

            if (isset($numeros_por_compra[$id_de_compra])) {

                $numeros[$id_de_fila] = (string) $numeros_por_compra[$id_de_compra];
            }
        }

        return $numeros;
    }

    /**
     * true si la fila de auditoría salió de una pantalla de compras (api/provider-order...).
     *
     * @param  object  $fila
     * @return bool
     */
    protected static function es_de_una_compra($fila)
    {
        return $fila->source === 'http' && strpos((string) $fila->origin, 'api/provider-order') !== false;
    }

    /**
     * De dónde salió el cambio, dicho para una persona: la compra N° …, la ficha, una pantalla o un proceso.
     *
     * @param  object  $fila  Fila de audit_logs.
     * @param  array<int, string>  $numeros_de_compras
     * @return string
     */
    protected static function desde_legible($fila, array $numeros_de_compras)
    {
        if ($fila->source !== 'http') {

            return 'un proceso del sistema';
        }

        $origen = (string) $fila->origin;

        if (self::es_de_una_compra($fila)) {

            return isset($numeros_de_compras[(int) $fila->id]) ? 'la compra N° ' . $numeros_de_compras[(int) $fila->id] : 'una compra';
        }

        if (preg_match('#^(PUT|PATCH|POST) api/article/\d+$#', $origen)) {

            return 'la ficha del artículo';
        }

        return 'la pantalla (' . $origen . ')';
    }

    /**
     * Los nombres de los proveedores que aparecen en los cambios y en el estado actual (sólo del dueño).
     *
     * @param  int  $owner_id
     * @param  array  $crudos  Los cambios sin traducir.
     * @param  Article  $articulo
     * @return array<int, string>  id → nombre.
     */
    protected static function nombres_de_proveedores($owner_id, array $crudos, Article $articulo)
    {
        $ids = [];

        if (!empty($articulo->provider_id)) {

            $ids[] = (int) $articulo->provider_id;
        }

        foreach ($crudos as $crudo) {

            foreach (['antes', 'despues'] as $lado) {

                if (!empty($crudo[$lado]['provider_id'])) {

                    $ids[] = (int) $crudo[$lado]['provider_id'];
                }
            }
        }

        $ids = array_values(array_unique($ids));

        if (!count($ids)) {

            return [];
        }

        return DB::table('providers')->where('user_id', $owner_id)->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /**
     * El nombre de un proveedor por su id: «(proveedor borrado)» si ya no existe, null si no hay proveedor.
     *
     * @param  mixed  $provider_id
     * @param  array<int, string>  $nombres
     * @return string|null
     */
    protected static function nombre_de_proveedor($provider_id, array $nombres)
    {
        if (is_null($provider_id) || $provider_id === '' || (int) $provider_id === 0) {

            return null;
        }

        return isset($nombres[(int) $provider_id]) ? (string) $nombres[(int) $provider_id] : '(proveedor borrado)';
    }

    /**
     * Arma los renglones {campo, antes, despues} de un cambio con los campos de la lista cerrada que de verdad cambiaron. Sin
     * permiso de costo, los campos de costo y margen no salen.
     *
     * @param  array  $antes  prop_key → valor de antes.
     * @param  array  $despues  prop_key → valor de después.
     * @param  bool  $ve_costo
     * @param  array<int, string>  $nombres_de_proveedores
     * @return array<int, array<string, mixed>>
     */
    protected static function campos_legibles(array $antes, array $despues, $ve_costo, array $nombres_de_proveedores)
    {
        $campos = [];

        foreach (self::CAMPOS as $prop_key => $definicion) {

            if ($definicion[2] && !$ve_costo) {

                continue;
            }

            if (!array_key_exists($prop_key, $despues)) {

                continue;
            }

            $valor_antes   = array_key_exists($prop_key, $antes) ? $antes[$prop_key] : null;
            $valor_despues = $despues[$prop_key];

            $antes_legible   = self::valor_legible($definicion[1], $valor_antes, $nombres_de_proveedores);
            $despues_legible = self::valor_legible($definicion[1], $valor_despues, $nombres_de_proveedores);

            // Un cambio de «3090.00» a «3090» no es un cambio.
            if ($antes_legible === $despues_legible) {

                continue;
            }

            $campos[] = [
                'campo'   => $definicion[0],
                'antes'   => $antes_legible,
                'despues' => $despues_legible,
            ];
        }

        return $campos;
    }

    /**
     * Un valor del registro dicho para una persona según el tipo de campo.
     *
     * @param  string  $tipo  texto | numero | proveedor | si_no.
     * @param  mixed  $valor
     * @param  array<int, string>  $nombres_de_proveedores
     * @return mixed
     */
    protected static function valor_legible($tipo, $valor, array $nombres_de_proveedores)
    {
        if ($tipo === 'proveedor') {

            return self::nombre_de_proveedor($valor, $nombres_de_proveedores);
        }

        if (is_null($valor) || $valor === '') {

            return null;
        }

        if ($tipo === 'numero') {

            return is_numeric($valor) ? round((float) $valor, 2) : (string) $valor;
        }

        if ($tipo === 'si_no') {

            return ((int) $valor === 1 || $valor === true || $valor === 'true') ? 'sí' : 'no';
        }

        return (string) $valor;
    }
}
