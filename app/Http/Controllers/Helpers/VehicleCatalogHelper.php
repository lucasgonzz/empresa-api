<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Facades\DB;

/**
 * Catálogo de vehículos del comercio (marcas → modelos → versiones) para el ABM de Autopartes: árbol con conteos,
 * sugerencias, renombrar, unificar y borrar. Todo acotado por `user_id`; las escrituras van en transacción con
 * bloqueo del origen y del destino. Errores: 404 ítem ajeno, 422 datos inválidos, 409 en uso (texto en `message`).
 */
class VehicleCatalogHelper
{
    /** Niveles del catálogo y su tabla. */
    const TABLES = ['brand' => 'vehicle_brands', 'model' => 'vehicle_models', 'version' => 'vehicle_versions'];

    /** Columna que agrupa a los hermanos de cada nivel (null: todos los del comercio). */
    const PARENT_COLUMN = ['brand' => null, 'model' => 'vehicle_brand_id', 'version' => 'vehicle_model_id'];

    /** Columna de `buyer_vehicles` que apunta a cada nivel. */
    const BUYER_COLUMN = ['brand' => 'vehicle_brand_id', 'model' => 'vehicle_model_id', 'version' => 'vehicle_version_id'];

    /**
     * Cuenta filas agrupadas por una columna.
     *
     * @param string $table
     * @param string $column
     * @param int $owner_id
     * @param bool $skip_zero Ignora el valor 0 (compatibilidades «todas las versiones»).
     * @return array id => cantidad
     */
    private static function counts(string $table, string $column, int $owner_id, bool $skip_zero = false): array
    {
        $query = DB::table($table)->where('user_id', $owner_id)->whereNotNull($column);
        if ($skip_zero) {
            $query->where($column, '<>', 0);
        }

        return array_map('intval', $query->groupBy($column)->selectRaw("{$column} as item_id, COUNT(*) as total")->pluck('total', 'item_id')->all());
    }

    /**
     * Árbol marcas → modelos → versiones con los conteos de compatibilidades y de vehículos de compradores.
     *
     * @param int $owner_id
     * @return array {brands:[...]} (PLAN §2.7)
     */
    public static function tree(int $owner_id): array
    {
        $model_compat = self::counts('article_vehicle_compatibilities', 'vehicle_model_id', $owner_id);
        $version_compat = self::counts('article_vehicle_compatibilities', 'vehicle_version_id', $owner_id, true);
        $brand_buyers = self::counts('buyer_vehicles', 'vehicle_brand_id', $owner_id);
        $model_buyers = self::counts('buyer_vehicles', 'vehicle_model_id', $owner_id);
        $version_buyers = self::counts('buyer_vehicles', 'vehicle_version_id', $owner_id);

        $versions = [];
        foreach (DB::table('vehicle_versions')->where('user_id', $owner_id)->orderBy('name')->get(['id', 'name', 'vehicle_model_id']) as $version) {
            $versions[(int) $version->vehicle_model_id][] = [
                'id' => (int) $version->id, 'name' => $version->name,
                'compatibilities_count' => $version_compat[(int) $version->id] ?? 0,
                'buyer_vehicles_count' => $version_buyers[(int) $version->id] ?? 0,
            ];
        }
        $models = [];
        foreach (DB::table('vehicle_models')->where('user_id', $owner_id)->orderBy('name')->get(['id', 'name', 'vehicle_brand_id']) as $model) {
            $models[(int) $model->vehicle_brand_id][] = [
                'id' => (int) $model->id, 'name' => $model->name,
                'compatibilities_count' => $model_compat[(int) $model->id] ?? 0,
                'buyer_vehicles_count' => $model_buyers[(int) $model->id] ?? 0,
                'versions' => $versions[(int) $model->id] ?? [],
            ];
        }
        $brands = [];
        foreach (DB::table('vehicle_brands')->where('user_id', $owner_id)->orderBy('name')->get(['id', 'name']) as $brand) {
            $brands[] = [
                'id' => (int) $brand->id, 'name' => $brand->name,
                'buyer_vehicles_count' => $brand_buyers[(int) $brand->id] ?? 0,
                'models' => $models[(int) $brand->id] ?? [],
            ];
        }

        return ['brands' => $brands];
    }

    /**
     * Sugerencias del editor de la ficha: marcas, modelos de la marca indicada y versiones de esa marca y modelo.
     *
     * @param int $owner_id
     * @param string|null $brand
     * @param string|null $model
     * @return array {brands:[string], models:[string], versions:[string]}
     */
    public static function suggestions(int $owner_id, ?string $brand, ?string $model): array
    {
        $result = ['brands' => [], 'models' => [], 'versions' => []];
        $result['brands'] = DB::table('vehicle_brands')->where('user_id', $owner_id)->orderBy('name')->limit(500)->pluck('name')->all();

        $brand_id = $brand === null || trim($brand) === '' ? null : DB::table('vehicle_brands')->where('user_id', $owner_id)
            ->where('normalized_name', VehicleCompatibilityHelper::normalize_name($brand))->value('id');
        if ($brand_id === null) {
            return $result;
        }
        $result['models'] = DB::table('vehicle_models')->where('user_id', $owner_id)->where('vehicle_brand_id', $brand_id)
            ->orderBy('name')->limit(500)->pluck('name')->all();

        $model_id = $model === null || trim($model) === '' ? null : DB::table('vehicle_models')->where('user_id', $owner_id)
            ->where('vehicle_brand_id', $brand_id)->where('normalized_name', VehicleCompatibilityHelper::normalize_name($model))->value('id');
        if ($model_id !== null) {
            $result['versions'] = DB::table('vehicle_versions')->where('user_id', $owner_id)->where('vehicle_model_id', $model_id)
                ->orderBy('name')->limit(500)->pluck('name')->all();
        }

        return $result;
    }

    /**
     * Ítem del comercio (404 si no existe o es de otro), opcionalmente bloqueado.
     *
     * @param string $level brand | model | version
     * @param int $id
     * @param int $owner_id
     * @param bool $lock
     * @return object
     */
    private static function item(string $level, int $id, int $owner_id, bool $lock = false)
    {
        $query = DB::table(self::TABLES[$level])->where('user_id', $owner_id)->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $item = $query->first();
        abort_if($item === null, 404, 'No encontramos ese elemento del catálogo.');

        return $item;
    }

    /**
     * Renombra un ítem. Si el nombre normalizado choca con un hermano responde 422 («Usá Unificar»).
     *
     * @param string $level
     * @param int $id
     * @param mixed $name
     * @param int $owner_id
     * @return array {item:{id,name}}
     */
    public static function rename(string $level, int $id, $name, int $owner_id): array
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', is_scalar($name) ? (string) $name : ''));
        $normalized = VehicleCompatibilityHelper::normalize_name($clean);
        abort_if($clean === '' || mb_strlen($clean) > 80 || $normalized === '' || strlen($normalized) > 80, 422, 'Ingresá un nombre de hasta 80 caracteres.');

        DB::transaction(function () use ($level, $id, $owner_id, $clean, $normalized) {
            $item = self::item($level, $id, $owner_id, true);
            $siblings = DB::table(self::TABLES[$level])->where('user_id', $owner_id)->where('id', '<>', $id)->where('normalized_name', $normalized);
            $parent = self::PARENT_COLUMN[$level];
            if ($parent !== null) {
                $siblings->where($parent, $item->{$parent});
            }
            abort_if($siblings->exists(), 422, "Ya existe «{$clean}». Usá Unificar.");
            DB::table(self::TABLES[$level])->where('id', $id)->update(['name' => $clean, 'normalized_name' => $normalized, 'updated_at' => now()]);
        });

        return ['item' => ['id' => $id, 'name' => $clean]];
    }

    /**
     * Anota ids en una estadística de lo movido (sin contar dos veces la misma fila).
     *
     * @param array $stats
     * @param string $key
     * @param array $ids
     * @return void
     */
    private static function note(array &$stats, string $key, array $ids): void
    {
        foreach ($ids as $id) {
            $stats[$key][(int) $id] = true;
        }
    }

    /**
     * Unifica el ítem de origen en el de destino. Devuelve lo que se movió.
     *
     * @param string $level
     * @param int $source_id
     * @param mixed $target_id
     * @param int $owner_id
     * @return array {moved:{models,versions,compatibilities,buyer_vehicles}}
     */
    public static function merge(string $level, int $source_id, $target_id, int $owner_id): array
    {
        $target_id = (int) $target_id;
        abort_if($target_id === $source_id, 422, 'Elegí un destino distinto del origen.');
        $stats = ['models' => [], 'versions' => [], 'compat' => [], 'buyers' => []];

        DB::transaction(function () use ($level, $source_id, $target_id, $owner_id, &$stats) {
            // Siempre en orden de id para no bloquearse entre dos unificaciones cruzadas.
            $ids = [$source_id, $target_id];
            sort($ids);
            $locked = [];
            foreach ($ids as $id) {
                $locked[$id] = $id === $source_id ? self::item($level, $id, $owner_id, true)
                    : DB::table(self::TABLES[$level])->where('user_id', $owner_id)->where('id', $id)->lockForUpdate()->first();
            }
            abort_if($locked[$target_id] === null, 422, 'El destino no existe en tu catálogo.');
            if ($level === 'version') {
                abort_if((int) $locked[$source_id]->vehicle_model_id !== (int) $locked[$target_id]->vehicle_model_id, 422, 'Sólo se pueden unificar versiones del mismo modelo.');
                self::merge_version($source_id, $target_id, $owner_id, $stats);
            } elseif ($level === 'model') {
                self::merge_model($source_id, $target_id, $owner_id, $stats);
            } else {
                self::merge_brand($source_id, $target_id, $owner_id, $stats);
            }
        });

        BuyerVehicleHelper::link_pending($owner_id);

        return ['moved' => [
            'models' => count($stats['models']), 'versions' => count($stats['versions']),
            'compatibilities' => count($stats['compat']), 'buyer_vehicles' => count($stats['buyers']),
        ]];
    }

    /**
     * Unifica una marca: cada modelo se une al homónimo del destino o se mueve; los vehículos de compradores pasan.
     *
     * @param int $source_id
     * @param int $target_id
     * @param int $owner_id
     * @param array $stats
     * @return void
     */
    private static function merge_brand(int $source_id, int $target_id, int $owner_id, array &$stats): void
    {
        $models = DB::table('vehicle_models')->where('user_id', $owner_id)->where('vehicle_brand_id', $source_id)->orderBy('id')->get();
        foreach ($models as $model) {
            $twin = DB::table('vehicle_models')->where('user_id', $owner_id)->where('vehicle_brand_id', $target_id)
                ->where('normalized_name', $model->normalized_name)->lockForUpdate()->first();
            self::note($stats, 'models', [$model->id]);
            if ($twin !== null) {
                self::merge_model((int) $model->id, (int) $twin->id, $owner_id, $stats);
            } else {
                DB::table('vehicle_models')->where('id', $model->id)->update(['vehicle_brand_id' => $target_id, 'updated_at' => now()]);
            }
        }
        $buyers = DB::table('buyer_vehicles')->where('user_id', $owner_id)->where('vehicle_brand_id', $source_id);
        self::note($stats, 'buyers', (clone $buyers)->pluck('id')->all());
        $buyers->update(['vehicle_brand_id' => $target_id, 'updated_at' => now()]);
        DB::table('vehicle_brands')->where('id', $source_id)->delete();
    }

    /**
     * Unifica un modelo (el destino puede ser de otra marca): versiones homónimas se unen, las otras se mueven;
     * compatibilidades y vehículos de compradores pasan al destino.
     *
     * @param int $source_id
     * @param int $target_id
     * @param int $owner_id
     * @param array $stats
     * @return void
     */
    private static function merge_model(int $source_id, int $target_id, int $owner_id, array &$stats): void
    {
        $target = DB::table('vehicle_models')->where('id', $target_id)->first();
        $versions = DB::table('vehicle_versions')->where('user_id', $owner_id)->where('vehicle_model_id', $source_id)->orderBy('id')->get();
        foreach ($versions as $version) {
            $twin = DB::table('vehicle_versions')->where('user_id', $owner_id)->where('vehicle_model_id', $target_id)
                ->where('normalized_name', $version->normalized_name)->lockForUpdate()->first();
            if ($twin !== null) {
                self::merge_version((int) $version->id, (int) $twin->id, $owner_id, $stats);
            } else {
                self::note($stats, 'versions', [$version->id]);
                DB::table('vehicle_versions')->where('id', $version->id)->update(['vehicle_model_id' => $target_id, 'updated_at' => now()]);
            }
        }

        self::repoint_compatibilities('vehicle_model_id', $source_id, $target_id, null, $owner_id, $stats);
        $buyers = DB::table('buyer_vehicles')->where('user_id', $owner_id)->where('vehicle_model_id', $source_id);
        self::note($stats, 'buyers', (clone $buyers)->pluck('id')->all());
        $buyers->update(['vehicle_model_id' => $target_id, 'vehicle_brand_id' => $target->vehicle_brand_id, 'updated_at' => now()]);
        DB::table('vehicle_models')->where('id', $source_id)->delete();
    }

    /**
     * Unifica una versión en otra del mismo modelo (o del modelo destino de una unificación de modelos).
     *
     * @param int $source_id
     * @param int $target_id
     * @param int $owner_id
     * @param array $stats
     * @return void
     */
    private static function merge_version(int $source_id, int $target_id, int $owner_id, array &$stats): void
    {
        self::note($stats, 'versions', [$source_id]);
        self::repoint_compatibilities('vehicle_version_id', $source_id, null, $target_id, $owner_id, $stats);
        $buyers = DB::table('buyer_vehicles')->where('user_id', $owner_id)->where('vehicle_version_id', $source_id);
        self::note($stats, 'buyers', (clone $buyers)->pluck('id')->all());
        $buyers->update(['vehicle_version_id' => $target_id, 'updated_at' => now()]);
        DB::table('vehicle_versions')->where('id', $source_id)->delete();
    }

    /**
     * Apunta compatibilidades a otro modelo o versión. Si queda duplicada por la clave única se conserva la del
     * destino (tomando la observación del origen si no tenía) y se borra la del origen.
     *
     * @param string $column vehicle_model_id | vehicle_version_id (columna que identifica el origen)
     * @param int $source_id
     * @param int|null $new_model_id
     * @param int|null $new_version_id
     * @param int $owner_id
     * @param array $stats
     * @return void
     */
    private static function repoint_compatibilities(string $column, int $source_id, ?int $new_model_id, ?int $new_version_id, int $owner_id, array &$stats): void
    {
        $rows = DB::table('article_vehicle_compatibilities')->where('user_id', $owner_id)->where($column, $source_id)->orderBy('id')->get();
        foreach ($rows as $row) {
            $model_id = $new_model_id ?? (int) $row->vehicle_model_id;
            $version_id = $new_version_id ?? (int) $row->vehicle_version_id;
            self::note($stats, 'compat', [$row->id]);
            $twin = DB::table('article_vehicle_compatibilities')->where('user_id', $owner_id)->where('article_id', $row->article_id)
                ->where('vehicle_model_id', $model_id)->where('vehicle_version_id', $version_id)
                ->where('year_from', $row->year_from)->where('year_to', $row->year_to)->where('id', '<>', $row->id)->lockForUpdate()->first();
            if ($twin === null) {
                DB::table('article_vehicle_compatibilities')->where('id', $row->id)
                    ->update(['vehicle_model_id' => $model_id, 'vehicle_version_id' => $version_id, 'updated_at' => now()]);
                continue;
            }
            if ($twin->observation === null && $row->observation !== null) {
                DB::table('article_vehicle_compatibilities')->where('id', $twin->id)->update(['observation' => $row->observation, 'updated_at' => now()]);
            }
            DB::table('article_vehicle_compatibilities')->where('id', $row->id)->delete();
        }
    }

    /**
     * Cantidad de compatibilidades y de vehículos de compradores que usan un ítem.
     *
     * @param string $level
     * @param int $id
     * @param int $owner_id
     * @return array [compatibilidades, vehículos de compradores]
     */
    private static function usage(string $level, int $id, int $owner_id): array
    {
        $buyers = DB::table('buyer_vehicles')->where('user_id', $owner_id)->where(self::BUYER_COLUMN[$level], $id)->count();
        $compat = DB::table('article_vehicle_compatibilities')->where('user_id', $owner_id);
        if ($level === 'brand') {
            $compat->whereIn('vehicle_model_id', DB::table('vehicle_models')->where('user_id', $owner_id)->where('vehicle_brand_id', $id)->select('id'));
        } else {
            $compat->where($level === 'model' ? 'vehicle_model_id' : 'vehicle_version_id', $id);
        }

        return [$compat->count(), $buyers];
    }

    /**
     * Borra un ítem sin uso. En uso es 409 con el detalle y la sugerencia de unificar.
     *
     * @param string $level
     * @param int $id
     * @param int $owner_id
     * @return void
     */
    public static function delete(string $level, int $id, int $owner_id): void
    {
        DB::transaction(function () use ($level, $id, $owner_id) {
            self::item($level, $id, $owner_id, true);
            list($compatibilities, $buyers) = self::usage($level, $id, $owner_id);
            abort_if(
                $compatibilities > 0 || $buyers > 0,
                409,
                "Está en uso en {$compatibilities} compatibilidades y {$buyers} vehículos de compradores. Unificalo con otro en lugar de borrarlo."
            );
            if ($level === 'brand') {
                abort_if(
                    DB::table('vehicle_models')->where('user_id', $owner_id)->where('vehicle_brand_id', $id)->exists(),
                    409,
                    'La marca tiene modelos cargados. Borralos o unificalos primero.'
                );
            }
            if ($level === 'model') {
                // Sus versiones no tienen uso (nada usa el modelo): se van con él.
                DB::table('vehicle_versions')->where('user_id', $owner_id)->where('vehicle_model_id', $id)->delete();
            }
            DB::table(self::TABLES[$level])->where('id', $id)->delete();
        });
    }
}
