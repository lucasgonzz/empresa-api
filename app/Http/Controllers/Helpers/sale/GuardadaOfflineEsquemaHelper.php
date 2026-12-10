<?php

namespace App\Http\Controllers\Helpers\sale;

use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Marca de venta "guardada offline" y guarda de esquema de sus columnas (misión
 * ventas-offline-ante-errores, 10/12/2026).
 *
 * Las columnas `sales.guardada_offline` y `sales.sincronizada_offline_at` (migración
 * `2026_12_17_100000`) se llenan SÓLO cuando la venta se crea por una subida desde el equipo
 * (`VentaOfflineHelper::es_subida_de_venta_offline`). Con eso el listado de Ventas muestra el
 * distintivo "Offline".
 *
 * 🔴 Mismo motivo que `OfflineUuidEsquemaHelper`: el deploy sube los archivos ANTES de migrar y
 * `Sale` declara `$guarded = []`. Si las columnas no están, las claves se OMITEN del payload y la
 * venta se guarda como hasta hoy (el default de la base hace el resto una vez migrada). Nunca una
 * excepción.
 *
 * Memoizada: una consulta por proceso.
 */
class GuardadaOfflineEsquemaHelper {

    /** La tabla que tiene (o va a tener) las columnas. */
    const TABLA = 'sales';

    /**
     * Resultado memoizado de "¿están las DOS columnas?". `null` = todavía no se preguntó.
     *
     * @var bool|null
     */
    private static $existe = null;

    /**
     * ¿La tabla `sales` de este cliente ya tiene las dos columnas?
     *
     * @return bool
     */
    static function hay_columnas() {

        if (is_null(Self::$existe)) {
            Self::$existe = Schema::hasColumn(Self::TABLA, 'guardada_offline')
                            && Schema::hasColumn(Self::TABLA, 'sincronizada_offline_at');
        }

        return Self::$existe;
    }

    /**
     * Borra la memoización (tests que esconden y devuelven las columnas, y para que el memo de un
     * test no se le filtre a los siguientes).
     *
     * @return void
     */
    static function olvidar() {
        Self::$existe = null;
    }

    /**
     * Agrega la marca al payload de `Sale::create()` si hay columnas Y el request es una subida
     * de venta offline (uuid válido + `venta_offline` verdadero). En cualquier otro caso devuelve
     * el payload tal cual, sin esas claves.
     *
     * @param  array                     $payload  El array que va a `Sale::create()`.
     * @param  \Illuminate\Http\Request  $request  El request del alta.
     * @return array
     */
    static function agregar_al_payload($payload, $request) {

        if (Self::hay_columnas() && VentaOfflineHelper::es_subida_de_venta_offline($request)) {
            $payload['guardada_offline'] = 1;
            $payload['sincronizada_offline_at'] = Carbon::now();
        }

        return $payload;
    }
}
