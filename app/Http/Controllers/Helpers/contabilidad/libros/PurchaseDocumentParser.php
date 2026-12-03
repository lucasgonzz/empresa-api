<?php

namespace App\Http\Controllers\Helpers\contabilidad\libros;

/**
 * Lee el numero de comprobante que el usuario escribe a mano en una factura de compra (mision
 * contabilidad-libros-cierre, b2). Texto libre como "A 0003-00001234", "FA-A 00003-00001234" o
 * "0002-00000077": de ahi salen la letra, el punto de venta y el numero que el Libro IVA Digital necesita.
 * Pura, sin base de datos.
 */
class PurchaseDocumentParser
{
    /**
     * Interpreta el texto de un comprobante.
     *
     * @param string|null $code  Texto escrito por el usuario.
     * @return array|null  ['letter' => 'A'|'B'|'C'|'M'|null, 'point_of_sale' => int, 'number' => int], o null si el
     *                     texto no trae punto de venta y numero ("0003-00001234").
     */
    public static function parse($code)
    {
        $text = trim((string) $code);

        // Punto de venta y numero: dos grupos de digitos separados por guion (con espacios opcionales).
        if ($text === '' || !preg_match('/(\d{1,5})\s*-\s*(\d{1,8})/', $text, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $point_of_sale = (int) $match[1][0];
        $number = (int) $match[2][0];

        // La letra se busca en lo que viene ANTES del numero. Va suelta ("A", "FA-A") o pegada a la F de factura
        // ("FA", "FB"); la ultima que aparece manda ("FA-A" es una A). El lookbehind y el lookahead evitan leer
        // las letras de palabras como "Factura".
        $before = substr($text, 0, $match[0][1]);
        $letter = null;

        if (preg_match_all('/(?<![A-Za-z])F?([ABCM])(?![A-Za-z])/i', $before, $letters) && count($letters[1]) > 0) {
            $letter = strtoupper(end($letters[1]));
        }

        return ['letter' => $letter, 'point_of_sale' => $point_of_sale, 'number' => $number];
    }
}
