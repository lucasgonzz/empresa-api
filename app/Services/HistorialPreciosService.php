<?php

namespace App\Services;

use App\Http\Controllers\Helpers\article\precios\RecalculoDePreciosEnLote;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Helpers\formulas\FormulaCostPropagationHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Una foto por operación confirmada, no por cada escritura intermedia del cálculo.
 * Los pivotes se escriben ANTES de setFinalPrice: mirar solo el precio general allí
 * perdía los cambios exclusivos de listas (ticket 98). El scope exterior captura
 * el antes, incluye SQL en lote y hace que los espejos interiores no dupliquen eventos.
 */
class HistorialPreciosService
{
    private static $contexto;

    /**
     * Eventos creados por la última operación confirmada del scope exterior:
     * [article_id => price_change_id]. Lo leen los que necesitan vincular el
     * evento con otra cosa (ofertas de proveedor, misión historial-precios-proveedor).
     * Se vacía al abrir un scope exterior nuevo y queda en [] si la operación
     * hace rollback.
     *
     * @var array
     */
    private static $ultimos_eventos = [];

    /**
     * Misión historial-precios-proveedor (ronda 2): acumulador de eventos mientras una operación
     * partida en varios scopes exteriores seguidos (las tandas de RecalculoDePreciosEnLote) corre
     * dentro de acumulando_eventos(). null = no hay acumulación abierta y cada scope exterior se
     * comporta como siempre (vacía last_events() al abrir). Se cierra siempre en el finally de
     * acumulando_eventos(), así que no queda abierto entre trabajos del mismo proceso.
     *
     * @var array|null [article_id => price_change_id]
     */
    private static $acumulador_de_eventos = null;

    /** a2b: [user_id => [article_id]] de dueños con `formulas_produccion` cuyo costo cambio en esta operacion. */
    private static $cambios_de_costo_para_formulas = [];

    /**
     * Devuelve [article_id => price_change_id] de los eventos que creó la última
     * operación exterior de ejecutar() (vacío si no creó ninguno o si hizo rollback).
     *
     * @return array
     */
    public static function last_events()
    {
        return self::$ultimos_eventos;
    }

    public static function activo()
    {
        return self::$contexto !== null;
    }

    /**
     * Misión historial-precios-proveedor (ronda 2): corre una operación que abre VARIOS scopes
     * exteriores seguidos (una tanda de RecalculoDePreciosEnLote por scope) y, al terminar, deja en
     * last_events() los eventos de TODOS ellos, no sólo los del último. Sin esto cada ejecutar()
     * exterior vacía last_events() al abrir y el que vincula eventos con otra cosa (las ofertas de
     * una compra) sólo veía la última tanda.
     *
     * No rompe el reseteo que evita mezclar operaciones: al abrir se vacía last_events(), el
     * acumulador sólo suma eventos creados por scopes que cierran ADENTRO de esta llamada, y se
     * descarta en el finally. Con un scope exterior ya abierto (los eventos todavía no existen) o con
     * otra acumulación en curso, corre la operación sin más. Si la operación tira, no queda ningún
     * evento visible: los scopes que ya cerraron confirmaron los suyos, pero el llamador va a
     * revertir o a reintentar.
     *
     * @param callable $operacion Operación que abre los scopes exteriores
     * @return mixed Lo que devuelva la operación
     */
    public static function acumulando_eventos(callable $operacion)
    {
        if (self::activo() || self::$acumulador_de_eventos !== null) {
            return $operacion();
        }

        self::$acumulador_de_eventos = [];
        self::$ultimos_eventos = [];

        try {
            $resultado = $operacion();
            self::$ultimos_eventos = self::$acumulador_de_eventos;
            return $resultado;
        } catch (\Throwable $e) {
            self::$ultimos_eventos = [];
            throw $e;
        } finally {
            self::$acumulador_de_eventos = null;
        }
    }

    /**
     * Ejecuta una operación dentro del scope del historial de precios.
     *
     * @param array $ids Artículos a capturar de entrada
     * @param mixed $actor Empleado que actúa (null = usuario autenticado)
     * @param string $origen Origen del evento ('importacion', 'recalculo_lote', ...)
     * @param callable $operacion Operación a ejecutar
     * @param array $options Opciones del scope EXTERIOR. 'record_cost_only_changes' (bool):
     *                       también crea evento cuando sólo cambió articles.cost (sin tocar
     *                       listas ni precio final). Por defecto apagada: nadie más la usa.
     * @return mixed Lo que devuelva la operación
     */
    public static function ejecutar(array $ids, $actor, $origen, callable $operacion, array $options = [])
    {
        if (self::activo()) {
            self::capturar($ids);
            return $operacion();
        }

        self::$contexto = [
            'antes' => [],
            'ids' => [],
            'actor' => $actor === null ? Auth::id() : $actor,
            'origen' => $origen,
            'record_cost_only_changes' => !empty($options['record_cost_only_changes']),
        ];

        // Scope exterior nuevo: se olvidan los eventos de la operación anterior (salvo los que
        // acumula una operación partida en tandas, ver acumulando_eventos()).
        self::$ultimos_eventos = self::$acumulador_de_eventos !== null ? self::$acumulador_de_eventos : [];

        try {
            $resultado = DB::transaction(function () use ($ids, $operacion) {
                self::capturar($ids);
                $resultado = $operacion();
                self::registrar();
                return $resultado;
            });
        } catch (\Throwable $e) {
            // Rollback: los eventos que se hubieran creado ya no existen
            self::$ultimos_eventos = [];
            self::$cambios_de_costo_para_formulas = [];
            throw $e;
        } finally {
            // Los workers y simulaciones reutilizan proceso: un rollback no debe
            // dejar el "antes" de una operación para el siguiente trabajo.
            self::$contexto = null;
        }
        // a2b: con el scope cerrado se recalculan los productos cuya formula sigue al insumo (un fallo no voltea nada).
        $cambios = self::$cambios_de_costo_para_formulas;
        $eventos_de_la_operacion = self::$ultimos_eventos;
        self::$cambios_de_costo_para_formulas = [];
        foreach ($cambios as $user_id => $article_ids) {
            try {
                FormulaCostPropagationHelper::propagate($user_id, $article_ids);
            } catch (\Throwable $e) {
                Log::error('No se pudo recalcular el costo de las formulas: ' . $e->getMessage());
            }
        }
        self::$ultimos_eventos = $cambios && self::$acumulador_de_eventos === null ? $eventos_de_la_operacion : self::$ultimos_eventos;
        return $resultado;
    }

    public static function capturar(array $ids)
    {
        if (!self::activo()) {
            return;
        }
        $nuevos = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && !isset(self::$contexto['ids'][$id])) {
                self::$contexto['ids'][$id] = true;
                $nuevos[] = $id;
            }
        }
        if ($nuevos) {
            self::$contexto['antes'] += self::foto($nuevos, true);
        }
    }

    private static function decimal($valor)
    {
        return $valor === null ? null : RecalculoDePreciosEnLote::decimal_como_lo_guarda_mysql($valor, 2);
    }

    private static function foto(array $ids, $bloquear = false)
    {
        sort($ids, SORT_NUMERIC);
        $foto = [];
        foreach (array_chunk($ids, 500) as $tanda) {
            $consulta = DB::table('articles')->whereIn('id', $tanda)->orderBy('id');
            if ($bloquear) {
                $consulta->lockForUpdate();
            }
            // Proyección exacta de la foto (la reconocen los tests de auditoría por su firma): el flag del dueño va aparte.
            $articulos = $consulta->get(['id', 'user_id', 'cost', 'price', 'final_price']);
            // Misma consulta de extensiones, ahora tambien con formulas de produccion (a2b).
            $con_moneda = [];
            $con_formulas = [];
            foreach (DB::table('extencion_empresa_user as eu')
                ->join('extencion_empresas as e', 'e.id', '=', 'eu.extencion_empresa_id')
                ->whereIn('eu.user_id', $articulos->pluck('user_id')->unique()->all())
                ->whereIn('e.slug', ['ventas_en_dolares', 'formulas_produccion'])->get(['eu.user_id', 'e.slug']) as $extension) {
                ${$extension->slug === 'ventas_en_dolares' ? 'con_moneda' : 'con_formulas'}[$extension->user_id] = true;
            }
            // Misión venta-en-dolares (14/12/2026): «tiene filas por moneda» sigue a la configuración «Vendo en
            // dólares» del dueño (users.vende_en_dolares: 1 sí, 0 no) y, mientras la cuenta no migró (NULL), a la
            // extensión de siempre (la consulta de arriba). Una sola lectura por tanda de los dueños de los
            // artículos (nunca una por artículo), con SQL crudo y una sola tabla.
            $ids_de_duenos = $articulos->pluck('user_id')->unique()->values()->all();
            if (count($ids_de_duenos) > 0) {
                $marcas = implode(',', array_fill(0, count($ids_de_duenos), '?'));
                foreach (DB::select('SELECT u.id, u.vende_en_dolares FROM users u WHERE u.id IN (' . $marcas . ')', $ids_de_duenos) as $dueno) {
                    if (is_null($dueno->vende_en_dolares)) {
                        continue;
                    }
                    if ((int) $dueno->vende_en_dolares === 1) {
                        $con_moneda[$dueno->id] = true;
                    } else {
                        unset($con_moneda[$dueno->id]);
                    }
                }
            }
            $ids_con_moneda = [];
            foreach ($articulos as $articulo) {
                if (isset($con_moneda[$articulo->user_id])) {
                    $ids_con_moneda[] = $articulo->id;
                }
                $foto[$articulo->id] = [
                    'cost' => $articulo->cost,
                    'price' => $articulo->price,
                    'final_price' => $articulo->final_price,
                    'final_comparable' => self::decimal($articulo->final_price),
                    'user_id' => $articulo->user_id,
                    'con_formulas' => isset($con_formulas[$articulo->user_id]),
                    'costos_de_insumo' => [$articulo->cost],
                    'listas' => [],
                    'pivotes' => [],
                ];
            }
            // a2b: solo para dueños con formulas se leen los demas componentes del costo (cero consultas para el resto).
            foreach ($con_formulas ? DB::table('articles')->whereIn('id', $tanda)->whereIn('user_id', array_keys($con_formulas))->get(['id', 'cost', 'costo_real', 'unidades_individuales', 'cost_in_dollars']) : [] as $componentes) {
                $foto[$componentes->id]['costos_de_insumo'] = [$componentes->cost, $componentes->costo_real, $componentes->unidades_individuales, $componentes->cost_in_dollars];
            }
            $pivotes = DB::table('article_price_type as apt')
                ->join('price_types as pt', 'pt.id', '=', 'apt.price_type_id')
                ->whereIn('apt.article_id', $tanda)->orderBy('apt.id')
                ->get(['apt.article_id', 'apt.price_type_id', 'apt.final_price', 'pt.name']);
            foreach ($pivotes as $pivote) {
                if (!isset($foto[$pivote->article_id])) {
                    continue;
                }
                $valor = self::decimal($pivote->final_price);
                // La relación histórica permite duplicados heredados. El lector
                // del catálogo elige la primera fila; la foto usa el mismo orden.
                if (array_key_exists($pivote->price_type_id, $foto[$pivote->article_id]['pivotes'])) {
                    continue;
                }
                $foto[$pivote->article_id]['pivotes'][$pivote->price_type_id] = $valor;
                $foto[$pivote->article_id]['listas'][$pivote->price_type_id . ':1'] = [
                    'lista_id' => (int) $pivote->price_type_id,
                    'lista_nombre' => $pivote->name,
                    'moneda_id' => 1,
                    'moneda_nombre' => 'Pesos',
                    'precio' => $valor,
                ];
            }
            $monedas = DB::table('article_price_type_monedas as apm')
                ->join('price_types as pt', 'pt.id', '=', 'apm.price_type_id')
                ->leftJoin('monedas as m', 'm.id', '=', 'apm.moneda_id')
                ->whereIn('apm.article_id', $ids_con_moneda)->orderBy('apm.id')
                ->get(['apm.article_id', 'apm.price_type_id', 'apm.moneda_id', 'apm.final_price', 'pt.name as lista_nombre', 'm.name as moneda_nombre']);
            $monedas_vistas = [];
            foreach ($monedas as $moneda) {
                if (!isset($foto[$moneda->article_id])) {
                    continue;
                }
                $clave_moneda = $moneda->article_id . ':' . $moneda->price_type_id . ':' . $moneda->moneda_id;
                if (isset($monedas_vistas[$clave_moneda])) {
                    continue;
                }
                $monedas_vistas[$clave_moneda] = true;
                // La fila en pesos por moneda y su pivote son el mismo precio
                // lógico. La fila por moneda es la fuente; el espejo no es otro cambio.
                $foto[$moneda->article_id]['listas'][$moneda->price_type_id . ':' . $moneda->moneda_id] = [
                    'lista_id' => (int) $moneda->price_type_id,
                    'lista_nombre' => $moneda->lista_nombre,
                    'moneda_id' => (int) $moneda->moneda_id,
                    'moneda_nombre' => $moneda->moneda_nombre,
                    'precio' => self::decimal($moneda->final_price),
                ];
            }
        }
        return $foto;
    }

    private static function registrar()
    {
        $despues = self::foto(array_keys(self::$contexto['ids']));
        $eventos = [];
        $fotos = [];
        $uuid = (string) Str::uuid();
        $ahora = now()->format('Y-m-d H:i:s');
        foreach ($despues as $id => $actual) {
            $previo = self::$contexto['antes'][$id] ?? ['final_price' => null, 'final_comparable' => null, 'listas' => []];
            // a2b: costo (o lo que lo compone) cambiado en un dueño con formulas.
            foreach (!empty($actual['con_formulas']) && isset($previo['costos_de_insumo']) ? $actual['costos_de_insumo'] : [] as $pos => $valor) {
                if (self::costo_cambio(isset($previo['costos_de_insumo'][$pos]) ? $previo['costos_de_insumo'][$pos] : null, $valor)) {
                    self::$cambios_de_costo_para_formulas[$actual['user_id']][] = $id;
                    break;
                }
            }
            $detalle = [];
            foreach (array_unique(array_merge(array_keys($previo['listas']), array_keys($actual['listas']))) as $clave) {
                $antes = $previo['listas'][$clave] ?? null;
                $nuevo = $actual['listas'][$clave] ?? null;
                if ($antes !== null && $nuevo !== null && $antes['precio'] === $nuevo['precio']) {
                    continue;
                }
                // Adjuntar una lista sin importe no es crear un precio. Una baja
                // de una fila con precio null sí conserva su identidad explícita.
                if ($antes === null && ($nuevo === null || $nuevo['precio'] === null)) {
                    continue;
                }
                $dato = $nuevo ?? $antes;
                unset($dato['precio']);
                $dato['precio_anterior'] = $antes['precio'] ?? null;
                $dato['precio_nuevo'] = $nuevo['precio'] ?? null;
                $dato['operacion'] = $antes === null ? 'alta' : ($nuevo === null ? 'baja' : 'cambio');
                $detalle[] = $dato;
            }
            // Cambio sólo de costo (opción del scope exterior): el costo cambió aunque
            // ninguna lista ni el precio final se hayan movido. Se compara con epsilon
            // y distinguiendo null (un costo null no es lo mismo que 0).
            $cambio_solo_costo = self::$contexto['record_cost_only_changes']
                && self::costo_cambio($previo['cost'] ?? null, $actual['cost']);
            if (!$detalle && !$cambio_solo_costo && $previo['final_comparable'] === $actual['final_comparable']) {
                continue;
            }
            $eventos[] = [
                'article_id' => $id,
                'cost' => $actual['cost'],
                'price' => $actual['price'],
                'final_price' => $actual['final_price'],
                'precio_final_anterior' => $previo['final_price'],
                'employee_id' => self::$contexto['actor'],
                'origen' => self::$contexto['origen'],
                'cambios_listas' => json_encode($detalle, JSON_UNESCAPED_UNICODE),
                'operacion_uuid' => $uuid,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ];
            $fotos[$id] = $actual['pivotes'];
        }
        foreach (array_chunk($eventos, 500) as $tanda) {
            DB::table('price_changes')->insert($tanda);
        }
        if (!$eventos) {
            return;
        }
        $pivotes = [];
        $ids_de_eventos = [];
        foreach (DB::table('price_changes')->where('operacion_uuid', $uuid)->get(['id', 'article_id']) as $evento) {
            $ids_de_eventos[(int) $evento->article_id] = (int) $evento->id;
            foreach ($fotos[$evento->article_id] as $lista_id => $precio) {
                $pivotes[] = ['price_change_id' => $evento->id, 'price_type_id' => $lista_id, 'final_price' => $precio];
            }
        }
        foreach (array_chunk($pivotes, 500) as $tanda) {
            DB::table('price_change_price_type')->insert($tanda);
        }
        if (self::$acumulador_de_eventos !== null) {
            // Operación partida en tandas: los eventos de esta tanda se suman a los anteriores.
            self::$acumulador_de_eventos = array_replace(self::$acumulador_de_eventos, $ids_de_eventos);
            self::$ultimos_eventos = self::$acumulador_de_eventos;
            return;
        }
        self::$ultimos_eventos = $ids_de_eventos;
    }

    /**
     * Indica si el costo cambió entre dos fotos, distinguiendo null de 0 y
     * tolerando diferencias de redondeo menores a una millonésima.
     *
     * @param mixed $antes Costo de la foto previa (null si no había)
     * @param mixed $despues Costo de la foto posterior
     * @return bool
     */
    private static function costo_cambio($antes, $despues)
    {
        if ($antes === null || $despues === null) {
            return ($antes === null) !== ($despues === null);
        }
        return abs((float) $antes - (float) $despues) >= 0.000001;
    }
}
