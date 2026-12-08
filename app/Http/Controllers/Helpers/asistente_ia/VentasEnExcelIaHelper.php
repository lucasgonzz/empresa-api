<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\sale\ListadoVentasHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\Mostrador\RecolectorDia;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Herramienta `exportar_ventas_excel` (misión asistente-diario-20261208, D6: I4): el listado de ventas de un período en Excel, armado
 * por el SERVIDOR.
 *
 * 🔴 EL CASO REAL (San Blas, 07/12): una empleada pidió el listado de 181 ventas; el asistente le preguntó el formato, después el
 * período y ofreció «una tabla acá en el chat». No existía una herramienta de Excel de ventas: sólo `exportar_excel` (las filas las
 * manda el modelo, con un tope de 1000) y `exportar_articulos_excel`.
 *
 * Qué hace:
 *  - Las filas son EL MISMO conjunto de ventas que `consultar_resumen_de_ventas` (`RecolectorDia::ventas_del_periodo`: ventas reales,
 *    terminadas y en pesos, con el criterio de fecha del comercio), ordenadas por fecha: número, fecha, cliente (o «Mostrador»),
 *    sucursal, quién la cargó, total, si fue a cuenta corriente y si está facturada.
 *  - El archivo sale por `ArchivosDelAgenteIaHelper::guardar_tabla_en_excel` (el mismo canal y la misma seguridad del link que los
 *    otros Excel del asistente).
 *  - Permisos: igual que la pantalla de Ventas, sólo el dueño o un administrador exporta (`ListadoVentasHelper::puede_exportar`); a
 *    cualquier otra persona se le contesta el mensaje de la pantalla, sin crear archivo. Un turno sin persona (el canal del dueño) es
 *    del dueño.
 *  - Tope de MAX_FILAS ventas: con más se pide acotar el rango.
 *
 * PHP 7.4: sin match, nullsafe ni funciones de PHP 8.
 */
class VentasEnExcelIaHelper
{
    /** Cuántas ventas entran en un Excel como máximo. */
    const MAX_FILAS = 5000;

    /** Lo que se le ofrece a quien no puede exportar: la pantalla de Ventas y el listado por el chat, por tandas y dentro de sus permisos. */
    const ALTERNATIVA_SIN_EXCEL = 'Puede ver el listado en la pantalla de Ventas. Por el chat se lo pasás por tandas (consultar_datos de ventas, que respeta lo que su usuario puede ver), sin volver a preguntar el formato ni armar un Excel a mano.';

    /**
     * Arma el Excel de las ventas del período.
     *
     * @param  int  $owner_id  Dueño (nunca Auth).
     * @param  AiConversation|null  $conversation  La conversación (de ahí sale quién pregunta).
     * @param  AiMessage|null  $assistant_message  El mensaje del asistente que pidió el archivo.
     * @param  array  $input  desde, hasta (AAAA-MM-DD, obligatorios), sucursal, cliente (opcionales), nombre_archivo.
     * @return array<string, mixed>  `link`, `ventas`, `total`, `desde`, `hasta`; o el error.
     */
    public static function exportar($owner_id, $conversation, $assistant_message, array $input): array
    {
        $owner_id = (int) $owner_id;

        $persona = ValorizacionDeStockIaHelper::persona($conversation);

        // Igual que la pantalla de Ventas: sólo el dueño o un administrador. Sin persona (canal del dueño) se permite.
        if (!is_null($persona) && !ListadoVentasHelper::puede_exportar($persona)) {

            // El `error` es el de la pantalla (tal cual); la `alternativa` va AL FINAL: qué puede hacer la persona en cambio.
            $negativa = RespuestaDeCargaIa::error(ListadoVentasHelper::MENSAJE_SIN_PERMISO_PARA_EXPORTAR);

            $negativa['alternativa'] = self::ALTERNATIVA_SIN_EXCEL;

            return $negativa;
        }

        $desde = self::fecha_pedida($input, 'desde');
        $hasta = self::fecha_pedida($input, 'hasta');

        if (is_null($desde) || is_null($hasta)) {

            return RespuestaDeCargaIa::error('Necesito el período: desde y hasta, los dos como AAAA-MM-DD (por ejemplo 2026-12-01 y 2026-12-07).');
        }

        if ($desde > $hasta) {

            return RespuestaDeCargaIa::error('La fecha «desde» es posterior a «hasta»: revisá el período.');
        }

        $owner = User::find($owner_id);

        if (is_null($owner)) {

            return RespuestaDeCargaIa::error('No encontré el negocio.');
        }

        // El conjunto de ventas del resumen, sin otro criterio de fecha ni de moneda.
        $consulta = (new RecolectorDia())->ventas_del_periodo($owner, Carbon::parse($desde)->startOfDay(), Carbon::parse($hasta)->startOfDay());

        // Filtros opcionales: la sucursal y el cliente, por nombre.
        $filtros = self::aplicar_filtros($consulta, $owner_id, $input);

        if (isset($filtros['error'])) {

            return RespuestaDeCargaIa::error($filtros['error']);
        }

        $cantidad = (int) (clone $consulta)->count();

        if ($cantidad === 0) {

            return RespuestaDeCargaIa::error('No hay ventas entre el ' . $desde . ' y el ' . $hasta . ' con ese criterio: no armé ningún Excel. Decíselo a la persona.');
        }

        if ($cantidad > self::MAX_FILAS) {

            return RespuestaDeCargaIa::error('Hay ' . $cantidad . ' ventas en ese período y un Excel entra hasta ' . self::MAX_FILAS . ': acotá el rango (por ejemplo por mes) y pedilo de nuevo.');
        }

        $ventas = $consulta
            ->orderBy('sales.created_at')
            ->orderBy('sales.id')
            ->get(['sales.id', 'sales.num', 'sales.created_at', 'sales.client_id', 'sales.address_id', 'sales.employee_id', 'sales.total', 'sales.omitir_en_cuenta_corriente']);

        $clientes    = self::mapa_de('clients', 'name', $ventas->pluck('client_id')->all());
        $sucursales  = self::mapa_de('addresses', 'street', $ventas->pluck('address_id')->all());
        $nombres     = self::nombres_de_la_cuenta($owner_id);
        $con_cuenta  = self::ids_con_cuenta_corriente($ventas);
        $facturadas  = self::ids_facturados($ventas);

        $filas = [];
        $total = 0.0;

        foreach ($ventas as $venta) {

            $total += (float) $venta->total;

            $filas[] = [
                'numero'           => is_null($venta->num) ? null : (int) $venta->num,
                'fecha'            => Carbon::parse($venta->created_at)->format('d/m/Y H:i'),
                'cliente'          => (int) $venta->client_id > 0 && isset($clientes[(int) $venta->client_id]) ? $clientes[(int) $venta->client_id] : 'Mostrador',
                'sucursal'         => (int) $venta->address_id > 0 && isset($sucursales[(int) $venta->address_id]) ? $sucursales[(int) $venta->address_id] : '',
                'cargo'            => self::nombre_de_quien_cargo($venta->employee_id, $nombres),
                'total'            => round((float) $venta->total, 2),
                'cuenta_corriente' => isset($con_cuenta[(int) $venta->id]) ? 'Sí' : 'No',
                'facturada'        => isset($facturadas[(int) $venta->id]) ? 'Sí' : 'No',
            ];
        }

        $tabla = [
            'titulo'   => 'Ventas del ' . Carbon::parse($desde)->format('d/m/Y') . ' al ' . Carbon::parse($hasta)->format('d/m/Y'),
            'columnas' => [
                ['clave' => 'numero', 'etiqueta' => 'Número', 'formato' => 'numero'],
                ['clave' => 'fecha', 'etiqueta' => 'Fecha', 'formato' => 'texto'],
                ['clave' => 'cliente', 'etiqueta' => 'Cliente', 'formato' => 'texto'],
                ['clave' => 'sucursal', 'etiqueta' => 'Sucursal', 'formato' => 'texto'],
                ['clave' => 'cargo', 'etiqueta' => 'Cargó', 'formato' => 'texto'],
                ['clave' => 'total', 'etiqueta' => 'Total', 'formato' => 'moneda'],
                ['clave' => 'cuenta_corriente', 'etiqueta' => 'A cuenta corriente', 'formato' => 'texto'],
                ['clave' => 'facturada', 'etiqueta' => 'Facturada', 'formato' => 'texto'],
            ],
            'filas'    => $filas,
        ];

        $respuesta = ArchivosDelAgenteIaHelper::guardar_tabla_en_excel(
            $owner_id,
            $conversation instanceof AiConversation ? $conversation : null,
            $assistant_message instanceof AiMessage ? $assistant_message : null,
            $tabla,
            isset($input['nombre_archivo']) ? $input['nombre_archivo'] : null
        );

        if (empty($respuesta['ok'])) {

            return $respuesta;
        }

        // Lo propio de esta herramienta, para que la persona (y el modelo) sepan qué hay adentro.
        $respuesta['ventas'] = count($filas);
        $respuesta['total']  = round($total, 2);
        $respuesta['desde']  = $desde;
        $respuesta['hasta']  = $hasta;

        if (count($filtros['aplicados'])) {

            $respuesta['filtros'] = $filtros['aplicados'];
        }

        return $respuesta;
    }

    /**
     * Lee una fecha AAAA-MM-DD del input.
     *
     * @param  array  $input
     * @param  string  $clave
     * @return string|null  La fecha, o null si no vino o no es válida.
     */
    protected static function fecha_pedida(array $input, $clave)
    {
        $texto = isset($input[$clave]) ? trim((string) $input[$clave]) : '';

        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texto, $partes)) {

            return null;
        }

        return checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1]) ? $texto : null;
    }

    /**
     * Aplica la sucursal y el cliente pedidos (por nombre) a la consulta de ventas.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $consulta  Se modifica.
     * @param  int  $owner_id
     * @param  array  $input
     * @return array{aplicados: array<string, string>}|array{error: string}
     */
    protected static function aplicar_filtros($consulta, $owner_id, array $input): array
    {
        $aplicados = [];

        $sucursal = isset($input['sucursal']) ? trim((string) $input['sucursal']) : '';

        if ($sucursal !== '') {

            $ids = DB::table('addresses')
                ->where('user_id', $owner_id)
                ->whereNull('buyer_id')
                ->where('street', 'LIKE', '%' . addcslashes($sucursal, '%_\\') . '%')
                ->pluck('id')
                ->all();

            if (!count($ids)) {

                return ['error' => 'No encontré ninguna sucursal que se llame «' . $sucursal . '».'];
            }

            $consulta->whereIn('sales.address_id', $ids);

            $aplicados['sucursal'] = $sucursal;
        }

        $cliente = isset($input['cliente']) ? trim((string) $input['cliente']) : '';

        if ($cliente !== '') {

            $ids = DB::table('clients')
                ->where('user_id', $owner_id)
                ->where('name', 'LIKE', '%' . addcslashes($cliente, '%_\\') . '%')
                ->pluck('id')
                ->all();

            if (!count($ids)) {

                return ['error' => 'No encontré ningún cliente que se llame «' . $cliente . '».'];
            }

            $consulta->whereIn('sales.client_id', $ids);

            $aplicados['cliente'] = $cliente;
        }

        return ['aplicados' => $aplicados];
    }

    /**
     * Las ventas que fueron a la cuenta corriente del cliente: con cliente, sin omitir y con su movimiento creado (el mismo criterio
     * que `RecolectorDia::ventas()`).
     *
     * @param  \Illuminate\Support\Collection  $ventas
     * @return array<int, bool>  id de venta → true.
     */
    protected static function ids_con_cuenta_corriente($ventas): array
    {
        $candidatas = $ventas->filter(function ($venta) {

            return !is_null($venta->client_id) && !$venta->omitir_en_cuenta_corriente;
        });

        $mapa = [];

        foreach ($candidatas->pluck('id')->chunk(500) as $lote) {

            foreach (DB::table('current_acounts')->whereIn('sale_id', $lote->all())->distinct()->pluck('sale_id') as $sale_id) {

                $mapa[(int) $sale_id] = true;
            }
        }

        return $mapa;
    }

    /**
     * Las ventas facturadas: con un comprobante de ARCA (AFIP) con CAE.
     *
     * @param  \Illuminate\Support\Collection  $ventas
     * @return array<int, bool>  id de venta → true.
     */
    protected static function ids_facturados($ventas): array
    {
        $mapa = [];

        foreach ($ventas->pluck('id')->chunk(500) as $lote) {

            $sale_ids = DB::table('afip_tickets')
                ->whereIn('sale_id', $lote->all())
                ->whereNotNull('cae')
                ->where('cae', '<>', '')
                ->distinct()
                ->pluck('sale_id');

            foreach ($sale_ids as $sale_id) {

                $mapa[(int) $sale_id] = true;
            }
        }

        return $mapa;
    }

    /**
     * Quién cargó la venta, con la misma regla que `RecolectorBase::nombre_de_empleado`: el empleado si es de la cuenta y, si no,
     * el dueño. La clave 0 de $nombres guarda el nombre del dueño.
     *
     * @param  mixed  $employee_id
     * @param  array<int, string>  $nombres
     * @return string
     */
    protected static function nombre_de_quien_cargo($employee_id, array $nombres): string
    {
        $employee_id = (int) $employee_id;

        if ($employee_id > 0 && isset($nombres[$employee_id])) {

            return $nombres[$employee_id];
        }

        return isset($nombres[0]) && $nombres[0] !== '' ? $nombres[0] : 'Dueño';
    }

    /**
     * Los nombres de las personas de la cuenta (dueño y empleados), con el del dueño también en la clave 0.
     *
     * @param  int  $owner_id
     * @return array<int, string>
     */
    protected static function nombres_de_la_cuenta($owner_id): array
    {
        $nombres = [];

        $personas = DB::table('users')
            ->where(function ($donde) use ($owner_id) {
                $donde->where('id', $owner_id)->orWhere('owner_id', $owner_id);
            })
            ->get(['id', 'name']);

        foreach ($personas as $persona) {

            $nombres[(int) $persona->id] = (string) $persona->name;
        }

        $nombres[0] = isset($nombres[$owner_id]) ? $nombres[$owner_id] : '';

        return $nombres;
    }

    /**
     * Un mapa id → valor de una columna, para los ids pedidos (en lotes, sin repetir ni contar los nulos).
     *
     * @param  string  $tabla
     * @param  string  $columna
     * @param  array  $ids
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

        $mapa = [];

        foreach (array_chunk(array_values($limpios), 500) as $lote) {

            foreach (DB::table($tabla)->whereIn('id', $lote)->get(['id', $columna]) as $fila) {

                $mapa[(int) $fila->id] = is_null($fila->{$columna}) ? '' : (string) $fila->{$columna};
            }
        }

        return $mapa;
    }
}
