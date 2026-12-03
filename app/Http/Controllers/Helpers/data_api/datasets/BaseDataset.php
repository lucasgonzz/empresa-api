<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Base de los datasets de la API de datos para tableros externos (mision api-datos-tableros, f2).
 *
 * Un dataset es una "vista" de solo lectura del negocio con columnas FIJAS (el contrato v1 que ve el usuario de
 * Power BI: renombrar o sacar una columna rompe tableros). Cada clase define:
 *  - `columns()`: nombre, tipo y descripcion de cada columna, en orden;
 *  - `date_column()`: la columna (del contrato) por la que filtran `desde` y `hasta`, o null si no tiene fecha;
 *  - `required_extension()`: la extension que el dueño necesita (null = ninguna);
 *  - `page()`: una pagina de filas por cursor (keyset, sin OFFSET).
 *
 * 🔴 REGLAS DE SEGURIDAD QUE CUMPLE CADA DATASET (los tests las escanean):
 *  - El dueño llega como parametro (sale de la clave): nunca se lee la sesion, `Auth` ni `UserHelper`.
 *  - Toda consulta filtra por el dueño en la tabla que manda y, en los joins con tablas de otro registro (clientes,
 *    articulos, proveedores...), exige que ese registro tambien sea del dueño: una referencia de un dueño a un dato
 *    de otro no se expone.
 *  - Columnas explicitas (lista blanca): jamas `select *`; ningun dataset lee la tabla de usuarios, los datos
 *    fiscales ni las tablas de integraciones.
 *  - Cada consulta de la tabla que manda lleva `limit`.
 */
abstract class BaseDataset
{
    /**
     * Identificador del dataset en la URL y en los alcances de las claves.
     *
     * @return string
     */
    abstract public function slug();

    /**
     * Nombre legible para la pantalla.
     *
     * @return string
     */
    abstract public function name();

    /**
     * Descripcion para la pantalla y la guia.
     *
     * @return string
     */
    abstract public function description();

    /**
     * Columnas del contrato, en orden: cada una `['nombre' => , 'tipo' => , 'descripcion' => ]`.
     *
     * @return array
     */
    abstract public function columns();

    /**
     * Columna del contrato por la que se filtra con `desde` y `hasta`, o null si el dataset no tiene fecha.
     *
     * @return string|null
     */
    abstract public function date_column();

    /**
     * Slug de la extension que el dueño necesita para este dataset, o null.
     *
     * @return string|null
     */
    abstract public function required_extension();

    /**
     * Una pagina de filas.
     *
     * @param int $owner_id  Dueño de la clave.
     * @param array $filters  `desde` y `hasta` ('Y-m-d' o null).
     * @param int $cursor  Se devuelven filas con identidad MAYOR a este valor (0 = desde el principio).
     * @param int $limit  Filas por pagina (aproximado en los datasets "por documento").
     * @return array  ['rows' => [filas asociativas por nombre de columna], 'next' => int|null].
     */
    abstract public function page($owner_id, array $filters, $cursor, $limit);

    /**
     * ¿El dueño puede usar este dataset? (tiene la extension que requiere).
     *
     * @param int $owner_id
     * @return bool
     */
    public function available_for($owner_id)
    {
        $slug = $this->required_extension();

        if (is_null($slug)) {
            return true;
        }

        if ($slug === AccountingGate::SLUG) {
            return AccountingGate::owner_enabled($owner_id);
        }

        return self::owner_has_extension($owner_id, $slug);
    }

    /**
     * ¿El dueño tiene la extension? Consulta directa a las tablas (sin sesion): el dueño sale de la clave.
     *
     * @param int $owner_id
     * @param string $slug
     * @return bool
     */
    public static function owner_has_extension($owner_id, $slug)
    {
        return DB::table('extencion_empresa_user')
            ->join('extencion_empresas', 'extencion_empresas.id', '=', 'extencion_empresa_user.extencion_empresa_id')
            ->where('extencion_empresa_user.user_id', (int) $owner_id)
            ->where('extencion_empresas.slug', $slug)
            ->exists();
    }

    /**
     * Arma la definicion de una columna.
     *
     * @param string $nombre
     * @param string $tipo  texto | entero | importe | cantidad | fecha | booleano
     * @param string $descripcion
     * @return array
     */
    protected function col($nombre, $tipo, $descripcion)
    {
        return ['nombre' => $nombre, 'tipo' => $tipo, 'descripcion' => $descripcion];
    }

    /**
     * Acota una consulta por el rango de fechas pedido. `hasta` incluye el dia COMPLETO (hasta las 23:59:59): se
     * compara contra la medianoche del dia siguiente con `<`.
     *
     * @param \Illuminate\Database\Query\Builder $query
     * @param string $columna  Columna de la base (con tabla).
     * @param array $filters
     * @return void
     */
    protected function apply_dates($query, $columna, array $filters)
    {
        if (!empty($filters['desde'])) {
            $query->where($columna, '>=', $filters['desde'] . ' 00:00:00');
        }

        if (!empty($filters['hasta'])) {
            $query->where($columna, '<', Carbon::parse($filters['hasta'])->addDay()->format('Y-m-d') . ' 00:00:00');
        }
    }

    /**
     * Recorta una lista ordenada de registros (traida con UNO de mas) al limite y calcula el cursor siguiente.
     *
     * @param array $registros  Objetos con `id`, ordenados por id ascendente, hasta limite + 1.
     * @param int $limit
     * @return array  [registros incluidos, cursor siguiente o null].
     */
    protected function cut_by_id(array $registros, $limit)
    {
        if (count($registros) <= $limit) {
            return [$registros, null];
        }

        $incluidos = array_slice($registros, 0, $limit);

        return [$incluidos, (int) $incluidos[count($incluidos) - 1]->id];
    }

    /**
     * Arma una pagina "por documento": junta las filas de cada documento (venta, compra, articulo, lote) en orden
     * hasta que sumar el siguiente pase el limite, y siempre incluye al menos uno. Asi nunca se parte un documento
     * entre dos paginas.
     *
     * @param array $documentos  Objetos con `id`, ordenados, hasta limite + 1.
     * @param array $filas_por_documento  id del documento => lista de filas.
     * @param int $limit
     * @return array  ['rows' => filas, 'next' => cursor o null].
     */
    protected function cut_by_document(array $documentos, array $filas_por_documento, $limit)
    {
        $filas = [];
        $consumidos = 0;
        $ultimo = null;

        foreach ($documentos as $documento) {
            $propias = isset($filas_por_documento[$documento->id]) ? $filas_por_documento[$documento->id] : [];

            if ($consumidos > 0 && count($filas) + count($propias) > $limit) {
                break;
            }

            foreach ($propias as $fila) {
                $filas[] = $fila;
            }

            $consumidos++;
            $ultimo = (int) $documento->id;
        }

        $hay_mas = $consumidos < count($documentos) || count($documentos) > $limit;

        return ['rows' => $filas, 'next' => $hay_mas ? $ultimo : null];
    }

    /**
     * Numero (float) de un valor de la base; null se toma como 0.
     *
     * @param mixed $valor
     * @return float
     */
    protected function number($valor)
    {
        return is_null($valor) ? 0.0 : (float) $valor;
    }
}
