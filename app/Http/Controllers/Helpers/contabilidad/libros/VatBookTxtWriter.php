<?php

namespace App\Http\Controllers\Helpers\contabilidad\libros;

/**
 * Escritor de los archivos TXT del Libro IVA Digital de ARCA (mision contabilidad-libros-cierre, b2). Puro:
 * recibe renglones ya armados (los de los libros de ventas y de compras) y devuelve texto, sin tocar la base.
 *
 * Diseño de registro oficial (RG 4597): ventas comprobantes 266 caracteres, ventas alicuotas 62, compras
 * comprobantes 325 y compras alicuotas 84. Los importes van en 15 posiciones (13 enteros y 2 decimales
 * implicitos), siempre positivos y sin separador; el tipo de cambio es `0001000000` con moneda `PES` (todos los
 * importes se informan en pesos); las fechas son AAAAMMDD; los textos van en ASCII, rellenos con espacios a la
 * derecha y truncados; y cada registro termina en CRLF (tambien el ultimo).
 */
class VatBookTxtWriter
{
    /** Fin de registro del archivo. */
    const EOL = "\r\n";

    /** Cantidad maxima de alicuotas distintas por comprobante que admite el diseño. */
    const MAX_RATES = 9;

    /**
     * Letras con tilde y simbolos comunes pasados a ASCII (ARCA no admite caracteres fuera de ASCII).
     *
     * @var array
     */
    const TRANSLITERATION = [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Å' => 'A',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e', 'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o', 'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O', 'Õ' => 'O',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
        'ñ' => 'n', 'Ñ' => 'N', 'ç' => 'c', 'Ç' => 'C', 'ß' => 'ss', 'º' => 'o', 'ª' => 'a', '°' => 'o',
        '–' => '-', '—' => '-', '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '€' => 'E',
    ];

    /**
     * Importe en pesos con dos decimales implicitos y 15 posiciones: 1234,5 -> 000000000123450. Siempre
     * positivo (la nota de credito la marca su tipo de comprobante) y redondeado al centavo.
     *
     * @param float|int|string|null $value
     * @return string  15 digitos.
     */
    public static function amount($value)
    {
        return str_pad((string) (int) round(abs((float) $value) * 100), 15, '0', STR_PAD_LEFT);
    }

    /**
     * Numero entero con ceros a la izquierda.
     *
     * @param int|string|null $value
     * @param int $width
     * @return string
     */
    public static function number($value, $width)
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        return str_pad(substr($digits, -$width), $width, '0', STR_PAD_LEFT);
    }

    /**
     * Texto ASCII de ancho fijo: sin tildes (la enie es una n), sin caracteres de control, truncado al ancho y
     * relleno con espacios a la derecha. El truncado cuenta caracteres, no bytes.
     *
     * @param string|null $value
     * @param int $width
     * @return string
     */
    public static function text($value, $width)
    {
        $ascii = strtr((string) $value, self::TRANSLITERATION);

        // Lo que no sea ASCII imprimible y no se pudo pasar a ASCII se cambia por un espacio.
        $ascii = preg_replace('/[^\x20-\x7E]+/u', ' ', $ascii);
        $ascii = preg_replace('/[^\x20-\x7E]+/', ' ', (string) $ascii);

        return str_pad(substr((string) $ascii, 0, $width), $width, ' ');
    }

    /**
     * Cantidad de alicuotas de un comprobante en un digito.
     *
     * @param int $count
     * @return string
     *
     * @throws \DomainException  Si son mas de 9: el diseño de registro no lo admite.
     */
    public static function rates_count($count)
    {
        if ((int) $count > self::MAX_RATES) {
            throw new \DomainException('Más de 9 alícuotas');
        }

        return (string) (int) $count;
    }

    /**
     * Fecha AAAAMMDD de una fecha 'Y-m-d' (o fecha-hora).
     *
     * @param string|null $date
     * @return string
     */
    public static function date($date)
    {
        return str_replace('-', '', substr((string) $date, 0, 10));
    }

    /**
     * Codigo de alicuota de ARCA (4 digitos) de una alicuota de la tabla de ARCA.
     *
     * @param int|string $arca_id  Id de la alicuota (3 = 0%, 4 = 10,5%, 5 = 21%, 6 = 27%, 8 = 5%, 9 = 2,5%).
     * @return string
     */
    public static function rate_code($arca_id)
    {
        return str_pad((string) (int) $arca_id, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Codigo de operacion del comprobante: 'X' para la exportacion; '0' si tiene alguna alicuota mayor a cero; si
     * no (sin alicuotas o solo la de 0%), 'E' cuando hay importe exento o solo la alicuota 0%, y 'N' cuando lo unico
     * que hay es importe no gravado. Criterio a validar con una importacion real en Portal IVA.
     *
     * @param array $row  Renglon del libro (alicuotas, exento, no_gravado, export).
     * @return string  Un caracter.
     */
    public static function operation_code(array $row)
    {
        if (!empty($row['export'])) {
            return 'X';
        }

        $has_zero_rate = false;

        foreach ($row['alicuotas'] as $rate) {

            if ((string) $rate['codigo'] !== '0003') {
                return '0';
            }

            $has_zero_rate = true;
        }

        if (abs((float) $row['exento']) >= 0.005) {
            return 'E';
        }

        if (abs((float) $row['no_gravado']) >= 0.005) {
            return 'N';
        }

        return $has_zero_rate ? 'E' : 'N';
    }

    /**
     * Registro de comprobante del libro de VENTAS (266 caracteres, sin el fin de linea).
     *
     * @param array $row  Renglon del libro de ventas.
     * @return string
     */
    public static function sales_voucher(array $row)
    {
        $rates = self::rates_of($row);
        $zero = self::amount(0);

        return self::date($row['fecha'])
            .self::number($row['cbte_tipo'], 3)
            .self::number($row['punto_venta'], 5)
            .self::number($row['cbte_numero'], 20)
            .self::number($row['cbte_numero'], 20)
            .self::number($row['doc_tipo'], 2)
            .self::number($row['doc_numero'], 20)
            .self::text($row['denominacion'], 30)
            .self::amount($row['total'])
            .self::amount($row['no_gravado'])
            .$zero
            .self::amount($row['exento'])
            .$zero.$zero.$zero.$zero
            .'PES'.'0001000000'
            .self::rates_count(count($rates))
            .self::operation_code($row)
            .self::amount(isset($row['otros_tributos']) ? $row['otros_tributos'] : 0)
            .'00000000';
    }

    /**
     * Registros de alicuota del libro de VENTAS (62 caracteres cada uno), por codigo ascendente.
     *
     * @param array $row
     * @return array  Lista de registros.
     */
    public static function sales_rates(array $row)
    {
        $records = [];

        foreach (self::rates_of($row) as $rate) {
            $records[] = self::number($row['cbte_tipo'], 3)
                .self::number($row['punto_venta'], 5)
                .self::number($row['cbte_numero'], 20)
                .self::amount($rate['neto'])
                .self::number($rate['codigo'], 4)
                .self::amount($rate['iva']);
        }

        return $records;
    }

    /**
     * Registro de comprobante del libro de COMPRAS (325 caracteres, sin el fin de linea).
     *
     * @param array $row  Renglon del libro de compras.
     * @return string
     */
    public static function purchases_voucher(array $row)
    {
        $rates = self::rates_of($row);
        $zero = self::amount(0);

        return self::date($row['fecha'])
            .self::number($row['cbte_tipo'], 3)
            .self::number($row['punto_venta'], 5)
            .self::number($row['cbte_numero'], 20)
            .str_repeat('0', 16)
            .self::number($row['doc_tipo'], 2)
            .self::number($row['doc_numero'], 20)
            .self::text($row['denominacion'], 30)
            .self::amount($row['total'])
            .self::amount($row['no_gravado'])
            .self::amount($row['exento'])
            .self::amount($row['percepcion_iva'])
            .$zero
            .self::amount($row['percepcion_iibb'])
            .$zero.$zero
            .'PES'.'0001000000'
            .self::rates_count(count($rates))
            .self::operation_code($row)
            .self::amount($row['credito_fiscal'])
            .self::amount($row['otros_tributos'])
            .str_repeat('0', 11)
            .self::text('', 30)
            .$zero;
    }

    /**
     * Registros de alicuota del libro de COMPRAS (84 caracteres cada uno), por codigo ascendente.
     *
     * @param array $row
     * @return array  Lista de registros.
     */
    public static function purchases_rates(array $row)
    {
        $records = [];

        foreach (self::rates_of($row) as $rate) {
            $records[] = self::number($row['cbte_tipo'], 3)
                .self::number($row['punto_venta'], 5)
                .self::number($row['cbte_numero'], 20)
                .self::number($row['doc_tipo'], 2)
                .self::number($row['doc_numero'], 20)
                .self::amount($rate['neto'])
                .self::number($rate['codigo'], 4)
                .self::amount($rate['iva']);
        }

        return $records;
    }

    /**
     * Une los registros en el cuerpo del archivo: cada uno termina en CRLF. Sin registros, el cuerpo es vacio.
     *
     * @param array $records
     * @return string
     */
    public static function join_records(array $records)
    {
        $body = '';

        foreach ($records as $record) {
            $body .= $record.self::EOL;
        }

        return $body;
    }

    /**
     * Nombre del archivo que se baja: LIBRO_IVA_DIGITAL_{VENTAS|COMPRAS}_{CBTE|ALICUOTAS}_AAAAMM.txt.
     *
     * @param string $book  'ventas' | 'compras'
     * @param string $file  'comprobantes' | 'alicuotas'
     * @param string $month  'AAAA-MM'
     * @return string
     */
    public static function file_name($book, $file, $month)
    {
        return 'LIBRO_IVA_DIGITAL_'.($book === 'compras' ? 'COMPRAS' : 'VENTAS').'_'.($file === 'alicuotas' ? 'ALICUOTAS' : 'CBTE').'_'.str_replace('-', '', substr((string) $month, 0, 7)).'.txt';
    }

    /**
     * Alicuotas que se informan de un renglon, ordenadas por codigo ascendente.
     *
     * @param array $row
     * @return array
     */
    protected static function rates_of(array $row)
    {
        $rates = $row['alicuotas'];

        usort($rates, function ($a, $b) {
            return strcmp((string) $a['codigo'], (string) $b['codigo']);
        });

        return $rates;
    }
}
