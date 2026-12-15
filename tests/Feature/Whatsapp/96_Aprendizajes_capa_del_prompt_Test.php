<?php

namespace Tests\Feature\Whatsapp;

use App\Services\WhatsappBotAiService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Misión aprendizajes-agente-wpp, CAPA DEL PROMPT, criterio CA12 (PLAN §6 y §2.6).
 *
 * Las reglas ACTIVAS del dueño se agregan como una capa nueva AL FINAL del `system` del agente de WhatsApp
 * (después de todas las capas opcionales) y sólo si hay reglas. Sin reglas el prompt queda idéntico byte
 * por byte: los tests 21 y 28 fijan que el prompt viejo sea prefijo del nuevo, y siguen verdes sin tocarlos
 * (CA12 v).
 *
 *  (i)   sin reglas activas (con propuestas, rechazadas y desactivadas presentes) el prompt no cambia;
 *  (ii)  con dos activas el `system` es el de antes + «\n\n» + la capa, en el orden en que se aceptaron;
 *  (iii) las activas de otro dueño no entran;
 *  (iv)  con 31 activas la capa lleva 30 líneas.
 *
 * El `system` se captura del stub de DeepSeek (mismo patrón que `28_Objetivo_del_agente_Test`).
 *
 * Estado esperado en el commit de tests (antes de implementar): ROJOS (falta la tabla de reglas); el
 * primero de ellos también falla por la tabla, no por el prompt.
 */
class Aprendizajes_capa_del_prompt_Test extends TestCase
{
    use DatabaseTransactions;
    use AprendizajesDelAgenteFixture;

    /** Primera línea de la capa. */
    const ENCABEZADO = 'Aprendizajes del negocio (correcciones del equipo que el dueño aprobó):';

    /** Final de la capa: las reglas fijas del sistema ganan. */
    const CIERRE_REGEX = '/ganan siempre las reglas fijas\.$/';

    protected function setUp(): void
    {
        parent::setUp();

        // Hora fija: el prompt puede llevar la fecha de hoy y los dos `system` se comparan entre sí.
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00'));

        $this->preparar_aprendizajes();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Dispara la generación del agente para el chat C y devuelve el `system` que viajó a la IA.
     *
     * @return string
     */
    protected function system_generado()
    {
        $this->solicitudes_ia = [];
        $this->texto_ia = 'Sí, tenemos el taladro.';

        (new WhatsappBotAiService())->generate_response($this->chat, $this->config->fresh());

        $this->assertNotEmpty($this->solicitudes_ia, 'La llamada a la IA tiene que haber salido.');

        return (string) (end($this->solicitudes_ia)['system'] ?? '');
    }

    /**
     * Inserta una regla activa del dueño (por defecto D) con su fecha de aceptación.
     *
     * @param  string  $texto
     * @param  Carbon  $decidida  Cuándo se aceptó (define el orden en el prompt).
     * @param  int|null  $user_id
     * @return int
     */
    protected function activa($texto, $decidida, $user_id = null)
    {
        return $this->crear_regla([
            'user_id'            => $user_id ?: $this->comercio->id,
            'text'               => $texto,
            'status'             => 'activa',
            'decided_by_user_id' => $user_id ?: $this->comercio->id,
            'decided_at'         => $decidida,
        ]);
    }

    /**
     * CA12 (i): con propuestas, rechazadas y desactivadas —pero ninguna activa— el `system` es idéntico byte
     * por byte al de un negocio sin ninguna regla.
     *
     * @group whatsapp
     * @test
     */
    public function test_sin_activas_prompt_identico()
    {
        $this->afirmar_tablas_de_aprendizajes();
        $sin_reglas = $this->system_generado();
        $this->assertStringNotContainsString(self::ENCABEZADO, $sin_reglas);

        $this->crear_regla(['text' => 'Regla propuesta que NO debe entrar.', 'status' => 'propuesta']);
        $this->crear_regla(['text' => 'Regla rechazada que NO debe entrar.', 'status' => 'rechazada']);
        $this->crear_regla(['text' => 'Regla desactivada que NO debe entrar.', 'status' => 'desactivada']);

        $this->assertSame($sin_reglas, $this->system_generado(), 'Sin reglas activas el prompt no cambia ni un byte.');
    }

    /**
     * CA12 (ii): con dos activas, el `system` es el de antes + «\n\n» + la capa; la capa abre con el
     * encabezado, lista R1 y R2 en el orden en que se ACEPTARON (no en el que se crearon) y cierra diciendo
     * que las reglas fijas ganan.
     *
     * @group whatsapp
     * @test
     */
    public function test_activas_al_final_como_sufijo()
    {
        $this->afirmar_tablas_de_aprendizajes();
        $sin_reglas = $this->system_generado();

        // R2 se crea primero (id menor) pero se aceptó DESPUÉS: el orden del prompt es por aceptación.
        $this->activa('Regla dos: ofrecé separar el producto.', Carbon::now()->subMinutes(1));
        $this->activa('Regla uno: tuteá siempre al cliente.', Carbon::now()->subMinutes(5));

        $con_reglas = $this->system_generado();

        $this->assertStringStartsWith($sin_reglas . "\n\n" . self::ENCABEZADO, $con_reglas, 'La capa va AL FINAL, después de todo lo que ya había (el prompt viejo es prefijo del nuevo).');

        $capa = substr($con_reglas, strlen($sin_reglas) + 2);
        $this->assertStringStartsWith(self::ENCABEZADO, $capa);
        $posicion_uno = strpos($capa, '- Regla uno: tuteá siempre al cliente.');
        $posicion_dos = strpos($capa, '- Regla dos: ofrecé separar el producto.');
        $this->assertNotFalse($posicion_uno, 'Falta la regla uno en la capa.');
        $this->assertNotFalse($posicion_dos, 'Falta la regla dos en la capa.');
        $this->assertLessThan($posicion_dos, $posicion_uno, 'Van en el orden en que se aceptaron.');
        $this->assertSame(1, preg_match(self::CIERRE_REGEX, trim($capa)), 'La capa cierra diciendo que las reglas fijas ganan siempre.');
    }

    /**
     * CA12 (iii): las reglas activas de otro dueño no aparecen en el prompt de D (y la capa tampoco, si D no
     * tiene ninguna).
     *
     * @group whatsapp
     * @test
     */
    public function test_reglas_de_otro_dueno_no_entran()
    {
        $this->afirmar_tablas_de_aprendizajes();
        $sin_reglas = $this->system_generado();

        $this->activa('Regla secreta del otro negocio.', Carbon::now()->subMinutes(3), $this->comercio_2->id);
        $this->assertSame($sin_reglas, $this->system_generado(), 'Si D no tiene reglas propias, su prompt no cambia.');

        $this->activa('Regla propia de D.', Carbon::now()->subMinutes(2));
        $con_propia = $this->system_generado();

        $this->assertStringContainsString('- Regla propia de D.', $con_propia);
        $this->assertStringNotContainsString('Regla secreta del otro negocio.', $con_propia);
    }

    /**
     * CA12 (iv): con 31 activas insertadas directo en la base, la capa lleva sólo 30 líneas `- ` (las 30
     * primeras aceptadas) y deja afuera la 31.
     *
     * @group whatsapp
     * @test
     */
    public function test_tope_30_en_el_prompt()
    {
        $this->afirmar_tablas_de_aprendizajes();

        for ($i = 1; $i <= 31; $i++) {
            $this->activa('Regla activa numero ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . '.', Carbon::now()->subMinutes(100 - $i));
        }

        $system = $this->system_generado();

        $inicio = strpos($system, self::ENCABEZADO);
        $this->assertNotFalse($inicio, 'La capa de aprendizajes tiene que estar en el prompt.');
        $capa = substr($system, $inicio);

        $this->assertSame(30, preg_match_all('/^- /m', $capa), 'La capa lleva exactamente 30 reglas.');
        $this->assertStringContainsString('Regla activa numero 01.', $capa);
        $this->assertStringContainsString('Regla activa numero 30.', $capa);
        $this->assertStringNotContainsString('Regla activa numero 31.', $capa, 'La 31 (la última aceptada) queda afuera.');
    }
}
