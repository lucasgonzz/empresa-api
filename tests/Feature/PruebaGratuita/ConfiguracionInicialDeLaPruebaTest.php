<?php

namespace Tests\Feature\PruebaGratuita;

use App\Http\Controllers\Helpers\DemoSetupHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use ReflectionMethod;
use Tests\EmpresaTestCase;

/**
 * La configuración inicial del sistema que arma el alta de la landing (misión alta-cliente-sin-prueba,
 * 14/12/2026): las respuestas del dueño (producción, entrega con fecha, ventas en dólares, costos en
 * dólares, redondeo a la centena y cuenta corriente) llegan en el payload de `admin-sync/demo-setup` y
 * tienen que quedar reflejadas en las extensiones y en la configuración del dueño, SOLO en el setup de
 * prueba. La demo de un lead queda idéntica.
 *
 * Los métodos del helper son privados: se invocan por reflexión (mismo patrón que DemoSetupDeLaPruebaTest)
 * y se evita crear el User, cuyo id fijo choca con el fixture de ferretería.
 *
 * @group semilla
 */
class ConfiguracionInicialDeLaPruebaTest extends EmpresaTestCase
{
    /**
     * Las cuatro extensiones que dependen de las respuestas (sin `costo_en_dolares`, que es de base).
     */
    const EXTENSIONES_DE_RESPUESTAS = [
        'production',
        'production.production_movement',
        'ventas_con_fecha_de_entrega',
        'ventas_en_dolares',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // El setup de prueba se reconoce por el objeto `prueba` del payload o por FOR_USER=prueba.
        config(['app.FOR_USER' => 'prueba']);
        PruebaHelper::olvidar_cache();
    }

    protected function tearDown(): void
    {
        PruebaHelper::olvidar_cache();
        parent::tearDown();
    }

    /**
     * Arma la lista de extensiones como lo hace run(): base + reglas de las banderas del payload.
     *
     * @param array $data Payload del demo setup.
     * @return string[]
     */
    private function extensiones_para(array $data)
    {
        $base = new ReflectionMethod(DemoSetupHelper::class, 'base_extencions');
        $base->setAccessible(true);
        $reglas = new ReflectionMethod(DemoSetupHelper::class, 'apply_flag_rules');
        $reglas->setAccessible(true);

        $extencions = $base->invoke(null);
        $seeders    = [];
        $argumentos = [$data, &$extencions, &$seeders];
        $reglas->invokeArgs(null, $argumentos);

        return $extencions;
    }

    /**
     * Llama a `configuracion_del_dueno()` (privada) con el payload dado.
     *
     * @param array $data
     * @return array
     */
    private function configuracion_del_dueno(array $data)
    {
        $metodo = new ReflectionMethod(DemoSetupHelper::class, 'configuracion_del_dueno');
        $metodo->setAccessible(true);

        return $metodo->invoke(null, $data);
    }

    /** CA-E1: con las respuestas en true, la prueba prende las cinco extensiones. */
    public function test_la_prueba_prende_las_extensiones_de_sus_respuestas()
    {
        $extensiones = $this->extensiones_para([
            'prueba'                      => ['dias' => 7],
            'produccion'                  => true,
            'ventas_con_fecha_de_entrega' => true,
            'ventas_en_dolares'           => true,
            'costos_en_dolares'           => true,
        ]);

        foreach (array_merge(self::EXTENSIONES_DE_RESPUESTAS, ['costo_en_dolares']) as $extension) {
            $this->assertContains($extension, $extensiones, "La prueba tenía que prender «{$extension}».");
        }
    }

    /** CA-E2: sin respuestas (o en false), las cuatro quedan apagadas y los costos en dólares, prendidos. */
    public function test_sin_respuestas_la_prueba_queda_como_hoy_y_con_costos_en_dolares()
    {
        $en_false = $this->extensiones_para([
            'prueba'                      => ['dias' => 7],
            'produccion'                  => false,
            'ventas_con_fecha_de_entrega' => false,
            'ventas_en_dolares'           => false,
            'costos_en_dolares'           => false,
        ]);
        $ausentes = $this->extensiones_para(['prueba' => ['dias' => 7]]);

        foreach ([$en_false, $ausentes] as $extensiones) {
            foreach (self::EXTENSIONES_DE_RESPUESTAS as $extension) {
                $this->assertNotContains($extension, $extensiones, "Sin respuesta, la prueba no tenía que prender «{$extension}».");
            }
            $this->assertContains('costo_en_dolares', $extensiones, 'Los costos en dólares van siempre activados.');
        }
    }

    /** CA-E3: la demo de un lead (sin `prueba`, FOR_USER=demo) no cambia, aunque el payload traiga las respuestas. */
    public function test_la_demo_de_un_lead_no_cambia()
    {
        config(['app.FOR_USER' => 'demo']);
        PruebaHelper::olvidar_cache();

        $extensiones = $this->extensiones_para([
            'produccion'                  => true,
            'ventas_con_fecha_de_entrega' => true,
            'ventas_en_dolares'           => true,
            'costos_en_dolares'           => true,
            'use_deposits'                => true,
        ]);

        foreach (self::EXTENSIONES_DE_RESPUESTAS as $extension) {
            $this->assertNotContains($extension, $extensiones, "La demo de un lead no tenía que prender «{$extension}».");
        }
        $this->assertContains('deposit_movements', $extensiones, 'Los depósitos siguen funcionando en la demo.');

        // En la prueba, `use_deposits` sigue prendiendo los movimientos de depósito.
        config(['app.FOR_USER' => 'prueba']);
        PruebaHelper::olvidar_cache();
        $en_prueba = $this->extensiones_para(['prueba' => ['dias' => 7], 'use_deposits' => true]);
        $this->assertContains('deposit_movements', $en_prueba);
    }

    /** CA-E4: redondeo y cuenta corriente del dueño salen del payload, sólo en la prueba. */
    public function test_redondeo_y_cuenta_corriente_del_dueno_salen_del_payload_solo_en_la_prueba()
    {
        $con_respuestas = $this->configuracion_del_dueno([
            'prueba'                       => ['dias' => 7],
            'redondear_centenas_en_vender' => true,
            'omitir_cuentas_corrientes'    => true,
        ]);
        $this->assertSame(1, $con_respuestas['redondear_centenas_en_vender']);
        $this->assertSame(1, $con_respuestas['siempre_omitir_en_cuenta_corriente']);

        $sin_respuestas = $this->configuracion_del_dueno(['prueba' => ['dias' => 7]]);
        $this->assertSame(0, $sin_respuestas['redondear_centenas_en_vender']);
        $this->assertSame(0, $sin_respuestas['siempre_omitir_en_cuenta_corriente']);

        // Demo de lead: las mismas respuestas se ignoran.
        config(['app.FOR_USER' => 'demo']);
        PruebaHelper::olvidar_cache();
        $en_demo = $this->configuracion_del_dueno([
            'redondear_centenas_en_vender' => true,
            'omitir_cuentas_corrientes'    => true,
        ]);
        $this->assertSame(0, $en_demo['redondear_centenas_en_vender']);
        $this->assertSame(0, $en_demo['siempre_omitir_en_cuenta_corriente']);
    }

    /** CA-E4 (fuente): create_demo_user ya no fija los dos valores en cero y usa configuracion_del_dueno(). */
    public function test_create_demo_user_toma_la_configuracion_del_dueno_del_payload()
    {
        $metodo = new ReflectionMethod(DemoSetupHelper::class, 'create_demo_user');
        $lineas = file($metodo->getFileName());
        $fuente = implode('', array_slice($lineas, $metodo->getStartLine() - 1, $metodo->getEndLine() - $metodo->getStartLine() + 1));

        $this->assertDoesNotMatchRegularExpression(
            "/'redondear_centenas_en_vender'\s*=>\s*0\b/",
            $fuente,
            'create_demo_user sigue fijando redondear_centenas_en_vender en 0.'
        );
        $this->assertDoesNotMatchRegularExpression(
            "/'siempre_omitir_en_cuenta_corriente'\s*=>\s*0\b/",
            $fuente,
            'create_demo_user sigue fijando siempre_omitir_en_cuenta_corriente en 0.'
        );
        $this->assertStringContainsString('configuracion_del_dueno(', $fuente, 'create_demo_user no usa configuracion_del_dueno().');
    }
}
