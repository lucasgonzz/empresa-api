<?php

namespace Tests\Feature\Autopartes;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * CA3 — versión (motor) opcional en las compatibilidades: Excel con y sin columna `version`, guardado y lectura
 * de la ficha, unicidad garantizada por la base y revisión estable.
 *
 * Antes de implementar fallan por columna/tabla inexistente (vehicle_version_id, vehicle_versions) y por la
 * clave `version` ausente en el detalle de la ficha.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class VehicleVersionCompatibilityTest extends AutopartesTestCase
{
    /**
     * Habilita la extensión: todo lo de este archivo es del comercio con Autopartes.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enable_extension();
    }

    /**
     * Filas de la ficha tal como las devuelve el detalle, en orden de carga.
     *
     * @param int $article_id
     * @return array
     */
    private function detail_rows(int $article_id): array
    {
        return $this->getJson("/api/article/{$article_id}/vehicle-compatibilities")->assertOk()->json('vehicle_compatibilities');
    }

    /**
     * CA3 — un Excel sin columna `version` deja exactamente las filas de hoy: versión 0 (todas), ninguna versión
     * creada y `version: null` en el detalle, con las claves en el orden del contrato.
     *
     * @return void
     */
    public function test_excel_sin_version_importa_como_antes(): void
    {
        $this->fake_imports();
        $article = $this->make_article('Parrilla Focus', ['sku' => 'FORD-1']);
        $file = $this->excel_upload(
            ['Código interno', 'Marca', 'Modelo', 'Año desde', 'Año hasta', 'Observación'],
            [['FORD-1', ' Ford ', 'Focus', 2010, 2014, 'Motor 2.0'], ['FORD-1', 'Ford', 'Focus', 2011, 2012, null]]
        );

        $import_id = $this->upload_and_run('/api/vehicle-compatibility-imports', $file);

        $status = $this->import_status($import_id);
        $this->assertSame('completed', $status['status']);
        $this->assertSame(2, $status['processed']);
        $this->assertSame(2, $status['imported']);
        $this->assertSame([], $status['errors']);
        $this->assertSame([0, 0], array_map('intval', DB::table('article_vehicle_compatibilities')
            ->where('article_id', $article->id)->orderBy('id')->pluck('vehicle_version_id')->all()));
        $this->assertSame(0, DB::table('vehicle_versions')->where('user_id', $this->owner_id())->count());
        $this->assertSame([
            ['brand' => 'Ford', 'model' => 'Focus', 'version' => null, 'year_from' => 2010, 'year_to' => 2014, 'observation' => 'Motor 2.0'],
            ['brand' => 'Ford', 'model' => 'Focus', 'version' => null, 'year_from' => 2011, 'year_to' => 2012, 'observation' => null],
        ], $this->detail_rows($article->id));
    }

    /**
     * CA3 — con columna `version`: «Gol / 1.6 8V / 2008 / 2012» y «Gol / (vacía) / 2008 / 2012» del mismo artículo
     * dejan 2 compatibilidades (versión creada con normalized_name '1.6 8v' y versión 0). Reimportar el mismo
     * archivo —o escribir la versión con otro caso o espacios— no duplica nada.
     *
     * @return void
     */
    public function test_excel_con_version_crea_y_asigna_sin_duplicar(): void
    {
        $this->fake_imports();
        $article = $this->make_article('Filtro Gol', ['sku' => 'VW-1']);
        $headers = ['Código interno', 'Marca', 'Modelo', 'Versión', 'Año desde', 'Año hasta'];
        $rows = [
            ['VW-1', 'Volkswagen', 'Gol', '1.6 8V', 2008, 2012],
            ['VW-1', 'Volkswagen', 'Gol', null, 2008, 2012],
        ];

        $first = $this->upload_and_run('/api/vehicle-compatibility-imports', $this->excel_upload($headers, $rows));
        $this->assertSame(2, $this->import_status($first)['imported']);

        $version = DB::table('vehicle_versions')->where('user_id', $this->owner_id())->first();
        $this->assertNotNull($version, 'La versión de la planilla se crea en el catálogo.');
        $this->assertSame('1.6 8v', $version->normalized_name);
        $this->assertSame('1.6 8V', $version->name);
        $gol_id = DB::table('vehicle_models')->where('user_id', $this->owner_id())->where('normalized_name', 'gol')->value('id');
        $this->assertSame((int) $gol_id, (int) $version->vehicle_model_id);

        $fitments = DB::table('article_vehicle_compatibilities')->where('article_id', $article->id)->orderBy('vehicle_version_id')->get();
        $this->assertCount(2, $fitments);
        $this->assertSame([0, (int) $version->id], $fitments->pluck('vehicle_version_id')->map(function ($id) {
            return (int) $id;
        })->all());

        // Reimportar el mismo archivo no duplica.
        $this->upload_and_run('/api/vehicle-compatibility-imports', $this->excel_upload($headers, $rows));
        $this->assertSame(2, DB::table('article_vehicle_compatibilities')->where('article_id', $article->id)->count());
        $this->assertSame(1, DB::table('vehicle_versions')->where('user_id', $this->owner_id())->count());

        // La misma versión escrita con otro caso y espacios de más es la misma versión.
        $rows[0][3] = ' 1.6  8v ';
        $this->upload_and_run('/api/vehicle-compatibility-imports', $this->excel_upload($headers, $rows));
        $this->assertSame(2, DB::table('article_vehicle_compatibilities')->where('article_id', $article->id)->count());
        $this->assertSame(1, DB::table('vehicle_versions')->where('user_id', $this->owner_id())->count());

        $this->assertSame([
            ['brand' => 'Volkswagen', 'model' => 'Gol', 'version' => '1.6 8V', 'year_from' => 2008, 'year_to' => 2012, 'observation' => null],
            ['brand' => 'Volkswagen', 'model' => 'Gol', 'version' => null, 'year_from' => 2008, 'year_to' => 2012, 'observation' => null],
        ], $this->detail_rows($article->id));
    }

    /**
     * El encabezado `Motor` es un sinónimo de `Versión` en la planilla.
     *
     * @return void
     */
    public function test_la_columna_motor_equivale_a_version(): void
    {
        $this->fake_imports();
        $article = $this->make_article('Bujía Palio', ['sku' => 'FIAT-1']);
        $file = $this->excel_upload(
            ['Código interno', 'Marca', 'Modelo', 'Motor', 'Año desde', 'Año hasta'],
            [['FIAT-1', 'Fiat', 'Palio', '1.3 Fire', 2004, 2009]]
        );

        $import_id = $this->upload_and_run('/api/vehicle-compatibility-imports', $file);

        $this->assertSame(1, $this->import_status($import_id)['imported']);
        $this->assertSame(
            [['brand' => 'Fiat', 'model' => 'Palio', 'version' => '1.3 Fire', 'year_from' => 2004, 'year_to' => 2009, 'observation' => null]],
            $this->detail_rows($article->id)
        );
    }

    /**
     * CA3 — guardar una fila con `version: '1.6 8V'` desde la ficha la devuelve en el GET; la versión vacía o
     * con sólo espacios es «todas» (null); cambiarla por PUT la reemplaza.
     *
     * @return void
     */
    public function test_ficha_guarda_y_devuelve_la_version(): void
    {
        $rows = [
            $this->compat_row('Volkswagen', 'Gol', '1.6 8V', 2008, 2012, 'Motor 1.6'),
            $this->compat_row('Volkswagen', 'Gol', null, 2008, 2012),
            $this->compat_row('Volkswagen', 'Polo', '   ', 2010, 2012),
        ];
        $id = $this->postJson('/api/article', $this->article_payload(['vehicle_compatibilities' => $rows]))
            ->assertCreated()->json('model.id');

        $expected = [
            $this->compat_row('Volkswagen', 'Gol', '1.6 8V', 2008, 2012, 'Motor 1.6'),
            $this->compat_row('Volkswagen', 'Gol', null, 2008, 2012),
            $this->compat_row('Volkswagen', 'Polo', null, 2010, 2012),
        ];
        $this->assertEqualsCanonicalizing($expected, $this->detail_rows($id));

        $version = DB::table('vehicle_versions')->where('user_id', $this->owner_id())->first();
        $this->assertSame('1.6 8v', $version->normalized_name);
        $this->assertSame(1, DB::table('vehicle_versions')->where('user_id', $this->owner_id())->count());

        $this->putJson("/api/article/{$id}", $this->article_payload([
            'id' => $id,
            'vehicle_compatibilities' => [$this->compat_row('Volkswagen', 'Gol', '1.4', 2008, 2012)],
        ]))->assertOk();
        $this->assertSame([$this->compat_row('Volkswagen', 'Gol', '1.4', 2008, 2012)], $this->detail_rows($id));
    }

    /**
     * Dos filas iguales salvo por el caso o los espacios de la versión son la misma fila; con una versión
     * distinta (o sin versión) son filas distintas.
     *
     * @return void
     */
    public function test_la_ficha_deduplica_por_version_normalizada(): void
    {
        $id = $this->postJson('/api/article', $this->article_payload(['vehicle_compatibilities' => [
            $this->compat_row('Ford', 'Focus', '2.0 Duratec', 2010, 2014),
            $this->compat_row('Ford', 'Focus', ' 2.0   duratec ', 2010, 2014),
            $this->compat_row('Ford', 'Focus', '1.6', 2010, 2014),
            $this->compat_row('Ford', 'Focus', null, 2010, 2014),
        ]]))->assertCreated()->json('model.id');

        $this->assertCount(3, $this->detail_rows($id));
        $this->assertSame(3, DB::table('article_vehicle_compatibilities')->where('article_id', $id)->count());
        $this->assertSame(2, DB::table('vehicle_versions')->where('user_id', $this->owner_id())->count());
    }

    /**
     * Una versión de más de 80 caracteres es un 422 y no crea el artículo.
     *
     * @return void
     */
    public function test_version_demasiado_larga_da_422(): void
    {
        $this->postJson('/api/article', $this->article_payload([
            'name' => 'Artículo con versión inválida',
            'vehicle_compatibilities' => [$this->compat_row('Ford', 'Focus', str_repeat('V', 81), 2010, 2014)],
        ]))->assertUnprocessable();

        $this->assertDatabaseMissing('articles', ['name' => 'Artículo con versión inválida']);
    }

    /**
     * CA3 — insertar dos veces la misma fila «todas las versiones» falla por el único: la base lo garantiza.
     * Con una versión distinta (o la misma fila en otro artículo) sí se puede.
     *
     * @return void
     */
    public function test_la_base_impide_duplicar_todas_las_versiones(): void
    {
        $article = $this->make_article('Amortiguador Gol');
        $other = $this->make_article('Otro amortiguador Gol');
        $model_id = $this->make_model($this->make_brand('Volkswagen'), 'Gol');
        $version_id = $this->make_version($model_id, '1.6 8V');
        $this->add_fitment($article->id, $model_id, 2008, 2012);

        // Una versión concreta y otro artículo conviven con la fila «todas».
        $this->add_fitment($article->id, $model_id, 2008, 2012, $version_id);
        $this->add_fitment($other->id, $model_id, 2008, 2012);

        $duplicate = [
            'user_id' => $this->owner_id(), 'article_id' => $article->id, 'vehicle_model_id' => $model_id,
            'vehicle_version_id' => 0, 'year_from' => 2008, 'year_to' => 2012,
            'observation' => null, 'created_at' => now(), 'updated_at' => now(),
        ];
        $this->assertSame(0, DB::table('article_vehicle_compatibilities')->insertOrIgnore($duplicate));
        $this->assertSame(2, DB::table('article_vehicle_compatibilities')->where('article_id', $article->id)->count());

        $this->expectException(QueryException::class);
        DB::table('article_vehicle_compatibilities')->insert($duplicate);
    }

    /**
     * La revisión de un artículo sin versiones no cambia respecto de la de hoy (una ficha abierta antes del
     * deploy no da 409 al guardar) y la versión cuenta en la revisión.
     *
     * @return void
     */
    public function test_la_revision_sin_versiones_no_cambia_y_con_version_si(): void
    {
        $id = $this->postJson('/api/article', $this->article_payload([
            'vehicle_compatibilities' => [$this->compat_row('Ford', 'Focus', null, 2010, 2014)],
        ]))->assertCreated()->json('model.id');

        $model_id = (int) DB::table('article_vehicle_compatibilities')->where('article_id', $id)->value('vehicle_model_id');
        $previous_revision = hash('sha256', json_encode([[$model_id, 2010, 2014, null]]));
        $detail = $this->getJson("/api/article/{$id}/vehicle-compatibilities")->assertOk();
        $this->assertSame($previous_revision, $detail->json('revision'), 'Sin versiones la revisión es la de siempre.');

        // Una ficha abierta antes del deploy guarda con la revisión vieja y no da 409.
        $this->putJson("/api/article/{$id}", $this->article_payload([
            'id' => $id,
            'vehicle_compatibilities' => [$this->compat_row('Ford', 'Focus', null, 2010, 2014)],
            'vehicle_compatibilities_revision' => $previous_revision,
        ]))->assertOk();

        // Con versión, la revisión es otra, y distinta para cada versión.
        $this->putJson("/api/article/{$id}", $this->article_payload([
            'id' => $id,
            'vehicle_compatibilities' => [$this->compat_row('Ford', 'Focus', '2.0', 2010, 2014)],
        ]))->assertOk();
        $with_version = $this->getJson("/api/article/{$id}/vehicle-compatibilities")->assertOk()->json('revision');
        $this->assertNotSame($previous_revision, $with_version);

        $this->putJson("/api/article/{$id}", $this->article_payload([
            'id' => $id,
            'vehicle_compatibilities' => [$this->compat_row('Ford', 'Focus', '1.6', 2010, 2014)],
        ]))->assertOk();
        $other_version = $this->getJson("/api/article/{$id}/vehicle-compatibilities")->assertOk()->json('revision');
        $this->assertNotSame($with_version, $other_version);
    }
}
