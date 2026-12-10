<?php

namespace Tests\Feature;

use App\Jobs\ImportVehicleCompatibility;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\EmpresaTestCase;

class VehicleCompatibilityTest extends EmpresaTestCase
{
    /** Usa la ruta real del artículo sin los cupos compartidos del entorno. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['recursos_articulos.activo' => false]);
    }

    /** La extensión apagada ignora el campo y bloquea carga y lectura nuevas. */
    public function test_disabled_feature_does_not_publish_compatibilities(): void
    {
        $response = $this->postJson('/api/article', $this->article_payload([
            'vehicle_compatibilities' => [$this->compatibility()],
        ]))->assertCreated();

        $id = $response->json('model.id');
        $this->getJson("/api/article/{$id}/vehicle-compatibilities")->assertForbidden();
        $this->postJson('/api/vehicle-compatibility-imports', [])->assertForbidden();
        $this->assertDatabaseMissing('article_vehicle_compatibilities', ['article_id' => $id]);
        $this->assertArrayNotHasKey('vehicle_compatibilities', $response->json('model'));
    }

    /** Guarda el catálogo compartido, conserva el campo omitido y permite vaciar las filas. */
    public function test_article_form_replaces_compatibilities_only_when_sent(): void
    {
        $this->enable_extension();
        $row = $this->compatibility();
        $id = $this->postJson('/api/article', $this->article_payload([
            'vehicle_compatibilities' => [$row],
        ]))->assertCreated()->json('model.id');

        $this->assertSame([$row], $this->getJson("/api/article/{$id}/vehicle-compatibilities")
            ->assertOk()->json('vehicle_compatibilities'));

        $this->putJson("/api/article/{$id}", $this->article_payload(['id' => $id]))->assertOk();
        $this->assertSame([$row], $this->getJson("/api/article/{$id}/vehicle-compatibilities")
            ->assertOk()->json('vehicle_compatibilities'));

        $this->putJson("/api/article/{$id}", $this->article_payload([
            'id' => $id,
            'vehicle_compatibilities' => [],
        ]))->assertOk();
        $this->assertSame([], $this->getJson("/api/article/{$id}/vehicle-compatibilities")
            ->assertOk()->json('vehicle_compatibilities'));
    }

    /** Un rango invertido devuelve 422 antes de cambiar los datos de la ficha. */
    public function test_invalid_range_keeps_article_untouched(): void
    {
        $this->enable_extension();
        $id = $this->postJson('/api/article', $this->article_payload())->assertCreated()->json('model.id');
        $this->putJson("/api/article/{$id}", $this->article_payload([
            'id' => $id,
            'name' => 'Cambio que debe revertirse',
            'vehicle_compatibilities' => [array_replace($this->compatibility(), ['year_to' => 2000])],
        ]))->assertUnprocessable();
        $this->assertDatabaseHas('articles', ['id' => $id, 'name' => 'Repuesto prueba de compatibilidad']);
    }

    /** El importador conserva ceros del código, procesa una fila inválida y sigue con las demás. */
    public function test_import_is_queued_and_keeps_processing_after_an_unknown_code(): void
    {
        $this->enable_extension();
        Queue::fake([ImportVehicleCompatibility::class]);
        Storage::fake('local');
        $first_id = $this->postJson('/api/article', $this->article_payload(['sku' => '00077201']))
            ->assertCreated()->json('model.id');
        $second_id = $this->postJson('/api/article', $this->article_payload([
            'name' => 'Segundo repuesto de prueba',
            'provider_code' => '00077202',
        ]))->assertCreated()->json('model.id');

        $upload = $this->excel_upload();
        $response = $this->post('/api/vehicle-compatibility-imports', ['file' => $upload], ['Accept' => 'application/json']);
        $response->assertStatus(202)->assertJsonPath('status', 'queued');
        $id = $response->json('id');

        Queue::assertPushed(ImportVehicleCompatibility::class, 1);
        $job = Queue::pushed(ImportVehicleCompatibility::class)->first();
        $this->app->call([$job, 'handle']);
        $this->app->call([$job, 'handle']);

        $status = $this->getJson("/api/vehicle-compatibility-imports/{$id}")->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('processed', 3)
            ->assertJsonPath('imported', 2)->assertJsonPath('errors.0.row', 3);
        $this->assertArrayNotHasKey('file_path', $status->json());
        $this->assertDatabaseHas('article_vehicle_compatibilities', ['article_id' => $first_id, 'year_from' => 2010]);
        $this->assertDatabaseHas('article_vehicle_compatibilities', ['article_id' => $second_id, 'year_from' => 2011]);
        $this->assertSame(1, DB::table('vehicle_brands')->where('user_id', auth()->id())->where('normalized_name', 'ford')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /** Reanuda desde un avance confirmado sin sobrescribir lo que cambió luego una ficha. */
    public function test_import_resumes_from_its_persisted_checkpoint(): void
    {
        $this->enable_extension();
        Queue::fake([ImportVehicleCompatibility::class]);
        Storage::fake('local');

        $observed = array_replace($this->compatibility(), ['observation' => 'Corrección posterior en la ficha']);
        $first_id = $this->postJson('/api/article', $this->article_payload([
            'sku' => '00077201',
            'vehicle_compatibilities' => [$observed],
        ]))->assertCreated()->json('model.id');
        $second_id = $this->postJson('/api/article', $this->article_payload([
            'name' => 'Repuesto pendiente del segundo lote',
            'provider_code' => '00077202',
        ]))->assertCreated()->json('model.id');
        $response = $this->post(
            '/api/vehicle-compatibility-imports',
            ['file' => $this->excel_upload()],
            ['Accept' => 'application/json']
        )->assertStatus(202);
        $id = $response->json('id');

        // Simula la marca del último lote que otro worker alcanzó a confirmar.
        DB::table('vehicle_compatibility_imports')->where('id', $id)
            ->update(['status' => 'processing', 'processed' => 1, 'imported' => 1]);
        $this->app->call([Queue::pushed(ImportVehicleCompatibility::class)->first(), 'handle']);

        $this->getJson("/api/vehicle-compatibility-imports/{$id}")->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('processed', 3)
            ->assertJsonPath('imported', 2)->assertJsonPath('errors.0.row', 3);
        $this->assertSame([$observed], $this->getJson("/api/article/{$first_id}/vehicle-compatibilities")
            ->assertOk()->json('vehicle_compatibilities'));
        $this->assertDatabaseHas('article_vehicle_compatibilities', ['article_id' => $second_id, 'year_from' => 2011]);
    }

    /** Una revisión antigua no puede sobreescribir filas que se agregaron desde Excel. */
    public function test_stale_article_revision_preserves_the_imported_rows(): void
    {
        $this->enable_extension();
        Queue::fake([ImportVehicleCompatibility::class]);
        Storage::fake('local');

        $original = array_replace($this->compatibility(), ['model' => 'Fiesta']);
        $imported = array_replace($this->compatibility(), ['observation' => 'Motor 2.0']);
        $id = $this->postJson('/api/article', $this->article_payload([
            'sku' => '00077201',
            'vehicle_compatibilities' => [$original],
        ]))->assertCreated()->json('model.id');
        $detail = "/api/article/{$id}/vehicle-compatibilities";
        $article = "/api/article/{$id}";
        $old_revision = $this->getJson($detail)->assertOk()->json('revision');
        $this->assertIsString($old_revision);

        $this->post('/api/vehicle-compatibility-imports', ['file' => $this->excel_upload()], ['Accept' => 'application/json'])
            ->assertStatus(202);
        $this->app->call([Queue::pushed(ImportVehicleCompatibility::class)->first(), 'handle']);

        $this->putJson($article, $this->article_payload([
            'id' => $id,
            'name' => 'Edición con revisión anterior',
            'vehicle_compatibilities' => [$original],
            'vehicle_compatibilities_revision' => $old_revision,
        ]))->assertStatus(409);
        $this->assertDatabaseHas('articles', ['id' => $id, 'name' => 'Repuesto prueba de compatibilidad']);
        $fresh = $this->getJson($detail)->assertOk();
        $this->assertSame([$original, $imported], $fresh->json('vehicle_compatibilities'));
        $this->assertNotSame($old_revision, $fresh->json('revision'));

        $edited = array_replace($imported, ['observation' => 'Motor 2.0 turbo']);
        $updated = $this->putJson($article, $this->article_payload([
            'id' => $id,
            'sku' => '00077201',
            'vehicle_compatibilities' => [$original, $edited],
            'vehicle_compatibilities_revision' => $fresh->json('revision'),
        ]))->assertOk();
        $after = $this->getJson($detail)->assertOk();
        $this->assertEqualsCanonicalizing([$original, $edited], $after->json('vehicle_compatibilities'));
        $this->assertNotSame($fresh->json('revision'), $after->json('revision'));
        $this->assertSame($after->json('revision'), $updated->json('vehicle_compatibilities_revision'));
    }

    /** Una cola externa al reset no puede operar con el mismo ID de una carga distinta. */
    public function test_old_job_cannot_change_an_import_id_reused_after_reset(): void
    {
        $this->enable_extension();
        Queue::fake([ImportVehicleCompatibility::class]);
        Storage::fake('local');

        $id = $this->post('/api/vehicle-compatibility-imports', ['file' => $this->excel_upload()], ['Accept' => 'application/json'])
            ->assertStatus(202)->json('id');
        $old_job = Queue::pushed(ImportVehicleCompatibility::class)->first();
        $new_path = 'vehicle-compatibility-imports/otra-planilla.xlsx';
        Storage::disk('local')->put($new_path, 'Planilla nueva');
        DB::table('vehicle_compatibility_imports')->where('id', $id)->update(['file_path' => $new_path]);

        $this->app->call([$old_job, 'handle']);
        $old_job->failed(new \RuntimeException('Fallo anterior al reset.'));

        Storage::disk('local')->assertExists($new_path);
        $this->getJson("/api/vehicle-compatibility-imports/{$id}")->assertOk()
            ->assertJsonPath('status', 'queued')->assertJsonPath('processed', 0);
    }

    /** Las rutas nuevas sólo ven artículos e importaciones del dueño autenticado. */
    public function test_foreign_records_are_not_visible_to_the_current_owner(): void
    {
        $this->enable_extension();
        $article = Article::query()->where('user_id', auth()->id())->firstOrFail();
        $foreign_owner = User::factory()->create();
        DB::table('articles')->where('id', $article->id)->update(['user_id' => $foreign_owner->id]);
        $this->getJson("/api/article/{$article->id}/vehicle-compatibilities")->assertNotFound();
        $this->getJson('/api/vehicle-compatibility-imports/987654321')->assertNotFound();
    }

    /** Asigna la extensión únicamente al comerciante ficticio del test. */
    private function enable_extension(): void
    {
        $extension = ExtencionEmpresa::where('slug', 'compatibilidad_vehiculos')->first();
        if ($extension === null) {
            $extension = new ExtencionEmpresa();
            $extension->slug = 'compatibilidad_vehiculos';
            $extension->name = 'Compatibilidad de vehículos';
            $extension->save();
        }

        auth()->user()->extencions()->syncWithoutDetaching([$extension->id]);
    }

    /**
     * Genera un Excel de tres filas para probar normalización, código textual y errores por fila.
     * @return UploadedFile
     */
    private function excel_upload(): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            ['Código interno', 'Código proveedor', 'Marca', 'Modelo', 'Año desde', 'Año hasta', 'Observación'],
            [null, null, ' Ford ', 'Focus', 2010, 2014, 'Motor 2.0'],
            [null, null, 'Ford', 'Focus', 2010, 2014, null],
            [null, null, 'FÓRD', 'Focus', 2011, 2012, null],
        ]);
        $sheet->setCellValueExplicit('A2', '00077201', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A3', '00077299', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('B4', '00077202', DataType::TYPE_STRING);

        $temporary = tmpfile();
        $path = stream_get_meta_data($temporary)['uri'];
        (new Xlsx($spreadsheet))->save($path);
        $content = file_get_contents($path);
        fclose($temporary);

        return UploadedFile::fake()->createWithContent('compatibilidades.xlsx', $content);
    }

    /**
     * Construye una fila con extremos inclusivos y comentario opcional.
     * @return array
     */
    private function compatibility(): array
    {
        return ['brand' => 'Ford', 'model' => 'Focus', 'version' => null, 'year_from' => 2010, 'year_to' => 2014, 'observation' => null];
    }

    /**
     * Construye el payload de artículo usado por el formulario.
     * @param array $overrides
     * @return array
     */
    private function article_payload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Repuesto prueba de compatibilidad',
            'cost' => 100, 'iva_id' => 2, 'aplicar_iva' => 1,
            'apply_provider_percentage_gain' => 0, 'cost_in_dollars' => 0, 'provider_cost_in_dollars' => 0,
            'online' => 0, 'in_offer' => 0, 'precio_pausado' => 0, 'default_in_vender' => 0,
            'personalizar_price_en_vender' => 0, 'omitir_en_lista_pdf' => 0, 'mercado_libre' => 0,
            'disponible_tienda_nube' => 0, 'requires_shipping' => 0, 'free_shipping' => 0, 'es_insumo' => 0,
            'featured' => 0, 'price_types' => [], 'price_type_monedas' => [], 'tags' => [],
            'addresses' => [], 'childrens' => [],
        ], $overrides);
    }
}
