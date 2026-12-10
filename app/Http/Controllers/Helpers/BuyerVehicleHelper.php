<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Facades\DB;

/**
 * Vehículos de los compradores de la tienda (`buyer_vehicles`): vinculación con el catálogo del comercio, patente
 * normalizada y reporte para el negocio. Quien escribe estas filas es la tienda; empresa sólo vincula los ids y los
 * unifica, y nunca toca `brand_text`, `model_text`, `version_text`, `plate`, `alias` ni `is_default`.
 */
class BuyerVehicleHelper
{
    /**
     * Normaliza una patente: mayúsculas y sólo letras y números (vacía → null).
     *
     * @param string|null $plate
     * @return string|null
     */
    public static function normalize_plate($plate): ?string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $plate));

        return $clean === '' ? null : $clean;
    }

    /**
     * Completa los ids de catálogo de los vehículos escritos a mano cuando el catálogo ya tiene esa marca, ese
     * modelo o esa versión (se compara con la normalización de nombres).
     *
     * @param int $owner_id
     * @return int Cantidad de filas actualizadas.
     */
    public static function link_pending(int $owner_id): int
    {
        $updated = 0;
        DB::table('buyer_vehicles')->where('user_id', $owner_id)->where(function ($pending) {
            $pending->whereNull('vehicle_brand_id')->orWhereNull('vehicle_model_id')
                ->orWhere(function ($version) {
                    $version->whereNull('vehicle_version_id')->whereNotNull('version_text');
                });
        })->chunkById(500, function ($rows) use ($owner_id, &$updated) {
            foreach ($rows as $row) {
                $changes = [];
                $brand_id = $row->vehicle_brand_id;
                $model_id = $row->vehicle_model_id;
                if ($brand_id === null) {
                    $brand_id = DB::table('vehicle_brands')->where('user_id', $owner_id)
                        ->where('normalized_name', VehicleCompatibilityHelper::normalize_name((string) $row->brand_text))->value('id');
                    if ($brand_id !== null) {
                        $changes['vehicle_brand_id'] = $brand_id;
                    }
                }
                if ($brand_id !== null && $model_id === null) {
                    $model_id = DB::table('vehicle_models')->where('user_id', $owner_id)->where('vehicle_brand_id', $brand_id)
                        ->where('normalized_name', VehicleCompatibilityHelper::normalize_name((string) $row->model_text))->value('id');
                    if ($model_id !== null) {
                        $changes['vehicle_model_id'] = $model_id;
                    }
                }
                if ($model_id !== null && $row->vehicle_version_id === null && $row->version_text !== null) {
                    $version_id = DB::table('vehicle_versions')->where('user_id', $owner_id)->where('vehicle_model_id', $model_id)
                        ->where('normalized_name', VehicleCompatibilityHelper::normalize_name((string) $row->version_text))->value('id');
                    if ($version_id !== null) {
                        $changes['vehicle_version_id'] = $version_id;
                    }
                }
                if ($changes !== []) {
                    DB::table('buyer_vehicles')->where('id', $row->id)->update($changes + ['updated_at' => now()]);
                    $updated++;
                }
            }
        });

        return $updated;
    }

    /**
     * Reporte «vehículos de tus compradores»: agrupa por marca, modelo y año, cuenta compradores distintos y
     * cruza con los repuestos cargados para ese vehículo.
     *
     * @param int $owner_id
     * @return array {rows:[{brand,model,year,buyers_count,in_catalog,articles_count}], total_buyers}
     */
    public static function report(int $owner_id): array
    {
        self::link_pending($owner_id);

        $vehicles = DB::table('buyer_vehicles as v')
            ->leftJoin('vehicle_brands as b', 'b.id', '=', 'v.vehicle_brand_id')
            ->leftJoin('vehicle_models as m', 'm.id', '=', 'v.vehicle_model_id')
            ->where('v.user_id', $owner_id)
            ->get(['v.buyer_id', 'v.vehicle_model_id', 'v.brand_text', 'v.model_text', 'v.year', 'b.name as brand_name', 'm.name as model_name']);

        $groups = [];
        $buyers = [];
        foreach ($vehicles as $vehicle) {
            $buyers[(int) $vehicle->buyer_id] = true;
            $brand = trim((string) ($vehicle->brand_name !== null ? $vehicle->brand_name : $vehicle->brand_text));
            $model = trim((string) ($vehicle->model_name !== null ? $vehicle->model_name : $vehicle->model_text));
            $year = $vehicle->year === null ? null : (int) $vehicle->year;
            $key = VehicleCompatibilityHelper::normalize_name($brand) . '|' . VehicleCompatibilityHelper::normalize_name($model) . '|' . ($year === null ? '' : $year);
            if (!isset($groups[$key])) {
                $groups[$key] = ['brand' => $brand, 'model' => $model, 'year' => $year, 'buyers' => [], 'model_id' => null];
            }
            $groups[$key]['buyers'][(int) $vehicle->buyer_id] = true;
            if ($vehicle->vehicle_model_id !== null) {
                $groups[$key]['model_id'] = (int) $vehicle->vehicle_model_id;
            }
        }

        // Primero se ordena y se recorta (el orden no depende de articles_count); el conteo de repuestos,
        // que es la parte cara, se calcula sólo para las filas que quedan.
        $rows = [];
        foreach ($groups as $group) {
            $rows[] = [
                'brand' => $group['brand'],
                'model' => $group['model'],
                'year' => $group['year'],
                'buyers_count' => count($group['buyers']),
                'in_catalog' => $group['model_id'] !== null,
                'articles_count' => 0,
                'model_id' => $group['model_id'],
            ];
        }
        usort($rows, function ($left, $right) {
            return [$right['buyers_count'], $left['brand'], $left['model'], (int) $left['year']]
                <=> [$left['buyers_count'], $right['brand'], $right['model'], (int) $right['year']];
        });
        $rows = array_slice($rows, 0, 200);
        foreach ($rows as &$row) {
            if ($row['model_id'] !== null && $row['year'] !== null) {
                $row['articles_count'] = count(VehicleFitmentHelper::article_ids($owner_id, $row['model_id'], $row['year']));
            }
            unset($row['model_id']);
        }
        unset($row);

        return ['rows' => $rows, 'total_buyers' => count($buyers)];
    }
}
