<?php

namespace App\Http\Controllers\Helpers\Afip;

use App\Models\AfipInformation;

/**
 * Valida el punto de venta fiscal (afip_information) que se le asigna a un medio de pago.
 *
 * El catálogo de medios de pago es global (sin user_id), así que la pertenencia se controla
 * contra los puntos de venta del dueño logueado. Este helper NO elige emisor de ninguna venta:
 * sólo normaliza y valida lo que el comercio configura en el medio de pago.
 */
class PuntoFiscalDelMedioDePagoHelper
{
    /** Mensaje (exacto) que devuelve la API cuando el punto no es del negocio. */
    const MENSAJE_PUNTO_AJENO = 'El punto de venta elegido no es de este negocio.';

    /**
     * Normaliza el valor recibido para `afip_information_id` de un medio de pago.
     *
     * - null, '', 0 y '0' significan "sin punto de venta" y dan valor null.
     * - Un id de un AfipInformation del dueño da ese id como entero.
     * - Cualquier otro valor (punto de otro dueño, inexistente, texto) es inválido.
     *
     * @param  mixed  $valor     Valor crudo del request.
     * @param  int    $owner_id  Id del dueño del negocio.
     * @return array  ['valido' => bool, 'valor' => int|null, 'motivo' => string|null]
     */
    public static function normalizar($valor, $owner_id)
    {
        // Valores que significan "sin punto de venta asignado".
        if (is_null($valor) || $valor === '' || $valor === 0 || $valor === '0') {
            return ['valido' => true, 'valor' => null, 'motivo' => null];
        }

        // Sólo se aceptan enteros (o su texto numérico): lo demás no puede ser un id.
        if (!is_numeric($valor) || (float) $valor != (int) $valor) {
            return ['valido' => false, 'valor' => null, 'motivo' => self::MENSAJE_PUNTO_AJENO];
        }

        // Id ya convertido a entero.
        $punto_id = (int) $valor;

        if ($punto_id <= 0) {
            return ['valido' => false, 'valor' => null, 'motivo' => self::MENSAJE_PUNTO_AJENO];
        }

        // El punto tiene que ser del dueño.
        $es_del_negocio = AfipInformation::where('id', $punto_id)
                                            ->where('user_id', $owner_id)
                                            ->exists();

        if (!$es_del_negocio) {
            return ['valido' => false, 'valor' => null, 'motivo' => self::MENSAJE_PUNTO_AJENO];
        }

        return ['valido' => true, 'valor' => $punto_id, 'motivo' => null];
    }

    /**
     * Normaliza el valor recibido al EDITAR un medio de pago que ya tiene un punto guardado.
     *
     * Si el valor enviado es igual (comparación laxa: mismo entero, o ambos vacíos) al que el medio
     * ya tiene guardado, no es un cambio: se conserva la columna tal cual SIN validar. Esto evita
     * el 422 cuando el punto guardado fue borrado (AfipInformationController@destroy no limpia la
     * columna) y el formulario del SPA reenvía el id viejo. Si el valor cambia, se valida con
     * normalizar() (un id inexistente o ajeno sigue dando inválido; null/0/'' limpian).
     *
     * @param  mixed     $valor     Valor crudo del request.
     * @param  int|null  $guardado  Valor que el medio tiene hoy en la columna.
     * @param  int       $owner_id  Id del dueño del negocio.
     * @return array  ['valido' => bool, 'valor' => int|null, 'motivo' => string|null]
     */
    public static function normalizar_al_editar($valor, $guardado, $owner_id)
    {
        // Valor enviado y guardado llevados a entero (vacío = 0) para comparar sin importar el tipo.
        $enviado_comparable  = is_numeric($valor) ? (int) $valor : 0;
        $guardado_comparable = is_numeric($guardado) ? (int) $guardado : 0;

        // Sólo se conserva sin validar si lo enviado es numérico o vacío (no texto basura) y coincide.
        $es_vacio_o_numerico = is_null($valor) || $valor === '' || is_numeric($valor);

        if ($es_vacio_o_numerico && $enviado_comparable === $guardado_comparable && (!is_numeric($valor) || (float) $valor == (int) $valor)) {
            // Sin cambio: la columna queda como está (null si no había nada).
            return ['valido' => true, 'valor' => $guardado_comparable > 0 ? $guardado_comparable : null, 'motivo' => null];
        }

        return self::normalizar($valor, $owner_id);
    }
}
