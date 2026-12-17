<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * El control de la MEDIDA dicha contra el artículo elegido (misión asistente-diario-20261217, ronda 2, B1 y B5).
 *
 * 🔴 EL DEFECTO. La búsqueda por frase compara por subcadena y saltea `es_seguro()`: «barniz marino 4» tomaba «BARNIZ MARINO 40L», «thinner 1» tomaba «THINNER 1/2L»
 * y «correa dentada 10», «CORREA DENTADA 1050». Un número dicho tiene que figurar como número o medida ENTERA en el nombre (o el código) del artículo elegido: si no,
 * el renglón es dudoso y se pregunta. Lo usan los dos helpers nuevos (pedido a un proveedor y equivalencias), que no tocan el código de ventas.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class MedidaDichaIaHelper
{
    /**
     * Los números dichos que NO figuran como número o medida entera en el nombre ni en los códigos del artículo.
     *
     * Un número dicho («4», «2,5», «40l») figura si algún token del nombre o del código es ese mismo número, o ese número seguido de su unidad («4l», «40mm»). Una
     * fracción del nombre («1/2») es un solo token: el «1» de «thinner 1» no está en ella. Los tokens que no empiezan con un dígito no se controlan.
     *
     * @param  string  $dicho  Lo que dijo la persona.
     * @param  array<int,string>  $del_articulo  Nombre y códigos del artículo elegido.
     * @return array<int,string>  Los números dichos que no figuran (vacío si todo figura).
     */
    public static function numeros_que_no_figuran($dicho, array $del_articulo)
    {
        $numeros = array_values(array_filter(self::tokens($dicho), function ($token) {
            return preg_match('/^\d/', $token) === 1;
        }));

        if (!count($numeros)) {

            return [];
        }

        $del_nombre = [];

        foreach ($del_articulo as $texto) {

            $del_nombre = array_merge($del_nombre, self::tokens($texto));
        }

        $faltan = [];

        foreach ($numeros as $numero) {

            $figura = false;

            foreach ($del_nombre as $token) {

                if (preg_match('/^' . preg_quote($numero, '/') . '[a-z]*$/', $token) === 1) {

                    $figura = true;
                    break;
                }
            }

            if (!$figura) {

                $faltan[] = $numero;
            }
        }

        return $faltan;
    }

    /**
     * Tokens de un texto, sin tildes y en minúsculas; una fracción («1/2») y un decimal («2,5») son un solo token.
     *
     * @param  string  $texto
     * @return array<int,string>
     */
    protected static function tokens($texto)
    {
        $texto = mb_strtolower((string) $texto, 'UTF-8');
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $texto = (string) preg_replace('/(\d+)\s*\/\s*(\d+)/', ' f$1f$2 ', $texto);
        $texto = (string) preg_replace('/(\d+)[.,](\d+)/', '$1d$2', $texto);

        $partes = preg_split('/[^a-z0-9]+/', $texto, -1, PREG_SPLIT_NO_EMPTY);

        return $partes === false ? [] : $partes;
    }
}
