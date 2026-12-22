<?php

namespace Tests\Feature\Horarios;

use App\Models\BusinessHoursConfig;
use App\Models\User;
use App\Services\BusinessHoursReader;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión agente-empleados-horario-laboral (22/12/2026) — CA4 y CA5: `BusinessHoursReader::estado_en()` y
 * `proxima_apertura()`, las consultas por instante.
 *
 * Semana del 4/1/2027 (lunes) al 10/1/2027 (domingo). PHP 7.4.
 *
 * @group horarios
 * @group agente-horario-laboral
 */
class Estado_en_un_instante_Test extends EmpresaTestCase
{
    /** Zona horaria del negocio. */
    const TZ = 'America/Argentina/Buenos_Aires';

    /** @var \App\Models\User Comercio propio del test. */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comercio = User::create([
            'name'     => 'Comercio instante',
            'email'    => 'hl-instante-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);
    }

    /**
     * CA4: rango [desde, hasta), en la zona del negocio; 23:59 vale hasta el fin del día; y la próxima apertura.
     *
     * @return void
     */
    public function test_bordes_del_horario()
    {
        $this->cargar($this->semana_base());
        $lector = BusinessHoursReader::for_user($this->comercio->id);

        $casos = [
            '2027-01-04 07:59:59' => 'cerrado',
            '2027-01-04 08:00:00' => 'abierto',
            '2027-01-04 12:59:59' => 'abierto',
            '2027-01-04 13:00:00' => 'cerrado',
            '2027-01-04 15:59:59' => 'cerrado',
            '2027-01-04 16:00:00' => 'abierto',
            '2027-01-04 19:59:59' => 'abierto',
            '2027-01-04 20:00:00' => 'cerrado',
            '2027-01-09 12:59:00' => 'abierto',
            '2027-01-09 13:00:00' => 'cerrado',
            '2027-01-10 11:00:00' => 'cerrado',
        ];

        foreach ($casos as $momento => $esperado) {
            $this->assertSame($esperado, $lector->estado_en($this->momento($momento)), $momento);
        }

        /* El instante llega en otra zona: 17:00 UTC son las 14:00 del negocio; 19:30 UTC, las 16:30. */
        $this->assertSame('cerrado', $lector->estado_en(Carbon::parse('2027-01-04 17:00:00', 'UTC')));
        $this->assertSame('abierto', $lector->estado_en(Carbon::parse('2027-01-04 19:30:00', 'UTC')));

        $aperturas = [
            '2027-01-04 07:00:00' => [0, 'Lunes', '08:00'],
            '2027-01-04 14:00:00' => [0, 'Lunes', '16:00'],
            '2027-01-04 20:00:00' => [1, 'Martes', '08:00'],
            '2027-01-09 15:00:00' => [2, 'Lunes', '08:00'],
        ];

        foreach ($aperturas as $momento => $esperada) {
            $this->assert_apertura($esperada, $lector->proxima_apertura($this->momento($momento)), $momento);
        }

        /* «Hasta las 23:59» es la convención de «cierra a medianoche». */
        $this->cargar([$this->dia(1, true, [['desde' => '18:00', 'hasta' => '23:59']])]);
        $lector = BusinessHoursReader::for_user($this->comercio->id);

        $this->assertSame('abierto', $lector->estado_en($this->momento('2027-01-04 23:59:30')));

        /* Si sólo abre los lunes, el lunes a la noche la próxima apertura es en siete días. */
        $semana = [$this->dia(1, true, [['desde' => '08:00', 'hasta' => '13:00']])];

        foreach ([0, 2, 3, 4, 5, 6] as $dow) {
            $semana[] = $this->dia($dow, false, []);
        }

        $this->cargar($semana);
        $lector = BusinessHoursReader::for_user($this->comercio->id);

        $this->assert_apertura([7, 'Lunes', '08:00'], $lector->proxima_apertura($this->momento('2027-01-04 20:00:00')), 'sólo lunes');
    }

    /**
     * CA5: sin dato no es cerrado, y no se promete una apertura que no se sabe.
     *
     * @return void
     */
    public function test_sin_dato_no_es_cerrado()
    {
        $lunes = $this->momento('2027-01-04 14:00:00');

        $this->assertSame('sin_dato', BusinessHoursReader::for_user($this->comercio->id)->estado_en($lunes), 'Sin fila.');
        $this->assertNull(BusinessHoursReader::for_user($this->comercio->id)->proxima_apertura($lunes), 'Sin fila.');

        $this->cargar($this->semana_base(), false);
        $this->assertSame('sin_dato', BusinessHoursReader::for_user($this->comercio->id)->estado_en($lunes), 'configurado false');

        $casos = [
            'abierto null'           => [$this->dia(1, null, []), 'sin_dato'],
            'abierto sin rangos'     => [$this->dia(1, true, []), 'sin_dato'],
            'abierto rango ilegible' => [$this->dia(1, true, [['desde' => 'mañana', 'hasta' => 'tarde']]), 'sin_dato'],
            'cerrado con rangos'     => [$this->dia(1, false, [['desde' => '08:00', 'hasta' => '20:00']]), 'cerrado'],
        ];

        foreach ($casos as $caso => $datos) {
            $this->cargar([$datos[0]]);

            $this->assertSame($datos[1], BusinessHoursReader::for_user($this->comercio->id)->estado_en($lunes), $caso);
        }

        /* El martes sin configurar corta la búsqueda: el lunes a las 20:00 no se sabe cuándo abre. */
        $semana = $this->semana_base();
        $semana[2] = $this->dia(2, null, []);
        $this->cargar($semana);

        $this->assertNull(BusinessHoursReader::for_user($this->comercio->id)->proxima_apertura($this->momento('2027-01-04 20:00:00')));
    }

    /**
     * @param  string  $momento  'Y-m-d H:i:s' en la zona del negocio.
     * @return \Carbon\Carbon
     */
    protected function momento($momento)
    {
        return Carbon::parse($momento, self::TZ);
    }

    /**
     * Compara la forma de `proxima_apertura()`.
     *
     * @param  array  $esperada  [dias, dia_label, hora]
     * @param  mixed  $obtenida
     * @param  string  $caso
     * @return void
     */
    protected function assert_apertura(array $esperada, $obtenida, $caso)
    {
        $this->assertNotNull($obtenida, $caso);
        $this->assertSame($esperada, [$obtenida['dias'], $obtenida['dia_label'], $obtenida['hora']], $caso);
    }

    /**
     * Un día de `semana`.
     *
     * @param  int  $dow  0 = domingo.
     * @param  bool|null  $abierto
     * @param  array  $rangos
     * @return array
     */
    protected function dia($dow, $abierto, array $rangos)
    {
        $nombres = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];
        $labels = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];

        return [
            'dia_semana' => $dow,
            'dia'        => $nombres[$dow],
            'dia_label'  => $labels[$dow],
            'abierto'    => $abierto,
            'estado'     => $abierto === null ? 'sin_configurar' : ($abierto ? 'con_horario' : 'cerrado'),
            'origen'     => $abierto === null ? 'sin_configurar' : 'dia_propio',
            'rangos'     => $rangos,
            'cierre'     => count($rangos) ? $rangos[count($rangos) - 1]['hasta'] : null,
        ];
    }

    /**
     * La semana base de la misión, indexada por día (0 = domingo).
     *
     * @return array
     */
    protected function semana_base()
    {
        $partido = [['desde' => '08:00', 'hasta' => '13:00'], ['desde' => '16:00', 'hasta' => '20:00']];
        $semana = [$this->dia(0, false, [])];

        for ($dow = 1; $dow <= 5; $dow++) {
            $semana[] = $this->dia($dow, true, $partido);
        }

        $semana[] = $this->dia(6, true, [$partido[0]]);

        return $semana;
    }

    /**
     * Guarda (o pisa) el horario del comercio del test.
     *
     * @param  array  $semana
     * @param  bool  $configurado
     * @return void
     */
    protected function cargar(array $semana, $configurado = true)
    {
        BusinessHoursConfig::updateOrCreate(['user_id' => $this->comercio->id], [
            'timezone'    => self::TZ,
            'configurado' => $configurado,
            'semana'      => $configurado ? $semana : [],
            'dias_crudos' => [],
        ]);
    }
}
