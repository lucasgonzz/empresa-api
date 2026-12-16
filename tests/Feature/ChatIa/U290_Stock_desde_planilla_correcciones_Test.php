<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaAjusteDeStockPorPlanillaIaHelper;
use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261216, tanda T1, RONDA 2: un test por cada hallazgo reproducido por los dos revisores de la
 * ronda 1 (los tests de U283 y U284 no se tocan).
 *
 * LECTURA: 1 el código y la cantidad salen de la MISMA fila de encabezado (y con dos «Cantidad» se pregunta); 2 con
 * columnas pedidas por letra ninguna fila se descarta en silencio; 3 una fecha en un .xls no entra como número de serie;
 * 4 un csv con «;» y comas en la descripción se lee y «1,500» es ambiguo; 5 la tarjeta cuenta las repetidas que juntó y
 * los códigos ubicados por aproximación, y la cuenta cierra.
 * EJECUCIÓN: 6 una segunda confirmación espera a que termine el ajuste en curso; 7 una excepción DESPUÉS del commit de un
 * sub-lote no deja la cola parada; 8 «sumar» sobre un stock negativo que sigue negativo queda afuera con el motivo real;
 * 9 un artículo que recibió variantes entre la tarjeta y la ejecución se cuenta como no hecho.
 *
 * Ningún test sale a la red. PHP 7.4: sin match, str_contains, nullsafe ni argumentos nombrados.
 *
 * @group chat-ia
 */
class U290_Stock_desde_planilla_correcciones_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    const TOOL = 'proponer_ajuste_de_stock_por_planilla';

    const JOB = \App\Jobs\ProcessAjusteDeStockPorPlanillaJob::class;

    const DELTA = 0.01;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake('local');
    }

    // ---------------------------------------------------------------- fixtures

    protected function xlsx(array $filas)
    {
        $ruta = tempnam(sys_get_temp_dir(), 'u290');

        $escritor = OpenSpoutCompatible::createXLSXWriter();
        $escritor->openToFile($ruta);
        $escritor->getCurrentSheet()->setName('Conteo');

        foreach ($filas as $fila) {
            $escritor->addRow(OpenSpoutCompatible::createRowFromArray($fila));
        }

        $escritor->close();

        $binario = (string) file_get_contents($ruta);

        @unlink($ruta);

        return $binario;
    }

    protected function conversacion_con_planilla($binario, $tipo = 'xlsx')
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $mensaje = AiMessage::create([
            'ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Ajustá el stock con el conteo', 'estado' => 'listo',
        ]);

        $path = 'asistente_archivos/' . $this->dueno->id . '/' . $mensaje->id . '/1.' . $tipo;

        Storage::disk('local')->put($path, $binario);

        $mensaje->archivos = [[
            'orden' => 1, 'nombre' => 'conteo.' . $tipo, 'tipo' => $tipo, 'mime' => 'x', 'tamano' => strlen($binario), 'path' => $path,
            'estado' => 'listo', 'texto' => 'x', 'recortado' => true, 'error' => null,
        ]];

        $mensaje->save();

        return [$conversation, $this->assistant_pendiente($conversation)];
    }

    protected function assistant_pendiente(AiConversation $conversation)
    {
        return AiMessage::create([
            'ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true,
        ]);
    }

    protected function planilla($conversation, $assistant, array $input = [])
    {
        $resultado = HerramientasDeCarga::ejecutar(self::TOOL, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    protected function crear_articulo($nombre, array $extra = [], $stock = 0)
    {
        $articulo = Article::create(array_merge(['name' => $nombre, 'user_id' => $this->dueno->id, 'status' => 'active'], $extra));

        DB::table('articles')->where('id', $articulo->id)->update(['stock' => $stock]);

        return $articulo->fresh();
    }

    protected function cantidades_de($tarjeta_id)
    {
        $cantidades = [];

        foreach (AiMessageAction::find($tarjeta_id)->datos['filas'] as $fila) {
            $cantidades[(int) $fila[0]] = (float) $fila[1];
        }

        return $cantidades;
    }

    protected function lineas_de($accion)
    {
        $lineas = [];

        foreach ($accion->presentacion['renglones'] as $renglon) {
            $lineas[] = $renglon['etiqueta'] . ': ' . $renglon['valor'];
        }

        return implode("\n", $lineas);
    }

    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta.';
        $assistant->estado = 'listo';
        $assistant->save();

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    protected function articulos_en_serie($cantidad, $stock)
    {
        $filas = [];

        for ($i = 1; $i <= $cantidad; $i++) {
            $filas[] = [
                'user_id' => $this->dueno->id, 'name' => 'Articulo U290 ' . $i, 'provider_code' => 'J-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'status' => 'active', 'stock' => $stock, 'created_at' => now(), 'updated_at' => now(),
            ];
        }

        foreach (array_chunk($filas, 300) as $tanda) {
            DB::table('articles')->insert($tanda);
        }

        return DB::table('articles')->where('user_id', $this->dueno->id)->where('provider_code', 'like', 'J-%')
            ->orderBy('provider_code')->pluck('id')->map(function ($id) {
                return (int) $id;
            })->all();
    }

    protected function planilla_en_serie($cantidad_de_filas, $cantidad)
    {
        $filas = [['Código', 'Cantidad']];

        for ($i = 1; $i <= $cantidad_de_filas; $i++) {
            $filas[] = ['J-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), $cantidad];
        }

        return $this->xlsx($filas);
    }

    /** Propone y confirma con la cola falsa: devuelve [conversation, assistant, tarjeta_id]. */
    protected function tarjeta_confirmada($binario, array $input)
    {
        list($conversation, $assistant) = $this->conversacion_con_planilla($binario);

        $respuesta = $this->planilla($conversation, $assistant, $input);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        return [$conversation, (int) $respuesta['tarjeta_id']];
    }

    protected function job_con_cursor($cursor)
    {
        foreach (Queue::pushed(self::JOB)->values()->all() as $job) {

            if ((int) $job->cursor_esperado === (int) $cursor) {
                return $job;
            }
        }

        return null;
    }

    // ------------------------------------------------------------- 1. encabezado

    /**
     * Hallazgo 1: con «STOCK» de título en A1 y los encabezados «N° | Código | Stock» en la fila 2, el código y la cantidad salen de
     * la fila de encabezados (no del título); con dos columnas «Cantidad» se pregunta; y la tarjeta dice de qué columnas leyó.
     *
     * @test
     */
    public function el_codigo_y_la_cantidad_salen_de_la_misma_fila_de_encabezado()
    {
        $a = $this->crear_articulo('Uno U290', ['provider_code' => 'K-1']);
        $b = $this->crear_articulo('Dos U290', ['provider_code' => 'K-2']);
        $c = $this->crear_articulo('Tres U290', ['provider_code' => 'K-3']);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx([
            ['STOCK'],
            ['N°', 'Código', 'Stock'],
            [1, 'K-1', 50],
            [2, 'K-2', 60],
            [3, 'K-3', 70],
        ]));

        $r = $this->planilla($conversation, $assistant, ['modo' => 'fijar', 'columna_codigo' => 'Código', 'columna_cantidad' => 'Stock']);

        $this->assertTrue($r['ok'], json_encode($r));

        $cantidades = $this->cantidades_de($r['tarjeta_id']);

        $this->assertEqualsWithDelta(50, $cantidades[$a->id], self::DELTA, 'No el número de renglón.');
        $this->assertEqualsWithDelta(60, $cantidades[$b->id], self::DELTA);
        $this->assertEqualsWithDelta(70, $cantidades[$c->id], self::DELTA);
        $this->assertSame(0, $r['quedaron_afuera']['total']);
        $this->assertSame('B', $r['planilla']['letra_codigo']);
        $this->assertSame('C', $r['planilla']['letra_cantidad']);

        $lineas = $this->lineas_de(AiMessageAction::find($r['tarjeta_id']));

        $this->assertStringContainsString('Columnas:', $lineas);
        $this->assertStringContainsString('columna B', $lineas);
        $this->assertStringContainsString('columna C', $lineas);

        // Sin pedir nada, también: el título «STOCK» no es el encabezado.
        $sin_pedir = $this->planilla($conversation, $this->assistant_pendiente($conversation), ['modo' => 'fijar']);

        $this->assertTrue($sin_pedir['ok'], json_encode($sin_pedir));
        $this->assertEqualsWithDelta(50, $this->cantidades_de($sin_pedir['tarjeta_id'])[$a->id], self::DELTA);

        // Con el título «Conteo» y las columnas por letra, no se informa una columna que no se leyó.
        list($conversation_dos, $assistant_dos) = $this->conversacion_con_planilla($this->xlsx([
            ['Conteo'],
            ['N°', 'Código', 'Cantidad'],
            [1, 'K-1', 5],
        ]));

        $por_letra = $this->planilla($conversation_dos, $assistant_dos, ['modo' => 'fijar', 'columna_codigo' => 'B', 'columna_cantidad' => 'C']);

        $this->assertTrue($por_letra['ok'], json_encode($por_letra));
        $this->assertNotSame('Conteo', $por_letra['planilla']['columna_codigo']);
        $this->assertSame('B', $por_letra['planilla']['letra_codigo']);

        // Dos columnas «Cantidad»: se pregunta, no se elige la primera.
        list($conversation_tres, $assistant_tres) = $this->conversacion_con_planilla($this->xlsx([
            ['Código', 'Cantidad', 'Cantidad'],
            ['K-1', 5, 9],
        ]));

        $dos = $this->planilla($conversation_tres, $assistant_tres, ['modo' => 'fijar']);

        $this->assertFalse($dos['ok']);
        $this->assertNotEmpty($dos['faltan']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_tres->id)->count());

        $dos_pedida = $this->planilla($conversation_tres, $this->assistant_pendiente($conversation_tres), ['modo' => 'fijar', 'columna_cantidad' => 'Cantidad']);

        $this->assertFalse($dos_pedida['ok'], 'Aunque la nombre, si hay dos con ese nombre se pregunta.');
    }

    // ---------------------------------------------------------- 2. columnas por letra

    /**
     * Hallazgo 2: con las columnas pedidas por letra no se buscan sinónimos de encabezado: una fila de datos con «UNI» no se vuelve
     * encabezado y ninguna fila desaparece; la que no sirve queda afuera con su motivo.
     *
     * @test
     */
    public function con_columnas_por_letra_ninguna_fila_se_descarta_en_silencio()
    {
        $a = $this->crear_articulo('Uno U290', ['provider_code' => 'K-1']);
        $b = $this->crear_articulo('Dos U290', ['provider_code' => 'K-2']);
        $d = $this->crear_articulo('Cuatro U290', ['provider_code' => 'K-4']);
        $pieza = $this->crear_articulo('Pieza U290', ['provider_code' => 'Pieza']);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx([
            ['Pieza', 'Hay', 'Medida'],
            ['K-1', 5, 'KG'],
            ['K-2', 6, 'KG'],
            ['K-3', 'UNI', 'UNI'],
            ['K-4', 7, 'UNI'],
        ]));

        $r = $this->planilla($conversation, $assistant, ['modo' => 'fijar', 'columna_codigo' => 'A', 'columna_cantidad' => 'B']);

        $this->assertTrue($r['ok'], json_encode($r));

        $cantidades = $this->cantidades_de($r['tarjeta_id']);

        $this->assertEqualsWithDelta(5, $cantidades[$a->id], self::DELTA);
        $this->assertEqualsWithDelta(6, $cantidades[$b->id], self::DELTA);
        $this->assertEqualsWithDelta(7, $cantidades[$d->id], self::DELTA);
        $this->assertSame(5, $r['planilla']['filas_leidas'], 'Las cinco filas, la primera incluida.');
        $this->assertSame(2, $r['quedaron_afuera']['total'], 'Pieza/Hay y K-3/UNI quedan afuera, con motivo.');

        $motivos = implode(' | ', array_keys((array) $r['quedaron_afuera']['por_motivo']));

        $this->assertStringContainsString('no es un número', $motivos);
    }

    // ------------------------------------------------------------- 3. fechas en .xls

    /**
     * Hallazgo 3: una fecha en la cantidad de un .xls queda afuera (no entra como número de serie) y una fecha en el código se escribe
     * como fecha, igual que en .xlsx.
     *
     * @test
     */
    public function una_fecha_en_un_xls_no_entra_como_numero_de_serie()
    {
        $this->crear_articulo('Uno U290', ['provider_code' => 'F-1']);

        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Conteo');
        $hoja->setCellValueExplicit('A1', 'Código', 's');
        $hoja->setCellValueExplicit('B1', 'Cantidad', 's');
        $hoja->setCellValueExplicit('A2', 'F-1', 's');
        $hoja->setCellValue('B2', Date::PHPToExcel(mktime(0, 0, 0, 3, 5, 2026)));
        $hoja->getStyle('B2')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $hoja->setCellValue('A3', Date::PHPToExcel(mktime(0, 0, 0, 3, 5, 2026)));
        $hoja->getStyle('A3')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $hoja->setCellValueExplicit('B3', '4', 's');

        $ruta = tempnam(sys_get_temp_dir(), 'u290');

        IOFactory::createWriter($libro, 'Xls')->save($ruta);

        $binario = (string) file_get_contents($ruta);

        @unlink($ruta);

        list($conversation, $assistant) = $this->conversacion_con_planilla($binario, 'xls');

        $r = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertFalse($r['ok'], 'Las dos filas quedan afuera: ' . json_encode($r));

        $ejemplos = $r['opciones']['quedaron_afuera']['ejemplos'];

        $por_fila = [];

        foreach ($ejemplos as $ejemplo) {
            $por_fila[(int) $ejemplo['fila']] = $ejemplo;
        }

        $this->assertStringContainsString('no es un número', $por_fila[2]['motivo'], 'La fecha en la cantidad no es 46.086 unidades.');
        $this->assertSame('05/03/2026', $por_fila[3]['codigo'], 'La fecha en el código se escribe como fecha.');
    }

    // ------------------------------------------------------------------- 4. csv

    /**
     * Hallazgo 4: un csv con «;» y comas en la descripción se lee con el separador del encabezado (como ArchivosAdjuntosIaHelper), y
     * «1,500» en un csv separado por coma es ambiguo: afuera con motivo, nunca 1,5 callado.
     *
     * @test
     */
    public function un_csv_con_punto_y_coma_y_comas_en_la_descripcion_se_lee()
    {
        $a = $this->crear_articulo('Uno U290', ['provider_code' => 'K-1']);
        $b = $this->crear_articulo('Dos U290', ['provider_code' => 'K-2']);

        $csv = "Código;Descripción;Cantidad\n"
            . "K-1;Tornillo, cabeza plana, rosca fina, 6 mm;5\n"
            . "K-2;Tarugo, nylon, 8 mm, con tope, x100;7\n";

        list($conversation, $assistant) = $this->conversacion_con_planilla($csv, 'csv');

        $r = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($r['ok'], json_encode($r));

        $cantidades = $this->cantidades_de($r['tarjeta_id']);

        $this->assertEqualsWithDelta(5, $cantidades[$a->id], self::DELTA);
        $this->assertEqualsWithDelta(7, $cantidades[$b->id], self::DELTA);

        // Separado por coma, «1,500» (entre comillas) es ambiguo.
        $coma = "Código,Cantidad\nK-1,\"1,500\"\nK-2,3\n";

        list($conversation_dos, $assistant_dos) = $this->conversacion_con_planilla($coma, 'csv');

        $r2 = $this->planilla($conversation_dos, $assistant_dos, ['modo' => 'fijar']);

        $this->assertTrue($r2['ok'], json_encode($r2));
        $this->assertArrayNotHasKey($a->id, $this->cantidades_de($r2['tarjeta_id']), 'No entra como 1,5.');
        $this->assertSame(1, $r2['quedaron_afuera']['total']);
        $this->assertStringContainsString('ambigua', implode(' | ', array_keys((array) $r2['quedaron_afuera']['por_motivo'])));
    }

    // ------------------------------------------------------------ 5. la cuenta cierra

    /**
     * Hallazgo 5: la tarjeta dice cuántas filas repetidas juntó y cuántos códigos ubicó por aproximación (con ejemplos), la cuenta cierra
     * (filas leídas = artículos + juntadas + afuera) y un código aproximado que cae en un artículo que otro código ya tomó exacto queda
     * afuera, no se suma.
     *
     * @test
     */
    public function la_tarjeta_cuenta_lo_juntado_y_lo_aproximado_y_la_cuenta_cierra()
    {
        $a = $this->crear_articulo('Exacto U290', ['bar_code' => '316-270']);
        $b = $this->crear_articulo('Aproximado U290', ['bar_code' => '555-100']);
        $c = $this->crear_articulo('Repetido U290', ['provider_code' => 'C-1']);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx([
            ['Código', 'Cantidad'],
            ['316-270', 4],
            ['31-6270', 5],
            ['555 100', 6],
            ['C-1', 2],
            ['C-1', 2],
        ]));

        $r = $this->planilla($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($r['ok'], json_encode($r));

        $cantidades = $this->cantidades_de($r['tarjeta_id']);

        $this->assertEqualsWithDelta(4, $cantidades[$a->id], self::DELTA, 'El aproximado no se suma al exacto.');
        $this->assertEqualsWithDelta(6, $cantidades[$b->id], self::DELTA);
        $this->assertEqualsWithDelta(2, $cantidades[$c->id], self::DELTA);

        $this->assertSame(['filas_leidas' => 5, 'articulos' => 3, 'juntadas' => 1, 'afuera' => 1], $r['cuenta']);
        $this->assertSame(5, $r['cuenta']['articulos'] + $r['cuenta']['juntadas'] + $r['cuenta']['afuera']);

        $this->assertSame(1, $r['aproximados']['total']);
        $this->assertSame('555 100', $r['aproximados']['ejemplos'][0]['codigo']);
        $this->assertSame('555-100', $r['aproximados']['ejemplos'][0]['encontrado']);

        $this->assertStringContainsString('aproximado', $r['quedaron_afuera']['ejemplos'][0]['motivo']);

        $lineas = $this->lineas_de(AiMessageAction::find($r['tarjeta_id']));

        $this->assertStringContainsString('Repetidas juntadas: 1', $lineas);
        $this->assertStringContainsString('Ubicados por aproximación: 1', $lineas);
        $this->assertStringContainsString('555 100 → 555-100', $lineas);
    }

    // ----------------------------------------------------------- 6. una a la vez

    /**
     * Hallazgo 6: mientras hay otro ajuste de planilla del mismo dueño sin terminar, la segunda confirmación da un 422 claro y su
     * tarjeta sigue pendiente; cuando el primero termina se confirma. Uno fallido o terminado no bloquea (el vencimiento por
     * tiempo se retiró en la ronda 3: ver U291).
     *
     * @test
     */
    public function una_segunda_confirmacion_espera_a_que_termine_el_ajuste_en_curso()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(3, 4);

        list($conversation_uno, $primera) = $this->tarjeta_confirmada($this->planilla_en_serie(3, 9), ['modo' => 'fijar']);

        list($conversation_dos, $assistant_dos) = $this->conversacion_con_planilla($this->planilla_en_serie(3, 1));

        $segunda = $this->planilla($conversation_dos, $assistant_dos, ['modo' => 'fijar']);

        $this->assertTrue($segunda['ok'], json_encode($segunda));

        $negada = $this->confirmar($conversation_dos, $assistant_dos, $segunda['tarjeta_id']);

        $negada->assertStatus(422);
        $this->assertStringContainsString('en curso', (string) $negada->json('message'));
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($segunda['tarjeta_id'])->estado, 'Sigue pendiente.');
        Queue::assertPushed(self::JOB, 1);

        // El primero termina de verdad: se corre su job.
        $this->job_con_cursor(0)->handle();

        $this->assertTrue((bool) AiMessageAction::find($primera)->resultado->planilla->terminada);

        $this->confirmar($conversation_dos, $assistant_dos, $segunda['tarjeta_id'])->assertStatus(200);
        Queue::assertPushed(self::JOB, 2);

        // Una tercera mientras la segunda corre: bloqueada; cuando la segunda termina, ya no.
        list($conversation_tres, $assistant_tres) = $this->conversacion_con_planilla($this->planilla_en_serie(3, 2));

        $tercera = $this->planilla($conversation_tres, $assistant_tres, ['modo' => 'fijar']);

        $this->confirmar($conversation_tres, $assistant_tres, $tercera['tarjeta_id'])->assertStatus(422);

        Queue::pushed(self::JOB)->values()->last()->handle();

        $this->assertTrue((bool) AiMessageAction::find($segunda['tarjeta_id'])->resultado->planilla->terminada);

        $this->confirmar($conversation_tres, $assistant_tres, $tercera['tarjeta_id'])->assertStatus(200);

        // Uno fallido no bloquea: se cierra la tercera como fallida y una cuarta se confirma.
        $ultimo = Queue::pushed(self::JOB)->values()->last();
        $ultimo->failed(new \RuntimeException('falla simulada'));

        $this->assertTrue((bool) AiMessageAction::find($tercera['tarjeta_id'])->resultado->planilla->fallo);

        // La segunda terminó y la tercera falló: una cuarta se confirma.
        list($conversation_cuatro, $assistant_cuatro) = $this->conversacion_con_planilla($this->planilla_en_serie(3, 3));

        $cuarta = $this->planilla($conversation_cuatro, $assistant_cuatro, ['modo' => 'fijar']);

        $this->confirmar($conversation_cuatro, $assistant_cuatro, $cuarta['tarjeta_id'])->assertStatus(200);
    }

    // ---------------------------------------------- 7. excepción después del commit

    /**
     * Hallazgo 7: si DB::transaction() lanza con el commit de un sub-lote ya hecho (un listener de after_commit), el cursor guardado es el
     * nuevo: la continuación sale desde ahí (no desde el cursor viejo, que no encolaba nada) y el ajuste termina bien.
     *
     * @test
     */
    public function una_excepcion_despues_del_commit_no_deja_la_cola_parada()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(250, 3);

        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada($this->planilla_en_serie(250, 20), ['modo' => 'fijar']);

        DobleConFallaPostCommitU290::$cursor_que_arma = 200;

        Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, function () {

            if (DobleConFallaPostCommitU290::$armada) {

                DobleConFallaPostCommitU290::$armada = false;

                throw new \RuntimeException('falla después del commit');
            }
        });

        // El primer sub-lote quedó guardado y el segundo (cursor 200) se guarda pero su commit lanza.
        DobleConFallaPostCommitU290::correr_tanda($tarjeta_id, 0);

        $this->assertSame(200, (int) AiMessageAction::find($tarjeta_id)->resultado->planilla->cursor, 'El segundo sub-lote quedó guardado.');

        $continuacion = $this->job_con_cursor(200);

        $this->assertNotNull($continuacion, 'La continuación sale desde el cursor guardado, no desde el viejo.');

        $continuacion->handle();

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(20, (float) DB::table('articles')->where('id', $id)->value('stock'), self::DELTA);
        }

        $this->assertSame(250, (int) DB::table('stock_movements')->whereIn('article_id', $ids)->count(), 'Ni uno de más.');
        $this->assertTrue((bool) AiMessageAction::find($tarjeta_id)->resultado->planilla->terminada);
    }

    // -------------------------------------------------------- 8. sumar sobre negativo

    /**
     * Hallazgo 8: «sumar» 5 a un stock de −10 (que sigue negativo) queda afuera en la PROPUESTA con el motivo real; uno que pasa a
     * positivo se ajusta. Y si el stock bajó a negativo entre la tarjeta y la ejecución, el motivo del no hecho también es el real.
     *
     * @test
     */
    public function sumar_sobre_un_stock_negativo_que_sigue_negativo_queda_afuera_con_el_motivo_real()
    {
        Queue::fake();

        $negativo = $this->crear_articulo('Negativo U290', ['provider_code' => 'N-1'], -10);
        $se_arregla = $this->crear_articulo('Se arregla U290', ['provider_code' => 'N-2'], -3);
        $cambia = $this->crear_articulo('Cambia U290', ['provider_code' => 'N-3'], 10);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx([
            ['Código', 'Cantidad'], ['N-1', 5], ['N-2', 5], ['N-3', 5],
        ]));

        $r = $this->planilla($conversation, $assistant, ['modo' => 'sumar']);

        $this->assertTrue($r['ok'], json_encode($r));

        $cantidades = $this->cantidades_de($r['tarjeta_id']);

        $this->assertArrayNotHasKey($negativo->id, $cantidades);
        $this->assertEqualsWithDelta(5, $cantidades[$se_arregla->id], self::DELTA);
        $this->assertSame(1, $r['quedaron_afuera']['total']);
        $this->assertStringContainsString('tiene -10 y sumando 5 sigue en negativo: corregilo aparte', $r['quedaron_afuera']['ejemplos'][0]['motivo']);

        // Entre la tarjeta y la ejecución «Cambia» queda en -20: al ejecutar el motivo es el real, no el de «restar».
        DB::table('articles')->where('id', $cambia->id)->update(['stock' => -20]);

        $this->confirmar($conversation, $assistant, $r['tarjeta_id'])->assertStatus(200);

        Queue::pushed(self::JOB)->values()->last()->handle();

        $this->assertEqualsWithDelta(-20, (float) DB::table('articles')->where('id', $cambia->id)->value('stock'), self::DELTA);

        $texto = AiMessageAction::find($r['tarjeta_id'])->resultado->texto;

        $this->assertStringContainsString('sigue en negativo', $texto);
        $this->assertStringNotContainsString('restarle', $texto);
    }

    // ------------------------------------------------- 9. variantes al ejecutar

    /**
     * Hallazgo 9: un artículo que recibió variantes entre la tarjeta y la ejecución no se ajusta (tampoco por el camino de depósitos): se
     * cuenta como no hecho con su motivo.
     *
     * @test
     */
    public function un_articulo_que_recibio_variantes_antes_de_ejecutar_es_un_no_hecho()
    {
        Queue::fake();

        $centro = Address::create(['street' => 'Centro U290', 'user_id' => $this->dueno->id]);
        Address::create(['street' => 'Galpon U290', 'user_id' => $this->dueno->id]);

        $con = $this->crear_articulo('Con variantes U290', ['provider_code' => 'V-1']);
        $con->addresses()->syncWithoutDetaching([$centro->id => ['amount' => 2]]);

        $sin = $this->crear_articulo('Sin variantes U290', ['provider_code' => 'V-2']);
        $sin->addresses()->syncWithoutDetaching([$centro->id => ['amount' => 2]]);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx([
            ['Código', 'Cantidad'], ['V-1', 9], ['V-2', 9],
        ]));

        $r = $this->planilla($conversation, $assistant, ['modo' => 'fijar', 'deposito' => 'Centro U290']);

        $this->assertTrue($r['ok'], json_encode($r));

        DB::table('article_variants')->insert(['article_id' => $con->id, 'variant_description' => 'Rojo', 'stock' => 1, 'oculta' => 0]);

        $this->confirmar($conversation, $assistant, $r['tarjeta_id'])->assertStatus(200);

        Queue::pushed(self::JOB)->values()->last()->handle();

        $this->assertEqualsWithDelta(2, (float) DB::table('address_article')->where('article_id', $con->id)->where('address_id', $centro->id)->value('amount'), self::DELTA, 'No se toca.');
        $this->assertEqualsWithDelta(9, (float) DB::table('address_article')->where('article_id', $sin->id)->where('address_id', $centro->id)->value('amount'), self::DELTA);

        $plan = AiMessageAction::find($r['tarjeta_id'])->resultado->planilla;

        $this->assertSame(1, (int) $plan->hechos);
        $this->assertSame(1, (int) $plan->no_hechos);
        $this->assertStringContainsString('variantes', AiMessageAction::find($r['tarjeta_id'])->resultado->texto);
    }
}

/**
 * Doble de la ejecución para el hallazgo 7: después de guardar el sub-lote que ARRANCA en `$cursor_que_arma` deja armado un listener que lanza
 * en el próximo commit (el del propio sub-lote), como un after_commit que falla.
 */
class DobleConFallaPostCommitU290 extends PropuestaAjusteDeStockPorPlanillaIaHelper
{
    /** @var int */
    public static $cursor_que_arma = 0;

    /** @var bool */
    public static $armada = false;

    protected static function correr_sublote($accion_id, $cursor_esperado, $adoptar, $inicio, $token): array
    {
        $paso = parent::correr_sublote($accion_id, $cursor_esperado, $adoptar, $inicio, $token);

        if ($paso['estado'] === 'sigue' && (int) $paso['cursor'] === (int) self::$cursor_que_arma) {
            self::$armada = true;
        }

        return $paso;
    }
}
