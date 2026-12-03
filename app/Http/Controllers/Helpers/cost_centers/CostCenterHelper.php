<?php

namespace App\Http\Controllers\Helpers\cost_centers;

use App\Models\CostCenter;
use Illuminate\Support\Facades\DB;

/**
 * ABM de centros de costo (misión centros-de-costo, d1): validaciones, unicidad del código por dueño y baja
 * sólo sin uso. Toda la lógica vive acá; el controlador sólo arma la respuesta.
 *
 * Sin foreign keys en la base: el "uso" de un centro (imputaciones y renglones de asiento) se mira a mano.
 */
class CostCenterHelper
{
    /**
     * Centros del dueño, activos e inactivos, ordenados por código.
     *
     * @param int $owner_id
     * @return \Illuminate\Support\Collection
     */
    public static function list($owner_id)
    {
        return CostCenter::where('user_id', $owner_id)->orderBy('code')->orderBy('id')->get();
    }

    /**
     * Crea un centro.
     *
     * @param int $owner_id
     * @param array $data  code, name.
     * @return \App\Models\CostCenter
     *
     * @throws \DomainException  Si faltan datos o el código ya existe.
     */
    public static function create($owner_id, array $data)
    {
        list($code, $name) = self::valid_code_and_name($owner_id, $data, null);

        return CostCenter::create([
            'user_id'   => $owner_id,
            'code'      => $code,
            'name'      => $name,
            'is_active' => 1,
        ]);
    }

    /**
     * Edita código, nombre y estado de un centro del dueño.
     *
     * @param int $owner_id
     * @param int $id
     * @param array $data  code, name, is_active.
     * @return \App\Models\CostCenter|null  null si el centro no es del dueño.
     *
     * @throws \DomainException  Si faltan datos o el código ya existe.
     */
    public static function update($owner_id, $id, array $data)
    {
        $center = CostCenter::where('user_id', $owner_id)->where('id', $id)->first();

        if (is_null($center)) {
            return null;
        }

        list($code, $name) = self::valid_code_and_name($owner_id, $data, $center->id);

        $center->code = $code;
        $center->name = $name;

        if (array_key_exists('is_active', $data) && !is_null($data['is_active'])) {
            $center->is_active = $data['is_active'] ? 1 : 0;
        }

        $center->save();

        return $center;
    }

    /**
     * Borra un centro sin uso.
     *
     * @param int $owner_id
     * @param int $id
     * @return bool  false si el centro no es del dueño.
     *
     * @throws \DomainException  Si el centro tiene imputaciones o renglones de asiento.
     */
    public static function delete($owner_id, $id)
    {
        $center = CostCenter::where('user_id', $owner_id)->where('id', $id)->first();

        if (is_null($center)) {
            return false;
        }

        $used = DB::table('cost_center_allocations')->where('cost_center_id', $center->id)->exists()
            || DB::table('journal_entry_lines')->where('cost_center_id', $center->id)->exists();

        if ($used) {
            throw new \DomainException('El centro de costo '.$center->name.' tiene imputaciones o asientos: desactivalo en lugar de borrarlo.');
        }

        $center->delete();

        return true;
    }

    /**
     * Normaliza y valida código y nombre; el código no puede repetirse entre los centros del dueño.
     *
     * @param int $owner_id
     * @param array $data
     * @param int|null $except_id  Centro que se está editando (no cuenta como repetido).
     * @return array  [código, nombre]
     *
     * @throws \DomainException
     */
    protected static function valid_code_and_name($owner_id, array $data, $except_id)
    {
        $code = isset($data['code']) ? trim((string) $data['code']) : '';
        $name = isset($data['name']) ? trim((string) $data['name']) : '';

        if ($code === '' || $name === '') {
            throw new \DomainException('Completá el código y el nombre del centro de costo.');
        }

        $code = mb_substr($code, 0, 30);
        $name = mb_substr($name, 0, 120);

        $query = CostCenter::where('user_id', $owner_id)->where('code', $code);

        if (!is_null($except_id)) {
            $query->where('id', '<>', $except_id);
        }

        if ($query->exists()) {
            throw new \DomainException('Ya existe un centro de costo con el código '.$code.'.');
        }

        return [$code, $name];
    }
}
