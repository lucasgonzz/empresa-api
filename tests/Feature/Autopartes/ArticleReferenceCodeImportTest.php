<?php

namespace Tests\Feature\Autopartes;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * CA8 — importador de equivalencias por Excel (POST article-reference-code-imports): modo agregar con errores
 * por fila, modo reemplazar que conserva los vínculos manuales y lo cargado por la misma planilla.
 *
 * El estado se lee por el mismo endpoint de las compatibilidades (GET vehicle-compatibility-imports/{id}).
 *
 * Antes de implementar fallan por ruta inexistente (404) y tabla inexistente (article_reference_codes).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class ArticleReferenceCodeImportTest extends AutopartesTestCase
{
    /** Endpoint de la planilla de equivalencias. */
    const ENDPOINT = '/api/article-reference-code-imports';

    /** Encabezados de la planilla de equivalencias. */
    const HEADERS = ['Código interno', 'Código proveedor', 'Referencias'];

    /**
     * Habilita la extensión y prepara las colas y el disco falsos.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enable_extension();
        $this->fake_imports();
    }

    /**
     * Crea un artículo con código interno.
     *
     * @param string $sku
     * @param string $name
     * @return Article
     */
    private function article_with_sku(string $sku, string $name): Article
    {
        return $this->make_article($name, ['sku' => $sku]);
    }

    /**
     * Deja a A con un vínculo manual (EQ-, source link, vía endpoint) y un código manual «OLD1», ambos con fecha
     * de alta anterior a cualquier planilla.
     *
     * @param Article $a
     * @param Article $partner Artículo con el que se vincula A.
     * @return void
     */
    private function give_a_link_and_a_manual_code(Article $a, Article $partner): void
    {
        $this->postJson("/api/article/{$a->id}/equivalents", ['article_id' => $partner->id])->assertOk();
        $this->postJson("/api/article/{$a->id}/reference-codes", ['code' => 'OLD1'])->assertCreated();
        // El modo reemplazar sólo toca lo anterior a la planilla: se retroceden las altas de A una hora.
        DB::table('article_reference_codes')->where('article_id', $a->id)
            ->update(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    }

    /**
     * Normalizados de A sin el EQ- (que depende del id de la fila).
     *
     * @param int $article_id
     * @return array
     */
    private function codes_without_link(int $article_id): array
    {
        return array_values(array_filter($this->normalized_codes($article_id), function ($code) {
            return strpos($code, 'eq') !== 0;
        }));
    }

    /**
     * CA8 modo agregar — A tenía «OLD1» (manual) y un EQ- (link); la planilla trae A «5U0 413 031; 1J0 413 031»,
     * B «5U0413031», una fila con código inexistente y una sin referencias: A queda con 4 códigos, B con 1,
     * imported = 2, errors con las dos filas correctas (número de fila del Excel) y estado completed.
     *
     * @return void
     */
    public function test_modo_agregar_con_errores_por_fila(): void
    {
        $a = $this->article_with_sku('ART-A', 'Pieza A');
        $b = $this->article_with_sku('ART-B', 'Pieza B');
        $c = $this->article_with_sku('ART-C', 'Pieza C');
        $partner = $this->article_with_sku('ART-E', 'Pieza E');
        $this->give_a_link_and_a_manual_code($a, $partner);

        $file = $this->excel_upload(self::HEADERS, [
            ['ART-A', null, '5U0 413 031; 1J0 413 031'],
            ['ART-B', null, '5U0413031,'],
            ['ART-NOPE', null, '9X9'],
            ['ART-C', null, null],
        ]);
        $import_id = $this->upload_and_run(self::ENDPOINT, $file, ['mode' => 'add']);

        $this->assertDatabaseHas('vehicle_compatibility_imports', ['id' => $import_id, 'kind' => 'reference_codes', 'mode' => 'add']);
        $status = $this->import_status($import_id);
        $this->assertSame('completed', $status['status']);
        $this->assertSame(4, $status['processed']);
        $this->assertSame(2, $status['imported']);
        $this->assertSame([
            ['row' => 4, 'message' => 'No encontramos un artículo con el código indicado.'],
            ['row' => 5, 'message' => 'La fila no trae referencias'],
        ], $status['errors']);

        $this->assertCount(4, $this->normalized_codes($a->id));
        $this->assertSame(['1j0413031', '5u0413031', 'old1'], $this->codes_without_link($a->id));
        $this->assertSame(['5u0413031'], $this->normalized_codes($b->id));
        $this->assertSame([], $this->normalized_codes($c->id));

        $imported = DB::table('article_reference_codes')->where('article_id', $a->id)->where('source', 'import')->pluck('code')->all();
        sort($imported);
        $this->assertSame(['1J0 413 031', '5U0 413 031'], $imported);
        $this->assertSame('import', DB::table('article_reference_codes')->where('article_id', $b->id)->value('source'));

        // Ahora A y B son equivalentes por el número de pieza cargado; E ya lo era por el vínculo previo.
        $equivalent_ids = array_map('intval', array_column(
            $this->getJson("/api/article/{$a->id}/equivalences")->assertOk()->json('equivalents'),
            'article_id'
        ));
        sort($equivalent_ids);
        $this->assertSame($this->sorted_ids([$b->id, $partner->id]), $equivalent_ids);
    }

    /**
     * Agregar es idempotente: reimportar la misma planilla no duplica códigos ni cuenta errores nuevos, y lo que
     * el artículo ya tenía cargado a mano no se pisa.
     *
     * @return void
     */
    public function test_modo_agregar_es_idempotente(): void
    {
        $a = $this->article_with_sku('ART-A', 'Pieza A');
        $this->add_code($a->id, '5U0 413 031', 'manual');
        $rows = [['ART-A', null, '5U0-413-031; 1J0 413 031']];

        $first = $this->upload_and_run(self::ENDPOINT, $this->excel_upload(self::HEADERS, $rows));
        $second = $this->upload_and_run(self::ENDPOINT, $this->excel_upload(self::HEADERS, $rows));

        $this->assertSame(1, $this->import_status($first)['imported']);
        $this->assertSame(1, $this->import_status($second)['imported']);
        $this->assertSame([], $this->import_status($second)['errors']);
        $this->assertSame(['1j0413031', '5u0413031'], $this->normalized_codes($a->id));
        $this->assertSame('manual', DB::table('article_reference_codes')->where('article_id', $a->id)->where('normalized_code', '5u0413031')->value('source'));
        $this->assertDatabaseHas('vehicle_compatibility_imports', ['id' => $first, 'kind' => 'reference_codes', 'mode' => 'add']);
    }

    /**
     * Una fila con más de 50 referencias es un error de fila y no carga ninguna; también cuenta el tope del
     * artículo; las referencias se separan por coma o punto y coma.
     *
     * @return void
     */
    public function test_mas_de_50_referencias_es_error_de_fila(): void
    {
        $a = $this->article_with_sku('ART-A', 'Pieza A');
        $b = $this->article_with_sku('ART-B', 'Pieza B');
        $many = [];
        for ($position = 1; $position <= 51; $position++) {
            $many[] = 'REF' . $position;
        }

        $import_id = $this->upload_and_run(self::ENDPOINT, $this->excel_upload(self::HEADERS, [
            ['ART-A', null, implode(';', $many)],
            ['ART-B', null, 'UNO-1, DOS-2; TRES-3'],
        ]));

        $status = $this->import_status($import_id);
        $this->assertSame('completed', $status['status']);
        $this->assertSame(1, $status['imported']);
        $this->assertCount(1, $status['errors']);
        $this->assertSame(2, $status['errors'][0]['row']);
        $this->assertSame([], $this->normalized_codes($a->id));
        $this->assertSame(['dos2', 'tres3', 'uno1'], $this->normalized_codes($b->id));
    }

    /**
     * CA8 modo reemplazar — A con «OLD1» (manual, anterior) y un EQ- (link): la planilla trae A «NEW1» en una
     * fila y A «NEW2» en otra. A queda con el EQ-, NEW1 y NEW2 (sin OLD1); lo de otro artículo no se toca.
     *
     * @return void
     */
    public function test_modo_reemplazar_conserva_vinculos_y_filas_del_mismo_archivo(): void
    {
        $a = $this->article_with_sku('ART-A', 'Pieza A');
        $partner = $this->article_with_sku('ART-E', 'Pieza E');
        $bystander = $this->article_with_sku('ART-B', 'Pieza B');
        $this->give_a_link_and_a_manual_code($a, $partner);
        $this->add_code($a->id, 'VIEJA-IMPORT', 'import', null, now()->subHour()->toDateTimeString());
        $this->add_code($bystander->id, 'KEEP1');
        $link_before = DB::table('article_reference_codes')->where('article_id', $a->id)->where('source', 'link')->value('normalized_code');

        $import_id = $this->upload_and_run(self::ENDPOINT, $this->excel_upload(self::HEADERS, [
            ['ART-A', null, 'NEW1'],
            ['ART-A', null, 'NEW2'],
        ]), ['mode' => 'replace']);

        $this->assertDatabaseHas('vehicle_compatibility_imports', ['id' => $import_id, 'kind' => 'reference_codes', 'mode' => 'replace']);
        $status = $this->import_status($import_id);
        $this->assertSame('completed', $status['status']);
        $this->assertSame(2, $status['imported']);
        $this->assertSame([], $status['errors']);

        $expected = [$link_before, 'new1', 'new2'];
        sort($expected);
        $this->assertSame($expected, $this->normalized_codes($a->id));
        $this->assertSame('link', DB::table('article_reference_codes')->where('article_id', $a->id)->where('normalized_code', $link_before)->value('source'));
        $this->assertSame(['keep1'], $this->normalized_codes($bystander->id));
        // El vínculo manual sigue funcionando: E es equivalente de A.
        $this->assertSame([$partner->id], array_map('intval', array_column(
            $this->getJson("/api/article/{$a->id}/equivalences")->assertOk()->json('equivalents'),
            'article_id'
        )));
    }
}
