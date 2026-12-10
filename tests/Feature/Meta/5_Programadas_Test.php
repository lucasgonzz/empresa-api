<?php

namespace Tests\Feature\Meta;

use App\Models\AiMessageAction;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-conexion-clientes (10/12/2026) — CA14 del plan: programar una publicación y que el comando por
 * minuto la publique a su hora.
 *
 * Contrato que fija (plan §2, decisión 4):
 *   - Una tarjeta con `programar_para` confirmada NO sale a Meta: deja una fila `pendiente` con
 *     `programada_para` en la hora de la app (Buenos Aires). Fecha pasada, a menos de 10 minutos o a más de 90
 *     días se rechaza al proponer.
 *   - `meta:publicar-programadas` publica las vencidas (ni un minuto antes), reintenta hasta 3 veces
 *     (`intentos`) y a la tercera queda `fallida`; el error 190 de Graph la deja `fallida` y marca el conector
 *     para reconectar. Una fila `publicando` (otra corrida la tomó) no se vuelve a publicar.
 *   - El comando está agendado cada minuto dentro del bloque `agentes_ia` del Kernel, con `->when()`.
 *
 * El reloj está fijo (`Carbon::setTestNow`): lo que se mide es «qué venció a esta hora».
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Programadas_Test extends MetaTestCase
{
    /** Comando que publica las programadas vencidas. */
    const COMANDO = 'meta:publicar-programadas';

    /**
     * Corre el comando de las programadas.
     *
     * @return int  Código de salida.
     */
    protected function correr_comando()
    {
        return Artisan::call(self::COMANDO);
    }

    /**
     * El evento del comando en el schedule del Kernel, o null. Por reflexión, porque `schedule()` es protected
     * (mismo mecanismo que `AsistenteWhatsapp/32_Tareas_del_asistente_despertar_Test`).
     *
     * @return \Illuminate\Console\Scheduling\Event|null
     */
    protected function evento_del_schedule()
    {
        $schedule = new Schedule();
        $kernel = $this->app->make(\App\Console\Kernel::class);
        $metodo = new \ReflectionMethod($kernel, 'schedule');
        $metodo->setAccessible(true);
        $metodo->invoke($kernel, $schedule);

        foreach ($schedule->events() as $evento) {
            if (strpos((string) $evento->command, self::COMANDO) !== false) {
                return $evento;
            }
        }

        return null;
    }

    /**
     * 🔴 CA14. Programar para el 20/12 a las 10:00 y confirmar deja la fila `pendiente` con la hora tal cual (hora
     * de la app) y no llama a Graph: Meta no se entera hasta que llega la hora.
     *
     * @group meta
     * @test
     */
    public function programar_no_llama_a_graph()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $propuesta = $this->proponer_publicacion([
            'destinos'       => ['facebook'],
            'texto'          => 'Ofertas del fin de semana',
            'programar_para' => '2026-12-20 10:00',
        ]);

        $this->assertFalse($propuesta['rechazada'], $propuesta['texto']);
        $this->assertNotNull($propuesta['tarjeta']);

        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(200);

        $filas = DB::table('meta_publicaciones')->where('user_id', $this->dueno->id)->get()->all();
        $this->assertCount(1, $filas);
        $this->assertSame('pendiente', $filas[0]->estado);
        $this->assertSame('2026-12-20 10:00:00', $filas[0]->programada_para);
        $this->assertSame('facebook', $filas[0]->destinos);
        $this->assertNull($filas[0]->publicada_at);

        $this->assertSame([], $this->pedidos_a_graph(), 'Programar no sale a Meta: se publica a su hora.');
    }

    /**
     * 🔴 CA14. A las 09:59 el comando no hace nada; a las 10:00 publica y la fila queda `publicada` con su id.
     *
     * @group meta
     * @test
     */
    public function el_comando_publica_las_vencidas_y_no_antes()
    {
        $this->conector_meta_conectado();
        $id = $this->publicacion_en_la_base(['programada_para' => '2026-12-20 10:00:00']);
        $this->fake_meta($this->stubs_de_publicacion());

        Carbon::setTestNow(Carbon::parse('2026-12-20 09:59:00'));
        $this->assertSame(0, $this->correr_comando());

        $this->assertSame('pendiente', $this->publicacion($id)->estado, 'A las 09:59 todavía no vence.');
        $this->assertSame([], $this->pedidos_a_graph());

        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));
        $this->assertSame(0, $this->correr_comando());

        $fila = $this->publicacion($id);
        $this->assertSame('publicada', $fila->estado);
        $this->assertSame('101_7', $fila->facebook_post_id);
        $this->assertNotNull($fila->publicada_at);
        $this->assertNotNull($this->pedido_a('POST', '101/feed'));

        // Ya publicada: otra corrida no la repite.
        $this->correr_comando();
        $this->assertCount(1, $this->escrituras_a_graph(), 'Una publicada no se publica dos veces.');
    }

    /**
     * 🔴 CA14. Con Graph caído (500) cada corrida suma un intento y la fila sigue `pendiente`; al tercer fallo
     * queda `fallida` con el error.
     *
     * @group meta
     * @test
     */
    public function reintenta_hasta_3_y_falla()
    {
        $this->conector_meta_conectado();
        $id = $this->publicacion_en_la_base(['programada_para' => '2026-12-17 11:00:00']);
        $stubs = $this->stubs_de_publicacion();
        $stubs[$this->patron_graph('101/feed')] = Http::response(['error' => ['message' => 'Error interno', 'code' => 2]], 500);
        $this->fake_meta($stubs);

        $this->correr_comando();
        $this->assertSame(1, (int) $this->publicacion($id)->intentos);
        $this->assertSame('pendiente', $this->publicacion($id)->estado);
        $this->assertNotEmpty($this->publicacion($id)->error);

        $this->correr_comando();
        $this->assertSame(2, (int) $this->publicacion($id)->intentos);
        $this->assertSame('pendiente', $this->publicacion($id)->estado);

        $this->correr_comando();
        $this->assertSame(3, (int) $this->publicacion($id)->intentos);
        $this->assertSame('fallida', $this->publicacion($id)->estado, 'Al tercer fallo deja de reintentar.');

        $antes = count($this->escrituras_a_graph());
        $this->correr_comando();
        $this->assertCount($antes, $this->escrituras_a_graph(), 'Una fallida no se vuelve a intentar.');
    }

    /**
     * 🔴 CA14. Un error 190 de Graph (token vencido) no se reintenta: la fila queda `fallida` y el conector pasa a
     * `error` (la solapa muestra «Reconectar»).
     *
     * @group meta
     * @test
     */
    public function error_190_marca_reconectar()
    {
        $conector = $this->conector_meta_conectado();
        $id = $this->publicacion_en_la_base(['programada_para' => '2026-12-17 11:00:00']);
        $stubs = $this->stubs_de_publicacion();
        $stubs[$this->patron_graph('101?*')] = Http::response($this->error_de_graph(190, 'Error validating access token'), 400);
        $this->fake_meta($stubs);

        $this->correr_comando();

        $fila = $this->publicacion($id);
        $this->assertSame('fallida', $fila->estado, 'Con el token vencido reintentar no sirve.');
        $this->assertSame('error', $conector->fresh()->status);

        $estado = $this->getJson('api/integraciones/meta');
        $this->assertSame('reconectar', $estado->json('conexion.estado'));
    }

    /**
     * 🔴 CA14. Una fecha pasada, a menos de 10 minutos o a más de 90 días se rechaza al proponer (sin tarjeta).
     * Ahora son las 12:00 del 17/12/2026.
     *
     * @group meta
     * @test
     */
    public function fecha_pasada_o_lejana()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        // Control: una fecha futura válida SÍ se acepta (si no, «se rechaza» pasaría con la herramienta sin construir).
        $valida = $this->proponer_publicacion(['destinos' => ['facebook'], 'texto' => 'Ofertas', 'programar_para' => '2026-12-20 10:00']);
        $this->assertFalse($valida['rechazada'], 'La fecha válida se acepta: ' . $valida['texto']);
        $this->assertNotNull($valida['tarjeta']);

        foreach ([
            'pasada'     => '2026-12-17 11:00',
            'en 5 min'   => '2026-12-17 12:05',
            'a 4 meses'  => '2027-04-17 10:00',
        ] as $caso => $fecha) {
            $propuesta = $this->proponer_publicacion([
                'destinos'       => ['facebook'],
                'texto'          => 'Ofertas',
                'programar_para' => $fecha,
            ]);

            $this->assertRechazada($propuesta, 'La fecha ' . $caso . ' (' . $fecha . ') tiene que rechazarse');
            $this->assertNull($propuesta['tarjeta'], 'La fecha ' . $caso . ' no deja tarjeta.');
        }

        $this->assertSame(1, AiMessageAction::where('tipo', 'publicacion_meta')->where('user_id', $this->dueno->id)->count(), 'Sólo la tarjeta de control: las fechas inválidas no dejan ninguna.');
        $this->assertSame([], $this->pedidos_a_graph());
    }

    /**
     * 🔴 CA14. Dos corridas a la vez no publican dos veces: lo que otra corrida ya tomó (`publicando`) no se toca.
     * (El bloqueo real es `lockForUpdate` + estado `publicando`; acá se mide el efecto: la fila tomada no sale.)
     *
     * @group meta
     * @test
     */
    public function no_toma_una_que_ya_esta_publicando()
    {
        $this->conector_meta_conectado();
        $id = $this->publicacion_en_la_base(['programada_para' => '2026-12-17 11:00:00', 'estado' => 'publicando']);
        $this->fake_meta($this->stubs_de_publicacion());

        $this->correr_comando();

        $this->assertSame('publicando', $this->publicacion($id)->estado);
        $this->assertSame([], $this->pedidos_a_graph(), 'Una fila que otra corrida está publicando no sale otra vez.');
    }

    /**
     * 🔴 CA14. El Kernel agenda `meta:publicar-programadas` cada minuto dentro del bloque `agentes_ia`, con
     * `->when()`: sin publicaciones vencidas el gate da false (cero procesos), con una vencida da true, y una
     * programada para más tarde no cuenta.
     *
     * @group meta
     * @test
     */
    public function kernel_agenda_el_comando()
    {
        $evento = $this->evento_del_schedule();

        $this->assertNotNull($evento, self::COMANDO . ' no está en el schedule del Kernel.');
        $this->assertSame('* * * * *', $evento->expression);

        // Sin nada vencido: no arranca.
        $this->assertFalse($evento->filtersPass($this->app), 'Sin publicaciones vencidas el gate tiene que dar false.');

        // Una para más tarde no cuenta.
        $this->publicacion_en_la_base(['programada_para' => '2026-12-20 10:00:00']);
        $this->assertFalse($evento->filtersPass($this->app), 'Una programada para el futuro no despierta el comando.');

        // Una vencida: arranca.
        $this->publicacion_en_la_base(['programada_para' => '2026-12-17 11:59:00']);
        $this->assertTrue($evento->filtersPass($this->app), 'Con una vencida el gate tiene que dar true.');

        // Sin Agentes de IA no se agenda.
        $this->quitar_agentes_ia();
        $this->assertNull($this->evento_del_schedule(), 'Sin Agentes de IA el comando no se agenda.');
    }
}
