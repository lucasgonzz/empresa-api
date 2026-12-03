<?php

namespace Tests\Feature\BienesDeUso;

use Illuminate\Support\Facades\DB;

/**
 * Bienes de uso (d2), CA12 - el cierre de ejercicio (b2) suma un sexto chequeo bloqueante `amortizaciones` SOLO si
 * el dueño tiene la extension: falla si algun bien vigente en el ejercicio tiene cuotas sin registrar hasta el mes
 * de cierre. Sin la extension la lista de chequeos queda identica a la de b2 y no se consulta ninguna tabla nueva.
 *
 * Escenario: contabilidad activada el 01/01/2027 (el primer ejercicio va del 01/01 al 31/12/2027), bien de
 * $1.200.000 con alta 01/01/2027 y hoy 05/01/2028.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Cierre_de_ejercicio_Test extends BienesDeUsoTestCase
{
    /** Texto exacto del chequeo cuando faltan amortizaciones de un bien. */
    const MENSAJE_FALTAN = 'Faltan registrar amortizaciones de 1 bien(es) de uso hasta el 31/12/2027. Usá «Amortizar hasta…» en Bienes de uso antes de cerrar.';

    /** Claves de los chequeos de b2, en orden. */
    const CHEQUEOS_DE_B2 = ['fecha', 'anterior_cerrado', 'pendientes', 'balancea', 'cotizacion'];

    /**
     * Vista previa del cierre de un ejercicio por el endpoint real.
     *
     * @param int $id
     * @return array
     */
    protected function vista_previa($id)
    {
        $respuesta = $this->getJson('api/contabilidad/ejercicios/'.$id.'/vista-previa');

        $respuesta->assertStatus(200);

        return $respuesta->json();
    }

    /**
     * Chequeo de la vista previa por clave.
     *
     * @param array $vista
     * @param string $clave
     * @return array|null
     */
    protected function chequeo($vista, $clave)
    {
        foreach ($vista['checks'] as $chequeo) {

            if ($chequeo['key'] === $clave) {
                return $chequeo;
            }
        }

        return null;
    }

    /**
     * CA12: con cuotas hasta noviembre el chequeo `amortizaciones` falla con el texto exacto, la vista previa dice que
     * no se puede cerrar y el cierre es 422 con ese texto; despues del comando de diciembre el chequeo da ok.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_chequeo_bloquea_y_libera()
    {
        $this->escenario_contable('2027-01-01', '2027-01-01');

        $bien = $this->crear_bien();

        $ejercicio = $this->ejercicio_que_empieza('2027-01-01');

        $this->assertNotNull($ejercicio, 'Precondicion: el primer ejercicio empieza en la activacion.');
        $this->assertSame('2027-12-31', substr((string) $ejercicio['end_date'], 0, 10));

        $this->mover_reloj('2028-01-05');

        $this->assertSame(0, $this->amortizar('2027-11'));
        $this->procesar();

        $this->assertCount(11, $this->cuotas_de($bien['id']), 'Precondicion: cuotas de enero a noviembre.');

        $vista = $this->vista_previa($ejercicio['id']);

        $faltan = $this->chequeo($vista, 'amortizaciones');

        $this->assertNotNull($faltan, 'Con la extension hay un sexto chequeo `amortizaciones`.');
        $this->assertFalse((bool) $faltan['ok'], 'Faltan las amortizaciones de diciembre.');
        $this->assertSame(self::MENSAJE_FALTAN, $faltan['message']);
        $this->assertFalse((bool) $vista['puede_cerrar'], 'No se puede cerrar.');
        $this->assertCount(6, $vista['checks'], 'Los cinco de b2 mas el de amortizaciones.');
        $this->assertSame('amortizaciones', $vista['checks'][5]['key'], 'Va al final.');

        $cierre = $this->cerrar_ejercicio($ejercicio['id']);

        $cierre->assertStatus(422);
        $this->assertSame(self::MENSAJE_FALTAN, $cierre->json('message'));

        /* Se amortiza diciembre y el chequeo se libera. */
        $this->assertSame(0, $this->amortizar());
        $this->assertStringContainsString('periodo=2027-12 cuotas=1', $this->salida_del_comando);

        $vista = $this->vista_previa($ejercicio['id']);

        $this->assertTrue((bool) $this->chequeo($vista, 'amortizaciones')['ok'], 'Con las doce cuotas el chequeo da ok.');
        $this->assertTrue((bool) $vista['puede_cerrar'], 'Y el ejercicio se puede cerrar.');
    }

    /**
     * CA12: un bien dado de baja antes del cierre o con alta posterior no exige cuotas del ejercicio: el chequeo
     * mira solo lo que estaba vigente.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_chequeo_ignora_lo_que_no_estaba_vigente()
    {
        $this->escenario_contable('2027-01-01', '2027-01-01');

        $this->crear_bien(['name' => 'Bien del año que viene', 'acquired_at' => '2028-03-01']);
        $roto = $this->crear_bien(['name' => 'Heladera rota']);

        $ejercicio = $this->ejercicio_que_empieza('2027-01-01');

        $this->mover_reloj('2028-01-05');

        /* La baja pone al dia las cuotas hasta febrero: despues de marzo ya no se le exige nada. */
        $this->postJson('api/fixed-assets/'.$roto['id'].'/dispose', ['date' => '2027-03-10', 'type' => 'write_off'])->assertStatus(200);

        $this->procesar();

        $chequeo = $this->chequeo($this->vista_previa($ejercicio['id']), 'amortizaciones');

        $this->assertNotNull($chequeo, 'Con la extension el chequeo existe.');
        $this->assertTrue((bool) $chequeo['ok'], 'Un bien con alta en 2028 no exige cuotas de 2027.');
    }

    /**
     * CA12: un dueño con contabilidad y SIN la extension tiene exactamente los cinco chequeos de b2 y el cierre no
     * hace ninguna consulta a las tablas `fixed_asset%`.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_sin_extension_checks_identicos()
    {
        /* Precondicion de esquema: la funcionalidad existe, asi que "no consulta nada" no pasa por vacio. */
        $this->assert_esquema();

        $this->mover_reloj('2027-01-01');
        $this->activar_contabilidad();
        $this->quitar_extension_bienes();

        $ejercicio = $this->ejercicio_que_empieza('2027-01-01');

        $this->assertNotNull($ejercicio);

        $this->mover_reloj('2028-01-05');

        /** Sentencias ejecutadas durante la vista previa. */
        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        $vista = $this->vista_previa($ejercicio['id']);

        $this->assertGreaterThan(5, count($consultas), 'El listener tiene que haber visto las consultas de la vista previa.');

        $claves = [];

        foreach ($vista['checks'] as $chequeo) {
            $claves[] = $chequeo['key'];
        }

        $this->assertSame(self::CHEQUEOS_DE_B2, $claves, 'Sin la extension los chequeos son los cinco de b2.');

        $de_bienes = [];

        foreach ($consultas as $sql) {

            if (preg_match('/fixed_asset/i', $sql)) {
                $de_bienes[] = $sql;
            }
        }

        $this->assertCount(0, $de_bienes, 'Sin la extension no hay SQL de bienes de uso. Primera: '.(isset($de_bienes[0]) ? $de_bienes[0] : ''));
    }
}
