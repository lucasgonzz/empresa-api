<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\DataApiKeyHelper;
use App\Http\Controllers\Helpers\data_api\DataApiDatasetCatalog;
use App\Http\Controllers\Helpers\data_api\DataApiResponder;
use Illuminate\Http\Request;

/**
 * Endpoint de datos para tableros externos (mision api-datos-tableros, f2): `GET api/datos/v1/{dataset}`.
 *
 * Solo lectura. La autenticacion, el limite de tasa, la extension y los bloqueos los resuelve el middleware
 * `datos.api.clave`, que deja la clave y el dueño en el request. Este controlador NO lee la sesion ni `UserHelper`:
 * el dueño es el de la clave y nada mas.
 *
 * Cada request con clave valida queda en el registro de uso (dataset, formato, filas, estado, IP, duracion).
 */
class DataApiController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     * @param string $dataset  Slug del dataset.
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function show(Request $request, $dataset)
    {
        $inicio = microtime(true);

        $clave = $request->attributes->get('data_api_key');
        $dueno_id = (int) $request->attributes->get('data_api_owner_id');

        $formato = $request->query('formato') === 'csv' ? 'csv' : 'json';

        if (!DataApiDatasetCatalog::exists($dataset)) {
            return $this->rechazar($request, $clave, $dataset, $formato, $inicio, 404, 'dataset_inexistente', 'Ese conjunto de datos no existe.');
        }

        if (!in_array($dataset, (array) $clave->scopes, true)) {
            return $this->rechazar($request, $clave, $dataset, $formato, $inicio, 403, 'fuera_de_alcance', 'Esta clave no tiene acceso a ese conjunto de datos.');
        }

        $definicion = DataApiDatasetCatalog::make($dataset);

        if (!$definicion->available_for($dueno_id)) {
            return $this->rechazar($request, $clave, $dataset, $formato, $inicio, 403, 'dataset_no_disponible', 'Ese conjunto de datos no está disponible para este comercio.');
        }

        $leidos = DataApiResponder::parse_params($request, $definicion);

        if (isset($leidos['error'])) {
            return $this->rechazar($request, $clave, $dataset, $formato, $inicio, 422, 'parametro_invalido', $leidos['error']);
        }

        $params = $leidos['params'];

        $respuesta = $params['formato'] === 'csv'
            ? $this->responder_csv($definicion, $dueno_id, $params, $filas_devueltas)
            : $this->responder_json($definicion, $dueno_id, $params, $filas_devueltas);

        DataApiKeyHelper::registrar_uso($clave, $dataset, $params['formato'], $filas_devueltas, $respuesta->getStatusCode(), $request->ip(), $inicio);

        return $respuesta;
    }

    /**
     * Una pagina JSON.
     *
     * @param \App\Http\Controllers\Helpers\data_api\datasets\BaseDataset $definicion
     * @param int $dueno_id
     * @param array $params
     * @param int $filas_devueltas  (salida) Cantidad de filas de la respuesta.
     * @return \Illuminate\Http\JsonResponse
     */
    protected function responder_json($definicion, $dueno_id, array $params, &$filas_devueltas)
    {
        $pagina = $definicion->page($dueno_id, $params['filtros'], $params['cursor'], $params['limite']);

        $columnas = $definicion->columns();

        $filas = [];

        foreach ($pagina['rows'] as $fila) {
            $filas[] = DataApiResponder::normalize_row($columnas, $fila);
        }

        $filas_devueltas = count($filas);

        return response()->json(
            DataApiResponder::json_payload($definicion, $filas, $pagina['next'], $params),
            200,
            ['Cache-Control' => 'no-store, private'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
    }

    /**
     * Un CSV: recorre el dataset en bloques por cursor (nunca carga todo) y lo va escribiendo en un archivo
     * temporal que despues sale por streaming.
     *
     * @param \App\Http\Controllers\Helpers\data_api\datasets\BaseDataset $definicion
     * @param int $dueno_id
     * @param array $params
     * @param int $filas_devueltas  (salida) Cantidad de filas escritas.
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    protected function responder_csv($definicion, $dueno_id, array $params, &$filas_devueltas)
    {
        $columnas = $definicion->columns();

        $region = $params['region'];

        $temporal = fopen('php://temp/maxmemory:2097152', 'w+');

        // Excel necesita el BOM para leer bien los acentos de un UTF-8; Power Query y Sheets lo ignoran.
        if ($region === 'ar') {
            fwrite($temporal, "\xEF\xBB\xBF");
        }

        DataApiResponder::csv_write($temporal, array_map(function ($columna) {
            return $columna['nombre'];
        }, $columnas), $region);

        $restante = $params['limite'];
        $cursor = $params['cursor'];
        $siguiente = null;
        $filas_devueltas = 0;
        $bloque_maximo = max(1, (int) config('api_datos.bloque_csv'));

        while ($restante > 0) {
            $pagina = $definicion->page($dueno_id, $params['filtros'], $cursor, min($restante, $bloque_maximo));

            foreach ($pagina['rows'] as $fila) {
                $normalizada = DataApiResponder::normalize_row($columnas, $fila);

                $celdas = [];

                foreach ($columnas as $columna) {
                    $celdas[] = DataApiResponder::csv_cell($columna, $normalizada[$columna['nombre']], $region);
                }

                DataApiResponder::csv_write($temporal, $celdas, $region);
            }

            $filas_devueltas += count($pagina['rows']);
            $restante -= count($pagina['rows']);

            if (is_null($pagina['next'])) {
                $siguiente = null;
                break;
            }

            $cursor = $pagina['next'];
            $siguiente = $cursor;

            if (!count($pagina['rows'])) {
                break;
            }
        }

        /*
         * Un CSV sin `despues_de` y sin un `limite` propio que llega al tope y todavia tiene filas NO se corta en
         * silencio (se perderian las mas nuevas): es un error que dice como acotarlo. Con `despues_de` (paginacion
         * programatica) o con un `limite` menor, sigue con el cursor en `X-Datos-Siguiente`.
         */
        $tope = (int) config('api_datos.limite_csv');

        if (!is_null($siguiente) && !$params['con_cursor'] && $params['limite'] >= $tope) {
            fclose($temporal);

            $filas_devueltas = 0;

            return response()->json([
                'code'    => 'demasiadas_filas',
                'message' => 'Son más de ' . number_format($tope, 0, ',', '.') . ' filas: acotá con desde y hasta (o usá la conexión paginada)',
            ], 422, [], JSON_UNESCAPED_UNICODE);
        }

        return DataApiResponder::csv_response($definicion->slug(), $temporal, $siguiente);
    }

    /**
     * Rechazo con registro de uso.
     *
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\DataApiKey $clave
     * @param string $dataset
     * @param string $formato
     * @param float $inicio
     * @param int $estado
     * @param string $codigo
     * @param string $mensaje
     * @return \Illuminate\Http\JsonResponse
     */
    protected function rechazar(Request $request, $clave, $dataset, $formato, $inicio, $estado, $codigo, $mensaje)
    {
        DataApiKeyHelper::registrar_uso($clave, $dataset, $formato, 0, $estado, $request->ip(), $inicio);

        return response()->json(['code' => $codigo, 'message' => $mensaje], $estado, [], JSON_UNESCAPED_UNICODE);
    }
}
