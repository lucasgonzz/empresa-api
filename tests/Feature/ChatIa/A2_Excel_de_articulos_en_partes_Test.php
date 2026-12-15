<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ValorizacionDeStockIaHelper;
use App\Models\AiArchivo;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215 (A2, U3) — el Excel de artículos de un catálogo grande sale en PARTES, sin repetidos ni faltantes.
 *
 * 🔴 EL CASO REAL (Ferre Total, conv 169, msgs 1138–1141): Pablo pidió «descargar un listado general de artículos». El Excel de artículos
 * tiene un tope de 15.000 filas y corta con error: con 15.043 artículos el asistente dividió el pedido por «contiene la letra A» y «contiene la
 * letra B», con miles de repetidos, y afirmó que entre los dos estaban los 15.043 sin comprobarlo (los que no llevan ni A ni B no estaban).
 *
 * Lo que fija este archivo (CA13 y CA14 del PLAN):
 *  - CA13  15.043 artículos → 2 archivos de 7.522 y 7.521 filas; leídos de vuelta, la unión son los 15.043 códigos, sin repetidos ni faltantes
 *          (incluidos los que no llevan ni A ni B);
 *  - CA14  con hasta 15.000 la respuesta es la de hoy (`link`, sin `archivos`); con más del techo de las partes, un error que nombra
 *          `formato: "sistema"` y ningún archivo (acá el techo se baja con una subclase: no se insertan 60.000 filas);
 *  - el reparto parejo en partes más chicas y la falla de una parte (no se entrega un listado incompleto como completo).
 *
 * El helper reparte con TRES topes que se leen con `static::` (el de un archivo, el de las partes y el de filas por parte): la subclase de
 * abajo los baja para probar el reparto y el error sin sembrar miles de filas. PHP 7.4.
 *
 * @group chat-ia
 */
class A2_Excel_de_articulos_en_partes_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Siembra `$cantidad` artículos del dueño, sin ninguna letra A ni B en el nombre (el caso que el asistente dejaba afuera), con código
     * `ZZ2` + 5 dígitos. Inserta de a 500 y con pocas columnas.
     *
     * @param  int  $cantidad
     * @return void
     */
    protected function sembrar_articulos($cantidad)
    {
        $lote = [];

        for ($i = 1; $i <= $cantidad; $i++) {

            $lote[] = [
                'name'       => 'zz2 ' . sprintf('%05d', $i),
                'bar_code'   => 'ZZ2' . sprintf('%05d', $i),
                'user_id'    => $this->dueno->id,
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (count($lote) === 500 || $i === $cantidad) {
                DB::table('articles')->insert($lote);
                $lote = [];
            }
        }
    }

    /**
     * Llama a la herramienta por el despacho real del bucle (o por la clase indicada) y devuelve el cuerpo decodificado.
     *
     * @param  array  $input
     * @param  string|null  $clase  Una subclase de ValorizacionDeStockIaHelper para bajar los topes; null = el despacho real.
     * @return array
     */
    protected function exportar(array $input, $clase = null)
    {
        list($conversation, $assistant) = $this->vuelta('pasame un listado general de artículos en excel');

        if (!is_null($clase)) {
            return $clase::exportar_excel((int) $this->dueno->id, $conversation, $assistant, $input);
        }

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type' => 'tool_use', 'id' => 'toolu_partes_' . uniqid(), 'name' => 'exportar_articulos_excel', 'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * Una subclase del helper con los topes bajados, para sembrar poco.
     *
     * @param  int  $por_archivo  El techo de un solo archivo.
     * @param  int  $en_partes  El techo de todas las partes juntas.
     * @param  int  $por_parte  Las filas que como mucho tiene una parte.
     * @param  bool  $falla_la_segunda  true = la parte 2 se rompe (para probar que no se entrega incompleto).
     * @return string  El nombre de la clase.
     */
    protected function helper_con_topes($por_archivo, $en_partes, $por_parte, $falla_la_segunda = false)
    {
        $clase = new class extends ValorizacionDeStockIaHelper {

            public static $topes = [10, 20, 10];

            public static $rompe_la_segunda = false;

            protected static function max_filas_de_un_archivo()
            {
                return static::$topes[0];
            }

            protected static function max_articulos_en_partes()
            {
                return static::$topes[1];
            }

            protected static function filas_por_parte()
            {
                return static::$topes[2];
            }

            protected static function guardar_parte($owner_id, $conversation, $assistant_message, array $tabla, $nombre)
            {
                if (static::$rompe_la_segunda && strpos((string) $nombre, 'parte-2') !== false) {
                    return ['ok' => false, 'link' => null, 'error' => 'falló la parte 2 (prueba)'];
                }

                return parent::guardar_parte($owner_id, $conversation, $assistant_message, $tabla, $nombre);
            }
        };

        $nombre = get_class($clase);

        $nombre::$topes            = [$por_archivo, $en_partes, $por_parte];
        $nombre::$rompe_la_segunda = $falla_la_segunda;

        return $nombre;
    }

    /**
     * Los códigos de barras de un archivo, en el orden en que están.
     *
     * @param  string  $link
     * @return array<int, string>
     */
    protected function codigos_del_link($link)
    {
        $uuid = basename((string) parse_url($link, PHP_URL_PATH));

        $archivo = AiArchivo::where('uuid', $uuid)->firstOrFail();

        $hoja = IOFactory::load(Storage::disk(ArchivosDelAgenteIaHelper::DISCO)->path($archivo->path))->getActiveSheet();

        $codigos = [];

        foreach ($hoja->toArray(null, true, true, false) as $i => $fila) {

            // La fila 1 es el encabezado.
            if ($i > 0) {
                $codigos[] = (string) $fila[1];
            }
        }

        return $codigos;
    }

    /**
     * @return int
     */
    protected function archivos()
    {
        return AiArchivo::where('user_id', $this->dueno->id)->count();
    }

    // ---------------------------------------------------------------------
    // CA13 y CA14
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA13: 15.043 artículos (más que los 15.000 de un archivo) salen en 2 archivos de 7.522 y 7.521 filas. Leídos de vuelta, la unión son
     * los 15.043 códigos, 0 repetidos y 0 faltantes, incluidos los que no tienen ni A ni B; el primer archivo tiene los primeros por nombre.
     *
     * @test
     */
    public function ca13_quince_mil_cuarenta_y_tres_articulos_salen_en_dos_archivos_sin_repetidos_ni_faltantes()
    {
        $this->sembrar_articulos(15043);

        $r = $this->exportar(['columnas' => ['nombre', 'codigo']]);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, (int) $r['partes']);
        $this->assertSame(15043, (int) $r['filas'], 'La suma real de las filas de los archivos.');
        $this->assertArrayNotHasKey('link', $r, 'Sin un link suelto: cada parte trae el suyo.');
        $this->assertCount(2, $r['archivos']);
        $this->assertSame(2, $this->archivos());

        $this->assertSame(7522, (int) $r['archivos'][0]['filas']);
        $this->assertSame(7521, (int) $r['archivos'][1]['filas']);

        foreach ($r['archivos'] as $i => $archivo) {
            $this->assertStringContainsString('/asistente/archivo/', $archivo['link']);
            $this->assertStringContainsString('parte-' . ($i + 1) . '-de-2', $archivo['nombre_archivo']);
        }

        $this->assertSame('zz2 00001', $r['archivos'][0]['desde']);
        $this->assertSame('zz2 07522', $r['archivos'][0]['hasta']);
        $this->assertSame('zz2 07523', $r['archivos'][1]['desde']);
        $this->assertSame('zz2 15043', $r['archivos'][1]['hasta']);

        $this->assertStringContainsStringIgnoringCase('todos los links', $r['nota']);

        $primero = $this->codigos_del_link($r['archivos'][0]['link']);
        $segundo = $this->codigos_del_link($r['archivos'][1]['link']);

        $this->assertCount(7522, $primero);
        $this->assertCount(7521, $segundo);

        $union = array_merge($primero, $segundo);

        $this->assertCount(15043, array_unique($union), 'Ni un repetido.');

        $esperados = [];

        for ($i = 1; $i <= 15043; $i++) {
            $esperados[] = 'ZZ2' . sprintf('%05d', $i);
        }

        $this->assertSame([], array_diff($esperados, $union), 'Ni un faltante (los que no tienen ni A ni B tampoco).');
        $this->assertSame([], array_diff($union, $esperados));
    }

    /**
     * 🔴 CA14: con hasta 15.000 artículos la respuesta es la de hoy: un solo archivo con `link` y SIN `archivos`.
     *
     * @test
     */
    public function ca14_hasta_el_techo_de_un_archivo_no_cambia_nada()
    {
        $this->sembrar_articulos(25);

        $r = $this->exportar(['columnas' => ['nombre', 'codigo']]);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('/asistente/archivo/', $r['link']);
        $this->assertArrayNotHasKey('archivos', $r);
        $this->assertArrayNotHasKey('partes', $r);
        $this->assertSame(25, (int) $r['filas']);
        $this->assertSame(1, $this->archivos());

        $this->assertSame(25, count($this->codigos_del_link($r['link'])));
    }

    /**
     * 🔴 CA14: con más artículos que el techo de las partes (60.000 de verdad) el error nombra `formato: "sistema"` (el Excel del Listado, en
     * segundo plano) y no se arma ningún archivo. Acá el techo se baja: 25 artículos, un archivo de hasta 10 y partes de hasta 20 en total.
     *
     * @test
     */
    public function ca14_pasado_el_techo_de_las_partes_ofrece_el_formato_sistema_y_no_arma_nada()
    {
        $this->sembrar_articulos(25);

        $clase = $this->helper_con_topes(10, 20, 10);

        $r = $this->exportar(['columnas' => ['nombre', 'codigo']], $clase);

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('formato', $r['error']);
        $this->assertStringContainsString('sistema', $r['error']);
        $this->assertSame(0, $this->archivos(), 'Ningún archivo.');
    }

    /**
     * El reparto en partes parejas con topes chicos: 25 artículos, un archivo de hasta 10, partes de hasta 10 y techo de 40 → 3 partes de
     * 9, 8 y 8; la unión son los 25, sin repetidos ni faltantes.
     *
     * @test
     */
    public function el_reparto_es_parejo_y_la_union_es_el_total()
    {
        $this->sembrar_articulos(25);

        $clase = $this->helper_con_topes(10, 40, 10);

        $r = $this->exportar(['columnas' => ['nombre', 'codigo']], $clase);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(3, (int) $r['partes']);
        $this->assertSame([9, 8, 8], array_map('intval', array_column($r['archivos'], 'filas')));
        $this->assertSame(25, (int) $r['filas']);

        $union = [];

        foreach ($r['archivos'] as $archivo) {
            $union = array_merge($union, $this->codigos_del_link($archivo['link']));
        }

        $esperados = [];

        for ($i = 1; $i <= 25; $i++) {
            $esperados[] = 'ZZ2' . sprintf('%05d', $i);
        }

        $this->assertSame($esperados, $union, 'En el orden del listado y sin repetir ni faltar.');
    }

    /**
     * Si una parte falla se devuelve el error y NO un listado incompleto presentado como completo: la respuesta no trae `archivos` con links.
     *
     * @test
     */
    public function si_una_parte_falla_no_se_entrega_un_listado_incompleto()
    {
        $this->sembrar_articulos(25);

        $clase = $this->helper_con_topes(10, 40, 10, true);

        $r = $this->exportar(['columnas' => ['nombre', 'codigo']], $clase);

        $this->assertFalse($r['ok']);
        $this->assertArrayNotHasKey('archivos', $r);
        $this->assertArrayNotHasKey('link', $r);
        $this->assertStringContainsString('falló la parte 2', $r['error']);
    }

    /**
     * La descripción de la herramienta ya no promete «hasta 15000» a secas: dice que pasado eso sale en varios archivos.
     *
     * @test
     */
    public function la_descripcion_de_la_herramienta_explica_las_partes()
    {
        $servicio = new AsistenteIaService();

        $descripcion = '';

        foreach ($servicio->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === 'exportar_articulos_excel') {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertStringContainsString('varios archivos', $descripcion);
        $this->assertStringNotContainsString('hasta 15000):', $descripcion, 'El techo de 15.000 ya no es el de la herramienta entera.');
    }
}
