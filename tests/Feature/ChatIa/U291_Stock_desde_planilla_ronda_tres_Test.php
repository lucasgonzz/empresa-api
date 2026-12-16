<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261216, tanda T1, RONDA 3: las dos conductas que la revisión 2 rechazó y que se RETIRAN (regla §4.4).
 *
 *  1. Mezclar una columna por letra con otra por nombre: las columnas se piden las DOS por letra o NINGUNA. Con una sola letra (venga o no la otra por
 *     nombre) no hay tarjeta: se pregunta pidiendo las dos letras, con los encabezados reales (no el título) y tres filas de muestra con la letra de cada columna.
 *  2. El vencimiento a los 120 minutos de un ajuste sin avance: mientras el anterior no esté terminado o fallido, la confirmación nueva da 422 (con
 *     cuántos van y el aviso a soporte) y la tarjeta sigue pendiente; la vieja, cuando avanza, termina bien.
 *
 * PHP 7.4: sin match, str_contains, nullsafe ni argumentos nombrados.
 *
 * @group chat-ia
 */
class U291_Stock_desde_planilla_ronda_tres_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    const TOOL = 'proponer_ajuste_de_stock_por_planilla';

    const JOB = \App\Jobs\ProcessAjusteDeStockPorPlanillaJob::class;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake('local');
    }

    protected function xlsx(array $filas)
    {
        $ruta = tempnam(sys_get_temp_dir(), 'u291');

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

    protected function conversacion_con_planilla($binario)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $mensaje = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Ajustá el stock', 'estado' => 'listo']);

        $path = 'asistente_archivos/' . $this->dueno->id . '/' . $mensaje->id . '/1.xlsx';

        Storage::disk('local')->put($path, $binario);

        $mensaje->archivos = [[
            'orden' => 1, 'nombre' => 'conteo.xlsx', 'tipo' => 'xlsx', 'mime' => 'x', 'tamano' => strlen($binario), 'path' => $path,
            'estado' => 'listo', 'texto' => 'x', 'recortado' => true, 'error' => null,
        ]];

        $mensaje->save();

        return [$conversation, $this->assistant_pendiente($conversation)];
    }

    protected function assistant_pendiente(AiConversation $conversation)
    {
        return AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);
    }

    protected function planilla($conversation, $assistant, array $input = [])
    {
        $resultado = HerramientasDeCarga::ejecutar(self::TOOL, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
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
                'user_id' => $this->dueno->id, 'name' => 'Articulo U291 ' . $i, 'provider_code' => 'J-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'status' => 'active', 'stock' => $stock, 'created_at' => now(), 'updated_at' => now(),
            ];
        }

        DB::table('articles')->insert($filas);

        return DB::table('articles')->where('user_id', $this->dueno->id)->where('provider_code', 'like', 'J-%')->orderBy('provider_code')->pluck('id')->all();
    }

    protected function planilla_en_serie($filas_n, $cantidad)
    {
        $filas = [['Código', 'Cantidad']];

        for ($i = 1; $i <= $filas_n; $i++) {
            $filas[] = ['J-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), $cantidad];
        }

        return $this->xlsx($filas);
    }

    /**
     * Retiro 1: con una sola columna por letra (con o sin la otra por nombre) no hay tarjeta y se pregunta por las dos letras, mostrando los
     * encabezados reales (no el título «STOCK») y tres filas de muestra con la letra de cada columna. Las dos letras juntas sí valen, y sin nada
     * con un encabezado ambiguo también se pregunta por las candidatas reales.
     *
     * @test
     */
    public function con_una_sola_letra_se_pregunta_por_las_dos_y_no_hay_tarjeta()
    {
        Article::create(['name' => 'Uno U291', 'user_id' => $this->dueno->id, 'status' => 'active', 'provider_code' => 'K-1']);

        $filas = [
            ['STOCK'],
            ['Código', 'Código de barras', 'Descripción', 'Stock'],
            ['K-1', '7791', 'Tornillo', 50],
            ['K-2', '7792', 'Tarugo', 60],
            ['K-3', '7793', 'Clavo', 70],
            ['K-4', '7794', 'Bulón', 80],
        ];

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->xlsx($filas));

        foreach ([['columna_codigo' => 'B'], ['columna_codigo' => 'B', 'columna_cantidad' => 'Stock'], ['columna_cantidad' => 'D'], ['columna_codigo' => 'Código', 'columna_cantidad' => 'D']] as $pedido) {

            $r = $this->planilla($conversation, $this->assistant_pendiente($conversation), array_merge(['modo' => 'fijar'], $pedido));

            $this->assertFalse($r['ok'], json_encode($pedido) . ': ' . json_encode($r));
            $this->assertStringContainsString('las dos', implode(' ', $r['faltan']), json_encode($pedido));
            $this->assertSame(['Código', 'Código de barras', 'Descripción', 'Stock'], $r['opciones']['encabezados'], 'Los encabezados reales, no el título.');
            $this->assertSame(['A', 'B', 'C', 'D'], $r['opciones']['letras']);
            $this->assertCount(3, $r['opciones']['muestra']);
            $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Ninguna tarjeta: ' . json_encode($pedido));
        }

        // Sin pedir nada, el encabezado es ambiguo (dos columnas de código): se muestran las candidatas reales.
        $sin_pedir = $this->planilla($conversation, $this->assistant_pendiente($conversation), ['modo' => 'fijar']);

        $this->assertFalse($sin_pedir['ok']);
        $this->assertSame(['Código', 'Código de barras', 'Descripción', 'Stock'], $sin_pedir['opciones']['encabezados']);

        // Las dos letras juntas valen: el código en la columna A y el stock en la D.
        $dos = $this->planilla($conversation, $this->assistant_pendiente($conversation), ['modo' => 'fijar', 'columna_codigo' => 'A', 'columna_cantidad' => 'D']);

        $this->assertTrue($dos['ok'], json_encode($dos));
        $this->assertSame('A', $dos['planilla']['letra_codigo']);
        $this->assertSame('D', $dos['planilla']['letra_cantidad']);
    }

    /**
     * Retiro 2: sin vencimiento. Un ajuste sin avance hace 121 minutos sigue bloqueando: la confirmación nueva da 422 (con cuántos van y el aviso a
     * soporte), su tarjeta sigue pendiente, y cuando el viejo avanza y termina bien, la nueva se confirma y corre sin que nadie pise a nadie.
     *
     * @test
     */
    public function un_ajuste_sin_avance_hace_121_minutos_sigue_bloqueando()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(3, 4);

        list($conversation_uno, $assistant_uno) = $this->conversacion_con_planilla($this->planilla_en_serie(3, 9));

        $primera = $this->planilla($conversation_uno, $assistant_uno, ['modo' => 'fijar']);

        $this->confirmar($conversation_uno, $assistant_uno, $primera['tarjeta_id'])->assertStatus(200);

        DB::table('ai_message_actions')->where('id', $primera['tarjeta_id'])->update(['updated_at' => now()->subMinutes(121)]);

        list($conversation_dos, $assistant_dos) = $this->conversacion_con_planilla($this->planilla_en_serie(3, 1));

        $segunda = $this->planilla($conversation_dos, $assistant_dos, ['modo' => 'fijar']);

        $negada = $this->confirmar($conversation_dos, $assistant_dos, $segunda['tarjeta_id']);

        $negada->assertStatus(422);
        $this->assertStringContainsString('van 0 de 3', (string) $negada->json('message'));
        $this->assertStringContainsString('soporte', (string) $negada->json('message'));
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($segunda['tarjeta_id'])->estado);
        Queue::assertPushed(self::JOB, 1);

        // La vieja avanza y termina bien.
        Queue::pushed(self::JOB)->values()->first()->handle();

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(9, (float) DB::table('articles')->where('id', $id)->value('stock'), 0.01);
        }

        $this->assertTrue((bool) AiMessageAction::find($primera['tarjeta_id'])->resultado->planilla->terminada);

        // Y ahora sí la nueva.
        $this->confirmar($conversation_dos, $assistant_dos, $segunda['tarjeta_id'])->assertStatus(200);

        Queue::pushed(self::JOB)->values()->last()->handle();

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(1, (float) DB::table('articles')->where('id', $id)->value('stock'), 0.01);
        }
    }
}
