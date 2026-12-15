<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\Mostrador\RecolectorBase;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Herramienta `exportar_compras_excel` (misión asistente-diario-20261215, U1, R1): el Excel de las COMPRAS a proveedores con UNA FILA POR
 * RENGLÓN de compra, armado por el SERVIDOR.
 *
 * 🔴 EL CASO REAL (Ferre Total, 14/12/2026, conv 170, msgs 1142–1159): Pablo pidió «tipo excel, y necesito también los artículos uno por uno» de las
 * compras con bonificación de una semana. No existía ninguna herramienta que armara un Excel de renglones de compra: el modelo intentó escribir
 * las 208 filas él mismo con `exportar_excel` (tope de salida de 1500 tokens), se cortó por largo y respondió nueve veces «escribime seguí»
 * sin mandar nunca el archivo. Las filas tienen que salir del servidor, nunca del modelo.
 *
 * Es el mismo molde que `PedidoDeReposicionIaHelper` (pedido a proveedores con lo vendido): lectura, sin tarjeta, un archivo por
 * `ArchivosDelAgenteIaHelper::guardar_tabla_en_excel` (mismo canal y misma seguridad del link).
 *
 * Qué entra:
 *  - una fila por renglón (`article_provider_order`) de cada compra del DUEÑO con `provider_orders.created_at` dentro del período (de `desde` a
 *    `hasta`, los dos días incluidos), de cualquier proveedor y depósito salvo que se filtre;
 *  - con `solo_con_bonificacion`, las compras que tienen una bonificación general (`provider_order_discounts` con porcentaje o monto mayor a 0) o
 *    algún renglón con `discount` mayor a 0: de esas entran TODOS los renglones. Un join con los descuentos duplicaría renglones (dos
 *    descuentos, dos filas), por eso se miran con `EXISTS` y los textos se leen aparte, en lote;
 *  - el renglón sin artículo (borrado) sale como «Artículo eliminado»: no se omite.
 *
 * Las cuentas NO se repiten: el importe del renglón es la expresión SQL de `RendimientoDeComprasIaHelper::expresion_renglon()` (la misma de la
 * herramienta de rendimiento de compras y la que usa la compra para sumar), y la cantidad es lo recibido si lo hay y, si no, lo pedido.
 *
 * Quién puede: `provider_order.index` (ver `PermisosDeLecturaIaHelper`). Sin `article.cost` el archivo sale sin costo, bonificaciones ni importe y
 * la respuesta lo dice; el empleado atado a su sucursal ve sólo las compras de la suya (`RendimientoDeComprasIaHelper::deposito()`).
 *
 * Techos: 10.000 renglones y 400 días; pasado eso es un error que pide acotar (nunca se corta callado). Sin compras: error y ningún archivo.
 *
 * PHP 7.4: sin match, nullsafe, str_contains ni argumentos nombrados.
 */
class ComprasEnExcelIaHelper
{
    /** Techo de renglones del archivo: más que esto se pide acotar el período, el proveedor o el depósito. */
    const MAX_RENGLONES = 10000;

    /** Las columnas de costo (sin `article.cost` no salen), con la clave de su fila. */
    const COLUMNAS_DE_COSTO = ['moneda_del_costo', 'costo_unitario', 'bonificacion_del_renglon', 'bonificacion_de_la_compra', 'importe'];

    /** Etiqueta con la que se muestra el dólar. */
    const ETIQUETA_DOLAR = 'US$';

    /** Etiqueta con la que se muestran los pesos. */
    const ETIQUETA_PESOS = '$';

    /** El nombre de un renglón cuyo artículo ya no existe. */
    const ARTICULO_ELIMINADO = 'Artículo eliminado';

    /**
     * Arma el Excel de las compras del período.
     *
     * @param  int  $owner_id  Dueño (nunca Auth): todo se acota por él (bases compartidas).
     * @param  AiConversation|null  $conversation  La conversación (dice quién pregunta: costos y sucursal).
     * @param  AiMessage|null  $assistant_message  El mensaje del asistente que pidió el archivo.
     * @param  array  $input  desde, hasta (AAAA-MM-DD, obligatorios), proveedor, deposito, solo_con_bonificacion, nombre_archivo.
     * @return array<string, mixed>  El resumen con su link; o la respuesta negativa.
     */
    public static function exportar($owner_id, $conversation, $assistant_message, array $input): array
    {
        $owner_id = (int) $owner_id;

        $owner = User::find($owner_id);

        if (is_null($owner)) {

            return RespuestaDeCargaIa::error('No se encontró el negocio.');
        }

        // El período: los dos días son obligatorios (sin ellos no se adivina «la semana»).
        $desde = isset($input['desde']) ? trim((string) $input['desde']) : '';
        $hasta = isset($input['hasta']) ? trim((string) $input['hasta']) : '';

        if ($desde === '' || $hasta === '') {

            return RespuestaDeCargaIa::error('Necesito el período: desde y hasta, los dos como AAAA-MM-DD (por ejemplo 2026-12-07 y 2026-12-13).');
        }

        $rango = RendimientoDeComprasIaHelper::rango(['desde' => $desde, 'hasta' => $hasta]);

        if (RespuestaDeCargaIa::es_negativa($rango)) {

            return $rango;
        }

        /** @var Carbon $inicio */
        /** @var Carbon $fin */
        list($inicio, $fin) = $rango;

        // Quién pregunta: sin costos el archivo sale sin plata ni bonificaciones.
        $ver_costo = ValorizacionDeStockIaHelper::puede_ver_costo($conversation);

        $solo_con_bonificacion = isset($input['solo_con_bonificacion']) && filter_var($input['solo_con_bonificacion'], FILTER_VALIDATE_BOOLEAN);

        if ($solo_con_bonificacion && !$ver_costo) {

            return RespuestaDeCargaIa::error('Quien pregunta no tiene permiso para ver costos, y las bonificaciones son parte del costo: no puedo filtrar las compras por bonificación. Decíselo tal cual y ofrecele el Excel de todas las compras (sin costos).');
        }

        // El depósito: el pedido o, para el empleado atado a su sucursal, siempre la suya.
        $deposito = RendimientoDeComprasIaHelper::deposito($owner_id, $conversation, isset($input['deposito']) ? $input['deposito'] : null);

        if (RespuestaDeCargaIa::es_negativa($deposito)) {

            return $deposito;
        }

        // El proveedor, si se pidió: sin adivinar (con dudas, la respuesta negativa vuelve tal cual).
        $proveedor = null;

        if (isset($input['proveedor']) && trim((string) $input['proveedor']) !== '') {

            $proveedor = RendimientoDeComprasIaHelper::resolver_proveedor($owner_id, (string) $input['proveedor']);

            if (RespuestaDeCargaIa::es_negativa($proveedor)) {

                return $proveedor;
            }
        }

        // El dólar del negocio para convertir los costos en dólares de una compra en pesos (misma cuenta que la compra).
        $dolar = (float) $owner->dollar > 0 ? (float) $owner->dollar : null;

        $consulta = self::consulta($owner_id, $inicio, $fin, $proveedor, $deposito, $solo_con_bonificacion);

        $total = (int) (clone $consulta)->count();

        if ($total === 0) {

            return RespuestaDeCargaIa::error(
                'No hay compras entre el ' . $inicio->format('Y-m-d') . ' y el ' . $fin->format('Y-m-d')
                . ($solo_con_bonificacion ? ' con bonificación' : '') . ($proveedor ? ' de ese proveedor' : '') . ($deposito ? ' en ese depósito' : '')
                . ': no armé ningún Excel. Decíselo a la persona.'
            );
        }

        if ($total > self::MAX_RENGLONES) {

            return RespuestaDeCargaIa::error(
                'Son ' . $total . ' renglones de compra y el Excel llega hasta ' . self::MAX_RENGLONES . '. No armé nada: preguntale a la persona '
                . 'cómo acotar (un período más corto, un proveedor o un depósito) y volvé a llamar.'
            );
        }

        $filas_de_la_base = (clone $consulta)
            ->selectRaw(
                'po.id as compra_id, po.num as compra_num, po.created_at as fecha, COALESCE(po.moneda_id, 1) as moneda_de_la_compra, '
                . 'prov_compra.name as proveedor, art_compra.name as articulo, art_compra.bar_code as codigo, art_compra.provider_code as codigo_de_proveedor, '
                . 'apo.id as renglon_id, apo.amount as pedido, apo.received as recibido, apo.cost as costo, apo.price as precio, '
                . 'COALESCE(apo.cost_in_dollars, 0) as costo_en_dolares, apo.discount as bonificacion, apo.article_id as article_id, '
                . RendimientoDeComprasIaHelper::expresion_renglon($dolar) . ' as importe'
            )
            ->orderBy('po.created_at')
            ->orderBy('po.num')
            ->orderBy('po.id')
            ->orderBy('apo.id')
            ->get();

        // Las bonificaciones generales de las compras del archivo, en lote (una consulta por tanda, nunca un join).
        $ids_de_compras = [];

        foreach ($filas_de_la_base as $fila) {

            $ids_de_compras[(int) $fila->compra_id] = true;
        }

        $descuentos = self::descuentos_de_las_compras(array_keys($ids_de_compras));

        // El armado de filas y los totales.
        $filas = [];
        $unidades = 0.0;
        $importe_en_pesos = 0.0;
        $compras_en_otra_moneda = [];
        $por_la_compra = [];
        $solo_por_renglon = [];
        $renglones_con_bonificacion = [];

        foreach ($filas_de_la_base as $fila) {

            $compra_id = (int) $fila->compra_id;

            $en_pesos = in_array((int) $fila->moneda_de_la_compra, RecolectorBase::MONEDAS_PESOS, true);

            $cantidad = !is_null($fila->recibido) ? (float) $fila->recibido : (float) $fila->pedido;

            $texto_de_la_compra = isset($descuentos[$compra_id]) ? $descuentos[$compra_id]['texto'] : '';

            $unidades += $cantidad;

            if (!$en_pesos) {

                $compras_en_otra_moneda[$compra_id] = true;

            } else {

                $importe_en_pesos += (float) $fila->importe;
            }

            if (isset($descuentos[$compra_id]) && $descuentos[$compra_id]['hay']) {

                $por_la_compra[$compra_id] = true;
            }

            if (!is_null($fila->bonificacion) && (float) $fila->bonificacion > 0) {

                $renglones_con_bonificacion[$compra_id] = true;
            }

            // El costo mostrado: el del renglón y, si no tiene, el precio que cargó la compra.
            $costo_mostrado = (!is_null($fila->costo) && (float) $fila->costo > 0) ? round((float) $fila->costo, 4) : ((!is_null($fila->precio) && (float) $fila->precio > 0) ? round((float) $fila->precio, 2) : null);

            $filas[] = [
                'compra'                     => is_null($fila->compra_num) ? $compra_id : (int) $fila->compra_num,
                'fecha'                      => Carbon::parse($fila->fecha)->format('d/m/Y'),
                'proveedor'                  => is_null($fila->proveedor) ? '' : (string) $fila->proveedor,
                'articulo'                   => is_null($fila->article_id) || is_null($fila->articulo) ? self::ARTICULO_ELIMINADO : (string) $fila->articulo,
                'codigo'                     => is_null($fila->codigo) ? '' : (string) $fila->codigo,
                'codigo_de_proveedor'        => is_null($fila->codigo_de_proveedor) ? '' : (string) $fila->codigo_de_proveedor,
                'cantidad'                   => round($cantidad, 2),
                'moneda_del_costo'           => (int) $fila->costo_en_dolares === 1 ? self::ETIQUETA_DOLAR : self::ETIQUETA_PESOS,
                'costo_unitario'             => $costo_mostrado,
                'bonificacion_del_renglon'   => is_null($fila->bonificacion) ? null : round((float) $fila->bonificacion, 2),
                'bonificacion_de_la_compra'  => $texto_de_la_compra,
                'importe'                    => round((float) $fila->importe, 2),
                'moneda_de_la_compra'        => $en_pesos ? self::ETIQUETA_PESOS : self::ETIQUETA_DOLAR,
            ];
        }

        // Las compras que entraron sólo por un renglón bonificado (no tienen bonificación general).
        foreach (array_keys($renglones_con_bonificacion) as $compra_id) {

            if (!isset($por_la_compra[$compra_id])) {

                $solo_por_renglon[$compra_id] = true;
            }
        }

        $tabla = [
            'titulo'   => 'Compras del ' . $inicio->format('d-m-Y') . ' al ' . $fin->format('d-m-Y'),
            'columnas' => self::columnas($ver_costo),
            'filas'    => self::filas_visibles($filas, $ver_costo),
        ];

        $respuesta = ArchivosDelAgenteIaHelper::guardar_tabla_en_excel(
            $owner_id,
            $conversation instanceof AiConversation ? $conversation : null,
            $assistant_message instanceof AiMessage ? $assistant_message : null,
            $tabla,
            isset($input['nombre_archivo']) && trim((string) $input['nombre_archivo']) !== ''
                ? $input['nombre_archivo']
                : 'compras-' . $inicio->format('Y-m-d') . '-al-' . $fin->format('Y-m-d')
        );

        // Si el archivo falla se devuelve esa negativa tal cual.
        if (empty($respuesta['ok'])) {

            return $respuesta;
        }

        $resumen = [
            'ok'             => true,
            'desde'          => $inicio->format('Y-m-d'),
            'hasta'          => $fin->format('Y-m-d'),
            'compras'        => count($ids_de_compras),
            'renglones'      => count($filas),
            'unidades'       => round($unidades, 2),
            'link'           => $respuesta['link'],
            'nombre_archivo' => $respuesta['nombre_archivo'],
            'vence'          => $respuesta['vence'],
        ];

        if ($ver_costo) {

            $resumen['importe_en_pesos']        = round($importe_en_pesos, 2);
            $resumen['compras_en_otra_moneda']  = count($compras_en_otra_moneda);
        }

        if ($solo_con_bonificacion) {

            $resumen['con_bonificacion'] = [
                'por_la_compra'    => count($por_la_compra),
                'solo_por_renglon' => count($solo_por_renglon),
            ];
        }

        if (!$ver_costo) {

            $resumen['sin_costos'] = 'Quien lo pidió no tiene permiso para ver costos: el Excel va sin costo, bonificaciones ni importe.';
        }

        $resumen['nota'] = 'El Excel ya está armado, con una fila por renglón de compra: pasá el link TAL CUAL y contá en una oración qué tiene (cuántas compras y renglones). '
            . 'No repitas las filas en el texto. ' . ($ver_costo
                ? 'El importe de cada renglón es cantidad por costo menos la bonificación del propio renglón: NO incluye la bonificación general de la compra, el IVA ni los costos extra, '
                    . 'así que no lo presentes como el total pagado. '
                    . ($solo_con_bonificacion ? 'Entraron las compras con bonificación general (por_la_compra) y las que sólo tienen un renglón bonificado (solo_por_renglon): contalo así. ' : '')
                    . 'Si compras_en_otra_moneda es mayor a 0, el importe en pesos no las suma. '
                : 'No hay importes ni bonificaciones: quien pregunta no puede ver costos. ')
            . 'Vence el ' . $respuesta['vence'] . '.';

        return $resumen;
    }

    /**
     * La consulta base (sin columnas): un renglón de compra por fila, de las compras del dueño que cumplen los filtros.
     *
     * Los alias (`po`, `apo`, `art_compra`, `prov_compra`) son los que espera `RendimientoDeComprasIaHelper::expresion_renglon()`.
     *
     * @param  int  $owner_id
     * @param  Carbon  $inicio  Primer día.
     * @param  Carbon  $fin  Último día (inclusive).
     * @param  array|null  $proveedor  {id, nombre} o null.
     * @param  array|null  $deposito  {address_id, nombre} o null.
     * @param  bool  $solo_con_bonificacion  true = sólo las compras con una bonificación general o un renglón bonificado.
     * @return \Illuminate\Database\Query\Builder
     */
    protected static function consulta($owner_id, Carbon $inicio, Carbon $fin, $proveedor, $deposito, $solo_con_bonificacion)
    {
        $consulta = DB::table('provider_orders as po')
            ->join('article_provider_order as apo', 'apo.provider_order_id', '=', 'po.id')
            ->leftJoin('articles as art_compra', 'art_compra.id', '=', 'apo.article_id')
            ->leftJoin('providers as prov_compra', 'prov_compra.id', '=', 'po.provider_id')
            ->where('po.user_id', $owner_id)
            ->where('po.created_at', '>=', $inicio->copy()->startOfDay()->format('Y-m-d H:i:s'))
            ->where('po.created_at', '<', $fin->copy()->startOfDay()->addDay()->format('Y-m-d H:i:s'));

        if (!is_null($proveedor)) {

            $consulta->where('po.provider_id', (int) $proveedor['id']);
        }

        if (!is_null($deposito)) {

            $consulta->where('po.address_id', (int) $deposito['address_id']);
        }

        if ($solo_con_bonificacion) {

            // Con EXISTS y no con un join: dos descuentos no pueden duplicar los renglones.
            $consulta->where(function ($donde) {

                $donde->whereExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('provider_order_discounts as pod')
                        ->whereColumn('pod.provider_order_id', 'po.id')
                        ->where(function ($con_valor) {
                            $con_valor->where('pod.percentage', '>', 0)->orWhere('pod.monto', '>', 0);
                        });
                })->orWhereExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('article_provider_order as apo_bonificado')
                        ->whereColumn('apo_bonificado.provider_order_id', 'po.id')
                        ->where('apo_bonificado.discount', '>', 0);
                });
            });
        }

        return $consulta;
    }

    /**
     * Las bonificaciones generales de un grupo de compras, en lote: por compra, si tiene alguna con valor y su texto («10% y 5%»).
     *
     * @param  array<int, int>  $ids  Ids de compras.
     * @return array<int, array{hay: bool, texto: string}>
     */
    protected static function descuentos_de_las_compras(array $ids): array
    {
        $por_compra = [];

        foreach (array_chunk($ids, 1000) as $tanda) {

            $filas = DB::table('provider_order_discounts')
                ->whereIn('provider_order_id', $tanda)
                ->orderBy('id')
                ->get(['provider_order_id', 'percentage', 'monto']);

            foreach ($filas as $fila) {

                $compra_id = (int) $fila->provider_order_id;

                if (!isset($por_compra[$compra_id])) {

                    $por_compra[$compra_id] = [];
                }

                if (!is_null($fila->percentage) && (float) $fila->percentage > 0) {

                    $por_compra[$compra_id][] = self::numero_legible((float) $fila->percentage) . '%';

                } elseif (!is_null($fila->monto) && (float) $fila->monto > 0) {

                    $por_compra[$compra_id][] = '$ ' . self::numero_legible((float) $fila->monto);
                }
            }
        }

        $resultado = [];

        foreach ($por_compra as $compra_id => $partes) {

            $resultado[$compra_id] = ['hay' => count($partes) > 0, 'texto' => self::unir_con_y($partes)];
        }

        return $resultado;
    }

    /**
     * Un número sin decimales de más: 10 → «10», 7,5 → «7,5», 1000 → «1.000».
     *
     * @param  float  $valor
     * @return string
     */
    protected static function numero_legible($valor): string
    {
        $decimales = abs($valor - round($valor)) < 0.005 ? 0 : 2;

        $texto = number_format($valor, $decimales, ',', '.');

        return $decimales === 2 ? rtrim(rtrim($texto, '0'), ',') : $texto;
    }

    /**
     * Une una lista con comas y una «y» antes del último: [a] → «a»; [a, b] → «a y b»; [a, b, c] → «a, b y c».
     *
     * @param  array<int, string>  $partes
     * @return string
     */
    protected static function unir_con_y(array $partes): string
    {
        if (count($partes) <= 1) {

            return count($partes) ? $partes[0] : '';
        }

        $ultima = array_pop($partes);

        return implode(', ', $partes) . ' y ' . $ultima;
    }

    /**
     * Las columnas del archivo, con las de costo sólo si quien pregunta puede verlas.
     *
     * @param  bool  $ver_costo
     * @return array<int, array{clave: string, etiqueta: string, formato: string}>
     */
    protected static function columnas($ver_costo): array
    {
        $todas = [
            ['clave' => 'compra', 'etiqueta' => 'Compra N°', 'formato' => 'numero'],
            ['clave' => 'fecha', 'etiqueta' => 'Fecha', 'formato' => 'texto'],
            ['clave' => 'proveedor', 'etiqueta' => 'Proveedor', 'formato' => 'texto'],
            ['clave' => 'articulo', 'etiqueta' => 'Artículo', 'formato' => 'texto'],
            ['clave' => 'codigo', 'etiqueta' => 'Código de barras', 'formato' => 'texto'],
            ['clave' => 'codigo_de_proveedor', 'etiqueta' => 'Código de proveedor', 'formato' => 'texto'],
            ['clave' => 'cantidad', 'etiqueta' => 'Cantidad', 'formato' => 'numero'],
            ['clave' => 'moneda_del_costo', 'etiqueta' => 'Moneda del costo', 'formato' => 'texto'],
            ['clave' => 'costo_unitario', 'etiqueta' => 'Costo unitario', 'formato' => 'numero'],
            ['clave' => 'bonificacion_del_renglon', 'etiqueta' => 'Bonificación del renglón %', 'formato' => 'numero'],
            ['clave' => 'bonificacion_de_la_compra', 'etiqueta' => 'Bonificación de la compra', 'formato' => 'texto'],
            ['clave' => 'importe', 'etiqueta' => 'Importe', 'formato' => 'numero'],
            ['clave' => 'moneda_de_la_compra', 'etiqueta' => 'Moneda de la compra', 'formato' => 'texto'],
        ];

        if ($ver_costo) {

            return $todas;
        }

        return array_values(array_filter($todas, function ($columna) {
            return !in_array($columna['clave'], self::COLUMNAS_DE_COSTO, true);
        }));
    }

    /**
     * Las filas sin las claves de costo cuando quien pregunta no puede verlas (la tabla ignora lo que no es columna, pero no viaja de más).
     *
     * @param  array<int, array<string, mixed>>  $filas
     * @param  bool  $ver_costo
     * @return array<int, array<string, mixed>>
     */
    protected static function filas_visibles(array $filas, $ver_costo): array
    {
        if ($ver_costo) {

            return $filas;
        }

        foreach ($filas as $i => $fila) {

            foreach (self::COLUMNAS_DE_COSTO as $clave) {

                unset($filas[$i][$clave]);
            }
        }

        return $filas;
    }
}
