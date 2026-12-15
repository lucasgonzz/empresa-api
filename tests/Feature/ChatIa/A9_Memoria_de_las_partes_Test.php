<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ValorizacionDeStockIaHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215, agregado de U3 — el turno corre en una cola cuyo memory_limit puede ser 128 MB. Al partir el catálogo se sube el piso con
 * `InstrumentaMemoria` (best effort) y, si no se puede y el total no entra con margen según lo medido, es un error claro que ofrece filtrar o `formato: "sistema"`.
 *
 * @group chat-ia
 */
class A9_Memoria_de_las_partes_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);

        $lote = [];

        for ($i = 1; $i <= 25; $i++) {
            $lote[] = ['name' => 'zz9 ' . sprintf('%03d', $i), 'bar_code' => 'ZZ9' . sprintf('%03d', $i), 'user_id' => $this->dueno->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()];
        }

        DB::table('articles')->insert($lote);
    }

    /** Una subclase con topes chicos y el memory_limit que se le indique (en bytes; -1 = sin límite). */
    protected function helper($limite)
    {
        $clase = new class extends ValorizacionDeStockIaHelper {

            public static $limite = -1;

            protected static function max_filas_de_un_archivo()
            {
                return 10;
            }

            protected static function max_articulos_en_partes()
            {
                return 40;
            }

            protected static function filas_por_parte()
            {
                return 10;
            }

            protected static function memoria_disponible()
            {
                return static::$limite;
            }
        };

        $nombre = get_class($clase);
        $nombre::$limite = $limite;

        return $nombre;
    }

    protected function exportar($clase)
    {
        list($c, $a) = $this->vuelta('excel de todos los artículos');

        return $clase::exportar_excel((int) $this->dueno->id, $c, $a, ['columnas' => ['nombre', 'codigo']]);
    }

    /** 🔴 Con un memory_limit de 64 MB que no se puede subir, partir el catálogo da un error claro que ofrece filtrar o el formato sistema, y no arma archivos. */
    public function test_sin_memoria_suficiente_es_un_error_que_ofrece_filtrar_o_el_formato_sistema()
    {
        $r = $this->exportar($this->helper(64 * 1048576));

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('memoria', mb_strtolower($r['error']));
        $this->assertStringContainsString('sistema', $r['error']);
        $this->assertStringContainsString('filtrar', $r['error']);
        $this->assertSame(0, \App\Models\AiArchivo::where('user_id', $this->dueno->id)->count());
    }

    /** Con memoria de sobra (o sin límite) sale en partes como siempre. */
    public function test_con_memoria_de_sobra_sale_en_partes()
    {
        $this->assertSame(3, (int) $this->exportar($this->helper(-1))['partes']);
        $this->assertSame(3, (int) $this->exportar($this->helper(512 * 1048576))['partes']);
    }

    /** El helper intenta subir el piso a 512M con el mecanismo que ya existe (la base devuelve lo que quedó vigente). */
    public function test_la_implementacion_base_usa_el_mecanismo_de_instrumenta_memoria()
    {
        $m = new \ReflectionMethod(ValorizacionDeStockIaHelper::class, 'memoria_disponible');
        $m->setAccessible(true);

        $antes = ini_get('memory_limit');

        // PHP no deja bajar el límite por debajo de lo que el proceso ya usa: en una corrida larga (la carpeta entera) este caso se prueba solo, no acá.
        if (memory_get_usage(true) > 200 * 1048576) {
            $this->markTestSkipped('El proceso ya usa más de 200 MB: el límite de prueba (256M) no se puede fijar. Corre completo con --filter A9_Memoria.');
        }

        try {
            ini_set('memory_limit', '256M');

            $vigente = $m->invoke(null);

            $this->assertGreaterThanOrEqual(256 * 1048576, $vigente);
            $this->assertSame((int) (512 * 1048576), (int) $vigente, 'Se subió al piso de 512M (si el entorno lo permite).');
        } finally {
            ini_set('memory_limit', $antes);
        }
    }
}
