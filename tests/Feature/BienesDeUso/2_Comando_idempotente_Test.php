<?php

namespace Tests\Feature\BienesDeUso;

use Illuminate\Support\Facades\DB;

/**
 * Bienes de uso (d2), CA4 - el comando `bienes-uso:amortizar` es idempotente (correr dos veces en el mismo mes =
 * una sola amortizacion), se pone al dia solo, nunca amortiza el mes en curso ni el futuro, y el boton "Amortizar
 * hasta..." (`POST fixed-assets/depreciate`) tiene las mismas garantias.
 *
 * Numeros del plan maestro §7: bien de $1.200.000, vida 60 meses, residual 0, alta 1/1/2027 -> 20.000 por mes.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Comando_idempotente_Test extends BienesDeUsoTestCase
{
    /**
     * CA4: hoy 01/02/2027, el comando dos veces deja UNA cuota (2027-01, 20.000) y UNA corrida; la salida informa
     * las cuotas creadas en cada pasada.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_dos_corridas_una_cuota()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-02-01');

        $bien = $this->crear_bien();

        $this->assertSame(0, $this->amortizar(), 'La primera corrida termina bien.');
        $this->assertStringContainsString('BIENES_USO_AMORTIZADOS owner='.$this->usuario()->id.' periodo=2027-01 cuotas=1', $this->salida_del_comando);

        $this->assertSame(0, $this->amortizar(), 'La segunda corrida termina bien.');
        $this->assertStringContainsString('periodo=2027-01 cuotas=0', $this->salida_del_comando, 'La segunda no crea nada.');

        $cuotas = $this->cuotas_de($bien['id']);

        $this->assertCount(1, $cuotas, 'Dos corridas del mes dejan una sola cuota.');
        $this->assertSame('2027-01', $cuotas[0]->period);
        $this->assertEqualsWithDelta(20000, (float) $cuotas[0]->amount, self::DELTA);

        $this->assertCount(1, $this->corridas_por_periodo(), 'Y una sola corrida (el documento contable).');
    }

    /**
     * CA4: hoy 01/01/2028 sin haber corrido antes, UNA corrida crea las 12 cuotas de 2027 (suma 240.000) y otra
     * pasada no suma nada: el comando se pone al dia solo, sin huecos.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_se_pone_al_dia()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2028-01-01');

        $bien = $this->crear_bien();

        $this->assertSame(0, $this->amortizar());
        $this->assertStringContainsString('periodo=2027-12 cuotas=12', $this->salida_del_comando);

        $this->assertCount(12, $this->cuotas_de($bien['id']), 'Doce cuotas, de 2027-01 a 2027-12.');
        $this->assertSame('2027-01', $this->periodos_de($bien['id'])[0]);
        $this->assertSame('2027-12', $this->periodos_de($bien['id'])[11]);
        $this->assertEqualsWithDelta(240000, $this->suma_de_cuotas($bien['id']), self::DELTA);

        $this->amortizar();

        $this->assertCount(12, $this->cuotas_de($bien['id']), 'Otra pasada sigue en doce.');
        $this->assertEqualsWithDelta(240000, $this->suma_de_cuotas($bien['id']), self::DELTA);
        $this->assertCount(12, $this->corridas_por_periodo(), 'Una corrida por mes.');
    }

    /**
     * CA4: un mes salteado no deja huecos: si el comando corrio hasta marzo y despues se corre en junio, crea abril,
     * mayo y junio... pero nunca el mes en curso.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_un_mes_salteado_no_deja_huecos()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-04-01');

        $bien = $this->crear_bien();

        $this->amortizar();

        $this->assertSame(['2027-01', '2027-02', '2027-03'], $this->periodos_de($bien['id']));

        $this->mover_reloj('2027-07-01');

        $this->amortizar();

        $this->assertSame(['2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06'], $this->periodos_de($bien['id']), 'Se completan abril, mayo y junio; julio (el mes en curso) no.');
    }

    /**
     * CA4: con `--periodo` del mes en curso o de un mes futuro el comando sale con error, con el texto exacto, y no
     * crea ninguna cuota.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_mes_en_curso_y_futuro_rechazados()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-02-10');

        $bien = $this->crear_bien();

        foreach (['2027-02', '2027-05'] as $periodo) {

            $codigo = $this->amortizar($periodo);

            $this->assertNotSame(0, $codigo, 'El periodo '.$periodo.' termina con error.');
            $this->assertStringContainsString('Solo se puede amortizar hasta el mes anterior al actual (01/2027).', $this->salida_del_comando);
            $this->assertCount(0, $this->cuotas_de($bien['id']), 'El periodo '.$periodo.' no crea cuotas.');
        }

        $this->assertSame(0, DB::table('fixed_asset_depreciation_runs')->where('user_id', $this->usuario()->id)->count(), 'Ni corridas.');
    }

    /**
     * CA4: `--periodo` explicito crea las cuotas faltantes hasta ese mes (no solo el ultimo) y `--user_id` limita a
     * un dueño.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_periodo_explicito_y_user_id()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-09-15');

        $bien = $this->crear_bien();

        $this->assertSame(0, $this->amortizar('2027-03', $this->usuario()->id));
        $this->assertStringContainsString('BIENES_USO_AMORTIZADOS owner='.$this->usuario()->id.' periodo=2027-03 cuotas=3', $this->salida_del_comando);
        $this->assertSame(['2027-01', '2027-02', '2027-03'], $this->periodos_de($bien['id']));
    }

    /**
     * CA4: `POST fixed-assets/depreciate` con el mismo periodo dos veces: la primera crea las cuotas y la segunda
     * crea 0 (doble clic / boton y comando a la vez); un periodo del mes en curso es 422 con el mismo texto.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_boton_amortizar_idempotente()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-02-01');

        $bien = $this->crear_bien();

        $primera = $this->postJson('api/fixed-assets/depreciate', ['period' => '2027-01']);

        $primera->assertStatus(200);
        $this->assertSame(1, (int) $primera->json('created'), 'La primera pasada crea la cuota de enero.');

        $segunda = $this->postJson('api/fixed-assets/depreciate', ['period' => '2027-01']);

        $segunda->assertStatus(200);
        $this->assertSame(0, (int) $segunda->json('created'), 'La segunda no crea nada.');

        $this->assertCount(1, $this->cuotas_de($bien['id']));
        $this->assertCount(1, $this->corridas_por_periodo());

        /* El boton y el comando comparten la logica: el comando de ese mes tampoco suma. */
        $this->amortizar('2027-01');

        $this->assertCount(1, $this->cuotas_de($bien['id']), 'El comando despues del boton tampoco duplica.');

        $en_curso = $this->postJson('api/fixed-assets/depreciate', ['period' => '2027-02']);

        $en_curso->assertStatus(422);
        $this->assertStringContainsString('Solo se puede amortizar hasta el mes anterior al actual (01/2027).', $en_curso->json('message'));
        $this->assertCount(1, $this->cuotas_de($bien['id']), 'El 422 no crea cuotas.');
    }
}
