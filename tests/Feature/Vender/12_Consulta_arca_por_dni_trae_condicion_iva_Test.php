<?php

namespace Tests\Feature\Vender;

use App\Http\Controllers\AfipConstanciaInscripcionController;
use Tests\TestCase;

/**
 * Misión pago-terceros-cc, ronda 3: la consulta a ARCA por DNI (padrón A13) no informa impuestos, así
 * que la condición de IVA salía siempre 'NO DETERMINADO' y el SPA daba de alta al tercero como
 * Consumidor final. Ahora, con el CUIT que devuelve el A13, se consulta la constancia de inscripción
 * (la misma que usa el camino por CUIT) y se toma su condición de IVA.
 *
 * Sin red: la constancia se reemplaza por una subclase de prueba que sobreescribe
 * `get_constancia_inscripcion()` (el método que pega contra ARCA).
 *
 * PHP 7.4 estricto: sin sintaxis de PHP 8.
 */
class Consulta_arca_por_dni_trae_condicion_iva_Test extends TestCase
{
    /**
     * Datos tal como los deja el mapeo del A13 (condición sin determinar).
     *
     * @return array
     */
    protected function datos_padron_a13()
    {
        return [
            'nombre'        => 'LUCAS',
            'apellido'      => 'GONZALEZ',
            'cuit'          => '20423548984',
            'dni'           => '42354898',
            'localidad'     => 'Sin asignar',
            'provincia'     => 'Sin asignar',
            'direccion'     => null,
            'condicion_iva' => 'NO DETERMINADO',
        ];
    }

    /**
     * Controlador de prueba cuya constancia devuelve lo indicado, sin red.
     *
     * @param  array  $respuesta_constancia
     * @return AfipConstanciaInscripcionController
     */
    protected function controlador_con_constancia($respuesta_constancia)
    {
        return new class($respuesta_constancia) extends AfipConstanciaInscripcionController {
            /** @var array */
            protected $respuesta;

            public function __construct($respuesta)
            {
                $this->respuesta = $respuesta;
            }

            public function get_constancia_inscripcion($cuit)
            {
                return $this->respuesta;
            }
        };
    }

    /**
     * @group cliente_desde_arca
     * @test
     */
    public function por_dni_toma_la_condicion_de_iva_de_la_constancia()
    {
        $controlador = $this->controlador_con_constancia([
            'hubo_un_error' => false,
            'afip_data'     => [
                'nombre'        => 'LUCAS',
                'apellido'      => 'GONZALEZ',
                'cuit'          => '20423548984',
                'localidad'     => 'GUALEGUAY',
                'provincia'     => 'ENTRE RIOS',
                'direccion'     => 'CARMEN GADEA 787',
                'condicion_iva' => 'MONOTRIBUTO',
            ],
        ]);

        $data = $controlador->completar_con_constancia($this->datos_padron_a13(), '42354898');

        $this->assertSame('MONOTRIBUTO', $data['condicion_iva']);
        $this->assertSame('LUCAS', $data['nombre']);
        $this->assertSame('GONZALEZ', $data['apellido']);
        $this->assertSame('20423548984', $data['cuit']);
        $this->assertSame('42354898', $data['dni']);
        $this->assertSame('CARMEN GADEA 787', $data['direccion']);
    }

    /**
     * @group cliente_desde_arca
     * @test
     */
    public function si_la_constancia_falla_queda_el_resultado_del_padron()
    {
        $controlador = $this->controlador_con_constancia([
            'hubo_un_error' => true,
            'error'         => 'ARCA no respondió',
        ]);

        $data = $controlador->completar_con_constancia($this->datos_padron_a13(), '42354898');

        $this->assertSame($this->datos_padron_a13(), $data);
    }

    /**
     * @group cliente_desde_arca
     * @test
     */
    public function si_la_constancia_no_determina_condicion_queda_el_resultado_del_padron()
    {
        $controlador = $this->controlador_con_constancia([
            'hubo_un_error' => false,
            'afip_data'     => ['nombre' => 'X', 'cuit' => '20423548984', 'condicion_iva' => 'NO DETERMINADO'],
        ]);

        $data = $controlador->completar_con_constancia($this->datos_padron_a13(), '42354898');

        $this->assertSame($this->datos_padron_a13(), $data);
    }

    /**
     * La constancia sin domicilio fiscal trae 'Sin asignar' / null por defecto: no tiene que pisar un
     * domicilio real del A13. La condición de IVA sí viene de la constancia.
     *
     * @group cliente_desde_arca
     * @test
     */
    public function la_constancia_sin_domicilio_no_pisa_el_domicilio_del_padron()
    {
        $padron = $this->datos_padron_a13();
        $padron['localidad'] = 'GUALEGUAY';
        $padron['provincia'] = 'ENTRE RIOS';
        $padron['direccion'] = 'CARMEN GADEA 787';

        $controlador = $this->controlador_con_constancia([
            'hubo_un_error' => false,
            'afip_data'     => [
                'nombre'        => 'LUCAS',
                'apellido'      => 'GONZALEZ',
                'cuit'          => '20423548984',
                'localidad'     => 'Sin asignar',
                'provincia'     => 'Sin asignar',
                'direccion'     => null,
                'condicion_iva' => 'MONOTRIBUTO',
            ],
        ]);

        $data = $controlador->completar_con_constancia($padron, '42354898');

        $this->assertSame('MONOTRIBUTO', $data['condicion_iva']);
        $this->assertSame('GUALEGUAY', $data['localidad']);
        $this->assertSame('ENTRE RIOS', $data['provincia']);
        $this->assertSame('CARMEN GADEA 787', $data['direccion']);
        $this->assertSame('42354898', $data['dni']);
    }
}
