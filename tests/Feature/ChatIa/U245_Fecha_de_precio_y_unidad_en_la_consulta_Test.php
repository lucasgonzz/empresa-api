<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Models\Article;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261205, unidad U7 (problemas F6 y F9, media y baja) — `consultar_stock_de_articulos` dice la
 * fecha del último cambio de precio y la unidad de medida del artículo.
 *
 * 🔴 LOS CASOS REALES (04/12/2026): (F6) una persona preguntó «¿cuándo se actualizó el precio de este artículo?» y el
 * asistente no pudo contestar: la columna `articles.final_price_updated_at` existe, pero la consulta de stock no la
 * traía (sólo `consultar_datos` con `campos` explícitos). (F9) preguntaron «¿en qué unidad está cargado?» y el asistente
 * mandó a revisar la ficha: ninguna consulta de artículo devolvía `unidad_medida_id` → `unidad_medidas.name`.
 *
 * Contrato: lo nuevo va AL FINAL de la fila (los tests U214 y 122 fijan el orden de las primeras claves):
 * `precio_actualizado` (`d/m/Y H:i`, o null si nunca se registró) y `unidad_medida` (nombre, o null si no tiene).
 *
 * Ningún test sale a la red. IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados.
 *
 * @group chat-ia
 */
class U245_Fecha_de_precio_y_unidad_en_la_consulta_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
    }

    /**
     * Un artículo activo del dueño con el precio dado.
     *
     * @param  string  $nombre
     * @return Article
     */
    protected function crear_articulo_u245($nombre)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 1500,
            'cost'        => 700,
            'stock'       => 12,
            'iva_id'      => 2,
        ]);
    }

    /**
     * CA23: el artículo con fecha de precio y unidad trae `precio_actualizado` = «20/11/2026 10:30» y `unidad_medida` =
     * «Kilo» como ÚLTIMAS claves de la fila; el que no tiene ni fecha ni unidad trae las dos en null. Las primeras claves
     * de siempre no se mueven. Por id y por búsqueda la fila es la misma.
     *
     * @test
     */
    public function la_fila_trae_fecha_de_precio_y_unidad()
    {
        $kilo = UnidadMedida::create(['name' => 'Kilo U245']);

        $con_datos = $this->crear_articulo_u245('Harina U245 con fecha y kilo');
        $sin_datos = $this->crear_articulo_u245('Azucar U245 sin fecha ni unidad');

        DB::table('articles')->where('id', $con_datos->id)->update(['final_price_updated_at' => '2026-11-20 10:30:00', 'unidad_medida_id' => $kilo->id]);
        DB::table('articles')->where('id', $sin_datos->id)->update(['final_price_updated_at' => null, 'unidad_medida_id' => null]);

        $fila = ConsultasSistemaIaHelper::stock_de_articulos((int) $this->dueno->id, '', (int) $con_datos->id)[0];

        $claves = array_keys($fila);

        $this->assertSame(['id', 'nombre', 'codigo', 'precio', 'stock', 'tiene_imagen'], array_slice($claves, 0, 6), 'Las primeras claves no cambian.');

        $this->assertArrayHasKey('precio_actualizado', $fila, 'La fila trae la fecha del último cambio de precio: ' . json_encode($claves));
        $this->assertArrayHasKey('unidad_medida', $fila, 'La fila trae la unidad de medida: ' . json_encode($claves));
        $this->assertSame('20/11/2026 10:30', $fila['precio_actualizado']);
        $this->assertSame('Kilo U245', $fila['unidad_medida']);
        $this->assertSame(['precio_actualizado', 'unidad_medida'], array_slice($claves, -2), 'Lo nuevo va al final de la fila.');

        $por_busqueda = ConsultasSistemaIaHelper::stock_de_articulos((int) $this->dueno->id, 'Harina U245 con fecha y kilo');

        $this->assertCount(1, $por_busqueda);
        $this->assertSame($fila, $por_busqueda[0], 'Por id y por búsqueda la fila es la misma.');

        $vacia = ConsultasSistemaIaHelper::stock_de_articulos((int) $this->dueno->id, '', (int) $sin_datos->id)[0];

        $this->assertArrayHasKey('precio_actualizado', $vacia, json_encode(array_keys($vacia)));
        $this->assertArrayHasKey('unidad_medida', $vacia, json_encode(array_keys($vacia)));
        $this->assertNull($vacia['precio_actualizado'], 'Sin fecha registrada: null, no una fecha inventada.');
        $this->assertNull($vacia['unidad_medida'], 'Sin unidad cargada: null.');
        $this->assertSame(['precio_actualizado', 'unidad_medida'], array_slice(array_keys($vacia), -2));
    }

    /**
     * CA24: la descripción de la herramienta que ve el modelo explica las dos claves nuevas (qué es cada una y qué
     * decir si es null).
     *
     * @test
     */
    public function la_descripcion_lo_dice()
    {
        $descripcion = '';

        foreach ((new AsistenteIaService())->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === 'consultar_stock_de_articulos') {
                $descripcion = (string) $herramienta['description'];
            }
        }

        $this->assertNotSame('', $descripcion, 'consultar_stock_de_articulos está entre las herramientas de lectura.');
        $this->assertTrue(strpos($descripcion, 'precio_actualizado') !== false, 'La descripción explica `precio_actualizado`.');
        $this->assertTrue(strpos($descripcion, 'unidad_medida') !== false, 'La descripción explica `unidad_medida`.');
    }
}
