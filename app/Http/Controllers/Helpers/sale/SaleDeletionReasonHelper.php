<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\UserHelper;
use App\Models\SaleDeletionReason;
use App\Models\SaleDeletionRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Motivos de eliminación de ventas y su historial (misión ventas-eliminadas-y-devoluciones).
 *
 * Reúne la lógica de negocio que usan el ABM de motivos, el borrado de una venta y su restauración:
 *
 *  - sembrar los tres motivos por defecto de un negocio (idempotente);
 *  - crear un motivo nuevo sin duplicar;
 *  - leer y validar el motivo que manda la pantalla al eliminar una venta;
 *  - dejar registrada cada baja (columnas de la venta + fila en `sale_deletion_records`) y cada restauración.
 *
 * 🔴 `registrar_baja()` se llama DENTRO de la transacción y del candado de la venta
 * (`DeleteSaleHelper::ejecutar_baja`): si la baja no se concreta, no queda motivo ni historial de una venta
 * que sigue viva. Y escribe con el query builder (sin eventos de Eloquent) para no disparar el observer de
 * contabilidad ni tocar `updated_at` de la venta.
 */
class SaleDeletionReasonHelper
{
    /** Motivos con los que arranca cada negocio. */
    const MOTIVOS_POR_DEFECTO = ['Se canceló la venta', 'Se cargó mal', 'El cliente se arrepintió'];

    /** Largo máximo del texto libre (columna `deletion_reason_text` y `motivo`). */
    const LARGO_MAXIMO_DEL_TEXTO = 255;

    /** Largo máximo del nombre de un motivo (columna `name`). */
    const LARGO_MAXIMO_DEL_NOMBRE = 120;

    /**
     * Crea los motivos por defecto de un dueño. Idempotente: busca incluso entre los borrados, así que no
     * duplica ni resucita uno que el dueño sacó de su lista.
     *
     * @param int $user_id Dueño del negocio (owner_id null).
     * @return void
     */
    public static function sembrar_motivos_por_defecto($user_id)
    {
        foreach (self::MOTIVOS_POR_DEFECTO as $nombre) {
            SaleDeletionReason::withTrashed()->firstOrCreate([
                'user_id' => $user_id,
                'name'    => $nombre,
            ]);
        }
    }

    /**
     * Crea un motivo nuevo, o devuelve el que ya existe con ese nombre (sin importar mayúsculas ni espacios
     * de los costados): el doble clic o el modal y el ABM a la vez no duplican.
     *
     * @param int $user_id Dueño del negocio.
     * @param string|null $nombre Nombre pedido.
     * @return array [\App\Models\SaleDeletionReason $motivo, bool $creado]
     * @throws \DomainException Si el nombre queda vacío.
     */
    public static function crear_motivo($user_id, $nombre)
    {
        $nombre = trim((string) $nombre);

        if ($nombre === '') {
            throw new \DomainException('Escribí el nombre del motivo.');
        }

        $nombre = mb_substr($nombre, 0, self::LARGO_MAXIMO_DEL_NOMBRE);

        // Comparación sin mayúsculas contra los motivos vivos del negocio (son pocos).
        $buscado = mb_strtolower($nombre);

        foreach (SaleDeletionReason::where('user_id', $user_id)->orderBy('id')->get() as $existente) {
            if (mb_strtolower(trim($existente->name)) === $buscado) {
                return [$existente, false];
            }
        }

        $motivo = SaleDeletionReason::create(['user_id' => $user_id, 'name' => $nombre]);

        return [$motivo, true];
    }

    /**
     * Lee del request el motivo con el que la pantalla elimina la venta.
     *
     * El id vale sólo si es un motivo vivo del negocio; el texto se recorta y un texto vacío es null.
     *
     * @param \Illuminate\Http\Request $request Con `sale_deletion_reason_id` y/o `deletion_reason_text` (opcionales).
     * @param int $user_id Dueño del negocio.
     * @return array ['sale_deletion_reason_id' => int|null, 'deletion_reason_text' => string|null, 'motivo_invalido' => bool]
     */
    public static function motivo_desde_request(Request $request, $user_id)
    {
        $motivo_id = null;
        $motivo_invalido = false;

        $enviado = $request->input('sale_deletion_reason_id');

        if (!is_null($enviado) && $enviado !== '') {
            $motivo = SaleDeletionReason::where('user_id', $user_id)->where('id', (int) $enviado)->first();

            if (is_null($motivo)) {
                // Mandó un motivo que no existe, es de otro negocio o fue borrado.
                $motivo_invalido = true;
            } else {
                $motivo_id = $motivo->id;
            }
        }

        $texto = trim((string) $request->input('deletion_reason_text'));
        $texto = $texto === '' ? null : mb_substr($texto, 0, self::LARGO_MAXIMO_DEL_TEXTO);

        return [
            'sale_deletion_reason_id' => $motivo_id,
            'deletion_reason_text'    => $texto,
            'motivo_invalido'         => $motivo_invalido,
        ];
    }

    /**
     * Mensaje de error si la pantalla exige motivo y no vino uno válido; null si se puede seguir.
     *
     * Sólo exige con `exigir_motivo=1` (lo manda el modal de Ventas). Las bajas que no pasan por la
     * pantalla (asistente, presupuestos, pedidos cancelados, semillas) no mandan el flag y se registran sin
     * motivo.
     *
     * @param \Illuminate\Http\Request $request
     * @param array $motivo Resultado de motivo_desde_request().
     * @return string|null
     */
    public static function motivo_faltante(Request $request, array $motivo)
    {
        if (!$request->boolean('exigir_motivo')) {
            return null;
        }

        if ($motivo['motivo_invalido']) {
            return 'El motivo elegido ya no existe. Elegí otro o escribí el motivo.';
        }

        if (is_null($motivo['sale_deletion_reason_id']) && is_null($motivo['deletion_reason_text'])) {
            return 'Elegí un motivo o escribí por qué eliminás la venta.';
        }

        return null;
    }

    /**
     * Texto con el que se muestra el motivo: el nombre del motivo elegido, el texto libre, o los dos juntos.
     *
     * @param string|null $nombre Nombre del motivo de la lista.
     * @param string|null $texto Texto libre.
     * @return string|null Null si no hubo ni uno ni otro.
     */
    public static function texto_del_motivo($nombre, $texto)
    {
        $nombre = is_null($nombre) ? '' : trim($nombre);
        $texto = is_null($texto) ? '' : trim($texto);

        if ($nombre !== '' && $texto !== '') {
            return mb_substr($nombre.' — '.$texto, 0, self::LARGO_MAXIMO_DEL_TEXTO);
        }

        if ($nombre !== '') {
            return $nombre;
        }

        return $texto !== '' ? $texto : null;
    }

    /**
     * Deja registrada la baja de la venta: columnas de motivo y autor en `sales` y una fila de historial.
     *
     * Va inmediatamente antes del `delete()` de la venta, adentro de la transacción de la baja. Sin motivo
     * igual registra quién y cuándo.
     *
     * @param \App\Models\Sale $sale Venta que se está dando de baja.
     * @param array|null $motivo Resultado de motivo_desde_request(), o null si la baja no trae motivo.
     * @return void
     */
    public static function registrar_baja($sale, $motivo = null)
    {
        $motivo_id = is_null($motivo) ? null : $motivo['sale_deletion_reason_id'];
        $texto_libre = is_null($motivo) ? null : $motivo['deletion_reason_text'];

        $nombre_del_motivo = null;

        if (!is_null($motivo_id)) {
            $razon = SaleDeletionReason::withTrashed()->find($motivo_id);
            $nombre_del_motivo = is_null($razon) ? null : $razon->name;
        }

        // Quién la hizo: el usuario logueado (puede ser un empleado), no el dueño.
        $autor = UserHelper::user(false);
        $autor_id = is_null($autor) ? null : $autor->id;
        $autor_nombre = is_null($autor) ? null : mb_substr((string) $autor->name, 0, 120);

        $columnas = [
            'sale_deletion_reason_id' => $motivo_id,
            'deletion_reason_text'    => $texto_libre,
            'deleted_by_user_id'      => $autor_id,
        ];

        // Query builder: sin eventos (no dispara contabilidad) y sin tocar updated_at.
        DB::table('sales')->where('id', $sale->id)->update($columnas);

        // La copia en memoria queda igual que la base y sin cambios pendientes de guardar.
        foreach ($columnas as $columna => $valor) {
            $sale->setAttribute($columna, $valor);
            $sale->syncOriginalAttribute($columna);
        }

        SaleDeletionRecord::create([
            'user_id'                 => $sale->user_id,
            'sale_id'                 => $sale->id,
            'sale_deletion_reason_id' => $motivo_id,
            'motivo'                  => self::texto_del_motivo($nombre_del_motivo, $texto_libre),
            'deleted_by_user_id'      => $autor_id,
            'deleted_by_name'         => $autor_nombre,
            'deleted_at'              => now(),
        ]);
    }

    /**
     * Marca como restaurada la última baja de la venta y le limpia las columnas de motivo. El motivo queda
     * en el historial.
     *
     * @param \App\Models\Sale $sale Venta que se restauró.
     * @return void
     */
    public static function registrar_restauracion($sale)
    {
        $autor = UserHelper::user(false);

        $baja = SaleDeletionRecord::where('sale_id', $sale->id)
            ->whereNull('restored_at')
            ->orderBy('id', 'DESC')
            ->first();

        if (!is_null($baja)) {
            $baja->restored_at = now();
            $baja->restored_by_user_id = is_null($autor) ? null : $autor->id;
            $baja->restored_by_name = is_null($autor) ? null : mb_substr((string) $autor->name, 0, 120);
            $baja->save();
        }

        $limpias = [
            'sale_deletion_reason_id' => null,
            'deletion_reason_text'    => null,
            'deleted_by_user_id'      => null,
        ];

        DB::table('sales')->where('id', $sale->id)->update($limpias);

        foreach ($limpias as $columna => $valor) {
            $sale->setAttribute($columna, $valor);
            $sale->syncOriginalAttribute($columna);
        }
    }
}
