<?php

namespace App\Http\Controllers\Helpers\data_api;

use App\Http\Controllers\Helpers\data_api\datasets\BaseDataset;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Arma las respuestas de la API de datos: lee y valida los parametros, normaliza los tipos de las columnas y
 * escribe el JSON y el CSV (RFC 4180, con proteccion contra inyeccion de formulas).
 */
class DataApiResponder
{
    /** Primeros caracteres que un programa de planillas interpreta como formula. */
    const INICIOS_DE_FORMULA = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * Lee y valida los parametros de la consulta.
     *
     * `desde` y `hasta` solo se validan (y se usan) si el dataset tiene fecha: en `stock` y `saldos` se ignoran.
     *
     * @param \Illuminate\Http\Request $request
     * @param BaseDataset $dataset
     * @return array  ['error' => mensaje] o ['params' => [...]] con formato, cursor, limite, filtros y los parametros
     *                que el usuario mando (para repetirlos en `siguiente_url`).
     */
    public static function parse_params($request, BaseDataset $dataset)
    {
        $consulta = $request->query();

        /** Parametros que el usuario mando y que se repiten en siguiente_url. */
        $mandados = [];

        $formato = isset($consulta['formato']) ? $consulta['formato'] : 'json';

        if (!is_string($formato) || !in_array($formato, ['json', 'csv'], true)) {
            return ['error' => "El formato tiene que ser 'json' o 'csv'."];
        }

        if (isset($consulta['formato'])) {
            $mandados['formato'] = $formato;
        }

        /** Region del CSV: `ar` = punto y coma, coma decimal y BOM (Excel, Power BI y Sheets con configuracion Argentina). */
        $region = null;

        if (isset($consulta['region'])) {

            if (!is_string($consulta['region']) || $consulta['region'] !== 'ar') {
                return ['error' => "La región tiene que ser 'ar'."];
            }

            $region = 'ar';
            $mandados['region'] = 'ar';
        }

        $cursor = 0;

        if (isset($consulta['despues_de'])) {

            if (!is_string($consulta['despues_de']) || preg_match('/^\d{1,18}$/', $consulta['despues_de']) !== 1) {
                return ['error' => "'despues_de' tiene que ser un número entero mayor o igual a 0."];
            }

            $cursor = (int) $consulta['despues_de'];
        }

        $maximo = $formato === 'csv' ? (int) config('api_datos.limite_csv') : (int) config('api_datos.limite_json_maximo');
        $limite = $formato === 'csv' ? (int) config('api_datos.limite_csv') : (int) config('api_datos.limite_json');

        if (isset($consulta['limite'])) {

            if (!is_string($consulta['limite']) || preg_match('/^\d{1,9}$/', $consulta['limite']) !== 1 || (int) $consulta['limite'] < 1) {
                return ['error' => "'limite' tiene que ser un número entero mayor a 0."];
            }

            $limite = min((int) $consulta['limite'], $maximo);
            $mandados['limite'] = $consulta['limite'];
        }

        $filtros = ['desde' => null, 'hasta' => null];

        if (!is_null($dataset->date_column())) {

            foreach (['desde', 'hasta'] as $nombre) {

                if (!isset($consulta[$nombre])) {
                    continue;
                }

                if (!is_string($consulta[$nombre]) || !self::is_valid_date($consulta[$nombre])) {
                    return ['error' => "La fecha '" . $nombre . "' tiene que tener el formato AAAA-MM-DD"];
                }

                $filtros[$nombre] = $consulta[$nombre];
                $mandados[$nombre] = $consulta[$nombre];
            }

            if (!is_null($filtros['desde']) && !is_null($filtros['hasta']) && $filtros['desde'] > $filtros['hasta']) {
                return ['error' => "'desde' no puede ser posterior a 'hasta'"];
            }
        }

        return ['params' => [
            'formato'   => $formato,
            'cursor'    => $cursor,
            'con_cursor' => isset($consulta['despues_de']),
            'region'    => $region,
            'limite'    => $limite,
            'filtros'   => $filtros,
            'mandados'  => $mandados,
        ]];
    }

    /**
     * ¿Es una fecha AAAA-MM-DD que existe en el calendario?
     *
     * @param string $texto
     * @return bool
     */
    public static function is_valid_date($texto)
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texto, $partes) !== 1) {
            return false;
        }

        return checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1]);
    }

    /**
     * Lleva cada valor de la fila al tipo de su columna (numeros como numero, nunca como texto).
     *
     * @param array $columnas  Definicion de columnas del dataset.
     * @param array $fila  Fila con las claves del contrato.
     * @return array  Fila en el orden de las columnas.
     */
    public static function normalize_row(array $columnas, array $fila)
    {
        $normalizada = [];

        foreach ($columnas as $columna) {
            $valor = array_key_exists($columna['nombre'], $fila) ? $fila[$columna['nombre']] : null;

            if (is_null($valor)) {
                $normalizada[$columna['nombre']] = null;

                continue;
            }

            switch ($columna['tipo']) {
                case 'entero':
                    $normalizada[$columna['nombre']] = (int) $valor;
                    break;
                case 'importe':
                    $normalizada[$columna['nombre']] = round((float) $valor, 2);
                    break;
                case 'cantidad':
                    $normalizada[$columna['nombre']] = round((float) $valor, 4);
                    break;
                case 'booleano':
                    $normalizada[$columna['nombre']] = $valor ? 1 : 0;
                    break;
                default:
                    $normalizada[$columna['nombre']] = (string) $valor;
            }
        }

        return $normalizada;
    }

    /**
     * El cuerpo JSON de una pagina.
     *
     * @param BaseDataset $dataset
     * @param array $filas  Filas ya normalizadas.
     * @param int|null $siguiente  Cursor de la pagina que sigue, o null en la ultima.
     * @param array $params  Parametros leidos (parse_params).
     * @return array
     */
    public static function json_payload(BaseDataset $dataset, array $filas, $siguiente, array $params)
    {
        return [
            'dataset'       => $dataset->slug(),
            'version'       => 1,
            'filtro_fecha'  => $dataset->date_column(),
            'columnas'      => array_map(function ($columna) {
                return ['nombre' => $columna['nombre'], 'tipo' => $columna['tipo']];
            }, $dataset->columns()),
            'filas'         => $filas,
            'cantidad'      => count($filas),
            'siguiente'     => $siguiente,
            'siguiente_url' => is_null($siguiente) ? null : self::next_url($dataset->slug(), $params['mandados'], $siguiente),
        ];
    }

    /**
     * Arma la URL de la pagina siguiente. Repite desde, hasta, limite y formato pero NUNCA la clave: la que se
     * mando por `?clave=` no puede quedar en los links que el cliente guarda.
     *
     * @param string $slug
     * @param array $mandados
     * @param int $cursor
     * @return string
     */
    public static function next_url($slug, array $mandados, $cursor)
    {
        $consulta = $mandados;
        $consulta['despues_de'] = $cursor;

        return url('api/datos/v1/' . $slug) . '?' . http_build_query($consulta);
    }

    /**
     * Una celda de CSV: los textos que empiezan con `=`, `+`, `-`, `@`, tab o CR se neutralizan con una comilla
     * simple adelante (OWASP, CSV injection); los numeros no se tocan.
     *
     * @param array $columna
     * @param mixed $valor  Valor ya normalizado.
     * @param string|null $region  `ar` = coma decimal y sin separador de miles; null = punto decimal.
     * @return string
     */
    public static function csv_cell(array $columna, $valor, $region = null)
    {
        $decimal = $region === 'ar' ? ',' : '.';

        if (is_null($valor)) {
            return '';
        }

        switch ($columna['tipo']) {
            case 'entero':
            case 'booleano':
                return (string) (int) $valor;
            case 'importe':
                return number_format((float) $valor, 2, $decimal, '');
            case 'cantidad':
                return number_format((float) $valor, 4, $decimal, '');
        }

        $texto = (string) $valor;

        if ($texto !== '' && in_array($texto[0], self::INICIOS_DE_FORMULA, true)) {
            return "'" . $texto;
        }

        return $texto;
    }

    /**
     * Escribe una fila en el CSV (RFC 4180: comillas dobles, sin caracter de escape propio). El separador es la coma,
     * o el punto y coma con la region `ar` (con la coma decimal, la coma no puede separar columnas).
     *
     * @param resource $recurso
     * @param array $celdas
     * @param string|null $region
     * @return void
     */
    public static function csv_write($recurso, array $celdas, $region = null)
    {
        fputcsv($recurso, $celdas, $region === 'ar' ? ';' : ',', '"', '');
    }

    /**
     * Respuesta CSV: sale por streaming de un archivo temporal (en memoria hasta 2 MB y despues en disco) para
     * poder mandar el cursor siguiente en un header (los headers salen antes del cuerpo).
     *
     * @param string $slug
     * @param resource $temporal  Recurso con el CSV completo, ya escrito.
     * @param int|null $siguiente
     * @return StreamedResponse
     */
    public static function csv_response($slug, $temporal, $siguiente)
    {
        rewind($temporal);

        $respuesta = new StreamedResponse(function () use ($temporal) {
            while (!feof($temporal)) {
                echo fread($temporal, 65536);
            }

            fclose($temporal);
        }, 200, [
            'Content-Type'           => 'text/csv; charset=UTF-8',
            'Content-Disposition'    => 'inline; filename="' . $slug . '.csv"',
            'Cache-Control'          => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        if (!is_null($siguiente)) {
            $respuesta->headers->set('X-Datos-Siguiente', (string) $siguiente);
        }

        return $respuesta;
    }
}
