<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\asistente_ia\PermisosIaHelper;
use App\Imports\ArticleReferenceCodeImport;
use App\Imports\VehicleCompatibilityImport as Workbook;
use App\Jobs\ImportVehicleCompatibility;
use App\Models\Article;
use App\Models\ArticleVehicleCompatibility;
use App\Models\User;
use App\Models\VehicleBrand;
use App\Models\VehicleCompatibilityImport;
use App\Models\VehicleModel;
use App\Models\VehicleVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Escrituras y lecturas de compatibilidad acotadas al catálogo de cada comercio. */
class VehicleCompatibilityHelper
{
    const EXTENSION = 'compatibilidad_vehiculos';

    /** Exige el mismo permiso de artículos que usa la interfaz para esta operación. */
    public static function authorize(string $permission): void
    {
        abort_unless(
            PermisosIaHelper::puede(UserHelper::user(false), $permission),
            403,
            'No tenés permiso para realizar esta operación sobre artículos.'
        );
    }

    /**
     * Obtiene el artículo del comercio. El importador lo bloquea al confirmar la escritura.
     * @param int $article_id
     * @param int $owner_id
     * @param bool $lock
     * @return Article
     */
    public static function owned_article(int $article_id, int $owner_id, bool $lock = false): Article
    {
        $query = Article::where('user_id', $owner_id)->whereKey($article_id);
        if ($lock) {
            $query->lockForUpdate();
        }
        return $query->firstOrFail();
    }

    /**
     * Proyecta el formulario y la revisión de las mismas filas en una sola lectura.
     * @param int $article_id
     * @param int $owner_id
     * @return array
     */
    public static function article_detail(int $article_id, int $owner_id): array
    {
        self::owned_article($article_id, $owner_id);

        $rows = ArticleVehicleCompatibility::query()->from('article_vehicle_compatibilities as c')
            ->join('vehicle_models as m', function ($join) {
                $join->on('m.id', '=', 'c.vehicle_model_id')->on('m.user_id', '=', 'c.user_id');
            })->join('vehicle_brands as b', function ($join) {
                $join->on('b.id', '=', 'm.vehicle_brand_id')->on('b.user_id', '=', 'm.user_id');
            })->leftJoin('vehicle_versions as v', function ($join) {
                // El 0 (todas las versiones) nunca coincide con un id de versión: queda `version` en null.
                $join->on('v.id', '=', 'c.vehicle_version_id')->on('v.user_id', '=', 'c.user_id');
            })->where('c.user_id', $owner_id)->where('c.article_id', $article_id)
            ->orderBy('c.id')
            ->get([
                'b.name as brand', 'm.name as model', 'v.name as version', 'c.vehicle_model_id', 'c.vehicle_version_id',
                'c.year_from', 'c.year_to', 'c.observation',
            ])->toArray();

        $revision = self::revision($rows);
        foreach ($rows as &$row) {
            unset($row['vehicle_model_id'], $row['vehicle_version_id']);
        }
        unset($row);

        return ['vehicle_compatibilities' => $rows, 'revision' => $revision];
    }

    /**
     * Calcula una revisión independiente del orden de carga y de los IDs de las filas reemplazadas.
     * El ID del modelo identifica canónicamente a la marca y al modelo. La observación también cuenta.
     * @param array $rows
     * @return string
     */
    private static function revision(array $rows): string
    {
        $content = [];
        foreach ($rows as $row) {
            $item = [
                (int) $row['vehicle_model_id'], (int) $row['year_from'], (int) $row['year_to'], $row['observation'],
            ];
            // La versión suma al final sólo si es concreta: las revisiones de artículos sin versiones no cambian
            // (una ficha abierta antes del deploy no da 409 al guardar).
            if ((int) ($row['vehicle_version_id'] ?? 0) !== 0) {
                $item[] = (int) $row['vehicle_version_id'];
            }
            $content[] = $item;
        }
        sort($content, SORT_REGULAR);

        return hash('sha256', json_encode($content, JSON_THROW_ON_ERROR));
    }

    /**
     * Lee la revisión bajo el bloqueo del artículo aunque la transacción ya tenga una foto anterior.
     * @param Article $article
     * @return string
     */
    public static function current_revision(Article $article): string
    {
        $rows = ArticleVehicleCompatibility::where('user_id', $article->user_id)
            ->where('article_id', $article->id)->lockForUpdate()
            ->get(['vehicle_model_id', 'vehicle_version_id', 'year_from', 'year_to', 'observation'])->toArray();

        return self::revision($rows);
    }

    /**
     * Protege las filas de cambios hechos desde otra ficha o por una importación.
     * @param Article $article Artículo bloqueado por quien lo va a guardar.
     * @param Request $request
     */
    public static function check_revision(Article $article, Request $request): void
    {
        if (!$request->exists('vehicle_compatibilities_revision')) {
            return;
        }
        $expected = $request->input('vehicle_compatibilities_revision');

        abort_unless(
            is_string($expected) && hash_equals(self::current_revision($article), $expected),
            409,
            'Las compatibilidades cambiaron mientras editabas. Volvé a cargar el artículo antes de guardar.'
        );
    }

    /**
     * Valida el campo nuevo para el guardado habitual. Omitido y vacío tienen significados distintos.
     * @param Request $request
     * @param string $permission
     * @return array|null
     */
    public static function submitted_rows(Request $request, string $permission): ?array
    {
        if (!$request->exists('vehicle_compatibilities') || !UserHelper::hasExtencion(self::EXTENSION)) {
            return null;
        }
        self::authorize($permission);
        $submitted = $request->input('vehicle_compatibilities');
        if (!is_array($submitted) || count($submitted) > 1000) {
            throw ValidationException::withMessages([
                'vehicle_compatibilities' => 'Ingresá una lista de hasta 1.000 compatibilidades por artículo.',
            ]);
        }

        $rows = [];
        foreach ($submitted as $position => $row) {
            try {
                if (!is_array($row)) {
                    throw new InvalidArgumentException('La compatibilidad debe ser una fila.');
                }
                $clean = self::validated_row($row);
            } catch (InvalidArgumentException $error) {
                throw ValidationException::withMessages([
                    'vehicle_compatibilities.' . $position => $error->getMessage(),
                ]);
            }

            // Las filas equivalentes comparten clave. Un orden fijo reduce bloqueos cruzados entre fichas.
            $key = implode("\0", [
                self::normalize_name($clean['brand']), self::normalize_name($clean['model']),
                $clean['version'] === null ? '' : self::normalize_name($clean['version']),
                $clean['year_from'], $clean['year_to'],
            ]);
            $rows[$key] = $clean;
        }

        ksort($rows, SORT_STRING);
        return array_values($rows);
    }

    /**
     * Valida y adapta una fila, tanto para Excel como para la ficha.
     * @param array $row
     * @return array
     */
    public static function validated_row(array $row): array
    {
        // Un Excel entrega «1.4» como número: se trata como texto.
        if (isset($row['version']) && (is_int($row['version']) || is_float($row['version']))) {
            $row['version'] = (string) $row['version'];
        }
        foreach (['brand', 'model', 'version'] as $key) {
            if (isset($row[$key]) && is_string($row[$key])) {
                $row[$key] = self::clean_name($row[$key]);
            }
        }
        // La versión es opcional: vacía o sólo espacios significa «todas las versiones».
        if (!isset($row['version']) || $row['version'] === '') {
            $row['version'] = null;
        }
        $latest_year = now()->year + 1;
        $validator = Validator::make($row, [
            'brand' => 'required|string|max:80',
            'model' => 'required|string|max:80',
            'version' => 'nullable|string|max:80',
            'year_from' => "required|integer|min:1886|max:{$latest_year}",
            'year_to' => "required|integer|min:1886|max:{$latest_year}|gte:year_from",
            'observation' => 'nullable|string|max:255',
        ], [
            'brand.*' => 'Ingresá una marca de hasta 80 caracteres.',
            'model.*' => 'Ingresá un modelo de hasta 80 caracteres.',
            'version.*' => 'Ingresá una versión de hasta 80 caracteres.',
            'year_from.*' => "Ingresá un año desde válido entre 1886 y {$latest_year}.",
            'year_to.gte' => 'El año hasta debe ser igual o posterior al año desde.',
            'year_to.*' => "Ingresá un año hasta válido entre 1886 y {$latest_year}.",
            'observation.*' => 'La observación admite hasta 255 caracteres de texto.',
        ]);
        if ($validator->fails()) {
            throw new InvalidArgumentException($validator->errors()->first());
        }

        // La transliteración puede expandir el nombre. Se valida la clave antes de insertarla.
        foreach (['brand' => 'marca', 'model' => 'modelo'] as $key => $label) {
            $normalized = self::normalize_name($row[$key]);
            if ($normalized === '' || strlen($normalized) > 80) {
                throw new InvalidArgumentException("Ingresá un nombre de {$label} válido.");
            }
        }
        if ($row['version'] !== null && (self::normalize_name($row['version']) === '' || strlen(self::normalize_name($row['version'])) > 80)) {
            throw new InvalidArgumentException('Ingresá una versión válida.');
        }
        $observation = trim($row['observation'] ?? '');
        return [
            'brand' => $row['brand'],
            'model' => $row['model'],
            'version' => $row['version'],
            'year_from' => (int) $row['year_from'],
            'year_to' => (int) $row['year_to'],
            'observation' => $observation === '' ? null : $observation,
        ];
    }

    /** Unifica los espacios de un nombre visible sin cambiar su caso ni sus tildes. */
    private static function clean_name(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    }

    /** Comparación de marcas y modelos equivalente a la que usa tienda-api. */
    public static function normalize_name(string $name): string
    {
        return Str::lower(self::clean_name(Str::ascii($name)));
    }

    /**
     * Sustituye las filas del artículo dentro de la transacción del guardado de la ficha.
     * @param Article $article
     * @param array $rows
     */
    public static function replace_rows(Article $article, array $rows): void
    {
        ArticleVehicleCompatibility::where('user_id', $article->user_id)
            ->where('article_id', $article->id)->delete();

        foreach ($rows as $row) {
            self::upsert_row($article, $row);
        }
    }

    /**
     * Crea o actualiza una compatibilidad validada mientras se tiene el bloqueo del artículo.
     * @param Article $article
     * @param array $row
     */
    public static function upsert_row(Article $article, array $row): void
    {
        $owner_id = (int) $article->user_id;
        $brand_key = ['user_id' => $owner_id, 'normalized_name' => self::normalize_name($row['brand'])];
        $brand_id = self::catalog_id(new VehicleBrand(), $brand_key, $row['brand']);
        $model_key = [
            'user_id' => $owner_id,
            'vehicle_brand_id' => $brand_id,
            'normalized_name' => self::normalize_name($row['model']),
        ];
        $model_id = self::catalog_id(new VehicleModel(), $model_key, $row['model']);

        // Sin versión el valor es 0 («todas»): la base garantiza la unicidad (un NULL no la garantizaría).
        $version_id = 0;
        if (($row['version'] ?? null) !== null) {
            $version_id = self::catalog_id(new VehicleVersion(), [
                'user_id' => $owner_id,
                'vehicle_model_id' => $model_id,
                'normalized_name' => self::normalize_name($row['version']),
            ], $row['version']);
        }

        ArticleVehicleCompatibility::updateOrCreate([
            'user_id' => $owner_id,
            'article_id' => $article->id,
            'vehicle_model_id' => $model_id,
            'vehicle_version_id' => $version_id,
            'year_from' => $row['year_from'],
            'year_to' => $row['year_to'],
        ], ['observation' => $row['observation']]);
    }

    /**
     * Obtiene el ID del nombre canónico de forma atómica con importaciones concurrentes.
     * @param VehicleBrand|VehicleModel|VehicleVersion $model
     * @param array $key
     * @param string $name
     * @return int
     */
    private static function catalog_id($model, array $key, string $name): int
    {
        $timestamp = now();
        $model->newQuery()->insertOrIgnore($key + [
            'name' => $name, 'created_at' => $timestamp, 'updated_at' => $timestamp,
        ]);

        // La lectura actual ve también la fila confirmada por otro escritor durante el insert.
        return (int) $model->newQuery()->where($key)->lockForUpdate()->firstOrFail(['id'])->id;
    }

    /**
     * Guarda el archivo fuera de public y despacha siempre con una conexión de fondo.
     * @param Request $request
     * @param int $owner_id
     * @param int $auth_user_id
     * @param string $kind compatibilities | reference_codes
     * @return VehicleCompatibilityImport
     */
    public static function queue_import(Request $request, int $owner_id, int $auth_user_id, string $kind = 'compatibilities'): VehicleCompatibilityImport
    {
        Validator::make($request->all(), [
            'file' => 'required|file|mimes:xlsx|max:10240',
            'mode' => 'nullable|in:add,replace',
        ], [
            'file.*' => 'Subí un archivo Excel (.xlsx) de hasta 10 MB.',
            'mode.*' => 'El modo de importación tiene que ser agregar o reemplazar.',
        ])->validate();

        $path = $request->file('file')->store('vehicle-compatibility-imports', 'local');
        if (!$path) {
            throw new RuntimeException('No se pudo guardar la planilla de compatibilidades.');
        }

        try {
            $import = VehicleCompatibilityImport::create([
                'user_id' => $owner_id,
                'auth_user_id' => $auth_user_id,
                'file_path' => $path,
                'status' => 'queued',
                'errors' => [],
                'kind' => $kind,
                'mode' => $request->input('mode') ?: 'add',
            ]);
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

        $connection = config('queue.default');
        $connection = $connection === 'sync' ? 'database' : $connection;
        $job = (new ImportVehicleCompatibility($import->id, $import->file_path))->onConnection($connection);
        $retry_after = config("queue.connections.{$connection}.retry_after");
        if ($retry_after !== null) {
            $job->timeout = min($job->timeout, max(1, (int) $retry_after - 10));
        }

        try {
            Bus::dispatch($job);
        } catch (Throwable $error) {
            report($error);
            self::finish_import($import, 'failed', 'No pudimos poner la importación en cola.');
        }
        return $import;
    }

    /**
     * Consume la planilla en lotes breves. Las filas y su avance se confirman juntas.
     * @param VehicleCompatibilityImport $import
     */
    public static function run_import(VehicleCompatibilityImport $import): void
    {
        $owner = User::find($import->user_id);
        $actor = User::find($import->auth_user_id);
        if ($owner === null || $actor === null
            || (int) ($actor->owner_id ?: $actor->id) !== $import->user_id
            || !UserHelper::hasExtencion(self::EXTENSION, $owner)
            || !PermisosIaHelper::puede($actor, 'article.update')) {
            self::finish_import($import, 'failed', 'El permiso o la extensión de compatibilidades ya no está habilitado.');
            return;
        }

        // El archivo aleatorio identifica la carga si un reset vuelve a asignar ese ID.
        $file_path = $import->file_path;
        $current = VehicleCompatibilityImport::whereKey($import->id)->where('file_path', $file_path);
        (clone $current)->where('status', 'queued')->update(['status' => 'processing']);
        $import = $current->first();
        if ($import === null || $import->status !== 'processing') {
            return;
        }

        $already_processed = $import->processed;
        $next_position = $already_processed;
        $batch = [];
        try {
            $reader = $import->kind === 'reference_codes' ? new ArticleReferenceCodeImport() : new Workbook();
            foreach ($reader->rows(Storage::disk('local')->path($file_path)) as $row_number => $row) {
                if ($already_processed > 0) {
                    $already_processed--;
                    continue;
                }
                $batch[$row_number] = $row;
                if (count($batch) === 100) {
                    if (!self::process_batch($import->id, $file_path, $next_position, $batch)) {
                        return;
                    }
                    $next_position += count($batch);
                    $batch = [];
                }
            }
        } catch (InvalidArgumentException $error) {
            self::finish_import($import, 'failed', $error->getMessage(), 1);
            return;
        }

        if ($batch !== [] && !self::process_batch($import->id, $file_path, $next_position, $batch)) {
            return;
        }
        self::finish_import($import, 'completed');
        // Autopartes: los vehículos de compradores escritos a mano se vinculan con lo que acaba de entrar al catálogo.
        if ($import->kind !== 'reference_codes') {
            BuyerVehicleHelper::link_pending((int) $import->user_id);
        }
    }

    /**
     * Registra el resultado por fila y conserva el punto de reanudación en la misma transacción.
     * @param int $import_id
     * @param string $file_path
     * @param int $expected_processed
     * @param array $batch
     * @return bool Puede seguir leyendo la planilla.
     */
    private static function process_batch(int $import_id, string $file_path, int $expected_processed, array $batch): bool
    {
        return DB::transaction(function () use ($import_id, $file_path, $expected_processed, $batch) {
            // El bloqueo acompaña al lote, no a la vida del worker. Un reintento o duplicado ve
            // el avance confirmado y nunca pisa una fila cuyo lote ya fue escrito.
            $import = VehicleCompatibilityImport::whereKey($import_id)->where('file_path', $file_path)
                ->lockForUpdate()->first();
            if ($import === null || $import->status !== 'processing') {
                return false;
            }
            if ($import->processed > $expected_processed) {
                return true;
            }
            if ($import->processed < $expected_processed) {
                throw new RuntimeException('La importación perdió su punto de avance.');
            }

            $errors = $import->errors ?? [];
            $successful = 0;

            foreach ($batch as $row_number => $row) {
                try {
                    if ($import->kind === 'reference_codes') {
                        // Importador de equivalencias: la fila trae el artículo y sus referencias.
                        ArticleEquivalenceHelper::import_row($import, $row);
                    } else {
                        $data = self::validated_row($row);
                        $article = Workbook::article_for_codes($import->user_id, $row);
                        self::upsert_row($article, $data);
                    }
                    $successful++;
                } catch (InvalidArgumentException $error) {
                    $errors[] = ['row' => $row_number, 'message' => $error->getMessage()];
                }
            }

            $import->update([
                'processed' => $import->processed + count($batch),
                'imported' => $import->imported + $successful,
                'errors' => $errors,
            ]);
            return true;
        }, 3);
    }

    /**
     * Publica estado terminal y borra el archivo. Si falla la limpieza se conserva su ruta para reintentar.
     * @param VehicleCompatibilityImport $import
     * @param string $status
     * @param string|null $message
     * @param int|null $row
     */
    public static function finish_import(
        VehicleCompatibilityImport $import,
        string $status,
        ?string $message = null,
        ?int $row = null
    ): void {
        $finished = DB::transaction(function () use ($import, $status, $message, $row) {
            $current = VehicleCompatibilityImport::whereKey($import->id)->where('file_path', $import->file_path)
                ->lockForUpdate()->first();
            if ($current !== null && !in_array($current->status, ['completed', 'failed'], true)) {
                $errors = $current->errors ?? [];
                if ($message !== null) {
                    $errors[] = ['row' => $row, 'message' => $message];
                }
                $current->update(['status' => $status, 'errors' => $errors]);
            }
            return $current;
        });
        if ($finished !== null) {
            $import->status = $finished->status;
            self::remove_import_file($finished);
        }
    }

    /** Borra el privado de una importación terminal. Conserva el nombre si el disco no permite borrarlo. */
    public static function remove_import_file(VehicleCompatibilityImport $import): void
    {
        if ($import->file_path !== null && Storage::disk('local')->delete($import->file_path)) {
            VehicleCompatibilityImport::whereKey($import->id)->where('file_path', $import->file_path)
                ->update(['file_path' => null]);
        }
    }
}
