<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\BackgroundProcess;
use App\Models\PermissionEmpresa;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261216, tanda T1 (S1) — la EJECUCIÓN del ajuste de stock desde una planilla: el sí, el job en
 * segundo plano y todo lo que tiene que sobrevivir a un reintento. La propuesta es U283.
 *
 * Cambia el stock de miles de artículos, así que lo que se prueba acá es lo que el revisor va a apretar:
 *
 *  - CA5: al confirmar NO cambia ningún stock en el acto: queda un job encolado y la tarjeta confirmada. Al correr el job,
 *    «fijar 20» deja el pivot en 20 y «sumar 5 sobre 11» deja 16, con un movimiento de stock por artículo, y el otro
 *    depósito no cambia.
 *  - CA6: correr dos veces el mismo job (mismo cursor) suma UNA sola vez; si un sub-lote lanza a la mitad, ni su stock ni su
 *    cursor quedan guardados, y el reintento termina con el total correcto. Si el error llega DESPUÉS de que un sub-lote ya
 *    quedó guardado, la cola no se queda parada: sale la continuación con el cursor nuevo.
 *  - CA7: con 250 filas y el tiempo del job agotado en el primer sub-lote se encola otro con cursor 100 (con `beforeCommit`:
 *    `config/queue.php` trae `after_commit`); al terminar hay 250 hechos, UN solo mensaje final y el proceso `completado`.
 *  - CA8: no se auto-confirma en ningún modo; con la cola en `sync` la confirmación da un 422 claro y no cambia stock; en la
 *    charla sin planilla la respuesta dice que por WhatsApp no llega; la planilla mandada dos mensajes antes se encuentra y
 *    el texto recortado de una planilla nombra la herramienta.
 *  - Además: el artículo borrado (o de otro comercio) entre la tarjeta y la ejecución; el permiso por sucursal de un
 *    empleado, al confirmar y mientras corre; `failed()`; una segunda confirmación; una tarjeta que nadie confirmó.
 *
 * El contrato que fija este archivo (lo implementan ProcessAjusteDeStockPorPlanillaJob y
 * PropuestaAjusteDeStockPorPlanillaIaHelper):
 *  - el job lleva `accion_id` y `cursor_esperado` PÚBLICOS y su `handle()` no recibe nada;
 *  - `PropuestaAjusteDeStockPorPlanillaIaHelper::$segundos_por_turno` (público, 40 por defecto) es lo que trabaja un job
 *    antes de volver a encolarse;
 *  - la tarjeta confirmada lleva `resultado->planilla` {cursor, total, hechos, no_hechos, terminada, fallo}.
 *
 * Con `Queue::fake()` los jobs no corren solos: se toman de lo encolado y se ejecutan con `handle()`, que es lo que hace el
 * worker. Ningún test sale a la red. PHP 7.4: sin match, str_contains, ?->, argumentos nombrados.
 *
 * @group chat-ia
 */
class U284_Stock_desde_planilla_ejecucion_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    const TOOL = 'proponer_ajuste_de_stock_por_planilla';

    const JOB = \App\Jobs\ProcessAjusteDeStockPorPlanillaJob::class;

    const HELPER = \App\Http\Controllers\Helpers\asistente_ia\PropuestaAjusteDeStockPorPlanillaIaHelper::class;

    const DELTA = 0.01;

    /** @var int|null El artículo en cuyo movimiento de stock el hook lanza una falla (null = apagado). */
    public static $falla_en_articulo = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake('local');

        self::$falla_en_articulo = null;

        // Una falla a mitad de un sub-lote: pasa en el movimiento de UN artículo, adentro de la transacción del sub-lote. Es un \Error (como un TypeError o un
        // límite de memoria atrapable), que la transacción del renglón NO se traga: sube hasta el sub-lote, que se revierte entero. (Un deadlock simulado no
        // sirve acá: Laravel lo trata como «el motor ya revirtió todo» y no hace ROLLBACK TO SAVEPOINT, y dentro de la transacción del test el motor no revirtió nada.)
        // Se registra en cada test (cada uno arma su aplicación y su despachador de eventos) y sólo actúa cuando `$falla_en_articulo` tiene un artículo.
        StockMovement::creating(function ($movimiento) {

            if (!is_null(U284_Stock_desde_planilla_ejecucion_Test::$falla_en_articulo)
                && (int) $movimiento->article_id === (int) U284_Stock_desde_planilla_ejecucion_Test::$falla_en_articulo) {

                throw new \Error('Falla simulada a mitad del sub-lote');
            }
        });
    }

    protected function tearDown(): void
    {
        self::$falla_en_articulo = null;

        if (class_exists(self::HELPER)) {

            $clase = self::HELPER;
            $clase::$segundos_por_turno = 40;
        }

        parent::tearDown();
    }

    // =====================================================================
    // Fixtures
    // =====================================================================

    /**
     * Un .xlsx con una sola hoja.
     *
     * @param  array  $filas
     * @return string
     */
    protected function xlsx(array $filas)
    {
        $ruta = tempnam(sys_get_temp_dir(), 'u284');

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

    /**
     * Una conversación de `$persona` (el dueño por defecto) con la planilla adjunta y el assistant pendiente.
     *
     * @param  string  $binario
     * @param  User|null  $persona
     * @param  string  $canal
     * @return array  [conversation, assistant]
     */
    protected function conversacion_con_planilla($binario, $persona = null, $canal = 'sistema')
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        $mensaje = AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Te paso el conteo, ajustá el stock',
            'estado'             => 'listo',
            'canal'              => $canal,
        ]);

        $path = 'asistente_archivos/' . $this->dueno->id . '/' . $mensaje->id . '/1.xlsx';

        Storage::disk('local')->put($path, $binario);

        $mensaje->archivos = [[
            'orden'     => 1,
            'nombre'    => 'conteo.xlsx',
            'tipo'      => 'xlsx',
            'mime'      => 'application/octet-stream',
            'tamano'    => strlen($binario),
            'path'      => $path,
            'estado'    => 'listo',
            'texto'     => '(no se usa en este test)',
            'recortado' => true,
            'error'     => null,
        ]];

        $mensaje->save();

        return [$conversation, $this->assistant_pendiente($conversation, $canal)];
    }

    /**
     * @param  AiConversation  $conversation
     * @param  string  $canal
     * @return AiMessage
     */
    protected function assistant_pendiente(AiConversation $conversation, $canal = 'sistema')
    {
        return AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => $canal,
        ]);
    }

    /**
     * Inserta N artículos «J-0001»… con ese stock total y devuelve sus ids en orden.
     *
     * @param  int  $cantidad
     * @param  mixed  $stock
     * @return array<int, int>
     */
    protected function articulos_en_serie($cantidad, $stock)
    {
        $filas = [];

        for ($i = 1; $i <= $cantidad; $i++) {

            $filas[] = [
                'user_id'       => $this->dueno->id,
                'name'          => 'Articulo U284 ' . $i,
                'provider_code' => 'J-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'status'        => 'active',
                'stock'         => $stock,
                'created_at'    => now(),
                'updated_at'    => now(),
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

    /**
     * Una planilla «J-0001…J-N» con la misma cantidad en todas.
     *
     * @param  int  $cantidad_de_filas
     * @param  mixed  $cantidad
     * @return string
     */
    protected function planilla_en_serie($cantidad_de_filas, $cantidad)
    {
        $filas = [['Código', 'Cantidad']];

        for ($i = 1; $i <= $cantidad_de_filas; $i++) {
            $filas[] = ['J-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), $cantidad];
        }

        return $this->xlsx($filas);
    }

    /**
     * Propone el ajuste por el despacho real y devuelve lo que lee el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  array  $input
     * @return array
     */
    protected function proponer($conversation, $assistant, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar(self::TOOL, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Confirma la tarjeta por el endpoint real, el mismo que aprieta la persona.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * Confirma la tarjeta como `$persona` por el mismo ejecutor que usa el botón (y la confirmación por texto): devuelve {status, body}.
     *
     * Un empleado no llega al endpoint del chat (`solo_el_dueno_ia`: «Solo el dueño puede usar el asistente de IA»); sí llega por WhatsApp, donde el ejecutor corre con la
     * persona autenticada. El permiso por sucursal se prueba contra ese ejecutor, que es donde vive la regla.
     *
     * @param  User  $persona
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @return array
     */
    protected function confirmar_como($persona, $conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        // La persona se lee de nuevo de la base, como en cada pedido real: la que tiene el test en memoria puede traer permisos viejos.
        $persona = User::find($persona->id);

        $this->actuar_como($persona);

        return \App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionesIaHelper::confirmar($conversation, $tarjeta_id, $persona, function () {
            return 1;
        });
    }

    /**
     * La tarjeta propuesta y confirmada con la cola falsa: devuelve [conversation, tarjeta_id].
     *
     * @param  string  $binario
     * @param  array  $input
     * @return array
     */
    protected function tarjeta_confirmada($binario, array $input, $persona = null)
    {
        list($conversation, $assistant) = $this->conversacion_con_planilla($binario, $persona);

        $respuesta = $this->proponer($conversation, $assistant, $input);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        if (is_null($persona)) {

            $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        } else {

            $this->assertSame(200, $this->confirmar_como($persona, $conversation, $assistant, $respuesta['tarjeta_id'])['status']);
        }

        return [$conversation, (int) $respuesta['tarjeta_id']];
    }

    /**
     * Los jobs encolados (con la cola falsa), en el orden en que salieron.
     *
     * @return array
     */
    protected function jobs_encolados()
    {
        return Queue::pushed(self::JOB)->values()->all();
    }

    /**
     * El job encolado con ese cursor (null si no hay).
     *
     * @param  int  $cursor
     * @return mixed
     */
    protected function job_con_cursor($cursor)
    {
        foreach ($this->jobs_encolados() as $job) {

            if ((int) $job->cursor_esperado === (int) $cursor) {
                return $job;
            }
        }

        return null;
    }

    /**
     * Que el job trabaje un solo sub-lote por turno (se le acaba el tiempo en el primero).
     *
     * @return void
     */
    protected function sin_tiempo()
    {
        $clase = self::HELPER;
        $clase::$segundos_por_turno = 0;
    }

    /**
     * El progreso guardado en la tarjeta.
     *
     * @param  int  $tarjeta_id
     * @return \stdClass
     */
    protected function planilla_de($tarjeta_id)
    {
        $resultado = AiMessageAction::find($tarjeta_id)->resultado;

        $this->assertNotNull($resultado, 'La tarjeta confirmada tiene resultado.');
        $this->assertTrue(isset($resultado->planilla), 'El resultado lleva el progreso: ' . json_encode($resultado));

        return $resultado->planilla;
    }

    /**
     * @param  int  $article_id
     * @return float
     */
    protected function stock_total($article_id)
    {
        return (float) DB::table('articles')->where('id', $article_id)->value('stock');
    }

    /**
     * @param  int  $article_id
     * @param  int  $address_id
     * @return float|null
     */
    protected function pivot($article_id, $address_id)
    {
        $fila = DB::table('address_article')->where('article_id', $article_id)->where('address_id', $address_id)->first(['amount']);

        return is_null($fila) ? null : (float) $fila->amount;
    }

    /**
     * Cuántos movimientos de stock tienen esos artículos.
     *
     * @param  array  $ids
     * @return int
     */
    protected function movimientos_de(array $ids)
    {
        return (int) DB::table('stock_movements')->whereIn('article_id', $ids)->count();
    }

    /**
     * Los mensajes del asistente en la conversación que anuncian el final del ajuste.
     *
     * @param  AiConversation  $conversation
     * @return \Illuminate\Support\Collection
     */
    protected function mensajes_finales(AiConversation $conversation)
    {
        return AiMessage::where('ai_conversation_id', $conversation->id)
            ->where('rol', 'assistant')
            ->where('estado', 'listo')
            ->where('contenido', 'like', '%Terminó el ajuste%')
            ->get();
    }

    /**
     * El proceso en segundo plano de la tarjeta.
     *
     * @param  int  $tarjeta_id
     * @return BackgroundProcess|null
     */
    protected function proceso_de($tarjeta_id)
    {
        return BackgroundProcess::where('tipo', 'ajuste_stock_planilla')
            ->where('referencia_type', AiMessageAction::class)
            ->where('referencia_id', $tarjeta_id)
            ->orderBy('id', 'DESC')
            ->first();
    }

    // =====================================================================
    // CA5 — el sí encola; el job ajusta
    // =====================================================================

    /**
     * CA5: al confirmar no cambia ningún stock en el acto (queda un job encolado y la tarjeta confirmada). Al correr el job,
     * fijar 20 deja el pivot en 20 y sumar 5 sobre 11 deja 16, con un movimiento de stock por artículo; el otro depósito
     * no cambia.
     *
     * @test
     */
    public function al_confirmar_se_encola_y_el_job_ajusta()
    {
        Queue::fake();

        $centro = Address::create(['street' => 'Centro U284', 'user_id' => $this->dueno->id]);
        $galpon = Address::create(['street' => 'Galpon U284', 'user_id' => $this->dueno->id]);

        $fijado = Article::create(['name' => 'Fijado U284', 'user_id' => $this->dueno->id, 'status' => 'active', 'provider_code' => 'J-F']);
        $fijado->addresses()->syncWithoutDetaching([$centro->id => ['amount' => 3], $galpon->id => ['amount' => 7]]);

        $sumado = Article::create(['name' => 'Sumado U284', 'user_id' => $this->dueno->id, 'status' => 'active', 'provider_code' => 'J-S']);
        $sumado->addresses()->syncWithoutDetaching([$centro->id => ['amount' => 11], $galpon->id => ['amount' => 2]]);

        // 1. Fijar 20.
        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada(
            $this->xlsx([['Código', 'Cantidad'], ['J-F', 20]]),
            ['modo' => 'fijar', 'deposito' => 'Centro U284']
        );

        $accion = AiMessageAction::find($tarjeta_id);

        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $accion->estado, 'La tarjeta queda confirmada.');
        $this->assertStringContainsString('Arrancó el ajuste de 1 artículo', $accion->resultado->texto);
        $this->assertStringContainsString('Te aviso en esta charla cuando termine', $accion->resultado->texto);

        Queue::assertPushed(self::JOB, 1);

        $this->assertEqualsWithDelta(3, $this->pivot($fijado->id, $centro->id), self::DELTA, 'En el acto no cambia nada.');
        $this->assertSame(0, $this->movimientos_de([$fijado->id]));

        $proceso = $this->proceso_de($tarjeta_id);

        $this->assertNotNull($proceso, 'El proceso en segundo plano se abre al confirmar.');
        $this->assertContains($proceso->status, [BackgroundProcess::STATUS_PENDIENTE, BackgroundProcess::STATUS_EN_PROCESO]);
        $this->assertSame((int) $this->dueno->id, (int) $proceso->user_id);

        $this->job_con_cursor(0)->handle();

        $this->assertEqualsWithDelta(20, $this->pivot($fijado->id, $centro->id), self::DELTA, 'Fijar 20 deja el pivot en 20.');
        $this->assertEqualsWithDelta(7, $this->pivot($fijado->id, $galpon->id), self::DELTA, 'El otro depósito no cambia.');
        $this->assertSame(1, $this->movimientos_de([$fijado->id]), 'Un movimiento de stock por artículo.');
        $this->assertSame(BackgroundProcess::STATUS_COMPLETADO, $this->proceso_de($tarjeta_id)->status);

        $planilla = $this->planilla_de($tarjeta_id);

        $this->assertTrue((bool) $planilla->terminada);
        $this->assertSame(1, (int) $planilla->hechos);
        $this->assertSame(0, (int) $planilla->no_hechos);

        // 2. Sumar 5 sobre 11.
        list($conversation_dos, $tarjeta_dos) = $this->tarjeta_confirmada(
            $this->xlsx([['Código', 'Cantidad'], ['J-S', 5]]),
            ['modo' => 'sumar', 'deposito' => 'Centro U284']
        );

        $this->assertEqualsWithDelta(11, $this->pivot($sumado->id, $centro->id), self::DELTA);

        $jobs = $this->jobs_encolados();
        $segundo = $jobs[count($jobs) - 1];

        $this->assertSame($tarjeta_dos, (int) $segundo->accion_id, 'El segundo job es el de la segunda tarjeta.');

        $segundo->handle();

        $this->assertEqualsWithDelta(16, $this->pivot($sumado->id, $centro->id), self::DELTA, 'Sumar 5 sobre 11 deja 16.');
        $this->assertEqualsWithDelta(2, $this->pivot($sumado->id, $galpon->id), self::DELTA);
        $this->assertSame(1, $this->movimientos_de([$sumado->id]));
    }

    /**
     * Sin depósitos el ajuste va al total del artículo, con su movimiento de stock.
     *
     * @test
     */
    public function sin_depositos_ajusta_el_total()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(3, 4);

        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada($this->planilla_en_serie(3, 9), ['modo' => 'fijar']);

        $this->assertEqualsWithDelta(4, $this->stock_total($ids[0]), self::DELTA);

        $this->job_con_cursor(0)->handle();

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(9, $this->stock_total($id), self::DELTA);
        }

        $this->assertSame(3, $this->movimientos_de($ids));
        $this->assertCount(1, $this->mensajes_finales($conversation));
    }

    // =====================================================================
    // CA6 — reintentar nunca duplica ni deja a medias
    // =====================================================================

    /**
     * CA6 (duplicado): correr dos veces el mismo job (mismo cursor) suma UNA sola vez, también cuando el primer turno se
     * cortó por tiempo y dejó la continuación encolada.
     *
     * @test
     */
    public function correr_dos_veces_el_mismo_job_suma_una_sola_vez()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(150, 11);

        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada($this->planilla_en_serie(150, 5), ['modo' => 'sumar']);

        $this->sin_tiempo();

        $primero = $this->job_con_cursor(0);

        $primero->handle();

        $this->assertEqualsWithDelta(16, $this->stock_total($ids[0]), self::DELTA, 'El primer sub-lote suma 5.');
        $this->assertEqualsWithDelta(16, $this->stock_total($ids[99]), self::DELTA);
        $this->assertEqualsWithDelta(11, $this->stock_total($ids[100]), self::DELTA, 'Un turno hace sólo un sub-lote de 100.');
        $this->assertSame(100, $this->movimientos_de($ids));
        $this->assertSame(100, (int) $this->planilla_de($tarjeta_id)->cursor);

        // El mismo job otra vez (entrega repetida): no hace nada.
        $primero->handle();
        $primero->handle();

        $this->assertEqualsWithDelta(16, $this->stock_total($ids[0]), self::DELTA, 'No se suma dos veces.');
        $this->assertEqualsWithDelta(11, $this->stock_total($ids[100]), self::DELTA);
        $this->assertSame(100, $this->movimientos_de($ids));
        $this->assertSame(100, (int) $this->planilla_de($tarjeta_id)->cursor);
        $this->assertCount(2, $this->jobs_encolados(), 'Ni la repetida encola otra continuación: el original y la continuación.');

        // La continuación termina y, repetida, tampoco duplica.
        $continuacion = $this->job_con_cursor(100);

        $this->assertNotNull($continuacion, 'Quedó encolada la continuación con el cursor 100.');

        $continuacion->handle();
        $continuacion->handle();
        $primero->handle();

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(16, $this->stock_total($id), self::DELTA);
        }

        $this->assertSame(150, $this->movimientos_de($ids), 'Un movimiento por artículo, ni uno más.');
        $this->assertCount(1, $this->mensajes_finales($conversation), 'Un solo mensaje final.');
    }

    /**
     * CA6 (a medias): si un sub-lote lanza a la mitad, ni su stock ni su cursor quedan guardados; el reintento
     * del mismo job termina con el total correcto y sin movimientos repetidos.
     *
     * @test
     */
    public function si_un_sublote_lanza_no_queda_a_medias_y_el_reintento_termina()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(150, 3);

        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada($this->planilla_en_serie(150, 20), ['modo' => 'fijar']);

        $job = $this->job_con_cursor(0);

        // La falla llega en el artículo 50, a la mitad del primer sub-lote.
        self::$falla_en_articulo = $ids[50];

        $lanzo = false;

        try {
            $job->handle();
        } catch (\Throwable $e) {
            $lanzo = true;
        }

        $this->assertTrue($lanzo, 'Un error en el primer sub-lote del turno se relanza para que la cola lo reintente.');

        foreach ([0, 10, 49, 50, 99] as $posicion) {
            $this->assertEqualsWithDelta(3, $this->stock_total($ids[$posicion]), self::DELTA, 'Nada del sub-lote queda guardado (artículo ' . $posicion . ').');
        }

        $this->assertSame(0, $this->movimientos_de($ids), 'Ni un movimiento de stock.');
        $this->assertSame(0, (int) $this->planilla_de($tarjeta_id)->cursor, 'El cursor tampoco avanzó.');
        $this->assertFalse((bool) $this->planilla_de($tarjeta_id)->terminada);
        $this->assertNotSame(BackgroundProcess::STATUS_COMPLETADO, $this->proceso_de($tarjeta_id)->status);

        // El reintento (la falla ya pasó) termina bien.
        self::$falla_en_articulo = null;

        $job->handle();

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(20, $this->stock_total($id), self::DELTA);
        }

        $this->assertSame(150, $this->movimientos_de($ids), 'Un movimiento por artículo: el sub-lote fallido no dejó restos.');
        $this->assertTrue((bool) $this->planilla_de($tarjeta_id)->terminada);
        $this->assertSame(150, (int) $this->planilla_de($tarjeta_id)->hechos);
        $this->assertCount(1, $this->mensajes_finales($conversation));
    }

    /**
     * CA6 (cola parada): si el error llega en el SEGUNDO sub-lote del turno, el primero ya quedó guardado (cursor 100) y el
     * reintento del job original saldría sin hacer nada por el cursor: el job deja encolada la continuación con el cursor
     * nuevo, y ésa termina. Si la continuación también falla, escala por los reintentos de la cola y `failed()` cierra el
     * proceso diciendo cuántos alcanzó.
     *
     * @test
     */
    public function un_error_despues_de_un_sublote_guardado_deja_la_continuacion_encolada()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(250, 3);

        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada($this->planilla_en_serie(250, 20), ['modo' => 'fijar']);

        $job = $this->job_con_cursor(0);

        // La falla llega en el artículo 120: el sub-lote 0-99 ya se guardó, el 100-199 se revierte.
        self::$falla_en_articulo = $ids[120];

        $job->handle();

        $this->assertEqualsWithDelta(20, $this->stock_total($ids[0]), self::DELTA, 'El primer sub-lote quedó guardado.');
        $this->assertEqualsWithDelta(20, $this->stock_total($ids[99]), self::DELTA);
        $this->assertEqualsWithDelta(3, $this->stock_total($ids[100]), self::DELTA, 'El que falló se revirtió entero.');
        $this->assertEqualsWithDelta(3, $this->stock_total($ids[119]), self::DELTA);
        $this->assertSame(100, $this->movimientos_de($ids));
        $this->assertSame(100, (int) $this->planilla_de($tarjeta_id)->cursor);

        $continuacion = $this->job_con_cursor(100);

        $this->assertNotNull($continuacion, 'Quedó encolada la continuación desde donde quedó.');

        // El job original, reintentado por la cola con su cursor viejo, no pisa nada.
        $job->handle();

        $this->assertSame(100, $this->movimientos_de($ids));

        // La continuación, con la falla todavía puesta, lanza (es el primer sub-lote de su turno): la cola la reintenta.
        $lanzo = false;

        try {
            $continuacion->handle();
        } catch (\Throwable $e) {
            $lanzo = true;
        }

        $this->assertTrue($lanzo);
        $this->assertSame(100, (int) $this->planilla_de($tarjeta_id)->cursor);

        // Se agotan los reintentos: failed() cierra el proceso y dice cuántos alcanzó.
        $continuacion->failed(new \RuntimeException('se agotaron los reintentos'));

        $this->assertSame(BackgroundProcess::STATUS_FALLO, $this->proceso_de($tarjeta_id)->status);

        $planilla = $this->planilla_de($tarjeta_id);

        $this->assertTrue((bool) $planilla->terminada);
        $this->assertTrue((bool) $planilla->fallo);
        $this->assertSame(100, (int) $planilla->hechos);

        $this->assertStringContainsString('se interrumpió', AiMessageAction::find($tarjeta_id)->resultado->texto);
        $this->assertStringContainsString('100', AiMessageAction::find($tarjeta_id)->resultado->texto);

        $avisos = AiMessage::where('ai_conversation_id', $conversation->id)->where('rol', 'assistant')
            ->where('contenido', 'like', '%se interrumpió%')->count();

        $this->assertSame(1, $avisos, 'El aviso del corte llega a la charla.');

        // Cerrar dos veces no avisa dos veces.
        $continuacion->failed(new \RuntimeException('otra vez'));

        $this->assertSame(1, AiMessage::where('ai_conversation_id', $conversation->id)->where('rol', 'assistant')
            ->where('contenido', 'like', '%se interrumpió%')->count());
    }

    /**
     * Un `failed()` de un job que ya no es el de la punta (la cola ya siguió con otro) no cierra el proceso.
     *
     * @test
     */
    public function failed_de_un_job_viejo_no_cierra_un_proceso_que_sigue()
    {
        Queue::fake();

        $this->articulos_en_serie(150, 3);

        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada($this->planilla_en_serie(150, 20), ['modo' => 'fijar']);

        $this->sin_tiempo();

        $job = $this->job_con_cursor(0);

        $job->handle();

        $this->assertSame(100, (int) $this->planilla_de($tarjeta_id)->cursor);

        $job->failed(new \RuntimeException('el original murió después de dejar la continuación'));

        $this->assertNotSame(BackgroundProcess::STATUS_FALLO, $this->proceso_de($tarjeta_id)->status, 'El proceso sigue con la continuación.');
        $this->assertFalse((bool) $this->planilla_de($tarjeta_id)->terminada);

        $this->job_con_cursor(100)->handle();

        $this->assertTrue((bool) $this->planilla_de($tarjeta_id)->terminada);
        $this->assertSame(BackgroundProcess::STATUS_COMPLETADO, $this->proceso_de($tarjeta_id)->status);
    }

    /**
     * CA6 (muerte del worker): si el worker muere después de guardar un sub-lote y antes de dejar la continuación, la cola
     * reintenta el job original (con su cursor viejo): como REINTENTO sigue desde el cursor guardado en la tarjeta, sin
     * repetir lo hecho.
     *
     * @test
     */
    public function un_reintento_tras_una_muerte_sigue_desde_el_cursor_guardado()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(150, 11);

        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada($this->planilla_en_serie(150, 5), ['modo' => 'sumar']);

        $this->sin_tiempo();

        $this->job_con_cursor(0)->handle();

        $this->assertSame(100, $this->movimientos_de($ids));

        // La continuación se perdió (el worker murió antes de dejarla). La cola reintenta el original.
        $clase = self::HELPER;

        $clase::correr_tanda((int) $tarjeta_id, 0, true);

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(16, $this->stock_total($id), self::DELTA, 'Cada uno suma 5 una sola vez.');
        }

        $this->assertSame(150, $this->movimientos_de($ids));
        $this->assertTrue((bool) $this->planilla_de($tarjeta_id)->terminada);
        $this->assertCount(1, $this->mensajes_finales($conversation));
    }

    // =====================================================================
    // CA7 — se vuelve a encolar y avisa una sola vez
    // =====================================================================

    /**
     * CA7: con 250 filas y el tiempo agotado en el primer sub-lote se encola otro con cursor 100 (con `beforeCommit`, porque
     * `config/queue.php` trae `after_commit`, y con demora); al terminar hay 250 hechos, un solo mensaje final en la charla
     * y el proceso `completado`.
     *
     * @test
     */
    public function se_reencola_y_avisa_una_sola_vez()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(250, 3);

        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada($this->planilla_en_serie(250, 20), ['modo' => 'fijar']);

        $this->sin_tiempo();

        $this->job_con_cursor(0)->handle();

        $segundo = $this->job_con_cursor(100);

        $this->assertNotNull($segundo, 'Se encoló otro job con el cursor 100.');
        $this->assertFalse($segundo->afterCommit, 'beforeCommit: un corte entre el commit y el despacho dejaría el ajuste a medias para siempre.');
        $this->assertNotNull($segundo->delay, 'Con unos segundos de demora.');

        $this->assertSame(BackgroundProcess::STATUS_EN_PROCESO, $this->proceso_de($tarjeta_id)->status);
        $this->assertSame(100, (int) $this->proceso_de($tarjeta_id)->procesados, 'El proceso muestra el avance.');
        $this->assertCount(0, $this->mensajes_finales($conversation), 'Todavía no avisa.');

        $segundo->handle();

        $tercero = $this->job_con_cursor(200);

        $this->assertNotNull($tercero);
        $this->assertCount(0, $this->mensajes_finales($conversation));

        $tercero->handle();

        $this->assertSame(250, $this->movimientos_de($ids), '250 hechos.');

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(20, $this->stock_total($id), self::DELTA);
        }

        $planilla = $this->planilla_de($tarjeta_id);

        $this->assertSame(250, (int) $planilla->hechos);
        $this->assertSame(250, (int) $planilla->cursor);
        $this->assertTrue((bool) $planilla->terminada);
        $this->assertFalse((bool) $planilla->fallo);
        $this->assertCount(3, $this->jobs_encolados(), 'Ni uno más: el último no se vuelve a encolar.');

        $this->assertSame(BackgroundProcess::STATUS_COMPLETADO, $this->proceso_de($tarjeta_id)->status);

        $finales = $this->mensajes_finales($conversation);

        $this->assertCount(1, $finales, 'Un solo mensaje final en la charla.');
        $this->assertStringContainsString('250', $finales[0]->contenido);
        $this->assertStringContainsString('Terminó el ajuste', AiMessageAction::find($tarjeta_id)->resultado->texto);

        // Un despacho repetido, tarde, no avisa de nuevo.
        $segundo->handle();
        $tercero->handle();

        $this->assertCount(1, $this->mensajes_finales($conversation));
        $this->assertSame(250, $this->movimientos_de($ids));
    }

    // =====================================================================
    // CA8 — siempre espera el sí, y dónde se manda la planilla
    // =====================================================================

    /**
     * CA8 (el sí): el tipo nunca se auto-confirma, ni en «directo» ni en «resuelto»: la herramienta deja la tarjeta esperando
     * y no encola nada.
     *
     * @test
     */
    public function nunca_se_auto_confirma_en_ningun_modo()
    {
        $this->assertContains('ajuste_stock_planilla', HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES);
        $this->assertNotContains('ajuste_stock_planilla', HerramientasDeCarga::AUTO_CONFIRMABLES);
        $this->assertNotContains('ajuste_stock_planilla', HerramientasDeCarga::AUTO_CONFIRMABLES_DIRECTO);
        $this->assertNotContains('ajuste_stock_planilla', HerramientasDeCarga::auto_confirmables_de('directo'));
        $this->assertNotContains('ajuste_stock_planilla', HerramientasDeCarga::auto_confirmables_de('resuelto'));

        $ids = $this->articulos_en_serie(3, 4);

        foreach (['directo', 'resuelto'] as $modo) {

            Queue::fake();

            $this->dueno->agente_confianza = $modo;
            $this->dueno->save();

            list($conversation, $assistant) = $this->conversacion_con_planilla($this->planilla_en_serie(3, 9));

            $respuesta = $this->proponer($conversation, $assistant, ['modo' => 'fijar']);

            $this->assertTrue($respuesta['ok'], $modo . ': ' . json_encode($respuesta));
            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($respuesta['tarjeta_id'])->estado, $modo . ': espera el sí.');

            Queue::assertNothingPushed();

            foreach ($ids as $id) {
                $this->assertEqualsWithDelta(4, $this->stock_total($id), self::DELTA, $modo);
            }
        }
    }

    /**
     * CA8 (cola): con la cola en `sync` (o sin worker) la confirmación da un 422 claro y no cambia stock: `sync` ignora las
     * pausas y haría todo el ajuste dentro del pedido.
     *
     * @test
     */
    public function con_la_cola_en_sync_la_confirmacion_da_422()
    {
        $ids = $this->articulos_en_serie(3, 4);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->planilla_en_serie(3, 9));

        $respuesta = $this->proponer($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        config(['queue.default' => 'sync']);

        $confirmada = $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id']);

        $confirmada->assertStatus(422);

        $this->assertStringContainsString('No se puede procesar ahora', (string) $confirmada->json('message'));

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(4, $this->stock_total($id), self::DELTA, 'No cambia stock.');
        }

        $this->assertSame(0, $this->movimientos_de($ids));
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($respuesta['tarjeta_id'])->estado, 'La tarjeta sigue esperando.');
        $this->assertNull($this->proceso_de($respuesta['tarjeta_id']), 'Y no abrió ningún proceso.');
    }

    /**
     * Una segunda confirmación de la misma tarjeta no encola otro job ni abre otro proceso.
     *
     * @test
     */
    public function una_segunda_confirmacion_no_encola_otro_job()
    {
        Queue::fake();

        $this->articulos_en_serie(3, 4);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->planilla_en_serie(3, 9));

        $respuesta = $this->proponer($conversation, $assistant, ['modo' => 'sumar']);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);
        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(409);

        Queue::assertPushed(self::JOB, 1);

        $this->assertSame(1, BackgroundProcess::where('tipo', 'ajuste_stock_planilla')->where('referencia_id', $respuesta['tarjeta_id'])->count());
    }

    /**
     * CA8 (por dónde se manda): en la charla sin planilla la respuesta dice que por WhatsApp los Excel no llegan; la planilla
     * mandada dos mensajes antes se encuentra.
     *
     * @test
     */
    public function dice_por_donde_mandar_la_planilla_y_encuentra_la_de_mensajes_antes()
    {
        $this->articulos_en_serie(2, 1);

        // Una charla por WhatsApp, sin ningún archivo.
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Te mando el Excel con el conteo',
            'estado' => 'listo', 'canal' => 'whatsapp',
        ]);

        $assistant = $this->assistant_pendiente($conversation, 'whatsapp');

        $sin_planilla = $this->proponer($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertFalse($sin_planilla['ok']);
        $this->assertStringContainsString('No tengo ninguna planilla en esta charla', (string) $sin_planilla['error']);
        $this->assertStringContainsString('por WhatsApp los Excel no me llegan', (string) $sin_planilla['error']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());

        // La planilla viene dos mensajes antes del pedido.
        list($conversation_dos, $primero) = $this->conversacion_con_planilla($this->planilla_en_serie(2, 7));

        $primero->contenido = 'Leí la planilla.';
        $primero->estado = 'listo';
        $primero->save();

        AiMessage::create(['ai_conversation_id' => $conversation_dos->id, 'rol' => 'user', 'contenido' => 'Ajustá todo con eso, es lo que hay', 'estado' => 'listo']);

        $ultimo = $this->assistant_pendiente($conversation_dos);

        $encontrada = $this->proponer($conversation_dos, $ultimo, ['modo' => 'fijar']);

        $this->assertTrue($encontrada['ok'], json_encode($encontrada));
        $this->assertSame(2, $encontrada['articulos_a_ajustar']);
    }

    /**
     * CA8 (el texto recortado): cuando la planilla viaja recortada al modelo (200 filas), el texto nombra la herramienta; una
     * planilla chica no lleva el aviso. Y el prompt trae la regla: una sola confirmación y la planilla se manda desde el
     * sistema o la app.
     *
     * @test
     */
    public function el_texto_recortado_nombra_la_herramienta_y_el_prompt_trae_la_regla()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $leer = function ($filas, $nombre) use ($conversation) {

            $mensaje = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Mirá', 'estado' => 'listo']);

            $path = 'asistente_archivos/' . $this->dueno->id . '/' . $mensaje->id . '/1.xlsx';

            Storage::disk('local')->put($path, $this->xlsx($filas));

            $mensaje->archivos = [[
                'orden' => 1, 'nombre' => $nombre, 'tipo' => 'xlsx', 'mime' => 'x', 'tamano' => 1, 'path' => $path,
                'estado' => 'pendiente', 'texto' => null, 'recortado' => false, 'error' => null,
            ]];

            $mensaje->save();

            \App\Http\Controllers\Helpers\asistente_ia\ArchivosAdjuntosIaHelper::extraer_pendientes($mensaje);

            return \App\Http\Controllers\Helpers\asistente_ia\ArchivosAdjuntosIaHelper::texto_para_el_modelo($mensaje->fresh());
        };

        $larga = [['Código', 'Cantidad']];

        for ($i = 1; $i <= 500; $i++) {
            $larga[] = ['L-' . $i, $i];
        }

        $texto_largo = $leer($larga, 'inventario.xlsx');

        $this->assertStringContainsString('se leyeron las primeras 200 filas', $texto_largo, 'La planilla de 500 filas viaja recortada.');
        $this->assertStringContainsString('proponer_ajuste_de_stock_por_planilla', $texto_largo);
        $this->assertStringContainsString('no copies los renglones', $texto_largo);

        $texto_corto = $leer([['Código', 'Cantidad'], ['L-1', 1], ['L-2', 2]], 'chica.xlsx');

        $this->assertStringNotContainsString('proponer_ajuste_de_stock_por_planilla', $texto_corto, 'Una planilla que viaja entera no necesita el aviso.');

        // La consigna del prompt.
        $service = new \App\Services\AsistenteIa\AsistenteIaService();

        foreach ([[true, false, false], [true, true, false], [true, false, true]] as $caso) {

            $prompt = $service->build_system_prompt($conversation, $this->dueno, $caso[0], $caso[1], $caso[2]);

            $this->assertStringContainsString('proponer_ajuste_de_stock_por_planilla', $prompt, json_encode($caso));
            $this->assertStringContainsString('20.000', $prompt, json_encode($caso));
        }
    }

    /**
     * La herramienta está al final de las de carga comunes (después de `poner_marca_de_agua`, antes de las de WhatsApp: el
     * prefijo del caché), no la ofrece el MCP, la tarjeta tiene su nombre legible y cuenta como una carga de artículos.
     *
     * @test
     */
    public function esta_registrada_al_final_y_no_va_por_mcp()
    {
        $nombres = HerramientasDeCarga::nombres(true);

        $posicion = array_search(self::TOOL, $nombres, true);

        $this->assertNotFalse($posicion, 'La herramienta está registrada.');
        $this->assertSame('poner_marca_de_agua', $nombres[$posicion - 1], 'Justo después de poner_marca_de_agua.');
        // asistente-diario-20261217 (tanda B): proponer_compra_con_articulos y proponer_equivalencia se suman detrás, al final de las comunes.
        $this->assertSame('proponer_compra_con_articulos', $nombres[$posicion + 1], 'Detrás va proponer_compra_con_articulos (B1).');
        $this->assertSame('proponer_equivalencia', $nombres[$posicion + 2], 'Y después proponer_equivalencia (B5).');
        // asistente-diario-20261218 (X1): consultar_proveedores_borrados y proponer_restaurar_proveedor se suman detrás, al final de las comunes.
        $this->assertSame('consultar_proveedores_borrados', $nombres[$posicion + 3], 'Y después consultar_proveedores_borrados (X1).');
        $this->assertSame('proponer_restaurar_proveedor', $nombres[$posicion + 4], 'Y proponer_restaurar_proveedor (X1).');
        // agente-borrado-masivo (19/12/2026): proponer_borrado_masivo_de_articulos cierra las comunes.
        $this->assertSame('proponer_borrado_masivo_de_articulos', $nombres[$posicion + 5], 'Y proponer_borrado_masivo_de_articulos (agente-borrado-masivo).');
        $this->assertSame('proponer_compra_con_factura', $nombres[$posicion + 6], 'Antes de las del canal de WhatsApp (la primera es proponer_compra_con_factura).');

        $this->assertContains(self::TOOL, \App\Services\AsistenteIa\Mcp\McpHerramientasHelper::EXCLUIDAS);
        $this->assertNotContains(self::TOOL, \App\Services\AsistenteIa\Mcp\McpHerramientasHelper::nombres());

        $this->assertArrayHasKey('ajuste_stock_planilla', \App\Http\Controllers\Helpers\asistente_ia\AccionesHechasPorElAsistenteIaHelper::TIPOS_LEGIBLES);
        $this->assertArrayHasKey('ajuste_stock_planilla', \App\Services\AsistenteIa\Mcp\McpServidor::NOMBRES_DE_LO_QUE_SIEMPRE_CONFIRMA);

        $this->assertTrue(\App\Http\Controllers\Helpers\asistente_ia\PresupuestoDeOperacionesIaHelper::es_de_articulos(
            new AiMessageAction(['tipo' => 'ajuste_stock_planilla'])
        ), 'Escribe artículos: entra en el presupuesto de operaciones.');

        $this->assertNotSame(\App\Http\Controllers\Helpers\asistente_ia\ProgresoIaHelper::etiqueta('proponer_herramienta_que_no_existe'), \App\Http\Controllers\Helpers\asistente_ia\ProgresoIaHelper::etiqueta(self::TOOL), 'Tiene su propia etiqueta de progreso.');
    }

    // =====================================================================
    // Lo que cambia entre la tarjeta y la ejecución
    // =====================================================================

    /**
     * El artículo borrado entre la tarjeta y la ejecución (o uno que la tarjeta nombra y es de OTRO comercio) va a `no_hechos`
     * con su motivo: el resto se ajusta, el aviso final lo cuenta y deja un Excel con lo que no se hizo.
     *
     * @test
     */
    public function el_articulo_borrado_o_ajeno_no_frena_al_resto_y_se_cuenta()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(4, 5);

        $otro_dueno = User::create([
            'name' => 'Otro comercio U284', 'email' => 'otro-u284-' . uniqid() . '@test.local', 'password' => Hash::make('secret'),
        ]);

        $ajeno = Article::create(['name' => 'Ajeno U284', 'user_id' => $otro_dueno->id, 'status' => 'active']);

        DB::table('articles')->where('id', $ajeno->id)->update(['stock' => 50]);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->planilla_en_serie(4, 9));

        $respuesta = $this->proponer($conversation, $assistant, ['modo' => 'fijar']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        // Entre la tarjeta y el sí, uno se borra; y la tarjeta (alterada) nombra además uno de otro negocio.
        Article::find($ids[1])->delete();

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);
        $datos = $accion->datos;
        $datos['filas'][] = [(int) $ajeno->id, 1, 99];
        $accion->datos = $datos;
        $accion->save();

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->job_con_cursor(0)->handle();

        $this->assertEqualsWithDelta(9, $this->stock_total($ids[0]), self::DELTA);
        $this->assertEqualsWithDelta(9, $this->stock_total($ids[2]), self::DELTA);
        $this->assertEqualsWithDelta(9, $this->stock_total($ids[3]), self::DELTA);
        $this->assertEqualsWithDelta(5, $this->stock_total($ids[1]), self::DELTA, 'El borrado no se toca.');
        $this->assertEqualsWithDelta(50, $this->stock_total($ajeno->id), self::DELTA, 'El de otro comercio no se toca nunca.');

        $planilla = $this->planilla_de($respuesta['tarjeta_id']);

        $this->assertSame(3, (int) $planilla->hechos);
        $this->assertSame(2, (int) $planilla->no_hechos);
        $this->assertTrue((bool) $planilla->terminada);
        $this->assertFalse((bool) $planilla->fallo, 'Que un artículo falle no es un ajuste fallido.');

        $texto = AiMessageAction::find($respuesta['tarjeta_id'])->resultado->texto;

        $this->assertStringContainsString('NO se ajustaron 2', $texto);
        $this->assertStringContainsString('/asistente/archivo/', $texto, 'El Excel de lo que no se hizo.');

        $finales = $this->mensajes_finales($conversation);

        $this->assertCount(1, $finales);
        $this->assertStringContainsString('NO se ajustaron 2', $finales[0]->contenido);
    }

    /**
     * Una tarjeta que nadie confirmó (propuesta, cancelada o reemplazada) no se ejecuta aunque llegue un job con su id.
     *
     * @test
     */
    public function un_job_sobre_una_tarjeta_sin_confirmar_no_hace_nada()
    {
        Queue::fake();

        $ids = $this->articulos_en_serie(3, 4);

        list($conversation, $assistant) = $this->conversacion_con_planilla($this->planilla_en_serie(3, 9));

        $respuesta = $this->proponer($conversation, $assistant, ['modo' => 'fijar']);

        $clase = self::HELPER;

        $clase::correr_tanda((int) $respuesta['tarjeta_id'], 0);

        foreach ($ids as $id) {
            $this->assertEqualsWithDelta(4, $this->stock_total($id), self::DELTA, 'Sin el sí no se ejecuta.');
        }

        $this->assertSame(0, $this->movimientos_de($ids));
        $this->assertCount(0, $this->mensajes_finales($conversation));
    }

    // =====================================================================
    // El permiso por sucursal de un empleado
    // =====================================================================

    /**
     * Un empleado del negocio con esos permisos y esa sucursal.
     *
     * @param  array  $slugs
     * @param  int|null  $address_id
     * @return User
     */
    protected function empleado(array $slugs, $address_id = null)
    {
        $empleado = User::create([
            'name'       => 'Empleado U284',
            'email'      => 'empleado-u284-' . uniqid() . '@test.local',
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

    /**
     * Un empleado con «sólo su sucursal» ajusta su sucursal de punta a punta (el job corre COMO él y deja el movimiento a su
     * nombre); si le sacan el permiso entre la tarjeta y el sí, la confirmación da 422 y no encola nada; y si se lo sacan
     * después del sí, el job frena, no toca stock y el proceso queda fallido con el motivo.
     *
     * @test
     */
    public function el_permiso_por_sucursal_vale_al_confirmar_y_mientras_corre()
    {
        Queue::fake();

        $suya = Address::create(['street' => 'Suya U284', 'user_id' => $this->dueno->id]);
        $otra = Address::create(['street' => 'Otra U284', 'user_id' => $this->dueno->id]);

        $articulo = Article::create(['name' => 'Sucursal U284', 'user_id' => $this->dueno->id, 'status' => 'active', 'provider_code' => 'J-0001']);
        $articulo->addresses()->syncWithoutDetaching([$suya->id => ['amount' => 2], $otra->id => ['amount' => 2]]);

        $empleado = $this->empleado(['article.edit_stock_only_sucursal'], $suya->id);

        $binario = $this->planilla_en_serie(1, 9);

        // 1. De punta a punta, como el empleado.
        $this->actuar_como($empleado);

        list($conversation, $tarjeta_id) = $this->tarjeta_confirmada($binario, ['modo' => 'fijar'], $empleado);

        $this->job_con_cursor(0)->handle();

        $this->assertEqualsWithDelta(9, $this->pivot($articulo->id, $suya->id), self::DELTA);
        $this->assertEqualsWithDelta(2, $this->pivot($articulo->id, $otra->id), self::DELTA, 'La sucursal ajena no se toca.');
        $this->assertSame((int) $empleado->id, (int) DB::table('stock_movements')->where('article_id', $articulo->id)->orderBy('id', 'DESC')->value('employee_id'), 'El movimiento queda a nombre de quien confirmó.');

        // 2. Le sacan el permiso entre la tarjeta y el sí: 422 y nada encolado.
        Queue::fake();

        list($conversation_dos, $assistant_dos) = $this->conversacion_con_planilla($this->planilla_en_serie(1, 4), $empleado);

        $respuesta = $this->proponer($conversation_dos, $assistant_dos, ['modo' => 'fijar']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $empleado->permissions()->sync([]);

        $negada = $this->confirmar_como($empleado, $conversation_dos, $assistant_dos, $respuesta['tarjeta_id']);

        $this->assertSame(422, $negada['status'], json_encode($negada['body']));
        $this->assertStringContainsString('permiso', (string) $negada['body']['message']);
        Queue::assertNothingPushed();
        $this->assertEqualsWithDelta(9, $this->pivot($articulo->id, $suya->id), self::DELTA);

        // 3. Se lo sacan después del sí y antes de que corra el job: frena sin tocar nada.
        $con_permiso = $this->empleado(['article.edit_stock_only_sucursal'], $suya->id);

        $this->actuar_como($con_permiso);

        Queue::fake();

        list($conversation_tres, $tarjeta_tres) = $this->tarjeta_confirmada($this->planilla_en_serie(1, 5), ['modo' => 'fijar'], $con_permiso);

        $con_permiso->permissions()->sync([]);

        $this->job_con_cursor(0)->handle();

        $this->assertEqualsWithDelta(9, $this->pivot($articulo->id, $suya->id), self::DELTA, 'Sin permiso no se toca el stock.');
        $this->assertSame(BackgroundProcess::STATUS_FALLO, $this->proceso_de($tarjeta_tres)->status);
        $this->assertStringContainsString('permiso', AiMessageAction::find($tarjeta_tres)->resultado->texto);
        $this->assertTrue((bool) $this->planilla_de($tarjeta_tres)->terminada);
        $this->assertTrue((bool) $this->planilla_de($tarjeta_tres)->fallo);
        $this->assertSame(0, (int) $this->planilla_de($tarjeta_tres)->hechos);
    }
}
