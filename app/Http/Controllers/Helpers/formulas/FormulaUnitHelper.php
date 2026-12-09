<?php

namespace App\Http\Controllers\Helpers\formulas;

use InvalidArgumentException;

/**
 * Conversion de unidades de las formulas (mision formulas-produccion-lotes, a2a).
 *
 * El usuario escribe la cantidad de cada insumo en una unidad de la lista fija `UNITS` (gramos,
 * mililitros...), aunque el insumo se compre y se lleve en stock en otra (kilos, litros, bolsas).
 * Este helper pasa esa cantidad a unidades de stock del insumo. Es calculo puro: no usa la base,
 * recibe la fila de `unidad_medidas` del insumo (con `name`, `magnitude` y `base_factor`) y su
 * `articles.medida`.
 */
class FormulaUnitHelper
{
    /** Clave de la unidad "igual que el insumo": la cantidad ya esta en la unidad de stock. */
    const SAME = 'same';

    /**
     * Unidades que se pueden elegir en una formula: clave => [magnitud, factor a la unidad base
     * (g, ml o cm)]. `same` no tiene magnitud ni factor.
     */
    const UNITS = [
        'mg'   => ['mass', 0.001],
        'g'    => ['mass', 1],
        'kg'   => ['mass', 1000],
        'ml'   => ['volume', 1],
        'cc'   => ['volume', 1],
        'l'    => ['volume', 1000],
        'cm'   => ['length', 1],
        'm'    => ['length', 100],
        self::SAME => [null, null],
    ];

    /**
     * Si la clave es una unidad valida de formula.
     *
     * @param string|null $unidad_formula
     * @return bool
     */
    public static function es_unidad_valida($unidad_formula)
    {
        return !is_null($unidad_formula) && isset(self::UNITS[$unidad_formula]);
    }

    /**
     * Convierte una cantidad escrita en la unidad de la formula a unidades de stock del insumo.
     *
     * Contenido de una unidad de stock = (medida > 0 ? medida : 1) x base_factor de la unidad del
     * insumo. Ej.: Litro sin medida = 1000 ml; Kilo con medida 25 (bolsa de 25 kg) = 25.000 g.
     *
     * @param float $cantidad  Cantidad en la unidad de la formula.
     * @param string $unidad_formula  Clave de `UNITS` ('g', 'ml', 'same'...).
     * @param object $unidad_del_insumo  Fila de `unidad_medidas` (name, magnitude, base_factor).
     * @param float|null $medida  `articles.medida` (contenido por unidad de stock; null = 1).
     * @param string|null $nombre_del_insumo  Para el texto del error (opcional).
     * @return float  Cantidad en unidades de stock del insumo.
     * @throws \InvalidArgumentException  Si la unidad no existe o no se puede convertir.
     */
    public static function to_stock_units($cantidad, $unidad_formula, $unidad_del_insumo, $medida, $nombre_del_insumo = null)
    {
        if (!self::es_unidad_valida($unidad_formula)) {
            throw new InvalidArgumentException('La unidad de la fórmula ('.$unidad_formula.') no es válida.');
        }

        // "Igual que el insumo": la cantidad ya viene en unidad de stock.
        if ($unidad_formula === self::SAME) {
            return (float) $cantidad;
        }

        // Magnitud y factor de la unidad elegida en la formula.
        list($magnitud_formula, $factor_formula) = self::UNITS[$unidad_formula];

        // Texto que identifica al insumo en los mensajes.
        $insumo = is_null($nombre_del_insumo) ? 'insumo' : 'insumo '.$nombre_del_insumo;

        $nombre_de_unidad = is_null($unidad_del_insumo) || !isset($unidad_del_insumo->name) ? '' : $unidad_del_insumo->name;

        $magnitud_insumo = is_null($unidad_del_insumo) || empty($unidad_del_insumo->magnitude) ? null : $unidad_del_insumo->magnitude;

        // Un insumo sin magnitud de peso, volumen o longitud solo admite "igual que el insumo".
        if (is_null($magnitud_insumo) || $magnitud_insumo === 'unit' || is_null($unidad_del_insumo->base_factor)) {
            throw new InvalidArgumentException(
                'El '.$insumo.' tiene la unidad '.$nombre_de_unidad.', que no es de peso, volumen ni longitud: usá "igual que el insumo".'
            );
        }

        if ($magnitud_insumo !== $magnitud_formula) {
            throw new InvalidArgumentException(
                'La unidad de la fórmula ('.$unidad_formula.') no se puede convertir a la del '.$insumo.' ('.$nombre_de_unidad.').'
            );
        }

        // Cuantas unidades base trae una unidad de stock del insumo.
        $contenido = ((float) $medida > 0 ? (float) $medida : 1) * (float) $unidad_del_insumo->base_factor;

        if ($contenido <= 0) {
            throw new InvalidArgumentException('El '.$insumo.' tiene una unidad sin factor de conversión.');
        }

        return (float) $cantidad * $factor_formula / $contenido;
    }

    /**
     * Etiqueta de la unidad de stock de un insumo para los mensajes. Un insumo que se lleva por
     * bulto (`medida` distinta de 1: bolsa de 25 kg) nombra el bulto y su contenido ("u. de 25 kg"),
     * porque la cantidad esta en bultos y no en kilos.
     *
     * @param object|null $unidad_del_insumo  Fila de `unidad_medidas`.
     * @param float|null $medida  `articles.medida`.
     * @return string
     */
    public static function etiqueta_de_stock($unidad_del_insumo, $medida = null)
    {
        $base = self::etiqueta_base($unidad_del_insumo);

        if (self::es_bulto($medida)) {
            return 'u. de '.self::formatear_cantidad_corta($medida).' '.$base;
        }

        return $base;
    }

    /**
     * Si el insumo se lleva por bulto con contenido (medida mayor que 0 y distinta de 1).
     *
     * @param float|null $medida
     * @return bool
     */
    public static function es_bulto($medida)
    {
        return (float) $medida > 0 && (float) $medida != 1.0;
    }

    /**
     * Equivalencia de una cantidad de bultos en la unidad base ("4,75 kg"); null si el insumo no
     * se lleva por bulto.
     *
     * @param float $cantidad  Cantidad en unidades de stock (bultos).
     * @param object|null $unidad_del_insumo  Fila de `unidad_medidas`.
     * @param float|null $medida  `articles.medida`.
     * @return string|null
     */
    public static function equivalencia($cantidad, $unidad_del_insumo, $medida = null)
    {
        if (!self::es_bulto($medida)) {
            return null;
        }

        return self::formatear_cantidad((float) $cantidad * (float) $medida).' '.self::etiqueta_base($unidad_del_insumo);
    }

    /**
     * Etiqueta de la unidad sin tener en cuenta el contenido por bulto ("kg", "l", "g"...). Una
     * unidad sin magnitud conocida usa su nombre en minusculas.
     *
     * @param object|null $unidad_del_insumo  Fila de `unidad_medidas`.
     * @return string
     */
    public static function etiqueta_base($unidad_del_insumo)
    {
        if (is_null($unidad_del_insumo)) {
            return 'u.';
        }

        $nombre = isset($unidad_del_insumo->name) ? mb_strtolower((string) $unidad_del_insumo->name, 'UTF-8') : 'u.';

        $magnitud = isset($unidad_del_insumo->magnitude) ? $unidad_del_insumo->magnitude : null;
        $factor = isset($unidad_del_insumo->base_factor) ? (float) $unidad_del_insumo->base_factor : null;

        $etiquetas = [
            'mass'   => ['1000' => 'kg', '1' => 'g'],
            'volume' => ['1000' => 'l', '1' => 'ml'],
            'length' => ['1' => 'cm', '100' => 'm'],
        ];

        if (!is_null($magnitud) && isset($etiquetas[$magnitud]) && !is_null($factor) && isset($etiquetas[$magnitud][(string) (int) $factor]) && $factor == (int) $factor) {
            return $etiquetas[$magnitud][(string) (int) $factor];
        }

        return $nombre;
    }

    /**
     * Numero para una etiqueta: sin ceros de mas ("25", "0,5").
     *
     * @param float $numero
     * @return string
     */
    protected static function formatear_cantidad_corta($numero)
    {
        return rtrim(rtrim(number_format((float) $numero, 4, ',', ''), '0'), ',');
    }

    /**
     * Formatea una cantidad como la muestran los mensajes: coma decimal, sin separador de miles,
     * hasta 6 decimales y al menos 2 ("0,0075", "0,01", "17,40").
     *
     * @param float $numero
     * @return string
     */
    public static function formatear_cantidad($numero)
    {
        $texto = number_format((float) $numero, 6, ',', '');

        // Se quitan los ceros del final, dejando al menos dos decimales.
        $texto = rtrim($texto, '0');

        $partes = explode(',', $texto);

        $decimales = isset($partes[1]) ? $partes[1] : '';

        return $partes[0].','.str_pad($decimales, 2, '0');
    }
}
