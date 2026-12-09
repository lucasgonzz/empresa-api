<?php

namespace App\Http\Controllers\Helpers\business_units;

use App\Models\BusinessUnit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Logica de las unidades de negocio (mision unidades-de-negocio, c1): unidad inicial, alta, edicion, baja y asignacion
 * de sucursales, cajas y puntos de venta. Los errores de negocio salen como `\DomainException` (el controlador los
 * convierte en 422, o 404 si la unidad no es del dueño).
 *
 * Regla unica de pertenencia: una sucursal, caja o punto de venta pertenece a lo sumo a UNA unidad (la columna
 * `business_unit_id`); lo que no esta en ninguna aparece como "sin unidad".
 */
class BusinessUnitHelper
{
    /** Tabla => clave de la lista de ids en el cuerpo y en las respuestas. */
    const RECURSOS = [
        'addresses'        => 'address_ids',
        'cajas'            => 'caja_ids',
        'afip_information' => 'afip_information_ids',
    ];

    /**
     * Si el dueño no tiene unidades, crea "Principal" y le asigna TODAS sus sucursales, cajas y puntos de venta que no
     * tengan unidad. Idempotente y segura ante dos pedidos simultaneos: transaccion con `lockForUpdate` sobre la fila
     * del dueño.
     *
     * @param int $owner_id
     * @return void
     */
    public static function asegurar_inicial($owner_id)
    {
        // Camino rapido (casi siempre): si ya tiene unidades no hay nada que bloquear ni escribir.
        if (BusinessUnit::where('user_id', $owner_id)->exists()) {
            return;
        }

        DB::transaction(function () use ($owner_id) {

            // Serializa a los pedidos simultaneos del mismo dueño (y se vuelve a preguntar adentro del candado).
            User::where('id', $owner_id)->lockForUpdate()->first();

            if (BusinessUnit::where('user_id', $owner_id)->exists()) {
                return;
            }

            $unidad = BusinessUnit::create(['user_id' => $owner_id, 'name' => 'Principal', 'color' => '#0a84ff']);

            // Cuentas por unidad (c3): la primera unidad del dueño fija, una sola vez, la fecha de activacion (users.multiempresa_desde).
            CuentaPorUnidadHelper::registrar_activacion($owner_id, $unidad->created_at);

            foreach (array_keys(self::RECURSOS) as $tabla) {
                DB::table($tabla)->where('user_id', $owner_id)->whereNull('business_unit_id')->update(['business_unit_id' => $unidad->id]);
            }
        });
    }

    /**
     * Listado del dueño: unidades con sus ids de recursos y lo que quedo sin unidad.
     *
     * @param int $owner_id
     * @return array  ['models' => [...], 'sin_unidad' => [address_ids, caja_ids, afip_information_ids]].
     */
    public static function listar($owner_id)
    {
        self::asegurar_inicial($owner_id);

        $modelos = [];

        foreach (BusinessUnit::where('user_id', $owner_id)->orderBy('id')->get() as $unidad) {
            $modelos[] = self::con_recursos($unidad)->toArray();
        }

        $sin_unidad = [];

        foreach (self::RECURSOS as $tabla => $clave) {
            $sin_unidad[$clave] = self::ids($tabla, $owner_id, null);
        }

        return ['models' => $modelos, 'sin_unidad' => $sin_unidad];
    }

    /**
     * Suma a una unidad las listas de ids de sus sucursales, cajas y puntos de venta.
     *
     * @param \App\Models\BusinessUnit $unidad
     * @return \App\Models\BusinessUnit  La misma unidad con `address_ids`, `caja_ids` y `afip_information_ids`.
     */
    public static function con_recursos($unidad)
    {
        foreach (self::RECURSOS as $tabla => $clave) {
            $unidad->setAttribute($clave, self::ids($tabla, $unidad->user_id, $unidad->id));
        }

        return $unidad;
    }

    /**
     * Alta de una unidad.
     *
     * @param int $owner_id
     * @param array $data  name, color, address_ids, caja_ids, afip_information_ids.
     * @return \App\Models\BusinessUnit
     * @throws \DomainException  422 con el texto de negocio.
     */
    public static function crear($owner_id, array $data)
    {
        return self::guardar($owner_id, null, $data);
    }

    /**
     * Edicion de una unidad: nombre, color y asignacion.
     *
     * @param int $owner_id
     * @param int $id
     * @param array $data
     * @return \App\Models\BusinessUnit
     * @throws \DomainException  404 si no es del dueño; 422 con el texto de negocio.
     */
    public static function actualizar($owner_id, $id, array $data)
    {
        return self::guardar($owner_id, self::de_duenio_o_404($owner_id, $id), $data);
    }

    /**
     * Borra una unidad (queda al menos una); sus recursos quedan sin unidad.
     *
     * @param int $owner_id
     * @param int $id
     * @return void
     * @throws \DomainException
     */
    public static function borrar($owner_id, $id)
    {
        $unidad = self::de_duenio_o_404($owner_id, $id);

        DB::transaction(function () use ($owner_id, $unidad) {

            if (BusinessUnit::where('user_id', $owner_id)->count() <= 1) {
                throw new \DomainException('Tiene que quedar al menos una unidad de negocio', 422);
            }

            // Cuentas por unidad (c3): antes de borrar, la fecha de activacion queda grabada (si venia de datos previos sin ella, se
            // completa con la de la unidad mas vieja): borrar "Principal" no puede correr el corte.
            CuentaPorUnidadHelper::fecha_de_activacion($owner_id);

            foreach (array_keys(self::RECURSOS) as $tabla) {
                DB::table($tabla)->where('business_unit_id', $unidad->id)->update(['business_unit_id' => null]);
            }

            $unidad->delete();
        });
    }

    /**
     * Valida y escribe una unidad (alta si `$unidad` es null) con su asignacion, todo en una transaccion: ante un error
     * no se escribe nada.
     *
     * @param int $owner_id
     * @param \App\Models\BusinessUnit|null $unidad
     * @param array $data
     * @return \App\Models\BusinessUnit
     * @throws \DomainException
     */
    protected static function guardar($owner_id, $unidad, array $data)
    {
        $nombre = trim(isset($data['name']) ? (string) $data['name'] : '');

        if ($nombre === '') {
            throw new \DomainException('Poné un nombre a la unidad de negocio', 422);
        }

        self::validar_nombre_libre($owner_id, $unidad, $nombre);

        // Listas pedidas (ids enteros sin repetir); todas tienen que ser del dueño.
        $pedidas = [];

        foreach (self::RECURSOS as $tabla => $clave) {

            $ids = array_values(array_unique(array_map('intval', isset($data[$clave]) && is_array($data[$clave]) ? $data[$clave] : [])));

            if (count($ids) && DB::table($tabla)->where('user_id', $owner_id)->whereIn('id', $ids)->count() !== count($ids)) {
                throw new \DomainException('Hay sucursales, cajas o puntos de venta que no son de este negocio', 422);
            }

            $pedidas[$tabla] = $ids;
        }

        return DB::transaction(function () use ($owner_id, $unidad, $nombre, $data, $pedidas) {

            // Las cajas y puntos de venta de una sucursal que cambia de unidad se mueven con ella.
            $pedidas = self::sumar_lo_que_acompana_a_las_sucursales($owner_id, $unidad, $pedidas);

            $color = isset($data['color']) && $data['color'] !== '' ? mb_substr((string) $data['color'], 0, 20) : null;

            if (is_null($unidad)) {

                // Cuentas por unidad (c3): ANTES de crear la nueva, la fecha de activacion queda grabada (si el dueño ya tenia unidades y la
                // columna estaba vacia, se completa con la mas vieja): la unidad nueva no puede adelantarla.
                CuentaPorUnidadHelper::fecha_de_activacion($owner_id);

                $unidad = BusinessUnit::create(['user_id' => $owner_id, 'name' => $nombre, 'color' => $color]);

                // Cuentas por unidad (c3): si es la primera unidad del dueño, fija la fecha de activacion (una sola vez).
                CuentaPorUnidadHelper::registrar_activacion($owner_id, $unidad->created_at);
            } else {
                $unidad->name = $nombre;
                $unidad->color = $color;
                $unidad->save();
            }

            foreach ($pedidas as $tabla => $ids) {

                // Lo que la unidad tenia y ya no viene queda sin unidad.
                $quitar = DB::table($tabla)->where('business_unit_id', $unidad->id);

                if (count($ids)) {
                    $quitar->whereNotIn('id', $ids);
                }

                $quitar->update(['business_unit_id' => null]);

                // Lo que viene pasa a esta unidad (sacandolo de la otra).
                if (count($ids)) {
                    DB::table($tabla)->where('user_id', $owner_id)->whereIn('id', $ids)->update(['business_unit_id' => $unidad->id]);
                }
            }

            return $unidad;
        });
    }

    /**
     * Cuando una sucursal pasa a esta unidad, sus cajas y puntos de venta (los que tienen `address_id` = la sucursal) se
     * mueven con ella: sin esto, Vender quedaria sin cajas ni punto de venta para la sucursal movida (el filtro por unidad
     * los esconderia). Solo acompañan los que estaban sin unidad o en la unidad de la que sale la sucursal; uno que alguien
     * asigno a una TERCERA unidad se respeta (gana lo explicito), y los que ya vienen en la lista no se tocan. Cajas y
     * puntos de venta sin sucursal no se mueven. Solo cuenta la sucursal que CAMBIA de unidad en este pedido: una caja que
     * el usuario saca a mano de una sucursal que se queda no vuelve sola.
     *
     * @param int $owner_id
     * @param \App\Models\BusinessUnit|null $unidad  La que se edita (null en el alta: ninguna sucursal es "ya suya").
     * @param array $pedidas  tabla => ids pedidos.
     * @return array  Las mismas listas con lo que acompaña sumado a cajas y puntos de venta.
     */
    protected static function sumar_lo_que_acompana_a_las_sucursales($owner_id, $unidad, array $pedidas)
    {
        if (!count($pedidas['addresses'])) {
            return $pedidas;
        }

        $destino = is_null($unidad) ? 0 : (int) $unidad->id;

        // Unidad de la que sale cada sucursal que cambia (null = no tenia).
        $origen = [];

        foreach (DB::table('addresses')->where('user_id', $owner_id)->whereIn('id', $pedidas['addresses'])->get(['id', 'business_unit_id']) as $sucursal) {

            if ((int) $sucursal->business_unit_id !== $destino) {
                $origen[(int) $sucursal->id] = is_null($sucursal->business_unit_id) ? null : (int) $sucursal->business_unit_id;
            }
        }

        if (!count($origen)) {
            return $pedidas;
        }

        foreach (['cajas', 'afip_information'] as $tabla) {

            foreach (DB::table($tabla)->where('user_id', $owner_id)->whereIn('address_id', array_keys($origen))->get(['id', 'address_id', 'business_unit_id']) as $fila) {

                $unidad_de_la_fila = is_null($fila->business_unit_id) ? null : (int) $fila->business_unit_id;

                if ($unidad_de_la_fila === $origen[(int) $fila->address_id] && !in_array((int) $fila->id, $pedidas[$tabla], true)) {
                    $pedidas[$tabla][] = (int) $fila->id;
                }
            }
        }

        return $pedidas;
    }

    /**
     * 422 si otra unidad del dueño ya se llama igual (sin distinguir mayusculas ni espacios de los extremos).
     *
     * @param int $owner_id
     * @param \App\Models\BusinessUnit|null $unidad  La que se edita (no cuenta como repetida).
     * @param string $nombre  Ya sin espacios de los extremos.
     * @return void
     */
    protected static function validar_nombre_libre($owner_id, $unidad, $nombre)
    {
        foreach (BusinessUnit::where('user_id', $owner_id)->get() as $otra) {

            if (!is_null($unidad) && (int) $otra->id === (int) $unidad->id) {
                continue;
            }

            if (mb_strtolower(trim($otra->name)) === mb_strtolower($nombre)) {
                throw new \DomainException('Ya hay una unidad de negocio llamada «'.$otra->name.'»', 422);
            }
        }
    }

    /**
     * La unidad del dueño o un 404.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\BusinessUnit
     * @throws \DomainException
     */
    protected static function de_duenio_o_404($owner_id, $id)
    {
        $unidad = BusinessUnit::where('user_id', $owner_id)->where('id', $id)->first();

        if (is_null($unidad)) {
            throw new \DomainException('La unidad de negocio no existe o no es de este negocio', 404);
        }

        return $unidad;
    }

    /**
     * Ids (enteros, ordenados) de las filas de una tabla de un dueño que pertenecen a una unidad (null = sin unidad).
     *
     * @param string $tabla
     * @param int $owner_id
     * @param int|null $unidad_id
     * @return array
     */
    protected static function ids($tabla, $owner_id, $unidad_id)
    {
        $consulta = DB::table($tabla)->where('user_id', $owner_id)->orderBy('id');

        if (is_null($unidad_id)) {
            $consulta->whereNull('business_unit_id');
        } else {
            $consulta->where('business_unit_id', $unidad_id);
        }

        return array_map('intval', $consulta->pluck('id')->all());
    }
}
