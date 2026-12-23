<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Services\AsistenteIa\Mcp\McpHerramientasHelper;
use App\Models\AiArchivo;
use App\Models\AiConversation;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261214-b, Q1 (alta) — «armame el pedido para comprar a un proveedor en base a los artículos
 * vendidos»: la herramienta `exportar_pedido_de_reposicion`.
 *
 * 🔴 EL CASO REAL (Servian, conv 4, msgs 13–34): Nicolás pidió el pedido de reposición con lo vendido en noviembre, de TODOS los
 * proveedores, «un Excel para cada proveedor» con la cantidad vendida. El asistente le pidió el proveedor de más, listó los
 * artículos en texto, prometió los Excel tres veces con «seguí», cortó dos respuestas por largo y terminó diciendo que no podía:
 * ninguna herramienta arma un pedido por proveedor desde lo vendido (el filtro por proveedor de exportar_articulos_excel trae TODO el
 * catálogo del proveedor, no lo vendido, y exportar_excel obliga al modelo a escribir cada fila).
 *
 * Lo que fija este archivo (CA1–CA7 del PLAN):
 *  - CA1  sin proveedor arma UN Excel por cada proveedor, ordenados por unidades vendidas, con «Sin proveedor» al final;
 *  - CA2  el contenido de cada hoja (columnas, códigos como texto, números como números) y el nombre del archivo;
 *  - CA3  `vendida_menos_stock`;
 *  - CA4  un solo proveedor, y los errores claros (proveedor inexistente, período sin ventas, fechas mal escritas);
 *  - CA5  las unidades son las MISMAS que las del ranking `consultar_articulos_mas_vendidos`;
 *  - CA6  páginas de 15 proveedores;
 *  - CA7  registro (última de las de lectura, en los tres canales, sin `filas`, en el MCP) y permiso de ventas.
 *
 * El escenario (prefijo `zz-r`, dueño propio de EnviosAClientesFixtures, ventas con fecha fija, todo en el mismo mes):
 *   BOBINA (Expoyer, stock -2)      1 u. el 13/11 + 5 u. en una venta BORRADA (no cuentan)
 *   CORREA (Expoyer, stock 0/min 0) 2 u. el 06/11
 *   BUJIA (Taranto, stock 10/min 4) 4 u. el 13/11
 *   FILTRO (sin proveedor)          1 u. el 20/11
 *   CAÑO (Expoyer)                  3 u. el 31/10 23:59 y 1 u. el 01/12 00:00 (fuera de noviembre)
 *   JUNTA (Expoyer)                 sin ventas
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class Q1_Pedido_de_reposicion_por_proveedor_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** El nombre de la herramienta nueva. */
    const HERRAMIENTA = 'exportar_pedido_de_reposicion';

    /** Primer día del período del escenario. */
    const DESDE = '2026-11-01';

    /** Último día del período del escenario. */
    const HASTA = '2026-11-30';

    /** @var array<string, int> Los ids de los artículos del escenario, por clave corta (bobina, correa, bujia, filtro, cano, junta). */
    protected $articulos = [];

    /** @var array<string, \App\Models\Provider> Los proveedores del escenario (expoyer, taranto). */
    protected $proveedores = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);

        $this->armar_escenario();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Un artículo del dueño (insertado directo: sin observers ni cálculos de precio) y su id.
     *
     * @param  string  $nombre
     * @param  string  $codigo_de_barras
     * @param  string|null  $codigo_de_proveedor
     * @param  float|null  $stock
     * @param  float|null  $stock_minimo
     * @param  int|null  $provider_id
     * @return int
     */
    protected function articulo_zzr($nombre, $codigo_de_barras, $codigo_de_proveedor, $stock, $stock_minimo, $provider_id)
    {
        return (int) DB::table('articles')->insertGetId([
            'name'          => $nombre,
            'bar_code'      => $codigo_de_barras,
            'provider_code' => $codigo_de_proveedor,
            'user_id'       => $this->dueno->id,
            'status'        => 'active',
            'stock'         => $stock,
            'stock_min'     => $stock_minimo,
            'cost'          => 100,
            'final_price'   => 150,
            'provider_id'   => $provider_id,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    /**
     * Una venta del dueño con UN renglón (`article_purchases`) de `$cantidad` unidades de un artículo, con las fechas de la venta y
     * del renglón fijadas a mano (el criterio del ranking mira `article_purchases.created_at`).
     *
     * @param  int  $article_id
     * @param  float  $cantidad
     * @param  string  $momento  AAAA-MM-DD HH:MM:SS
     * @param  bool  $borrada  true = la venta quedó con soft delete.
     * @return void
     */
    protected function venta_zzr($article_id, $cantidad, $momento, $borrada = false)
    {
        $venta = Sale::create([
            'user_id'    => $this->dueno->id,
            'total'      => 1000,
            'terminada'  => 1,
            'moneda_id'  => 1,
            'created_at' => $momento,
        ]);

        DB::table('sales')->where('id', $venta->id)->update([
            'created_at' => $momento,
            'deleted_at' => $borrada ? $momento : null,
        ]);

        DB::table('article_purchases')->insert([
            'sale_id'    => $venta->id,
            'article_id' => $article_id,
            'amount'     => $cantidad,
            'price'      => 150,
            'cost'       => 100,
            'created_at' => $momento,
            'updated_at' => $momento,
        ]);
    }

    /**
     * Arma el escenario de la tabla del PLAN (§6).
     *
     * @return void
     */
    protected function armar_escenario()
    {
        $this->proveedores['expoyer'] = Provider::create(['name' => 'Expoyer ZZR', 'user_id' => $this->dueno->id]);
        $this->proveedores['taranto'] = Provider::create(['name' => 'Taranto ZZR', 'user_id' => $this->dueno->id]);

        $expoyer = $this->proveedores['expoyer']->id;
        $taranto = $this->proveedores['taranto']->id;

        $this->articulos['bobina'] = $this->articulo_zzr('zz-r BOBINA ENCENDIDO PALIO', '7791001', 'EXP-1', -2, null, $expoyer);
        $this->articulos['correa'] = $this->articulo_zzr('zz-r CORREA 6PK-1824', '7791002', 'EXP-2', 0, 0, $expoyer);
        $this->articulos['bujia']  = $this->articulo_zzr('zz-r BUJIA NGK PALIO', '7791003', null, 10, 4, $taranto);
        $this->articulos['filtro'] = $this->articulo_zzr('zz-r FILTRO ACEITE FIRE', '7791004', null, null, null, null);
        $this->articulos['cano']   = $this->articulo_zzr('zz-r CAÑO DESCARGA CORSA', '7791005', null, 3, null, $expoyer);
        $this->articulos['junta']  = $this->articulo_zzr('zz-r JUNTA TAPA (sin ventas)', '7791006', null, 8, null, $expoyer);

        $this->venta_zzr($this->articulos['bobina'], 1, '2026-11-13 10:00:00');
        $this->venta_zzr($this->articulos['bobina'], 5, '2026-11-14 10:00:00', true);
        $this->venta_zzr($this->articulos['correa'], 2, '2026-11-06 11:00:00');
        $this->venta_zzr($this->articulos['bujia'], 4, '2026-11-13 12:00:00');
        $this->venta_zzr($this->articulos['filtro'], 1, '2026-11-20 09:00:00');
        $this->venta_zzr($this->articulos['cano'], 3, '2026-10-31 23:59:00');
        $this->venta_zzr($this->articulos['cano'], 1, '2026-12-01 00:00:00');
    }

    /**
     * Llama a la herramienta por el despacho real del bucle (`execute_tool_calls`) y devuelve el cuerpo decodificado.
     *
     * @param  array  $input
     * @param  AiConversation|null  $conversation  Para seguir una conversación (la segunda página).
     * @return array
     */
    protected function exportar(array $input, $conversation = null)
    {
        list($conversation, $assistant) = $this->vuelta('armame el pedido para los proveedores con lo vendido en noviembre', $conversation);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_pedido_' . uniqid(),
            'name'  => self::HERRAMIENTA,
            'input' => $input,
        ]], $conversation, $assistant);

        // Ni un error de excepción: lo que sale mal vuelve como respuesta negativa del propio sistema.
        $this->assertArrayNotHasKey('is_error', $resultados[0], (string) $resultados[0]['content']);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * La hoja del .xlsx que dejó el link.
     *
     * @param  string  $link
     * @return \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet
     */
    protected function hoja_del_link($link)
    {
        $uuid = basename((string) parse_url($link, PHP_URL_PATH));

        $archivo = AiArchivo::where('uuid', $uuid)->firstOrFail();

        return IOFactory::load(Storage::disk(ArchivosDelAgenteIaHelper::DISCO)->path($archivo->path))->getActiveSheet();
    }

    /**
     * El elemento de `proveedores` de un proveedor por su nombre.
     *
     * @param  array  $respuesta
     * @param  string  $nombre
     * @return array
     */
    protected function del_proveedor(array $respuesta, $nombre)
    {
        foreach ($respuesta['proveedores'] as $fila) {
            if ($fila['proveedor'] === $nombre) {
                return $fila;
            }
        }

        $this->fail('No vino el proveedor «' . $nombre . '»: ' . json_encode(array_column($respuesta['proveedores'], 'proveedor'), JSON_UNESCAPED_UNICODE));
    }

    /**
     * Cuántos archivos del dueño hay guardados.
     *
     * @return int
     */
    protected function archivos()
    {
        return AiArchivo::where('user_id', $this->dueno->id)->count();
    }

    // ---------------------------------------------------------------------
    // CA1 a CA6: la herramienta
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA1: sin proveedor, el pedido sale de TODOS los proveedores: un Excel por cada uno, ordenados por unidades vendidas, con «Sin
     * proveedor» al final. Nada de lo que está fuera del período, sin ventas o en una venta borrada.
     *
     * @test
     */
    public function ca1_sin_proveedor_arma_un_excel_por_proveedor()
    {
        $r = $this->exportar(['desde' => self::DESDE, 'hasta' => self::HASTA]);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $this->assertSame(['Taranto ZZR', 'Expoyer ZZR', 'Sin proveedor'], array_column($r['proveedores'], 'proveedor'), 'Por unidades vendidas, y «Sin proveedor» siempre al final.');

        $taranto = $this->del_proveedor($r, 'Taranto ZZR');
        $expoyer = $this->del_proveedor($r, 'Expoyer ZZR');
        $sin = $this->del_proveedor($r, 'Sin proveedor');

        $this->assertSame(1, (int) $taranto['articulos']);
        $this->assertEquals(4, $taranto['unidades_vendidas']);
        $this->assertEquals(4, $taranto['unidades_a_pedir']);

        $this->assertSame(2, (int) $expoyer['articulos'], 'BOBINA y CORREA: ni el CAÑO (fuera del período) ni la JUNTA (sin ventas).');
        $this->assertEquals(3, $expoyer['unidades_vendidas'], 'Las 5 de la venta borrada no cuentan.');
        $this->assertEquals(3, $expoyer['unidades_a_pedir']);

        $this->assertSame(1, (int) $sin['articulos']);
        $this->assertEquals(1, $sin['unidades_vendidas']);
        $this->assertEquals(1, $sin['unidades_a_pedir']);

        foreach ($r['proveedores'] as $fila) {
            $this->assertStringContainsString('/asistente/archivo/', $fila['link'], 'Cada proveedor trae su link.');
            $this->assertNotEmpty($fila['nombre_archivo']);
        }

        $this->assertEquals(3, $r['totales']['proveedores_en_total']);
        $this->assertEquals(4, $r['totales']['articulos']);
        $this->assertEquals(8, $r['totales']['unidades_vendidas']);
        $this->assertEquals(8, $r['totales']['unidades_a_pedir']);

        $this->assertFalse((bool) $r['hay_mas']);
        $this->assertSame(3, $this->archivos(), 'Exactamente un archivo por proveedor.');

        $this->assertStringContainsString('un Excel por proveedor', $r['nota']);
        $this->assertStringContainsString('TAL CUAL', $r['nota']);
    }

    /**
     * 🔴 CA2: el contenido del archivo de un proveedor: encabezados, filas por nombre, códigos como TEXTO, números como números, el mínimo
     * vacío si es nulo o 0, y el nombre del archivo.
     *
     * @test
     */
    public function ca2_el_archivo_trae_las_columnas_y_las_filas_del_pedido()
    {
        $r = $this->exportar(['desde' => self::DESDE, 'hasta' => self::HASTA]);

        $expoyer = $this->del_proveedor($r, 'Expoyer ZZR');

        $this->assertSame('pedido-expoyer-zzr-2026-11-01-al-2026-11-30.xlsx', $expoyer['nombre_archivo']);

        $hoja = $this->hoja_del_link($expoyer['link']);

        $this->assertSame(
            ['Artículo', 'Código de barras', 'Código de proveedor', 'Vendido en el período', 'Stock actual', 'Stock mínimo', 'A pedir'],
            [
                $hoja->getCell('A1')->getValue(), $hoja->getCell('B1')->getValue(), $hoja->getCell('C1')->getValue(), $hoja->getCell('D1')->getValue(),
                $hoja->getCell('E1')->getValue(), $hoja->getCell('F1')->getValue(), $hoja->getCell('G1')->getValue(),
            ]
        );

        // Fila 2: BOBINA (vendió 1; las 5 de la venta borrada no cuentan; stock negativo; sin mínimo).
        $this->assertSame('zz-r BOBINA ENCENDIDO PALIO', $hoja->getCell('A2')->getValue());
        $this->assertSame('7791001', (string) $hoja->getCell('B2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $hoja->getCell('B2')->getDataType(), 'Un código de barras es texto (no pierde ceros).');
        $this->assertSame('EXP-1', $hoja->getCell('C2')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $hoja->getCell('D2')->getDataType());
        $this->assertEquals(1, $hoja->getCell('D2')->getValue());
        $this->assertEquals(-2, $hoja->getCell('E2')->getValue());
        $this->assertNull($hoja->getCell('F2')->getValue(), 'Sin mínimo: la celda va vacía.');
        $this->assertSame(DataType::TYPE_NUMERIC, $hoja->getCell('G2')->getDataType());
        $this->assertEquals(1, $hoja->getCell('G2')->getValue());

        // Fila 3: CORREA (vendió 2; stock 0 es un 0 de verdad; mínimo 0 va vacío).
        $this->assertSame('zz-r CORREA 6PK-1824', $hoja->getCell('A3')->getValue());
        $this->assertSame('EXP-2', $hoja->getCell('C3')->getValue());
        $this->assertEquals(2, $hoja->getCell('D3')->getValue());
        $this->assertNotNull($hoja->getCell('E3')->getValue(), 'Un stock de 0 no es un stock vacío.');
        $this->assertSame(DataType::TYPE_NUMERIC, $hoja->getCell('E3')->getDataType());
        $this->assertNull($hoja->getCell('F3')->getValue(), 'Un mínimo de 0 va vacío.');
        $this->assertEquals(2, $hoja->getCell('G3')->getValue());

        $this->assertNull($hoja->getCell('A4')->getValue(), 'Sólo los dos artículos vendidos de ese proveedor.');

        // «Sin proveedor»: FILTRO, con el stock vacío (nulo).
        $sin = $this->del_proveedor($r, 'Sin proveedor');
        $hoja_sin = $this->hoja_del_link($sin['link']);

        $this->assertSame('zz-r FILTRO ACEITE FIRE', $hoja_sin->getCell('A2')->getValue());
        $this->assertNull($hoja_sin->getCell('E2')->getValue(), 'Un stock nulo va vacío.');
        $this->assertEquals(1, $hoja_sin->getCell('G2')->getValue());
    }

    /**
     * 🔴 CA3: `cantidad: vendida_menos_stock` → a pedir = max(0, vendida − stock), con el stock nulo tomado como 0; el vendido no cambia.
     *
     * @test
     */
    public function ca3_vendida_menos_stock()
    {
        $r = $this->exportar(['desde' => self::DESDE, 'hasta' => self::HASTA, 'cantidad' => 'vendida_menos_stock']);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $expoyer = $this->hoja_del_link($this->del_proveedor($r, 'Expoyer ZZR')['link']);

        $this->assertEquals(3, $expoyer->getCell('G2')->getValue(), 'BOBINA: 1 − (−2) = 3 (el stock negativo suma).');
        $this->assertEquals(2, $expoyer->getCell('G3')->getValue(), 'CORREA: 2 − 0 = 2.');

        $taranto = $this->hoja_del_link($this->del_proveedor($r, 'Taranto ZZR')['link']);

        $this->assertSame('zz-r BUJIA NGK PALIO', $taranto->getCell('A2')->getValue(), 'La fila sigue aunque no haya nada que pedir.');
        $this->assertEquals(10, $taranto->getCell('E2')->getValue());
        $this->assertEquals(4, $taranto->getCell('F2')->getValue());
        $this->assertEquals(0, $taranto->getCell('G2')->getValue(), 'BUJIA: 4 − 10 → 0.');
        $this->assertNotNull($taranto->getCell('G2')->getValue(), 'Un 0 a pedir es un 0, no una celda vacía.');

        $sin = $this->hoja_del_link($this->del_proveedor($r, 'Sin proveedor')['link']);

        $this->assertEquals(1, $sin->getCell('G2')->getValue(), 'FILTRO: stock nulo = 0 → 1 − 0 = 1.');

        $this->assertEquals(6, $r['totales']['unidades_a_pedir'], '3 + 2 + 0 + 1.');
        $this->assertEquals(8, $r['totales']['unidades_vendidas'], 'Lo vendido no cambia.');
    }

    /**
     * 🔴 CA4: un solo proveedor por nombre (sin importar mayúsculas), y los errores claros: proveedor inexistente, período sin ventas, fechas
     * mal escritas o al revés. Ninguno deja archivos.
     *
     * @test
     */
    public function ca4_un_proveedor_y_los_errores_claros()
    {
        $r = $this->exportar(['desde' => self::DESDE, 'hasta' => self::HASTA, 'proveedor' => 'expoyer zzr']);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $r['proveedores']);
        $this->assertSame('Expoyer ZZR', $r['proveedores'][0]['proveedor']);
        $this->assertSame(2, (int) $r['proveedores'][0]['articulos']);
        $this->assertSame(1, $this->archivos());

        $antes = $this->archivos();

        // Un proveedor que no existe: la respuesta negativa de la resolución del proveedor, sin archivos.
        $r = $this->exportar(['desde' => self::DESDE, 'hasta' => self::HASTA, 'proveedor' => 'Inexistente ZZR']);

        $this->assertFalse($r['ok']);
        $this->assertTrue(!empty($r['error']) || !empty($r['faltan']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame($antes, $this->archivos());

        // Un período sin ventas.
        $r = $this->exportar(['desde' => '2026-09-01', 'hasta' => '2026-09-30']);

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('No hubo ventas', $r['error']);
        $this->assertSame($antes, $this->archivos());

        // Una fecha que no existe y una que falta.
        $r = $this->exportar(['desde' => '2026-11-31', 'hasta' => self::HASTA]);

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('AAAA-MM-DD', $r['error']);

        $r = $this->exportar(['desde' => self::DESDE]);

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('AAAA-MM-DD', $r['error']);

        // Un período al revés.
        $r = $this->exportar(['desde' => '2026-11-30', 'hasta' => '2026-11-01']);

        $this->assertFalse($r['ok']);
        $this->assertNotEmpty($r['error']);

        $this->assertSame($antes, $this->archivos(), 'Ningún error deja un archivo.');
    }

    /**
     * 🔴 CA5: las unidades son las del ranking `consultar_articulos_mas_vendidos` (mismo criterio): total y por artículo.
     *
     * @test
     */
    public function ca5_mismo_numero_que_el_ranking_de_mas_vendidos()
    {
        $r = $this->exportar(['desde' => self::DESDE, 'hasta' => self::HASTA]);

        $ranking = ConsultasSistemaIaHelper::mas_vendidos($this->dueno->id, 30, self::DESDE, self::HASTA, 100);

        $suma = 0.0;
        $por_articulo = [];

        foreach ($ranking as $fila) {
            $suma += $fila['total_vendido'];
            $por_articulo[$fila['nombre']] = $fila['total_vendido'];
        }

        $this->assertEquals(8, $suma, 'Precondición: el ranking suma las 8 unidades del escenario.');
        $this->assertEquals($suma, $r['totales']['unidades_vendidas'], 'Mismo total que el ranking.');

        // Por artículo: lo que dice cada hoja es lo que dice el ranking.
        foreach (['Expoyer ZZR', 'Taranto ZZR', 'Sin proveedor'] as $nombre_de_proveedor) {

            $hoja = $this->hoja_del_link($this->del_proveedor($r, $nombre_de_proveedor)['link']);

            for ($fila = 2; !is_null($hoja->getCell('A' . $fila)->getValue()); $fila++) {

                $articulo = $hoja->getCell('A' . $fila)->getValue();

                $this->assertArrayHasKey($articulo, $por_articulo, 'El ranking también tiene «' . $articulo . '».');
                $this->assertEquals($por_articulo[$articulo], $hoja->getCell('D' . $fila)->getValue(), 'Unidades de «' . $articulo . '».');
            }
        }
    }

    /**
     * 🔴 CA6: páginas de 15 proveedores. Con 16 proveedores de más (19 en total, contando «Sin proveedor») la página 1 trae 15 y `hay_mas`; la
     * 2 trae los 4 que faltan, sin repetir, y «Sin proveedor» queda último.
     *
     * @test
     */
    public function ca6_pagina_de_15_proveedores()
    {
        for ($i = 1; $i <= 16; $i++) {

            $proveedor = Provider::create(['name' => sprintf('Prov ZZR %02d', $i), 'user_id' => $this->dueno->id]);

            $articulo = $this->articulo_zzr(sprintf('zz-r ARTICULO PROV %02d', $i), '77920' . sprintf('%02d', $i), null, 5, null, $proveedor->id);

            $this->venta_zzr($articulo, 1, '2026-11-10 10:00:00');
        }

        list($conversation) = $this->vuelta('armame el pedido para los proveedores con lo vendido en noviembre');

        $primera = $this->exportar(['desde' => self::DESDE, 'hasta' => self::HASTA], $conversation);

        $this->assertTrue($primera['ok'], json_encode($primera, JSON_UNESCAPED_UNICODE));
        $this->assertCount(15, $primera['proveedores']);
        $this->assertTrue((bool) $primera['hay_mas']);
        $this->assertEquals(19, $primera['totales']['proveedores_en_total']);
        $this->assertEquals(1, $primera['pagina']);
        $this->assertSame(15, $this->archivos(), 'Sólo se arman los archivos de la página pedida.');

        $segunda = $this->exportar(['desde' => self::DESDE, 'hasta' => self::HASTA, 'pagina' => 2], $conversation);

        $this->assertTrue($segunda['ok'], json_encode($segunda, JSON_UNESCAPED_UNICODE));
        $this->assertCount(4, $segunda['proveedores']);
        $this->assertFalse((bool) $segunda['hay_mas']);
        $this->assertEquals(19, $segunda['totales']['proveedores_en_total'], 'Los totales son de TODOS los proveedores, no de la página.');

        $nombres = array_merge(array_column($primera['proveedores'], 'proveedor'), array_column($segunda['proveedores'], 'proveedor'));

        $this->assertCount(19, $nombres);
        $this->assertCount(19, array_unique($nombres), 'Sin repetidos entre las dos páginas.');
        $this->assertSame('Sin proveedor', end($nombres), '«Sin proveedor» es el último de la última página.');
    }

    /**
     * 🔴 Ronda 2 (revisión 1): dos proveedores DISTINTOS con el mismo nombre salen en dos Excel distintos (se agrupa por el id del
     * proveedor de la ficha, no por su nombre): cada archivo trae sólo los artículos de su proveedor.
     *
     * @test
     */
    public function dos_proveedores_con_el_mismo_nombre_salen_en_excel_distintos()
    {
        $gemelo_a = Provider::create(['name' => 'Gemelo ZZR', 'user_id' => $this->dueno->id]);
        $gemelo_b = Provider::create(['name' => 'Gemelo ZZR', 'user_id' => $this->dueno->id]);

        $articulo_a = $this->articulo_zzr('zz-r ARTICULO DEL GEMELO A', '7793001', null, 5, null, $gemelo_a->id);
        $articulo_b = $this->articulo_zzr('zz-r ARTICULO DEL GEMELO B', '7793002', null, 5, null, $gemelo_b->id);

        $this->venta_zzr($articulo_a, 1, '2026-11-10 10:00:00');
        $this->venta_zzr($articulo_b, 1, '2026-11-11 10:00:00');

        $r = $this->exportar(['desde' => self::DESDE, 'hasta' => self::HASTA]);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $gemelos = [];

        foreach ($r['proveedores'] as $fila) {
            if (strpos($fila['proveedor'], 'Gemelo ZZR') === 0) {
                $gemelos[] = $fila;
            }
        }

        $this->assertCount(2, $gemelos, 'Dos proveedores, dos elementos: ' . json_encode(array_column($r['proveedores'], 'proveedor'), JSON_UNESCAPED_UNICODE));
        $this->assertNotSame($gemelos[0]['link'], $gemelos[1]['link']);
        $this->assertNotSame($gemelos[0]['nombre_archivo'], $gemelos[1]['nombre_archivo'], 'Archivos con nombres distintos.');
        $this->assertSame(1, (int) $gemelos[0]['articulos']);
        $this->assertSame(1, (int) $gemelos[1]['articulos']);
        $this->assertEquals(5, $r['totales']['proveedores_en_total'], 'Taranto, Expoyer, los dos Gemelo y Sin proveedor.');

        $nombres_de_articulo = [];

        foreach ($gemelos as $gemelo) {
            $nombres_de_articulo[] = $this->hoja_del_link($gemelo['link'])->getCell('A2')->getValue();
        }

        sort($nombres_de_articulo);

        $this->assertSame(['zz-r ARTICULO DEL GEMELO A', 'zz-r ARTICULO DEL GEMELO B'], $nombres_de_articulo, 'Cada archivo con su artículo.');
    }

    // ---------------------------------------------------------------------
    // CA7: registro y permisos
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA7: es la ÚLTIMA de las de lectura (justo después de `consultar_actualizacion_masiva`), está en los tres canales sin `filas`, entra al
     * MCP y no es una «lectura sin efectos» (guarda archivos).
     *
     * @test
     */
    public function ca7_esta_al_final_del_registro_en_los_tres_canales_y_sin_filas()
    {
        $servicio = new AsistenteIaService();

        $nombres = $servicio->nombres_de_lectura();

        // (asistente-diario-20261215, U1: exportar_compras_excel pasó a ser la última; ésta es la anteúltima y consultar_actualizacion_masiva la antepenúltima.)
        // (asistente-diario-20261216, T3: consultar_equivalentes_y_vehiculos pasó a ser la última: -2 → -3 y -3 → -4.)
        // (asistente-diario-20261223, AB2: consultar_carritos_abiertos al final del registro: -3 → -4 y -4 → -5)
        $this->assertSame(self::HERRAMIENTA, $nombres[count($nombres) - 4], 'Va al final del registro de lectura (el prefijo del caché no se mueve).');
        $this->assertSame('consultar_actualizacion_masiva', $nombres[count($nombres) - 5]);

        $this->assertContains(self::HERRAMIENTA, array_column($servicio->build_tools(true, true, $this->dueno), 'name'), 'WhatsApp.');
        $this->assertContains(self::HERRAMIENTA, array_column($servicio->build_tools(true, false, $this->dueno, true), 'name'), 'La app.');

        $definicion = null;

        foreach ($servicio->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === self::HERRAMIENTA) {
                $definicion = $herramienta;
            }
        }

        $this->assertNotNull($definicion, 'La definición está en las herramientas de lectura.');
        $this->assertArrayNotHasKey('filas', $definicion['input_schema']['properties'], 'Las filas las arma el servidor, no el modelo.');
        $this->assertSame(['desde', 'hasta'], $definicion['input_schema']['required']);

        foreach (['desde', 'hasta', 'proveedor', 'cantidad', 'pagina'] as $clave) {
            $this->assertArrayHasKey($clave, $definicion['input_schema']['properties'], $clave);
        }

        $this->assertTrue(McpHerramientasHelper::existe(self::HERRAMIENTA), 'Entra sola al MCP.');

        $metodo = new \ReflectionMethod(AsistenteIaService::class, 'es_lectura_sin_efectos');
        $metodo->setAccessible(true);

        $this->assertFalse($metodo->invoke($servicio, self::HERRAMIENTA), 'Guarda archivos: no es una lectura sin efectos.');
    }

    /**
     * 🔴 CA7: un empleado SIN el permiso de ventas (`sale.index`) recibe el rechazo del permiso (con «ventas») y no se crea ningún archivo.
     *
     * @test
     */
    public function ca7_un_empleado_sin_permiso_de_ventas_no_arma_el_pedido()
    {
        $empleado = User::create([
            'name'     => 'Empleado ZZR sin ventas',
            'email'    => 'zzr-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        // Sólo ve artículos: tiene un permiso cualquiera, pero no el de ventas.
        $permiso = PermissionEmpresa::where('slug', 'article.index')->first()
            ?: PermissionEmpresa::forceCreate(['slug' => 'article.index', 'name' => 'article.index', 'model_name' => 'Asistente']);

        $empleado->permissions()->sync([$permiso->id]);
        $empleado->load('permissions');

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $empleado->id]);

        list($conversation, $assistant) = $this->vuelta('armame el pedido a los proveedores', $conversation);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_pedido_empleado',
            'name'  => self::HERRAMIENTA,
            'input' => ['desde' => self::DESDE, 'hasta' => self::HASTA],
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);
        $this->assertTrue(!empty($cuerpo['sin_permiso']), 'El rechazo de PermisosDeLecturaIaHelper: ' . $resultados[0]['content']);
        $this->assertStringContainsString('ventas', (string) $cuerpo['motivo']);
        $this->assertSame(0, $this->archivos(), 'No se creó ningún archivo.');
    }
}
