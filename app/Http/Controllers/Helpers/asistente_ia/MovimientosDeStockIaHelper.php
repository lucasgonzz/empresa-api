<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\Article;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Herramienta de lectura `consultar_movimientos_de_stock` (misión asistente-diario-20261208, D1: I1 + I10).
 *
 * 🔴 EL CASO REAL (San Blas, 07/12): la persona preguntó por el stock de un cemento y el asistente dio 126, después 103 y después 241,
 * y ante «los movimientos no cierran» dijo «el dato anterior estaba mal». No estaba mal: el stock CAMBIÓ por un ingreso de 160 unidades
 * a mitad del día. El asistente no tenía una herramienta de movimientos de stock: los sacaba de `consultar_datos` (20 filas, las más
 * nuevas primero, crudas y sin saldo que cierre), así que la lista salía recortada y fuera de orden y el modelo no podía reconstruir
 * el día.
 *
 * Qué devuelve: los movimientos de stock de UN artículo en un período (por defecto hoy), en orden CRONOLÓGICO, cada uno con el stock
 * total de antes y de después, el depósito, el comprobante (venta, compra…) y quién lo cargó, y los totales del período (stock al
 * inicio, ingresos, egresos y stock al final) calculados con SQL sobre TODOS los movimientos aunque la lista traiga sólo los últimos.
 * Con eso el saldo cierra: inicio + ingresos + egresos = final.
 *
 * Reglas:
 *  - Sólo artículos del dueño (tenencia); un artículo de otro dueño es «no encontrado». Sólo lectura. Nunca devuelve costos.
 *  - El artículo se resuelve como en `consultar_historial_de_articulo`: por id o por texto y, si encajan varios, devuelve las opciones
 *    para que la persona elija (nunca elige en silencio).
 *  - Un traslado entre depósitos (con depósito de origen y de destino) no cambia el stock total: no suma a ingresos ni a egresos.
 *
 * PHP 7.4: sin match, nullsafe, str_contains ni argumentos nombrados.
 */
class MovimientosDeStockIaHelper
{
    /** Cuántos movimientos trae la lista como máximo (los más nuevos); los totales cubren todos. */
    const MAX_MOVIMIENTOS = 50;

    /** Tolerancia al comparar saldos (el stock se guarda con dos decimales). */
    const TOLERANCIA = 0.01;

    /** Lo que dice la nota fija de la respuesta. */
    const NOTA = 'Si no cierra, no digas que un dato anterior estaba mal: contá la diferencia tal cual. stock_antes y stock_despues son el stock TOTAL del artículo (todos los depósitos); cantidad es con signo (negativa = salió).';

    /**
     * La herramienta: los movimientos de stock de un artículo en un período y sus totales.
     *
     * @param  int  $owner_id  Dueño (nunca Auth).
     * @param  User|null  $persona  Quien pregunta (no cambia lo que ve: el permiso `article.index` se exige al despachar la herramienta).
     * @param  array  $input  articulo_id | articulo (texto), desde, hasta (AAAA-MM-DD, por defecto hoy), deposito (nombre, opcional).
     * @return array<string, mixed>
     */
    public static function consultar($owner_id, $persona, array $input): array
    {
        $owner_id = (int) $owner_id;

        // El período: por defecto, hoy.
        $hoy = Carbon::now()->format('Y-m-d');

        $desde = self::fecha_pedida($input, 'desde', $hoy);
        $hasta = self::fecha_pedida($input, 'hasta', $hoy);

        if ($desde === false || $hasta === false) {

            return RespuestaDeCargaIa::error('Las fechas van como AAAA-MM-DD (por ejemplo 2026-12-08).');
        }

        if ($desde > $hasta) {

            return RespuestaDeCargaIa::error('La fecha «desde» es posterior a «hasta»: revisá el período.');
        }

        // Sin artículo no hay qué mirar (el resolver del historial hablaría de «historial»).
        if (empty($input['articulo_id']) && trim((string) (isset($input['articulo']) ? $input['articulo'] : '')) === '') {

            return RespuestaDeCargaIa::error('Decime de qué artículo querés ver los movimientos de stock (articulo_id, o su nombre o código).');
        }

        $resolucion = HistorialDeArticuloIaHelper::resolver_articulo($owner_id, $input);

        if (!($resolucion instanceof Article)) {

            // No encontrado, o «hay varios: elegí»: se devuelve tal cual, sin elegir.
            return $resolucion;
        }

        $articulo = $resolucion;

        // El filtro opcional por depósito.
        $deposito = null;

        if (isset($input['deposito']) && trim((string) $input['deposito']) !== '') {

            $deposito = self::resolver_deposito($owner_id, trim((string) $input['deposito']));

            if (!is_object($deposito)) {

                return $deposito;
            }
        }

        // Los límites del período, de las 00:00:00 del primer día a las 23:59:59 del último.
        $inicio_del_periodo = $desde . ' 00:00:00';
        $fin_del_periodo    = $hasta . ' 23:59:59';

        $totales = self::totales($owner_id, $articulo, $inicio_del_periodo, $fin_del_periodo, $deposito);

        $movimientos = self::movimientos($owner_id, $articulo, $inicio_del_periodo, $fin_del_periodo, $deposito);

        $respuesta = [
            'ok'                        => true,
            'articulo'                  => (string) $articulo->name,
            'articulo_id'               => (int) $articulo->id,
            'stock_actual'              => is_null($articulo->stock) ? null : (float) $articulo->stock,
            'stock_por_deposito_actual' => self::stock_actual_por_deposito($owner_id, $articulo),
            'desde'                     => $desde,
            'hasta'                     => $hasta,
        ];

        if (!is_null($deposito)) {

            $respuesta['deposito_filtrado'] = (string) $deposito->street;
        }

        $respuesta = array_merge($respuesta, $totales['resumen']);

        $respuesta['movimientos_en_el_periodo'] = $totales['cantidad'];
        $respuesta['movimientos_en_esta_lista'] = count($movimientos);
        $respuesta['faltan']                    = max(0, $totales['cantidad'] - count($movimientos));
        $respuesta['movimientos']               = $movimientos;
        $respuesta['nota']                      = self::NOTA;

        return $respuesta;
    }

    /**
     * Lee una fecha AAAA-MM-DD del input.
     *
     * @param  array  $input
     * @param  string  $clave  `desde` o `hasta`.
     * @param  string  $por_defecto  Lo que vale si no vino.
     * @return string|false  La fecha normalizada, o false si no es una fecha válida.
     */
    protected static function fecha_pedida(array $input, $clave, $por_defecto)
    {
        if (!isset($input[$clave]) || trim((string) $input[$clave]) === '') {

            return $por_defecto;
        }

        // La misma normalización de fechas que usa el resto del asistente (acepta una hora y descarta lo que no es una fecha).
        $fecha = \App\Http\Controllers\Helpers\ConsultasSistemaIaHelper::fecha_del_rango($input[$clave]);

        return is_null($fecha) ? false : $fecha;
    }

    /**
     * Encuentra el depósito (sucursal) del dueño por su nombre.
     *
     * @param  int  $owner_id
     * @param  string  $nombre
     * @return object|array  La fila de `addresses`, o la respuesta de error lista para devolver.
     */
    protected static function resolver_deposito($owner_id, $nombre)
    {
        // Las sucursales son las `addresses` del dueño SIN comprador (las con buyer_id son domicilios de la tienda).
        $depositos = DB::table('addresses')
            ->where('user_id', $owner_id)
            ->whereNull('buyer_id')
            ->orderBy('id')
            ->get(['id', 'street']);

        $normalizado = BusquedaPorPalabrasIaHelper::normalizar($nombre);

        $exactos   = [];
        $parecidos = [];

        foreach ($depositos as $deposito) {

            $nombre_del_deposito = BusquedaPorPalabrasIaHelper::normalizar((string) $deposito->street);

            if ($nombre_del_deposito === $normalizado) {

                $exactos[] = $deposito;

            } elseif ($normalizado !== '' && strpos($nombre_del_deposito, $normalizado) !== false) {

                $parecidos[] = $deposito;
            }
        }

        if (count($exactos) === 1) {

            return $exactos[0];
        }

        if (!count($exactos) && count($parecidos) === 1) {

            return $parecidos[0];
        }

        $nombres = [];

        foreach ($depositos as $deposito) {

            $nombres[] = (string) $deposito->street;
        }

        return RespuestaDeCargaIa::error('No pude ubicar un único depósito llamado «' . $nombre . '». Los depósitos del negocio son: ' . implode(', ', $nombres) . '.');
    }

    /**
     * La consulta base de los movimientos del artículo en el período (y, si se pidió, de un depósito).
     *
     * @param  int  $owner_id
     * @param  Article  $articulo
     * @param  string  $inicio  Fecha y hora de inicio del período.
     * @param  string  $fin  Fecha y hora de fin del período.
     * @param  object|null  $deposito  Fila de `addresses` si se filtra por depósito.
     * @return \Illuminate\Database\Query\Builder
     */
    protected static function consulta_del_periodo($owner_id, Article $articulo, $inicio, $fin, $deposito)
    {
        $consulta = DB::table('stock_movements')
            ->where('stock_movements.article_id', (int) $articulo->id)
            ->where('stock_movements.user_id', $owner_id)
            ->where('stock_movements.created_at', '>=', $inicio)
            ->where('stock_movements.created_at', '<=', $fin);

        if (!is_null($deposito)) {

            $consulta->where(function ($donde) use ($deposito) {
                $donde->where('stock_movements.from_address_id', (int) $deposito->id)
                    ->orWhere('stock_movements.to_address_id', (int) $deposito->id);
            });
        }

        return $consulta;
    }

    /**
     * Los totales del período, calculados por SQL sobre TODOS los movimientos (no sólo los de la lista).
     *
     * `resumen` trae: stock_al_inicio, ingresos, egresos, stock_al_final, cierra y, si no cierra, diferencia. Con filtro de depósito
     * los saldos son del artículo entero y no se pueden cuadrar contra un solo depósito: vienen en null.
     *
     * @param  int  $owner_id
     * @param  Article  $articulo
     * @param  string  $inicio
     * @param  string  $fin
     * @param  object|null  $deposito
     * @return array{cantidad: int, resumen: array<string, mixed>}
     */
    protected static function totales($owner_id, Article $articulo, $inicio, $fin, $deposito): array
    {
        $cantidad = (int) self::consulta_del_periodo($owner_id, $articulo, $inicio, $fin, $deposito)->count();

        // Un traslado (con depósito de origen Y de destino) no cambia el stock total: no es ingreso ni egreso.
        $sin_traslados = 'NOT (COALESCE(stock_movements.from_address_id, 0) > 0 AND COALESCE(stock_movements.to_address_id, 0) > 0)';

        $ingresos = (float) self::consulta_del_periodo($owner_id, $articulo, $inicio, $fin, $deposito)
            ->whereRaw($sin_traslados)
            ->where('stock_movements.amount', '>', 0)
            ->sum('stock_movements.amount');

        $egresos = (float) self::consulta_del_periodo($owner_id, $articulo, $inicio, $fin, $deposito)
            ->whereRaw($sin_traslados)
            ->where('stock_movements.amount', '<', 0)
            ->sum('stock_movements.amount');

        $resumen = [
            'stock_al_inicio' => null,
            'ingresos'        => round($ingresos, 2),
            'egresos'         => round($egresos, 2),
            'stock_al_final'  => null,
            'cierra'          => null,
        ];

        // Los saldos son del artículo entero: sólo se calculan sin filtro de depósito y con movimientos en el período.
        if (is_null($deposito) && $cantidad > 0) {

            $primero = self::consulta_del_periodo($owner_id, $articulo, $inicio, $fin, null)
                ->orderBy('stock_movements.created_at', 'asc')
                ->orderBy('stock_movements.id', 'asc')
                ->first(['stock_movements.stock_anterior', 'stock_movements.stock_resultante']);

            $ultimo = self::consulta_del_periodo($owner_id, $articulo, $inicio, $fin, null)
                ->orderBy('stock_movements.created_at', 'desc')
                ->orderBy('stock_movements.id', 'desc')
                ->first(['stock_movements.stock_resultante']);

            // El stock de partida: el «antes» del primer movimiento o, si no se guardó, el «después» del último anterior al período.
            $al_inicio = is_null($primero->stock_anterior) ? null : (float) $primero->stock_anterior;

            if (is_null($al_inicio)) {

                $anterior = DB::table('stock_movements')
                    ->where('article_id', (int) $articulo->id)
                    ->where('user_id', $owner_id)
                    ->where('created_at', '<', $inicio)
                    ->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc')
                    ->first(['stock_resultante']);

                if (!is_null($anterior) && !is_null($anterior->stock_resultante)) {

                    $al_inicio = (float) $anterior->stock_resultante;
                }
            }

            $al_final = is_null($ultimo->stock_resultante) ? null : (float) $ultimo->stock_resultante;

            $resumen['stock_al_inicio'] = $al_inicio;
            $resumen['stock_al_final']  = $al_final;

            if (!is_null($al_inicio) && !is_null($al_final)) {

                $diferencia = round($al_final - ($al_inicio + $ingresos + $egresos), 2);

                $resumen['cierra'] = abs($diferencia) < self::TOLERANCIA;

                if (!$resumen['cierra']) {

                    $resumen['diferencia'] = $diferencia;
                }
            }
        }

        return ['cantidad' => $cantidad, 'resumen' => $resumen];
    }

    /**
     * La lista de movimientos: los MÁS NUEVOS (hasta MAX_MOVIMIENTOS), en orden cronológico ascendente.
     *
     * @param  int  $owner_id
     * @param  Article  $articulo
     * @param  string  $inicio
     * @param  string  $fin
     * @param  object|null  $deposito
     * @return array<int, array<string, mixed>>
     */
    protected static function movimientos($owner_id, Article $articulo, $inicio, $fin, $deposito): array
    {
        $filas = self::consulta_del_periodo($owner_id, $articulo, $inicio, $fin, $deposito)
            ->orderBy('stock_movements.created_at', 'desc')
            ->orderBy('stock_movements.id', 'desc')
            ->limit(self::MAX_MOVIMIENTOS)
            ->get([
                'stock_movements.id',
                'stock_movements.created_at',
                'stock_movements.concepto_stock_movement_id',
                'stock_movements.concepto',
                'stock_movements.amount',
                'stock_movements.stock_anterior',
                'stock_movements.stock_resultante',
                'stock_movements.from_address_id',
                'stock_movements.to_address_id',
                'stock_movements.sale_id',
                'stock_movements.provider_order_id',
                'stock_movements.nota_credito_id',
                'stock_movements.order_id',
                'stock_movements.employee_id',
            ])
            ->reverse()
            ->values();

        if (!$filas->count()) {

            return [];
        }

        $conceptos = self::mapa_de('concepto_stock_movements', 'name', $filas->pluck('concepto_stock_movement_id')->all());
        $ventas    = self::mapa_de('sales', 'num', $filas->pluck('sale_id')->all());
        $compras   = self::mapa_de('provider_orders', 'num', $filas->pluck('provider_order_id')->all());
        $nombres   = self::nombres_de_la_cuenta($owner_id);

        $direcciones = [];

        foreach ($filas as $fila) {

            $direcciones[] = $fila->from_address_id;
            $direcciones[] = $fila->to_address_id;
        }

        $depositos = self::mapa_de('addresses', 'street', $direcciones);

        $lista = [];

        foreach ($filas as $fila) {

            $nombre_del_concepto = isset($conceptos[(int) $fila->concepto_stock_movement_id])
                ? $conceptos[(int) $fila->concepto_stock_movement_id]
                : trim((string) $fila->concepto);

            $lista[] = [
                'fecha'       => Carbon::parse($fila->created_at)->format('d/m H:i'),
                'concepto'    => $nombre_del_concepto === '' ? null : $nombre_del_concepto,
                'cantidad'    => is_null($fila->amount) ? 0.0 : (float) $fila->amount,
                'stock_antes' => is_null($fila->stock_anterior) ? null : (float) $fila->stock_anterior,
                'stock_despues' => is_null($fila->stock_resultante) ? null : (float) $fila->stock_resultante,
                'deposito'    => self::texto_del_deposito($fila, $depositos),
                'comprobante' => self::texto_del_comprobante($fila, $ventas, $compras),
                'cargado_por' => self::nombre_de_quien_cargo($fila->employee_id, $nombres),
            ];
        }

        return $lista;
    }

    /**
     * El stock actual de cada depósito, sólo si el negocio tiene dos o más (con uno solo no hay reparto que contar).
     *
     * @param  int  $owner_id
     * @param  Article  $articulo
     * @return array<int, array{deposito: string, stock: float}>|null
     */
    protected static function stock_actual_por_deposito($owner_id, Article $articulo)
    {
        $filas = DB::table('addresses')
            ->leftJoin('address_article', function ($join) use ($articulo) {
                $join->on('address_article.address_id', '=', 'addresses.id')
                    ->where('address_article.article_id', '=', (int) $articulo->id);
            })
            ->where('addresses.user_id', $owner_id)
            ->whereNull('addresses.buyer_id')
            ->orderBy('addresses.id')
            ->get(['addresses.street as nombre', 'address_article.amount as cantidad']);

        if ($filas->count() < 2) {

            return null;
        }

        $reparto = [];

        foreach ($filas as $fila) {

            $reparto[] = [
                'deposito' => (string) $fila->nombre,
                'stock'    => is_null($fila->cantidad) ? 0.0 : (float) $fila->cantidad,
            ];
        }

        return $reparto;
    }

    /**
     * «Ferretería», «de Ferretería a Corralón» o null: dónde pasó el movimiento.
     *
     * @param  object  $fila  Fila de `stock_movements`.
     * @param  array<int, string>  $depositos  id → nombre.
     * @return string|null
     */
    protected static function texto_del_deposito($fila, array $depositos)
    {
        $origen  = isset($depositos[(int) $fila->from_address_id]) ? $depositos[(int) $fila->from_address_id] : null;
        $destino = isset($depositos[(int) $fila->to_address_id]) ? $depositos[(int) $fila->to_address_id] : null;

        if (!is_null($origen) && !is_null($destino)) {

            return 'de ' . $origen . ' a ' . $destino;
        }

        if (!is_null($origen)) {

            return $origen;
        }

        return $destino;
    }

    /**
     * «venta N° 11792», «compra N° 45», «nota de crédito», «pedido de la tienda» o null si el movimiento no viene de un comprobante.
     *
     * @param  object  $fila  Fila de `stock_movements`.
     * @param  array<int, string>  $ventas  id de venta → número.
     * @param  array<int, string>  $compras  id de compra → número.
     * @return string|null
     */
    protected static function texto_del_comprobante($fila, array $ventas, array $compras)
    {
        if ((int) $fila->sale_id > 0) {

            return isset($ventas[(int) $fila->sale_id]) && $ventas[(int) $fila->sale_id] !== ''
                ? 'venta N° ' . $ventas[(int) $fila->sale_id]
                : 'venta';
        }

        if ((int) $fila->provider_order_id > 0) {

            return isset($compras[(int) $fila->provider_order_id]) && $compras[(int) $fila->provider_order_id] !== ''
                ? 'compra N° ' . $compras[(int) $fila->provider_order_id]
                : 'compra';
        }

        if ((int) $fila->nota_credito_id > 0) {

            return 'nota de crédito';
        }

        if ((int) $fila->order_id > 0) {

            return 'pedido de la tienda';
        }

        return null;
    }

    /**
     * El nombre de quien cargó el movimiento (misma regla que `RecolectorBase::nombre_de_empleado`: una persona que no es de la
     * cuenta cuenta como el dueño). Un movimiento sin persona (lo hizo el sistema solo) devuelve null.
     *
     * @param  mixed  $employee_id
     * @param  array<int, string>  $nombres  users.id → nombre de la cuenta (dueño en la clave 0 para los desconocidos).
     * @return string|null
     */
    protected static function nombre_de_quien_cargo($employee_id, array $nombres)
    {
        $employee_id = (int) $employee_id;

        if ($employee_id <= 0) {

            return null;
        }

        return isset($nombres[$employee_id]) ? $nombres[$employee_id] : (isset($nombres[0]) ? $nombres[0] : null);
    }

    /**
     * Los nombres de las personas de la cuenta (dueño y empleados). La clave 0 guarda el nombre del dueño, para las personas
     * que no son de la cuenta.
     *
     * @param  int  $owner_id
     * @return array<int, string>
     */
    protected static function nombres_de_la_cuenta($owner_id): array
    {
        $personas = DB::table('users')
            ->where(function ($donde) use ($owner_id) {
                $donde->where('id', $owner_id)->orWhere('owner_id', $owner_id);
            })
            ->get(['id', 'name']);

        $nombres = [];

        foreach ($personas as $persona) {

            $nombres[(int) $persona->id] = (string) $persona->name;
        }

        if (isset($nombres[$owner_id])) {

            $nombres[0] = $nombres[$owner_id];
        }

        return $nombres;
    }

    /**
     * Un mapa id → valor de una columna, para los ids pedidos (una sola consulta).
     *
     * @param  string  $tabla
     * @param  string  $columna
     * @param  array  $ids  Pueden venir nulos o repetidos.
     * @return array<int, string>
     */
    protected static function mapa_de($tabla, $columna, array $ids): array
    {
        $limpios = [];

        foreach ($ids as $id) {

            if ((int) $id > 0) {

                $limpios[(int) $id] = (int) $id;
            }
        }

        if (!count($limpios)) {

            return [];
        }

        $mapa = [];

        foreach (DB::table($tabla)->whereIn('id', array_values($limpios))->get(['id', $columna]) as $fila) {

            $mapa[(int) $fila->id] = is_null($fila->{$columna}) ? '' : (string) $fila->{$columna};
        }

        return $mapa;
    }
}
