<?php

namespace Tests\Feature\Autopartes;

use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Jobs\ImportVehicleCompatibility;
use App\Models\Article;
use App\Models\Brand;
use App\Models\Buyer;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\Compras\CodigosDeProveedor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\EmpresaTestCase;

/**
 * Base de los tests de la extensión «Autopartes» (misión autopartes-versiones-y-equivalencias).
 *
 * Todos los tests corren contra la base de testing real y los endpoints reales; las fábricas de acá
 * escriben directo en las tablas del contrato (PLAN §2.1) para armar escenarios exactos sin depender
 * de la lógica que se prueba. Los datos viven dentro de la transacción de EmpresaTestCase.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
abstract class AutopartesTestCase extends EmpresaTestCase
{
    /** Slug de la extensión que activa todo lo de autopartes (no cambia con el renombre). */
    const EXTENSION = 'compatibilidad_vehiculos';

    /** @var User Dueño autenticado por EmpresaTestCase (comercio del fixture). */
    protected $owner;

    /**
     * Usa la ruta real del artículo sin los cupos compartidos del entorno y fija al dueño.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['recursos_articulos.activo' => false]);
        $this->owner = auth()->user();
    }

    /**
     * Id del dueño autenticado.
     *
     * @return int
     */
    protected function owner_id(): int
    {
        return (int) $this->owner->id;
    }

    /**
     * Asigna una extensión (por defecto la de autopartes) al dueño del test, creándola si no existe.
     *
     * @param string $slug
     * @return void
     */
    protected function enable_extension(string $slug = self::EXTENSION): void
    {
        $extension = ExtencionEmpresa::where('slug', $slug)->first();
        if ($extension === null) {
            $extension = new ExtencionEmpresa();
            $extension->slug = $slug;
            $extension->name = $slug;
            $extension->save();
        }
        $this->owner->extencions()->syncWithoutDetaching([$extension->id]);
        $this->owner->load('extencions');
    }

    /**
     * Quita una extensión (por defecto la de autopartes) al dueño del test.
     *
     * @param string $slug
     * @return void
     */
    protected function disable_extension(string $slug = self::EXTENSION): void
    {
        $extension = ExtencionEmpresa::where('slug', $slug)->first();
        if ($extension !== null) {
            $this->owner->extencions()->detach([$extension->id]);
        }
        $this->owner->load('extencions');
    }

    /**
     * Crea un segundo comercio para probar el aislamiento entre dueños.
     *
     * @return User
     */
    protected function make_other_owner(): User
    {
        return User::factory()->create();
    }

    /**
     * Persiste un artículo activo del dueño (o del comercio indicado).
     *
     * @param string $name
     * @param array $values Campos que pisan los de por defecto.
     * @return Article
     */
    protected function make_article(string $name, array $values = []): Article
    {
        return Article::forceCreate($values + [
            'name' => $name,
            'user_id' => $this->owner_id(),
            'status' => 'active',
            'final_price' => 100,
        ]);
    }

    /**
     * Persiste una marca de artículos (tabla brands) y devuelve su id.
     *
     * @param string $name
     * @param int|null $owner_id
     * @return int
     */
    protected function make_article_brand(string $name, ?int $owner_id = null): int
    {
        return (int) Brand::forceCreate(['name' => $name, 'user_id' => $owner_id ?: $this->owner_id()])->id;
    }

    /**
     * Crea (o reutiliza) una marca de vehículos con su nombre normalizado, como el helper actual.
     *
     * @param string $name
     * @param int|null $owner_id
     * @return int
     */
    protected function make_brand(string $name, ?int $owner_id = null): int
    {
        $owner_id = $owner_id ?: $this->owner_id();
        $normalized = VehicleCompatibilityHelper::normalize_name($name);
        $existing = DB::table('vehicle_brands')->where('user_id', $owner_id)->where('normalized_name', $normalized)->value('id');
        if ($existing) {
            return (int) $existing;
        }

        return (int) DB::table('vehicle_brands')->insertGetId([
            'user_id' => $owner_id, 'name' => $name, 'normalized_name' => $normalized,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Crea un modelo de vehículo dentro de una marca.
     *
     * @param int $brand_id
     * @param string $name
     * @param int|null $owner_id
     * @return int
     */
    protected function make_model(int $brand_id, string $name, ?int $owner_id = null): int
    {
        return (int) DB::table('vehicle_models')->insertGetId([
            'user_id' => $owner_id ?: $this->owner_id(), 'vehicle_brand_id' => $brand_id,
            'name' => $name, 'normalized_name' => VehicleCompatibilityHelper::normalize_name($name),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Crea una versión (motor) dentro de un modelo.
     *
     * @param int $model_id
     * @param string $name
     * @param int|null $owner_id
     * @return int
     */
    protected function make_version(int $model_id, string $name, ?int $owner_id = null): int
    {
        return (int) DB::table('vehicle_versions')->insertGetId([
            'user_id' => $owner_id ?: $this->owner_id(), 'vehicle_model_id' => $model_id,
            'name' => $name, 'normalized_name' => VehicleCompatibilityHelper::normalize_name($name),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Carga una compatibilidad propia de un artículo. Versión 0 = sirve para todas las versiones.
     *
     * @param int $article_id
     * @param int $model_id
     * @param int $year_from
     * @param int $year_to
     * @param int $version_id
     * @param string|null $observation
     * @return int
     */
    protected function add_fitment(int $article_id, int $model_id, int $year_from, int $year_to, int $version_id = 0, ?string $observation = null): int
    {
        return (int) DB::table('article_vehicle_compatibilities')->insertGetId([
            'user_id' => $this->owner_id(), 'article_id' => $article_id, 'vehicle_model_id' => $model_id,
            'vehicle_version_id' => $version_id, 'year_from' => $year_from, 'year_to' => $year_to,
            'observation' => $observation, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Carga un código de referencia con la normalización de la misión 01 (minúsculas, sin espacios ni guiones).
     *
     * @param int $article_id
     * @param string $code Código tal como lo cargaría el negocio.
     * @param string $source manual | import | link
     * @param int|null $owner_id
     * @param string|null $created_at Fecha de alta (para probar el modo reemplazar).
     * @return int
     */
    protected function add_code(int $article_id, string $code, string $source = 'manual', ?int $owner_id = null, ?string $created_at = null): int
    {
        $stamp = $created_at ?: now()->toDateTimeString();

        return (int) DB::table('article_reference_codes')->insertGetId([
            'user_id' => $owner_id ?: $this->owner_id(), 'article_id' => $article_id,
            'code' => trim(preg_replace('/\s+/u', ' ', $code)),
            'normalized_code' => CodigosDeProveedor::normalize_code($code),
            'source' => $source, 'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
    }

    /**
     * Códigos (normalizados) de un artículo, ordenados, para comparar sin depender del orden de carga.
     *
     * @param int $article_id
     * @return array
     */
    protected function normalized_codes(int $article_id): array
    {
        $codes = DB::table('article_reference_codes')->where('user_id', $this->owner_id())
            ->where('article_id', $article_id)->pluck('normalized_code')->all();
        sort($codes);

        return $codes;
    }

    /**
     * Crea un comprador de la tienda del comercio indicado.
     *
     * @param string $name
     * @param int|null $owner_id
     * @return int
     */
    protected function make_buyer(string $name, ?int $owner_id = null): int
    {
        return (int) Buyer::create(['name' => $name, 'user_id' => $owner_id ?: $this->owner_id()])->id;
    }

    /**
     * Inserta un vehículo de comprador (lo que escribiría la tienda). Los textos son obligatorios.
     *
     * @param int $buyer_id
     * @param array $values Pisa los valores por defecto (ids null, año null, is_default 0).
     * @param int|null $owner_id
     * @return int
     */
    protected function add_buyer_vehicle(int $buyer_id, array $values, ?int $owner_id = null): int
    {
        return (int) DB::table('buyer_vehicles')->insertGetId($values + [
            'user_id' => $owner_id ?: $this->owner_id(), 'buyer_id' => $buyer_id,
            'vehicle_brand_id' => null, 'vehicle_model_id' => null, 'vehicle_version_id' => null,
            'brand_text' => 'Sin marca', 'model_text' => 'Sin modelo', 'version_text' => null,
            'year' => null, 'plate' => null, 'alias' => null, 'is_default' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Prepara las colas y el disco falsos de las importaciones por Excel.
     *
     * @return void
     */
    protected function fake_imports(): void
    {
        Queue::fake([ImportVehicleCompatibility::class]);
        Storage::fake('local');
    }

    /**
     * Arma un .xlsx con encabezados y filas (la primera fila es la 1 de la planilla).
     *
     * @param array $headers
     * @param array $rows
     * @return UploadedFile
     */
    protected function excel_upload(array $headers, array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray(array_merge([$headers], $rows));

        $temporary = tmpfile();
        $path = stream_get_meta_data($temporary)['uri'];
        (new Xlsx($spreadsheet))->save($path);
        $content = file_get_contents($path);
        fclose($temporary);

        return UploadedFile::fake()->createWithContent('planilla.xlsx', $content);
    }

    /**
     * Sube una planilla al endpoint indicado y ejecuta el job encolado como lo haría el worker.
     * Requiere haber llamado antes a fake_imports().
     *
     * @param string $endpoint
     * @param UploadedFile $file
     * @param array $fields Campos extra del formulario (por ejemplo mode).
     * @return int Id de la importación.
     */
    protected function upload_and_run(string $endpoint, UploadedFile $file, array $fields = []): int
    {
        $response = $this->post($endpoint, ['file' => $file] + $fields, ['Accept' => 'application/json'])
            ->assertStatus(202);
        $job = Queue::pushed(ImportVehicleCompatibility::class)->last();
        $this->app->call([$job, 'handle']);

        return (int) $response->json('id');
    }

    /**
     * Lee el estado de una importación por el endpoint compartido.
     *
     * @param int $import_id
     * @return array
     */
    protected function import_status(int $import_id): array
    {
        return $this->getJson("/api/vehicle-compatibility-imports/{$import_id}")->assertOk()->json();
    }

    /**
     * Ids de artículos ordenados, para comparar conjuntos sin depender del orden de la respuesta.
     *
     * @param array $ids
     * @return array
     */
    protected function sorted_ids(array $ids): array
    {
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }

    /**
     * Payload del formulario de artículo que usa la SPA (el mismo de VehicleCompatibilityTest).
     *
     * @param array $overrides
     * @return array
     */
    protected function article_payload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Repuesto prueba de autopartes',
            'cost' => 100, 'iva_id' => 2, 'aplicar_iva' => 1,
            'apply_provider_percentage_gain' => 0, 'cost_in_dollars' => 0, 'provider_cost_in_dollars' => 0,
            'online' => 0, 'in_offer' => 0, 'precio_pausado' => 0, 'default_in_vender' => 0,
            'personalizar_price_en_vender' => 0, 'omitir_en_lista_pdf' => 0, 'mercado_libre' => 0,
            'disponible_tienda_nube' => 0, 'requires_shipping' => 0, 'free_shipping' => 0, 'es_insumo' => 0,
            'featured' => 0, 'price_types' => [], 'price_type_monedas' => [], 'tags' => [],
            'addresses' => [], 'childrens' => [],
        ], $overrides);
    }

    /**
     * Fila de compatibilidad de la ficha, con las claves en el orden del contrato.
     *
     * @param string $brand
     * @param string $model
     * @param string|null $version
     * @param int $year_from
     * @param int $year_to
     * @param string|null $observation
     * @return array
     */
    protected function compat_row(string $brand, string $model, ?string $version, int $year_from, int $year_to, ?string $observation = null): array
    {
        return [
            'brand' => $brand, 'model' => $model, 'version' => $version,
            'year_from' => $year_from, 'year_to' => $year_to, 'observation' => $observation,
        ];
    }
}
