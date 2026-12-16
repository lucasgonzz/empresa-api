<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible;
use App\Models\Address;
use App\Models\AiArchivo;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261216, tanda T1 (S1) — el stock de TODO el inventario desde una planilla completa:
 * la propuesta (`proponer_ajuste_de_stock_por_planilla`). La ejecución en segundo plano es U284.
 *
 * 🔴 EL CASO REAL (Servian, 15/12/2026): Nicolás quería cargar el conteo de su inventario entero desde un Excel. El
 * asistente leía 3 hojas × 200 filas y la tarjeta de lote admite 60 renglones: el modelo habría tenido que escribir
 * miles de renglones a mano. La herramienta nueva lee la planilla ADJUNTA completa en el servidor, ubica cada artículo
 * por su código y arma UNA tarjeta; lo que no puede ubicar queda afuera, con su motivo y en un Excel.
 *
 * Lo que protege este archivo (CA1 a CA4 del PLAN):
 *  - CA1: 1.200 filas → UNA tarjeta con 1.200 artículos, sin que el modelo mande un solo renglón.
 *  - CA2: ubica por código de barras, de proveedor, sku y el del proveedor en `article_provider`; «316 270» encuentra
 *    «316-270»; un código en dos artículos es ambiguo (afuera, con los dos candidatos); uno de OTRO comercio no existe.
 *  - CA3: sin cantidad, con texto, negativa, con variantes y repetido con cantidades distintas quedan afuera con su
 *    motivo; en «sumar» 3 + 2 son 5; el Excel de lo que quedó afuera tiene esas filas y su link baja.
 *  - CA4: 20.001 filas se rechazan diciendo el tope; sin columnas reconocibles, sin hoja o sin modo se pregunta: nada se
 *    adivina por posición.
 *  - Además: códigos con ceros a la izquierda y números grandes en xlsx; cantidades con coma o con punto decimal; csv y
 *    xls; el filtro por tipo de código y por proveedor; el depósito y el permiso por sucursal de un empleado.
 *
 * El contrato de la respuesta que fija este archivo (lo implementa PropuestaAjusteDeStockPorPlanillaIaHelper):
 *  `planilla` {archivo, hoja, filas_leidas, columna_codigo, columna_cantidad}, `modo`, `deposito`,
 *  `articulos_a_ajustar`, `suben`, `bajan`, `sin_cambio`, `unidades_antes`, `unidades_despues` y
 *  `quedaron_afuera` {total, por_motivo, ejemplos (hasta 5: fila, codigo, cantidad, motivo, candidatos), excel}.
 *  La tarjeta guarda `datos` {deposito_id, modo, filas: [[article_id, cantidad, fila], …]}.
 *
 * Ningún test sale a la red. PHP 7.4: sin match, str_contains, ?->, argumentos nombrados.
 *
 * @group chat-ia
 */
class U283_Stock_desde_planilla_propuesta_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    const TOOL = 'proponer_ajuste_de_stock_por_planilla';

    const DELTA = 0.01;

    /** @var int Contador para que cada archivo del test tenga un orden propio. */
    protected $mensajes_con_planilla = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        // El disco privado donde viven los adjuntos y los Excel de lo que queda afuera.
        Storage::fake('local');
    }

    // =====================================================================
    // Fixtures
    // =====================================================================

    /**
     * Arma un .xlsx en memoria. `$hojas` es [nombre de la hoja => filas]; cada fila es un array de celdas
     * (un string queda texto, un int o float queda número).
     *
     * @param  array  $hojas
     * @return string  El binario.
     */
    protected function xlsx(array $hojas)
    {
        $ruta = tempnam(sys_get_temp_dir(), 'u283');

        $escritor = OpenSpoutCompatible::createXLSXWriter();
        $escritor->openToFile($ruta);

        $primera = true;

        foreach ($hojas as $nombre => $filas) {

            if ($primera) {
                $escritor->getCurrentSheet()->setName((string) $nombre);
                $primera = false;
            } else {
                $escritor->addNewSheetAndMakeItCurrent()->setName((string) $nombre);
            }

            foreach ($filas as $fila) {
                $escritor->addRow(OpenSpoutCompatible::createRowFromArray($fila));
            }
        }

        $escritor->close();

        $binario = (string) file_get_contents($ruta);

        @unlink($ruta);

        return $binario;
    }

    /**
     * Un .xls (el formato binario viejo) con las filas de una sola hoja.
     *
     * @param  array  $filas
     * @return string
     */
    protected function xls(array $filas)
    {
        $planilla = new Spreadsheet();

        $planilla->getActiveSheet()->setTitle('Conteo');

        foreach ($filas as $i => $fila) {
            foreach ($fila as $j => $valor) {
                $planilla->getActiveSheet()->setCellValueExplicitByColumnAndRow($j + 1, $i + 1, $valor, is_string($valor) ? 's' : 'n');
            }
        }

        $ruta = tempnam(sys_get_temp_dir(), 'u283');

        IOFactory::createWriter($planilla, 'Xls')->save($ruta);

        $binario = (string) file_get_contents($ruta);

        @unlink($ruta);

        return $binario;
    }

    /**
     * Una conversación del dueño (o de `$persona`) cuyo primer mensaje trae la planilla adjunta, y el assistant
     * pendiente que va a llamar a la herramienta. El adjunto queda como lo deja ArchivosAdjuntosIaHelper::guardar().
     *
     * @param  string  $binario
     * @param  string  $nombre  Nombre con el que la persona mandó el archivo.
     * @param  string  $tipo  xlsx | xls | csv
     * @param  User|null  $persona
     * @return array  [conversation, assistant]
     */
    protected function conversacion_con_planilla($binario, $nombre = 'conteo.xlsx', $tipo = 'xlsx', $persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        $mensaje = AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Te paso el conteo de todo el inventario, ajustá el stock',
            'estado'             => 'listo',
        ]);

        $path = 'asistente_archivos/' . $this->dueno->id . '/' . $mensaje->id . '/1.' . $tipo;

        Storage::disk('local')->put($path, $binario);

        $mensaje->archivos = [[
            'orden'     => 1,
            'nombre'    => $nombre,
            'tipo'      => $tipo,
            'mime'      => 'application/octet-stream',
            'tamano'    => strlen($binario),
            'path'      => $path,
            'estado'    => 'listo',
            'texto'     => '(el texto que lee el modelo no se usa en este test)',
            'recortado' => true,
            'error'     => null,
        ]];

        $mensaje->save();

        return [$conversation, $this->assistant_pendiente($conversation)];
    }

    /**
     * El assistant pendiente de una conversación.
     *
     * @param  AiConversation  $conversation
     * @return AiMessage
     */
    protected function assistant_pendiente(AiConversation $conversation)
    {
        return AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);
    }

    /**
     * La herramienta por el despacho real. Devuelve lo que lee el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  array  $input
     * @return array
     */
    protected function planilla($conversation, $assistant, array $input = [])
    {
        $resultado = HerramientasDeCarga::ejecutar(self::TOOL, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Un artículo del negocio del test, con su stock total.
     *
     * @param  string  $nombre
     * @param  array  $extra  Columnas de más (bar_code, provider_code, sku…).
     * @param  mixed  $stock
     * @param  int|null  $owner_id
     * @return Article
     */
    protected function crear_articulo($nombre, array $extra = [], $stock = 0, $owner_id = null)
    {
        $articulo = Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => is_null($owner_id) ? $this->dueno->id : $owner_id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'iva_id'      => 2,
        ], $extra));

        DB::table('articles')->where('id', $articulo->id)->update(['stock' => $stock]);

        return $articulo->fresh();
    }

    /**
     * Los renglones de la tarjeta como «etiqueta: valor».
     *
     * @param  AiMessageAction  $accion
     * @return array<int, string>
     */
    protected function lineas_de($accion)
    {
        $lineas = [];

        foreach ($accion->presentacion['renglones'] as $renglon) {
            $lineas[] = $renglon['etiqueta'] . ': ' . $renglon['valor'];
        }

        return $lineas;
    }

    /**
     * Las filas de la tarjeta como [article_id => cantidad].
     *
     * @param  int  $tarjeta_id
     * @return array<int, float>
     */
    protected function cantidades_de($tarjeta_id)
    {
        $cantidades = [];

        foreach (AiMessageAction::find($tarjeta_id)->datos['filas'] as $fila) {
            $cantidades[(int) $fila[0]] = (float) $fila[1];
        }

        return $cantidades;
    }

    /**
     * Los renglones de una hoja ya escrita en el disco, como arrays de celdas.
     *
     * @param  string  $path  Ruta dentro del disco `local`.
     * @return array
     */
    protected function filas_del_excel($path)
    {
        return IOFactory::load(Storage::disk('local')->path($path))->getActiveSheet()->toArray(null, true, false, false);
    }

    // =====================================================================
    // CA1 — una planilla de 1.200 filas, UNA tarjeta
    // =====================================================================

    /**
     * CA1: la planilla de 1.200 filas (código de proveedor y cantidad), modo fijar, sin depósitos, arma UNA tarjeta con
     * 1.200 artículos sin que el modelo mande renglones, y antes del sí no se mueve nada.
     *
     * @test
     */
    public function una_planilla_de_1200_filas_arma_una_sola_tarjeta()
    {
        $filas = [['Código', 'Cantidad']];
        $inserts = [];
        $unidades = 0;

        for ($i = 1; $i <= 1200; $i++) {

            $codigo = 'PC' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $cantidad = ($i % 7) + 1;
            $unidades += $cantidad;

            $inserts[] = [
                'user_id'       => $this->dueno->id,
                'name'          => 'Articulo U283 ' . $codigo,
                'provider_code' => $codigo,
                'status'        => 'active',
                'stock'         => 0,
                'created_at'    => now(),
                'updated_at'    => now(),
            ];

            $filas[] = [$codigo, $cantidad];
        }

        foreach (array_chunk($inserts, 300) as $tanda) {
            DB::table('articles')->insert($tanda);
        }

        $movimientos_antes = DB::table('stock_movements')->count();

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => $filas]));

        $resultado = HerramientasDeCarga::ejecutar(self::TOOL, ['modo' => 'fijar'], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);
        $this->assertLessThan(20000, strlen($resultado['content']), 'La respuesta al modelo no puede llevar los 1.200 renglones.');

        $respuesta = json_decode($resultado['content'], true);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame('ajuste_stock_planilla', $respuesta['tipo']);
        $this->assertSame(1200, $respuesta['articulos_a_ajustar']);
        $this->assertSame(1200, $respuesta['suben']);
        $this->assertSame(0, $respuesta['bajan']);
        $this->assertEqualsWithDelta(0, $respuesta['unidades_antes'], self::DELTA);
        $this->assertEqualsWithDelta($unidades, $respuesta['unidades_despues'], self::DELTA);
        $this->assertSame('conteo.xlsx', $respuesta['planilla']['archivo']);
        $this->assertSame(1200, $respuesta['planilla']['filas_leidas']);
        $this->assertSame(0, $respuesta['quedaron_afuera']['total']);

        // UNA tarjeta, con las 1.200 filas guardadas en el servidor.
        $this->assertSame(1, AiMessageAction::where('ai_message_id', $assistant->id)->count(), 'Una sola tarjeta.');

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame('ajuste_stock_planilla', $accion->tipo);
        $this->assertSame('ajuste_stock_planilla:0', $accion->clave);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $accion->estado);
        $this->assertCount(1200, $accion->datos['filas']);
        $this->assertSame('fijar', $accion->datos['modo']);
        $this->assertSame(0, (int) $accion->datos['deposito_id']);

        // Cada fila es [article_id, cantidad, fila de la planilla]: la primera de datos es la fila 2 (la 1 es el encabezado).
        $primera = $accion->datos['filas'][0];
        $this->assertSame('PC0001', DB::table('articles')->where('id', $primera[0])->value('provider_code'));
        $this->assertEquals(2, $primera[1]);
        $this->assertSame(2, (int) $primera[2]);
        $this->assertSame(1201, (int) $accion->datos['filas'][1199][2]);

        $lineas = implode("\n", $this->lineas_de($accion));

        foreach (['Planilla:', 'Modo:', 'Artículos a ajustar:', 'Unidades antes:', 'Unidades después:'] as $etiqueta) {
            $this->assertStringContainsString($etiqueta, $lineas, 'La tarjeta muestra ' . $etiqueta);
        }

        // Antes del sí no cambia nada.
        $this->assertSame($movimientos_antes, DB::table('stock_movements')->count());
        $this->assertSame(0, (int) DB::table('articles')->where('user_id', $this->dueno->id)->where('stock', '>', 0)->count());
    }

    // =====================================================================
    // CA2 — cómo se ubica cada código
    // =====================================================================

    /**
     * CA2: por código de barras, de proveedor, sku y el del proveedor en `article_provider`; «316 270» encuentra
     * «316-270»; un código en dos artículos es ambiguo (afuera, con los dos candidatos); el de OTRO comercio figura como
     * no encontrado.
     *
     * @test
     */
    public function ubica_por_cada_codigo_y_separa_ambiguos_y_ajenos()
    {
        $barras = $this->crear_articulo('Por barras U283', ['bar_code' => '7791111111111']);
        $proveedor = $this->crear_articulo('Por código de proveedor U283', ['provider_code' => 'PROV-B']);
        $sku = $this->crear_articulo('Por sku U283', ['sku' => 'SKU-C']);
        $del_proveedor = $this->crear_articulo('Por article_provider U283');
        $con_guion = $this->crear_articulo('Con guión U283', ['bar_code' => '316-270']);
        $repetido_uno = $this->crear_articulo('Repetido uno U283', ['provider_code' => 'DUP-1']);
        $repetido_dos = $this->crear_articulo('Repetido dos U283', ['provider_code' => 'DUP-1']);

        $proveedor_real = Provider::create(['name' => 'Proveedor U283', 'user_id' => $this->dueno->id]);

        DB::table('article_provider')->insert([
            'article_id'    => $del_proveedor->id,
            'provider_id'   => $proveedor_real->id,
            'provider_code' => 'AP-D',
        ]);

        // El mismo código en un artículo de OTRO negocio: para éste no existe.
        $otro_dueno = User::create([
            'name'     => 'Otro comercio U283',
            'email'    => 'otro-u283-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $ajeno = $this->crear_articulo('Ajeno U283', ['bar_code' => 'AJENO-1'], 0, $otro_dueno->id);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => [
            ['Código', 'Cantidad'],
            [7791111111111, 5],
            ['PROV-B', 6],
            ['SKU-C', 7],
            ['AP-D', 8],
            ['316 270', 9],
            ['DUP-1', 10],
            ['AJENO-1', 11],
        ]]));

        $respuesta = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $cantidades = $this->cantidades_de($respuesta['tarjeta_id']);

        $this->assertEqualsWithDelta(5, $cantidades[$barras->id], self::DELTA, 'Por código de barras (una celda numérica de 13 dígitos).');
        $this->assertEqualsWithDelta(6, $cantidades[$proveedor->id], self::DELTA, 'Por código de proveedor.');
        $this->assertEqualsWithDelta(7, $cantidades[$sku->id], self::DELTA, 'Por sku.');
        $this->assertEqualsWithDelta(8, $cantidades[$del_proveedor->id], self::DELTA, 'Por el código del proveedor en article_provider.');
        $this->assertEqualsWithDelta(9, $cantidades[$con_guion->id], self::DELTA, '«316 270» encuentra «316-270».');
        $this->assertCount(5, $cantidades, 'Entran los cinco que se ubicaron.');
        $this->assertArrayNotHasKey($repetido_uno->id, $cantidades);
        $this->assertArrayNotHasKey($repetido_dos->id, $cantidades);
        $this->assertArrayNotHasKey($ajeno->id, $cantidades, 'Un artículo de otro comercio nunca entra.');

        $this->assertSame(2, $respuesta['quedaron_afuera']['total']);

        $ambiguo = null;
        $no_encontrado = null;

        foreach ($respuesta['quedaron_afuera']['ejemplos'] as $ejemplo) {

            if ($ejemplo['codigo'] === 'DUP-1') {
                $ambiguo = $ejemplo;
            }

            if ($ejemplo['codigo'] === 'AJENO-1') {
                $no_encontrado = $ejemplo;
            }
        }

        $this->assertNotNull($ambiguo, 'El código repetido queda afuera: ' . json_encode($respuesta['quedaron_afuera']));
        $this->assertStringContainsString('ambiguo', $ambiguo['motivo']);
        $this->assertSame(7, (int) $ambiguo['fila'], 'La fila 7 de la planilla (la 1 es el encabezado).');
        $this->assertCount(2, $ambiguo['candidatos'], 'Los dos artículos que comparten el código.');

        $ids_candidatos = [];

        foreach ($ambiguo['candidatos'] as $candidato) {
            $ids_candidatos[] = (int) $candidato['articulo_id'];
        }

        sort($ids_candidatos);

        $this->assertSame([(int) $repetido_uno->id, (int) $repetido_dos->id], $ids_candidatos);

        $this->assertNotNull($no_encontrado, 'El código del otro comercio figura como no encontrado.');
        $this->assertStringContainsString('no encontrado', $no_encontrado['motivo']);
        $this->assertSame([], isset($no_encontrado['candidatos']) ? $no_encontrado['candidatos'] : [], 'Y no se le cuenta ni un candidato del otro negocio.');
    }

    /**
     * Los códigos que empiezan con ceros siguen siendo texto («007891234» no es «7891234») y un número grande de una celda
     * numérica de Excel se lee entero, sin notación científica.
     *
     * @test
     */
    public function codigos_con_ceros_a_la_izquierda_y_numeros_grandes()
    {
        $con_ceros = $this->crear_articulo('Con ceros U283', ['bar_code' => '007891234']);
        $sin_ceros = $this->crear_articulo('Sin ceros U283', ['bar_code' => '7891234']);
        $ean = $this->crear_articulo('EAN trece U283', ['bar_code' => '7791234567890']);
        $ean_flotante = $this->crear_articulo('EAN flotante U283', ['bar_code' => '7792222222222']);
        $gtin = $this->crear_articulo('GTIN catorce U283', ['bar_code' => '17791234567893']);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => [
            ['Código de barras', 'Cantidad'],
            ['007891234', 3],           // texto con ceros: es el artículo CON ceros
            [7791234567890, 4],         // número entero de 13 dígitos
            [7792222222222.0, 5],       // el mismo número como flotante
            [17791234567893, 6],        // 14 dígitos
        ]]));

        $respuesta = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $cantidades = $this->cantidades_de($respuesta['tarjeta_id']);

        $this->assertEqualsWithDelta(3, $cantidades[$con_ceros->id], self::DELTA);
        $this->assertArrayNotHasKey($sin_ceros->id, $cantidades, '«007891234» no se confunde con «7891234».');
        $this->assertEqualsWithDelta(4, $cantidades[$ean->id], self::DELTA);
        $this->assertEqualsWithDelta(5, $cantidades[$ean_flotante->id], self::DELTA);
        $this->assertEqualsWithDelta(6, $cantidades[$gtin->id], self::DELTA);
        $this->assertSame(0, $respuesta['quedaron_afuera']['total']);
    }

    /**
     * `tipo_codigo` limita la búsqueda a esa columna, y `proveedor` a los artículos de ese proveedor (un código que en el
     * negocio entero es ambiguo deja de serlo).
     *
     * @test
     */
    public function el_tipo_de_codigo_y_el_proveedor_acotan_la_busqueda()
    {
        $proveedor_a = Provider::create(['name' => 'Proveedor A U283', 'user_id' => $this->dueno->id]);
        $proveedor_b = Provider::create(['name' => 'Proveedor B U283', 'user_id' => $this->dueno->id]);

        $de_a = $this->crear_articulo('Del A U283', ['provider_code' => 'COM-1', 'provider_id' => $proveedor_a->id]);
        $de_b = $this->crear_articulo('Del B U283', ['provider_code' => 'COM-1', 'provider_id' => $proveedor_b->id]);
        $por_barras = $this->crear_articulo('Sólo barras U283', ['bar_code' => 'SOLO-BARRAS']);

        // Sin acotar, «COM-1» está en dos artículos: ambiguo.
        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => [
            ['Código', 'Cantidad'],
            ['COM-1', 4],
            ['SOLO-BARRAS', 2],
        ]]));

        $sin_acotar = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($sin_acotar['ok'], json_encode($sin_acotar));
        $this->assertSame(1, $sin_acotar['quedaron_afuera']['total']);
        $this->assertStringContainsString('ambiguo', $sin_acotar['quedaron_afuera']['ejemplos'][0]['motivo']);

        // Con el proveedor, sólo los suyos: «COM-1» es el del A.
        $assistant_dos = $this->assistant_pendiente($conversation);

        $con_proveedor = $this->planilla($conversation, $assistant_dos, ['modo' => 'fijar', 'proveedor' => 'Proveedor A U283']);

        $this->assertTrue($con_proveedor['ok'], json_encode($con_proveedor));

        $cantidades = $this->cantidades_de($con_proveedor['tarjeta_id']);

        $this->assertEqualsWithDelta(4, $cantidades[$de_a->id], self::DELTA);
        $this->assertArrayNotHasKey($de_b->id, $cantidades);
        $this->assertArrayNotHasKey($por_barras->id, $cantidades, 'Un artículo de otro proveedor queda afuera.');

        // Con tipo_codigo = código de barras sólo se busca en bar_code: «COM-1» (de proveedor) no se encuentra.
        $assistant_tres = $this->assistant_pendiente($conversation);

        $solo_barras = $this->planilla($conversation, $assistant_tres, ['modo' => 'fijar', 'tipo_codigo' => 'codigo_de_barras']);

        $this->assertTrue($solo_barras['ok'], json_encode($solo_barras));

        $cantidades = $this->cantidades_de($solo_barras['tarjeta_id']);

        $this->assertEqualsWithDelta(2, $cantidades[$por_barras->id], self::DELTA);
        $this->assertCount(1, $cantidades);
        $this->assertSame(1, $solo_barras['quedaron_afuera']['total']);
        $this->assertStringContainsString('no encontrado', $solo_barras['quedaron_afuera']['ejemplos'][0]['motivo']);
    }

    // =====================================================================
    // CA3 — lo que queda afuera, con su motivo y en un Excel
    // =====================================================================

    /**
     * CA3: sin cantidad, con texto, negativa, con variantes, sin código y repetido con cantidades distintas quedan afuera
     * con su motivo (los dos renglones del repetido); el repetido con la misma cantidad cuenta uno. El Excel de lo que quedó
     * afuera tiene esas filas y su link baja.
     *
     * @test
     */
    public function lo_que_no_entra_queda_con_motivo_y_en_un_excel()
    {
        $this->crear_articulo('Sin cantidad U283', ['provider_code' => 'C-1']);
        $this->crear_articulo('Con texto U283', ['provider_code' => 'C-2']);
        $this->crear_articulo('Negativa U283', ['provider_code' => 'C-3']);
        $con_variantes = $this->crear_articulo('Con variantes U283', ['provider_code' => 'C-V']);
        $this->crear_articulo('Repetido distinto U283', ['provider_code' => 'C-4']);
        $repetido_igual = $this->crear_articulo('Repetido igual U283', ['provider_code' => 'C-5']);
        $normal = $this->crear_articulo('Normal U283', ['provider_code' => 'C-6']);

        DB::table('article_variants')->insert([
            'article_id'          => $con_variantes->id,
            'variant_description' => 'Rojo',
            'stock'               => 1,
            'oculta'              => 0,
        ]);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => [
            ['Código', 'Cantidad'],     // 1
            ['C-1', ''],                // 2 sin cantidad
            ['C-2', 'abc'],             // 3 con texto
            ['C-3', -4],                // 4 negativa
            ['C-V', 5],                 // 5 con variantes
            ['C-4', 3],                 // 6 repetido, distinta cantidad
            ['C-4', 4],                 // 7 repetido, distinta cantidad
            ['C-5', 2],                 // 8 repetido, misma cantidad
            ['C-5', 2],                 // 9 repetido, misma cantidad
            ['C-6', 7],                 // 10 normal
            ['', 9],                    // 11 sin código
        ]]));

        $respuesta = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $cantidades = $this->cantidades_de($respuesta['tarjeta_id']);

        $this->assertCount(2, $cantidades, 'Sólo entran el repetido con la misma cantidad (cuenta uno) y el normal.');
        $this->assertEqualsWithDelta(2, $cantidades[$repetido_igual->id], self::DELTA);
        $this->assertEqualsWithDelta(7, $cantidades[$normal->id], self::DELTA);

        $afuera = $respuesta['quedaron_afuera'];

        $this->assertSame(7, $afuera['total'], 'Filas 2, 3, 4, 5, 6, 7 y 11.');

        // Los motivos, uno por fila (con el total en `por_motivo` y hasta 5 ejemplos en la respuesta).
        $this->assertLessThanOrEqual(5, count($afuera['ejemplos']));
        $this->assertSame(7, array_sum($afuera['por_motivo']));

        $motivos_juntos = implode(' | ', array_keys($afuera['por_motivo']));

        foreach (['sin cantidad', 'no es un número', 'negativa', 'variantes', 'repetido con cantidades distintas', 'sin código'] as $motivo) {
            $this->assertStringContainsString($motivo, $motivos_juntos, 'Falta el motivo «' . $motivo . '»: ' . $motivos_juntos);
        }

        $this->assertSame(2, $this->valor_del_motivo($afuera['por_motivo'], 'repetido con cantidades distintas'), 'Los DOS renglones del repetido quedan afuera.');

        // El Excel de lo que quedó afuera: el link baja y trae esas filas.
        $this->assertNotEmpty($afuera['excel'], 'El link del Excel va en la respuesta.');
        $this->assertStringContainsString('/asistente/archivo/', $afuera['excel']);

        $partes = explode('?t=', $afuera['excel']);
        $uuid = basename($partes[0]);

        $archivo = AiArchivo::where('uuid', $uuid)->first();

        $this->assertNotNull($archivo);
        $this->assertSame($this->dueno->id, (int) $archivo->user_id);

        $this->app['auth']->forgetGuards();

        $this->get('/asistente/archivo/' . $uuid . '?t=' . $partes[1])->assertStatus(200);

        $filas = $this->filas_del_excel($archivo->path);

        $this->assertSame(['Fila', 'Código', 'Cantidad', 'Motivo', 'Candidatos'], array_slice($filas[0], 0, 5), 'El encabezado del Excel.');
        $this->assertCount(8, $filas, 'El encabezado y las 7 filas que quedaron afuera.');

        $numeros_de_fila = [];

        foreach (array_slice($filas, 1) as $fila) {
            $numeros_de_fila[] = (int) $fila[0];
            $this->assertNotSame('', trim((string) $fila[3]), 'Cada fila lleva su motivo.');
        }

        sort($numeros_de_fila);

        $this->assertSame([2, 3, 4, 5, 6, 7, 11], $numeros_de_fila);

        // El aviso de la tarjeta lo dice antes del sí.
        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertStringContainsString('Quedan afuera:', implode("\n", $this->lineas_de($accion)));
    }

    /**
     * El valor de un motivo en `por_motivo`, buscando por un pedazo del texto del motivo.
     *
     * @param  array  $por_motivo
     * @param  string  $pedazo
     * @return int
     */
    protected function valor_del_motivo(array $por_motivo, $pedazo)
    {
        foreach ($por_motivo as $motivo => $cantidad) {

            if (strpos((string) $motivo, $pedazo) !== false) {
                return (int) $cantidad;
            }
        }

        return -1;
    }

    /**
     * En «sumar» los renglones del mismo código se suman (3 + 2 = 5); la cantidad 0 no tiene nada que sumar y queda afuera.
     *
     * @test
     */
    public function en_sumar_los_repetidos_se_suman_y_el_cero_queda_afuera()
    {
        $sumado = $this->crear_articulo('Sumado U283', ['provider_code' => 'S-1'], 11);
        $en_cero = $this->crear_articulo('En cero U283', ['provider_code' => 'S-2'], 4);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => [
            ['Código', 'Cantidad'],
            ['S-1', 3],
            ['S-1', 2],
            ['S-2', 0],
        ]]));

        $respuesta = $this->planilla($conversation, $assistant, ['modo' => 'sumar']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame('sumar', $respuesta['modo']);

        $cantidades = $this->cantidades_de($respuesta['tarjeta_id']);

        $this->assertCount(1, $cantidades);
        $this->assertEqualsWithDelta(5, $cantidades[$sumado->id], self::DELTA, '3 + 2 del mismo código son 5.');
        $this->assertArrayNotHasKey($en_cero->id, $cantidades);
        $this->assertSame(1, $respuesta['quedaron_afuera']['total']);

        // En «sumar» el «después» es lo que hay más lo que se suma.
        $this->assertEqualsWithDelta(11, $respuesta['unidades_antes'], self::DELTA);
        $this->assertEqualsWithDelta(16, $respuesta['unidades_despues'], self::DELTA);
        $this->assertSame('sumar', AiMessageAction::find($respuesta['tarjeta_id'])->datos['modo']);
    }

    /**
     * Cantidades escritas como las escribe una persona: «2,5» y «3.5» son decimales; «1.500,5» es mil quinientos y medio;
     * «1.500» es ambiguo (¿1.500 o 1,5?) y no se adivina; más de dos decimales tampoco se redondean en silencio.
     *
     * @test
     */
    public function cantidades_con_coma_o_punto_decimal()
    {
        $a = $this->crear_articulo('Coma U283', ['provider_code' => 'Q-1']);
        $b = $this->crear_articulo('Punto U283', ['provider_code' => 'Q-2']);
        $c = $this->crear_articulo('Miles y coma U283', ['provider_code' => 'Q-3']);
        $d = $this->crear_articulo('Ambigua U283', ['provider_code' => 'Q-4']);
        $e = $this->crear_articulo('Numérica U283', ['provider_code' => 'Q-5']);
        $f = $this->crear_articulo('Tres decimales U283', ['provider_code' => 'Q-6']);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => [
            ['Código', 'Cantidad'],
            ['Q-1', '2,5'],
            ['Q-2', '3.5'],
            ['Q-3', '1.500,5'],
            ['Q-4', '1.500'],
            ['Q-5', 1.25],
            ['Q-6', '1,234'],
        ]]));

        $respuesta = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $cantidades = $this->cantidades_de($respuesta['tarjeta_id']);

        $this->assertEqualsWithDelta(2.5, $cantidades[$a->id], 0.0001, '«2,5».');
        $this->assertEqualsWithDelta(3.5, $cantidades[$b->id], 0.0001, '«3.5».');
        $this->assertEqualsWithDelta(1500.5, $cantidades[$c->id], 0.0001, '«1.500,5».');
        $this->assertEqualsWithDelta(1.25, $cantidades[$e->id], 0.0001, 'Un número de Excel.');
        $this->assertArrayNotHasKey($d->id, $cantidades, '«1.500» no se adivina.');
        $this->assertArrayNotHasKey($f->id, $cantidades, 'Tres decimales no se redondean en silencio.');
        $this->assertSame(2, $respuesta['quedaron_afuera']['total']);

        $motivos_juntos = implode(' | ', array_keys($respuesta['quedaron_afuera']['por_motivo']));

        $this->assertStringContainsString('ambigua', $motivos_juntos);
        $this->assertStringContainsString('decimales', $motivos_juntos);
    }

    // =====================================================================
    // CA4 — el tope y lo que no se adivina
    // =====================================================================

    /**
     * CA4 (tope): 20.001 filas se rechazan enteras diciendo «20.000», sin tarjeta; con 20.000 el tope no se dispara.
     *
     * @test
     */
    public function el_tope_de_20000_filas_no_se_corta_en_silencio()
    {
        $filas_de_mas = [['Código', 'Cantidad']];

        for ($i = 1; $i <= 20001; $i++) {
            $filas_de_mas[] = ['X' . $i, 1];
        }

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => $filas_de_mas]));

        $respuesta = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertFalse($respuesta['ok']);
        $this->assertStringContainsString('20.000', (string) $respuesta['error'], 'El rechazo dice el tope.');
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Sin tarjeta: no se corta en silencio.');

        // Justo en el tope: se lee entera (ningún código existe, así que no hay nada para ajustar, pero no es por el tope).
        $filas_justas = array_slice($filas_de_mas, 0, 20001);

        list($conversation_dos, $assistant_dos) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => $filas_justas]));

        $en_el_tope = $this->planilla($conversation_dos, $assistant_dos, ['modo' => 'fijar']);

        $this->assertFalse($en_el_tope['ok']);
        $this->assertStringNotContainsString('tope', mb_strtolower((string) $en_el_tope['error']), 'Con 20.000 filas con datos no se dispara el tope: ' . $en_el_tope['error']);
        $this->assertStringContainsString('No se cargó nada', (string) $en_el_tope['error'], 'Ninguna se ubicó: se dice y no hay tarjeta.');
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_dos->id)->count());
    }

    /**
     * CA4 (columnas): sin columnas reconocibles se pregunta, mostrando los encabezados y 3 filas de muestra; con dos
     * candidatas a código también. Nunca se adivina por posición. Si la persona (o el modelo) las nombra, por encabezado o
     * por letra, se usan.
     *
     * @test
     */
    public function las_columnas_no_se_adivinan()
    {
        $articulo = $this->crear_articulo('Columnas U283', ['provider_code' => 'K-1']);

        // 1. Ninguna columna reconocible.
        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Hoja1' => [
            ['Producto', 'Total'],
            ['K-1', 3],
            ['K-2', 4],
            ['K-3', 5],
            ['K-4', 6],
        ]]));

        $sin_columnas = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertFalse($sin_columnas['ok']);
        $this->assertNotEmpty($sin_columnas['faltan'], 'Pregunta qué columnas son: ' . json_encode($sin_columnas));
        $this->assertSame(['Producto', 'Total'], $sin_columnas['opciones']['encabezados']);
        $this->assertCount(3, $sin_columnas['opciones']['muestra'], 'Tres filas de muestra.');
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());

        // 2. La persona las nombra: por encabezado y por letra.
        $por_encabezado = $this->planilla($conversation, $this->assistant_pendiente($conversation), [
            'modo' => 'fijar', 'columna_codigo' => 'Producto', 'columna_cantidad' => 'Total',
        ]);

        $this->assertTrue($por_encabezado['ok'], json_encode($por_encabezado));
        $this->assertEqualsWithDelta(3, $this->cantidades_de($por_encabezado['tarjeta_id'])[$articulo->id], self::DELTA);

        $por_letra = $this->planilla($conversation, $this->assistant_pendiente($conversation), [
            'modo' => 'fijar', 'columna_codigo' => 'A', 'columna_cantidad' => 'B',
        ]);

        $this->assertTrue($por_letra['ok'], json_encode($por_letra));
        $this->assertEqualsWithDelta(3, $this->cantidades_de($por_letra['tarjeta_id'])[$articulo->id], self::DELTA);

        // 3. Dos candidatas a código (código y código de barras): se pregunta, no se elige una.
        list($conversation_dos, $assistant_dos) = $this->conversacion_con_planilla($this->xlsx(['Hoja1' => [
            ['Código', 'Código de barras', 'Cantidad'],
            ['K-1', '7790000000001', 3],
        ]]));

        $dos_codigos = $this->planilla($conversation_dos, $assistant_dos, ['modo' => 'fijar']);

        $this->assertFalse($dos_codigos['ok']);
        $this->assertNotEmpty($dos_codigos['faltan']);
        $this->assertSame(['Código', 'Código de barras', 'Cantidad'], $dos_codigos['opciones']['encabezados']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_dos->id)->count());
    }

    /**
     * CA4 (modo): sin `modo` se pregunta si la cantidad es lo que hay o se suma; acá no se asume. Y con dos hojas con datos
     * sin decir cuál, también se pregunta.
     *
     * @test
     */
    public function el_modo_y_la_hoja_no_se_adivinan()
    {
        $articulo = $this->crear_articulo('Modo U283', ['provider_code' => 'M-1'], 2);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx([
            'Conteo' => [['Código', 'Cantidad'], ['M-1', 9]],
            'Viejo'  => [['Código', 'Cantidad'], ['M-1', 1]],
        ]));

        // Sin hoja: hay dos con datos.
        $sin_hoja = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertFalse($sin_hoja['ok']);
        $this->assertNotEmpty($sin_hoja['faltan']);
        $this->assertSame(['Conteo', 'Viejo'], $sin_hoja['opciones']['hojas']);

        // Con la hoja pero sin modo: pregunta el modo.
        $sin_modo = $this->planilla($conversation, $this->assistant_pendiente($conversation), ['hoja' => 'Conteo']);

        $this->assertFalse($sin_modo['ok']);
        $this->assertNotEmpty($sin_modo['faltan']);
        $this->assertStringContainsString('lo que hay', implode(' ', $sin_modo['faltan']), 'Pregunta si la cantidad es lo que hay o se suma.');
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Ninguna de las dos arma tarjeta.');

        // Con las dos cosas, sí; y se usa la hoja pedida.
        $completa = $this->planilla($conversation, $this->assistant_pendiente($conversation), ['hoja' => 'Conteo', 'modo' => 'fijar']);

        $this->assertTrue($completa['ok'], json_encode($completa));
        $this->assertSame('Conteo', $completa['planilla']['hoja']);
        $this->assertEqualsWithDelta(9, $this->cantidades_de($completa['tarjeta_id'])[$articulo->id], self::DELTA);
    }

    /**
     * Un CSV con «;», decimales con coma y Latin-1, y un .xls: los tres formatos de planilla se leen.
     *
     * @test
     */
    public function lee_csv_y_xls()
    {
        $uno = $this->crear_articulo('Csv uno U283', ['provider_code' => 'F-1']);
        $dos = $this->crear_articulo('Csv dos U283', ['provider_code' => 'F-2']);

        // CSV en Latin-1 (como lo guarda el Excel en español): «Código;Cantidad», decimal con coma.
        $csv = mb_convert_encoding("Código;Cantidad\nF-1;2,5\nF-2;4\n", 'ISO-8859-1', 'UTF-8');

        list($conversation, $assistant) = $this->conversacion_con_planilla($csv, 'conteo.csv', 'csv');

        $respuesta_csv = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($respuesta_csv['ok'], json_encode($respuesta_csv));

        $cantidades = $this->cantidades_de($respuesta_csv['tarjeta_id']);

        $this->assertEqualsWithDelta(2.5, $cantidades[$uno->id], 0.0001);
        $this->assertEqualsWithDelta(4, $cantidades[$dos->id], 0.0001);

        // El .xls.
        list($conversation_dos, $assistant_dos) = $this->conversacion_con_planilla(
            $this->xls([['Código', 'Cantidad'], ['F-1', 7], ['F-2', 8]]),
            'conteo.xls',
            'xls'
        );

        $respuesta_xls = $this->planilla($conversation_dos, $assistant_dos, ['modo' => 'fijar']);

        $this->assertTrue($respuesta_xls['ok'], json_encode($respuesta_xls));

        $cantidades = $this->cantidades_de($respuesta_xls['tarjeta_id']);

        $this->assertEqualsWithDelta(7, $cantidades[$uno->id], self::DELTA);
        $this->assertEqualsWithDelta(8, $cantidades[$dos->id], self::DELTA);
    }

    // =====================================================================
    // Depósitos y permisos
    // =====================================================================

    /**
     * Con depósitos: la tarjeta es del depósito nombrado (clave y datos), cuenta cuántos suben, bajan y no cambian contra lo
     * que hay en ESE depósito, deja afuera de la lista los que ya estaban en ese número, y no mira el otro depósito.
     *
     * @test
     */
    public function con_deposito_cuenta_lo_que_sube_baja_y_no_cambia()
    {
        $centro = Address::create(['street' => 'Centro U283', 'user_id' => $this->dueno->id]);
        $galpon = Address::create(['street' => 'Galpon U283', 'user_id' => $this->dueno->id]);

        $sube = $this->crear_articulo('Sube U283', ['provider_code' => 'D-1']);
        $sube->addresses()->syncWithoutDetaching([$centro->id => ['amount' => 4], $galpon->id => ['amount' => 100]]);

        $baja = $this->crear_articulo('Baja U283', ['provider_code' => 'D-2']);
        $baja->addresses()->syncWithoutDetaching([$centro->id => ['amount' => 10]]);

        $igual = $this->crear_articulo('Igual U283', ['provider_code' => 'D-3']);
        $igual->addresses()->syncWithoutDetaching([$centro->id => ['amount' => 6]]);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx(['Conteo' => [
            ['Código', 'Cantidad'],
            ['D-1', 9],
            ['D-2', 3],
            ['D-3', 6],
        ]]));

        // Con dos depósitos y sin decir cuál (ni uno por defecto), se pregunta.
        $sin_deposito = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertFalse($sin_deposito['ok']);
        $this->assertCount(2, $sin_deposito['opciones']['depositos']);

        $respuesta = $this->planilla($conversation, $this->assistant_pendiente($conversation), ['modo' => 'fijar', 'deposito' => 'Centro U283']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame('Centro U283', $respuesta['deposito']);
        $this->assertSame(2, $respuesta['articulos_a_ajustar'], 'El que ya estaba en 6 no se ajusta.');
        $this->assertSame(1, $respuesta['suben']);
        $this->assertSame(1, $respuesta['bajan']);
        $this->assertSame(1, $respuesta['sin_cambio']);
        $this->assertEqualsWithDelta(20, $respuesta['unidades_antes'], self::DELTA, '4 + 10 + 6 en el Centro (no cuenta el Galpón).');
        $this->assertEqualsWithDelta(18, $respuesta['unidades_despues'], self::DELTA, '9 + 3 + 6.');

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame('ajuste_stock_planilla:' . $centro->id, $accion->clave);
        $this->assertSame((int) $centro->id, (int) $accion->datos['deposito_id']);

        $cantidades = $this->cantidades_de($respuesta['tarjeta_id']);

        $this->assertCount(2, $cantidades);
        $this->assertArrayNotHasKey($igual->id, $cantidades);
        $this->assertStringContainsString('Depósito: Centro U283', implode("\n", $this->lineas_de($accion)));

        // El depósito no se toca antes del sí.
        $this->assertEqualsWithDelta(4, (float) DB::table('address_article')->where('article_id', $sube->id)->where('address_id', $centro->id)->value('amount'), self::DELTA);
        $this->assertEqualsWithDelta(100, (float) DB::table('address_article')->where('article_id', $sube->id)->where('address_id', $galpon->id)->value('amount'), self::DELTA);
    }

    /**
     * El permiso por sucursal de un empleado: con sólo `article.edit_stock_only_sucursal` puede proponer para SU sucursal
     * (la usa por defecto) y no para otra; sin ningún permiso de stock se rechaza.
     *
     * @test
     */
    public function el_empleado_de_una_sucursal_solo_ajusta_la_suya()
    {
        $suya = Address::create(['street' => 'Suya U283', 'user_id' => $this->dueno->id]);
        $ajena = Address::create(['street' => 'Ajena U283', 'user_id' => $this->dueno->id]);

        $articulo = $this->crear_articulo('Sucursal U283', ['provider_code' => 'E-1']);
        $articulo->addresses()->syncWithoutDetaching([$suya->id => ['amount' => 1], $ajena->id => ['amount' => 1]]);

        $empleado = $this->empleado(['article.edit_stock_only_sucursal'], $suya->id);

        $binario = $this->xlsx(['Conteo' => [['Código', 'Cantidad'], ['E-1', 8]]]);

        // A la sucursal ajena: no.
        list($conversation, $assistant) = $this->conversacion_con_planilla($binario, 'conteo.xlsx', 'xlsx', $empleado);

        $a_la_ajena = $this->planilla($conversation, $assistant, ['modo' => 'fijar', 'deposito' => 'Ajena U283']);

        $this->assertFalse($a_la_ajena['ok'], json_encode($a_la_ajena));
        $this->assertStringContainsString('sucursal que tiene asignada', (string) $a_la_ajena['error']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());

        // Sin decir depósito: el suyo.
        $por_defecto = $this->planilla($conversation, $this->assistant_pendiente($conversation), ['modo' => 'fijar']);

        $this->assertTrue($por_defecto['ok'], json_encode($por_defecto));
        $this->assertSame('Suya U283', $por_defecto['deposito']);
        $this->assertSame((int) $suya->id, (int) AiMessageAction::find($por_defecto['tarjeta_id'])->datos['deposito_id']);

        // Sin ningún permiso de stock: ni siquiera propone.
        $sin_permiso = $this->empleado([], $suya->id);

        list($conversation_dos, $assistant_dos) = $this->conversacion_con_planilla($binario, 'conteo.xlsx', 'xlsx', $sin_permiso);

        $rechazada = $this->planilla($conversation_dos, $assistant_dos, ['modo' => 'fijar']);

        $this->assertFalse($rechazada['ok']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_dos->id)->count());
    }

    /**
     * Un empleado del negocio con esos permisos y esa sucursal en su ficha.
     *
     * @param  array  $slugs
     * @param  int|null  $address_id
     * @return User
     */
    protected function empleado(array $slugs, $address_id = null)
    {
        $empleado = User::create([
            'name'       => 'Empleado U283',
            'email'      => 'empleado-u283-' . uniqid() . '@test.local',
            'password'   => Hash::make('secreto'),
            'owner_id'   => $this->dueno->id,
            'address_id' => $address_id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {
                $permiso = PermissionEmpresa::forceCreate(['name' => $slug, 'slug' => $slug, 'model_name' => 'article']);
            }

            $ids[] = $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }
}
