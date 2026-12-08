<?php

namespace Tests\Feature\ApiDatos;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2) - CA13 y CA14: limite de tasa y registro de
 * uso.
 *
 * Lo que protege este archivo: que un tablero (o alguien con una clave filtrada) no pueda tirar abajo el hosting
 * compartido pidiendo sin freno (429 `demasiadas_consultas` con `Retry-After`, por clave, sin afectar a las otras
 * claves ni a otros comercios); que adivinar claves tenga un freno por IP; y que cada consulta con clave valida
 * quede registrada (dataset, formato, filas, estado, IP, duracion) SIN la clave, para detectar una clave filtrada, con
 * poda de lo viejo que no toca el registro de otro dueño.
 *
 * El limite se baja por configuracion (`api_datos.consultas_por_minuto`, `api_datos.fallos_por_minuto`): el test
 * no hace 120 requests.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Limite_y_registro_de_uso_Test extends ApiDatosTestCase
{
    /**
     * La configuracion trae los defaults del plan (`config/api_datos.php`).
     *
     * @group api_datos
     * @test
     */
    public function test_configuracion_por_defecto()
    {
        $this->assertSame(120, (int) config('api_datos.consultas_por_minuto'), 'Consultas por minuto y por clave.');
        $this->assertSame(30, (int) config('api_datos.fallos_por_minuto'), 'Intentos fallidos por minuto y por IP.');
        $this->assertSame(10, (int) config('api_datos.max_claves'), 'Claves activas por dueño.');
        $this->assertSame(90, (int) config('api_datos.retencion_dias'), 'Dias que se conserva el registro de uso.');
        $this->assertSame(50000, (int) config('api_datos.limite_csv'), 'Tope de filas del CSV.');
    }

    /**
     * CA13: con 3 consultas por minuto, la cuarta de la misma clave da 429 `demasiadas_consultas` con
     * `Retry-After`; otra clave del mismo dueño y la de otro dueño siguen en 200; y al minuto siguiente la clave
     * vuelve a andar.
     *
     * @group api_datos
     * @test
     */
    public function test_limite_por_clave()
    {
        config(['api_datos.consultas_por_minuto' => 3]);

        $this->ventas_en_lote($this->dueno_a, 2);
        $this->ventas_en_lote($this->dueno_b, 1);

        $clave_1 = $this->crear_clave($this->dueno_a, ['ventas'], 'Primera')['clave'];
        $clave_2 = $this->crear_clave($this->dueno_a, ['ventas'], 'Segunda')['clave'];
        $clave_b = $this->crear_clave($this->dueno_b, ['ventas'], 'De B')['clave'];

        for ($i = 1; $i <= 3; $i++) {
            $this->datos('ventas', [], $clave_1)->assertStatus(200);
        }

        $r = $this->datos('ventas', [], $clave_1);

        $r->assertStatus(429);
        $this->assertSame('demasiadas_consultas', $r->json('code'));
        $this->assertArrayNotHasKey('filas', (array) $r->json(), 'Pasado el limite no se devuelve ni una fila.');

        $espera = $r->headers->get('Retry-After');

        $this->assertNotNull($espera, '429 con Retry-After.');
        $this->assertTrue(ctype_digit((string) $espera), 'Retry-After son segundos.');
        $this->assertGreaterThan(0, (int) $espera);
        $this->assertLessThanOrEqual(60, (int) $espera);

        /* Sigue limitada mientras dure el minuto, aunque sea otro dataset o la clave venga por la URL. */
        $this->datos('ventas', [], $clave_1)->assertStatus(429);
        $this->datos('ventas', ['clave' => $clave_1])->assertStatus(429);

        /* Las otras claves, no. */
        $this->datos('ventas', [], $clave_2)->assertStatus(200);
        $this->datos('ventas', [], $clave_b)->assertStatus(200);

        /* Al minuto siguiente, vuelve. */
        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        $this->datos('ventas', [], $clave_1)->assertStatus(200);
    }

    /**
     * CA13: con 2 fallos por minuto, el tercer intento con una clave inventada desde la misma IP da 429 (con
     * `Retry-After`); los intentos fallidos no dejan registro de uso ni tocan ninguna clave.
     *
     * @group api_datos
     * @test
     */
    public function test_limite_de_fallos_por_ip()
    {
        config(['api_datos.fallos_por_minuto' => 2]);

        $buena = $this->crear_clave($this->dueno_a, ['ventas']);

        $registros_antes = DB::table('data_api_requests')->count();

        $this->datos('ventas', [], 'ccd_' . Str::random(48))->assertStatus(401);
        $this->datos('ventas', [], 'ccd_' . Str::random(48))->assertStatus(401);

        $r = $this->datos('ventas', [], 'ccd_' . Str::random(48));

        $r->assertStatus(429);
        $this->assertNotNull($r->headers->get('Retry-After'), 'El 429 por fallos trae Retry-After.');
        $this->assertGreaterThan(0, (int) $r->headers->get('Retry-After'));
        $this->assertArrayNotHasKey('filas', (array) $r->json());

        /* Ningun intento fallido deja registro de uso ni marca la clave buena como usada. */
        $this->assertSame($registros_antes, DB::table('data_api_requests')->count(), 'Los fallos no se registran como uso de una clave.');
        $this->assertNull(DB::table('data_api_keys')->where('id', $buena['id'])->value('last_used_at'));

        /* El freno vence con el minuto: un intento fallido mas vuelve a ser 401, no 429. */
        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        $this->datos('ventas', [], 'ccd_' . Str::random(48))->assertStatus(401);
    }

    /**
     * CA14: dos consultas a `ventas` (3 filas) y una 403 de alcance dejan 3 filas en `data_api_requests` (dataset,
     * formato, filas 3/3/0, estado 200/200/403, IP), ninguna con la clave; `last_used_at` se actualiza; los
     * intentos con clave invalida no se registran; `GET api/data-api-keys` informa `consultas_30_dias = 3` y
     * `filas_30_dias = 6`, y borra del registro de ESE dueño lo de mas de 90 dias sin tocar el de B.
     *
     * @group api_datos
     * @test
     */
    public function test_registro_de_uso_y_poda()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas']);
        $clave_b = $this->crear_clave($this->dueno_b, ['ventas']);

        $this->ventas_en_lote($this->dueno_a, 3);

        $this->assertNull(DB::table('data_api_keys')->where('id', $clave['id'])->value('last_used_at'), 'Precondicion: la clave nunca se uso.');

        /* Intentos con una clave inventada: no se registran. */
        $this->datos('ventas', [], 'ccd_' . Str::random(48))->assertStatus(401);

        $this->assertSame(0, DB::table('data_api_requests')->count(), 'Una clave inventada no deja registro.');

        /* Dos consultas validas (JSON y CSV) y una fuera de alcance. */
        $this->datos('ventas', [], $clave['clave'])->assertStatus(200)->assertJsonPath('cantidad', 3);

        $csv = $this->datos('ventas', ['formato' => 'csv'], $clave['clave']);

        $csv->assertStatus(200);
        $this->assertSame(4, count($this->parsear_csv($this->cuerpo_de($csv))), 'El CSV trae encabezado y 3 filas (y termina de enviarse antes de mirar el registro).');

        $this->datos('compras', [], $clave['clave'])->assertStatus(403);

        $registros = DB::table('data_api_requests')->where('data_api_key_id', $clave['id'])->orderBy('id')->get();

        $this->assertCount(3, $registros, 'Una fila por request con clave valida.');

        $this->assertSame(['ventas', 'ventas', 'compras'], $registros->pluck('dataset')->all());
        $this->assertSame(['json', 'csv'], array_slice($registros->pluck('format')->all(), 0, 2));
        $this->assertSame([3, 3, 0], array_map('intval', $registros->pluck('rows')->all()));
        $this->assertSame([200, 200, 403], array_map('intval', $registros->pluck('status')->all()));

        foreach ($registros as $registro) {
            $this->assertSame('127.0.0.1', $registro->ip);
            $this->assertSame((int) $this->dueno_a->id, (int) $registro->user_id);
            $this->assertGreaterThanOrEqual(0, (int) $registro->duration_ms);
            $this->assertNotNull($registro->created_at);
            $this->assertStringNotContainsString($clave['clave'], json_encode((array) $registro), 'El registro de uso no guarda la clave.');
            $this->assertStringNotContainsString(hash('sha256', $clave['clave']), json_encode((array) $registro), 'Ni su hash.');
        }

        /* La clave marca su ultimo uso. */
        $fila = DB::table('data_api_keys')->where('id', $clave['id'])->first();

        $this->assertNotNull($fila->last_used_at, 'last_used_at se actualiza.');
        $this->assertSame('127.0.0.1', $fila->last_used_ip);

        /* Registro viejo de A (91 dias), uno reciente de A (89) y uno viejo de B (91). */
        $viejo_a = $this->insertar_uso($this->dueno_a, $clave['id'], 91);
        $reciente_a = $this->insertar_uso($this->dueno_a, $clave['id'], 89);
        $viejo_b = $this->insertar_uso($this->dueno_b, $clave_b['id'], 91);

        /* El listado informa los ultimos 30 dias y poda lo de mas de 90 de ESTE dueño. */
        $listado = $this->como_persona($this->dueno_a)->getJson('api/data-api-keys');

        $listado->assertStatus(200);

        $modelo = $listado->json('models.0');

        $this->assertSame(3, (int) $modelo['consultas_30_dias'], 'Tres consultas en los ultimos 30 dias (la de 89 dias no cuenta).');
        $this->assertSame(6, (int) $modelo['filas_30_dias'], '3 + 3 + 0 filas.');
        $this->assertNotNull($modelo['ultimo_uso_at']);
        $this->assertSame('127.0.0.1', $modelo['ultimo_uso_ip']);

        $this->assertSame(0, DB::table('data_api_requests')->where('id', $viejo_a)->count(), 'Lo de mas de 90 dias de A se borra.');
        $this->assertSame(1, DB::table('data_api_requests')->where('id', $reciente_a)->count(), 'Lo de 89 dias se conserva.');
        $this->assertSame(1, DB::table('data_api_requests')->where('id', $viejo_b)->count(), 'El registro de B no se toca desde el listado de A.');
        $this->assertSame(3, DB::table('data_api_requests')->where('data_api_key_id', $clave['id'])->where('created_at', '>=', Carbon::now()->subDay())->count(), 'Los 3 recientes siguen.');

        /* El listado de B informa lo suyo (cero) y poda lo suyo. */
        $listado_b = $this->como_persona($this->dueno_b)->getJson('api/data-api-keys');

        $this->assertSame(0, (int) $listado_b->json('models.0.consultas_30_dias'), 'Las consultas de A no se cuentan en la clave de B.');
        $this->assertSame(0, DB::table('data_api_requests')->where('id', $viejo_b)->count(), 'Ahora si, lo viejo de B se borra desde su listado.');
        $this->assertSame(1, DB::table('data_api_requests')->where('id', $reciente_a)->count(), 'Y lo de A sigue.');
    }

    /**
     * Inserta una fila de uso de una clave con `created_at` de hace N dias.
     *
     * @param \App\Models\User $dueno
     * @param int $clave_id
     * @param int $dias
     * @return int  id
     */
    protected function insertar_uso($dueno, $clave_id, $dias)
    {
        return (int) DB::table('data_api_requests')->insertGetId([
            'user_id'         => $dueno->id,
            'data_api_key_id' => $clave_id,
            'dataset'         => 'ventas',
            'format'          => 'json',
            'rows'            => 10,
            'status'          => 200,
            'ip'              => '10.0.0.1',
            'duration_ms'     => 5,
            'created_at'      => Carbon::now()->subDays($dias)->format('Y-m-d H:i:s'),
        ]);
    }
}
