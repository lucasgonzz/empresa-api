<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (c2), CA10 - contabilidad: solo la MERMA asienta (Mermas de mercadería D / Mercaderías H por
 * cantidad x costo unitario del renglón, fechado el día de la recepción o de la resolución); el envío, la recepción, el faltante, el
 * sobrante y la devolución no tienen asiento propio; el motor es idempotente y la conciliación recupera un asiento perdido; sin la
 * extensión `contabilidad` no se encola nada.
 *
 * @group transferencias-entre-unidades
 */
class Contabilidad_de_mermas_Test extends TransferenciasTestCase
{
    /** Fuente contable de la bitácora de diferencias. */
    const FUENTE = 'deposit_movement_differences';

    /** Nombre de la cuenta que se crea a demanda. */
    const CUENTA_MERMAS = 'Mermas de mercadería';

    /**
     * Escenario base con la contabilidad activada (la foto de saldos se toma al final).
     *
     * @return array
     */
    protected function escenario_contable()
    {
        $e = $this->escenario();

        $this->activar_contabilidad();

        return $e;
    }

    /**
     * Id de la diferencia de un tipo de una transferencia (la primera).
     *
     * @param int $id
     * @param string $tipo
     * @return int|null
     */
    protected function diferencia_id($id, $tipo)
    {
        $valor = DB::table('deposit_movement_differences')->where('deposit_movement_id', $id)->where('kind', $tipo)->orderBy('id')->value('id');

        return is_null($valor) ? null : (int) $valor;
    }

    /**
     * Asientos activos de una fila de la bitácora de diferencias.
     *
     * @param int $diferencia_id
     * @return \Illuminate\Support\Collection
     */
    protected function asientos_de_la_diferencia($diferencia_id)
    {
        return $this->activos_de(self::FUENTE, $diferencia_id);
    }

    /**
     * Cantidad de asientos (de cualquier estado) del dueño con una fuente.
     *
     * @param string $fuente
     * @return int
     */
    protected function cantidad_de_asientos($fuente)
    {
        return DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', $fuente)->count();
    }

    /**
     * Código de la cuenta de mermas del dueño (null si no existe).
     *
     * @return string|null
     */
    protected function codigo_de_mermas()
    {
        $codigo = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', self::CUENTA_MERMAS)->value('code');

        return is_null($codigo) ? null : (string) $codigo;
    }

    /**
     * CA10: tras CA4 (merma de 5 del lote L1 a costo 1000) y procesar la bandeja hay UN asiento de la merma: Mermas de mercadería D
     * 5.000 y Mercaderías (1.1.06.01) H 5.000, balanceado y fechado el día de la recepción; envío y recepción no tienen asientos
     * propios. La cuenta nace bajo 5.2 con el rol `transfer_shrinkage`.
     *
     * @test
     */
    public function test_asiento_de_merma_5000()
    {
        $e = $this->escenario_contable();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'merma']])->assertStatus(200);

        $this->procesar();

        $diferencia = $this->diferencia_id($id, 'merma');

        $this->assertNotNull($diferencia, 'Precondición: la recepción dejó una diferencia de tipo merma.');

        $asientos = $this->asientos_de_la_diferencia($diferencia);

        $this->assertCount(1, $asientos, 'La merma tiene un único asiento activo.');

        $codigo = $this->codigo_de_mermas();

        $this->assertNotNull($codigo, 'Se crea la cuenta "'.self::CUENTA_MERMAS.'".');

        $this->assert_lineas($asientos[0]->id, [
            $codigo     => [5000, 0],
            '1.1.06.01' => [0, 5000],
        ], 'Asiento de la merma');

        $this->assert_balancea($asientos[0]->id);

        $this->assertSame('2027-01-01', substr((string) $asientos[0]->date, 0, 10), 'Fechado el día de la recepción.');
        $this->assertStringContainsString('Merma en transferencia N°', (string) $asientos[0]->description);
        $this->assertStringContainsString('Base helado chocolate', (string) $asientos[0]->description);
        $this->assertStringContainsString('lote L1', (string) $asientos[0]->description);

        $this->assertEqualsWithDelta(5000, $this->delta_por_nombre(self::CUENTA_MERMAS), self::DELTA, 'Mermas de mercadería (debe).');
        $this->assertEqualsWithDelta(-5000, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderías (haber).');

        $this->assertSame(0, $this->cantidad_de_asientos('deposit_movements'), 'El envío y la recepción no tienen asientos propios.');

        /* La cuenta cuelga de 5.2 y lleva su rol. */
        $cuenta = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', self::CUENTA_MERMAS)->first();

        $this->assertSame($this->cuenta_id('5.2'), (int) $cuenta->parent_id, 'La cuenta de mermas cuelga de 5.2.');
        $this->assertSame(
            1,
            DB::table('accounting_account_roles')->where('user_id', $this->usuario()->id)->where('role', 'transfer_shrinkage')->where('accounting_account_id', $cuenta->id)->count(),
            'La cuenta de mermas tiene el rol transfer_shrinkage.'
        );
    }

    /**
     * CA10: el envío, la recepción con un faltante y el faltante pendiente no asientan nada: sin asientos de la bitácora ni del
     * movimiento, y Mercaderías sin cambios.
     *
     * @test
     */
    public function test_sin_asiento_en_envio_recepcion_y_faltante()
    {
        $e = $this->escenario_contable();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->procesar();

        $this->assertSame(0, $this->cantidad_de_asientos('deposit_movements'), 'Enviar no asienta.');
        $this->assertSame(0, $this->cantidad_de_asientos(self::FUENTE), 'Enviar no asienta.');

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'faltante']])->assertStatus(200);

        $this->procesar();

        $this->assertSame(0, $this->cantidad_de_asientos('deposit_movements'), 'Recibir no asienta.');
        $this->assertSame(0, $this->cantidad_de_asientos(self::FUENTE), 'Un faltante pendiente no asienta: sigue siendo mercadería del negocio.');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderías sin cambios.');
    }

    /**
     * CA10: un faltante que se resuelve como merma asienta ese momento: faltante 5 (sin asiento), resolver merma 5 -> un asiento de
     * 5.000.
     *
     * @test
     */
    public function test_merma_de_faltante()
    {
        $e = $this->escenario_contable();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'faltante']])->assertStatus(200);

        $this->procesar();

        $this->assertSame(0, $this->cantidad_de_asientos(self::FUENTE), 'Mientras es faltante no hay asiento.');

        $linea = $this->linea_de($id, $e['chocolate'], $e['l1']);

        $this->resolver($id, $linea->id, 'merma', 5)->assertStatus(200);

        $this->procesar();

        $diferencia = $this->diferencia_id($id, 'merma');

        $this->assertNotNull($diferencia, 'La resolución deja una diferencia de tipo merma.');
        $this->assertSame(1, (int) DB::table('deposit_movement_differences')->where('id', $diferencia)->value('from_missing'), 'Marcada como proveniente de un faltante.');

        $asientos = $this->asientos_de_la_diferencia($diferencia);

        $this->assertCount(1, $asientos);
        $this->assert_lineas($asientos[0]->id, [
            $this->codigo_de_mermas() => [5000, 0],
            '1.1.06.01'               => [0, 5000],
        ], 'Asiento de la merma de un faltante');

        $this->assertEqualsWithDelta(5000, $this->delta_por_nombre(self::CUENTA_MERMAS), self::DELTA);
        $this->assertSame([], $this->en_camino(), 'Resuelto, nada queda en camino.');
    }

    /**
     * CA10: una merma de 4 cucuruchos (sin lote) asienta 200,00: el costo del artículo.
     *
     * @test
     */
    public function test_merma_sin_lote_al_costo_del_articulo()
    {
        $e = $this->escenario_contable();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['cucurucho']) => [146, 'merma']])->assertStatus(200);

        $this->procesar();

        $diferencia = $this->diferencia_id($id, 'merma');

        $this->assertNotNull($diferencia);
        $this->assertEquals(50.0, (float) DB::table('deposit_movement_differences')->where('id', $diferencia)->value('unit_cost'), 'Sin lote, el costo del artículo.');

        $asientos = $this->asientos_de_la_diferencia($diferencia);

        $this->assertCount(1, $asientos);
        $this->assert_lineas($asientos[0]->id, [
            $this->codigo_de_mermas() => [200, 0],
            '1.1.06.01'               => [0, 200],
        ], 'Asiento de la merma de cucuruchos');
    }

    /**
     * CA10: procesar dos veces deja los mismos asientos, y la cuenta "Mermas de mercadería" se crea una sola vez aunque haya dos
     * mermas (chocolate 5 y cucurucho 4).
     *
     * @test
     */
    public function test_idempotente_y_cuenta_unica()
    {
        $e = $this->escenario_contable();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [
            $this->clave($e['chocolate'], $e['l1']) => [95, 'merma'],
            $this->clave($e['cucurucho'])           => [146, 'merma'],
        ])->assertStatus(200);

        $this->procesar();

        $cantidad = $this->cantidad_de_asientos(self::FUENTE);

        $this->assertSame(2, $cantidad, 'Dos mermas, dos asientos.');

        $this->procesar();

        $this->assertSame($cantidad, $this->cantidad_de_asientos(self::FUENTE), 'Procesar de nuevo no duplica.');

        $this->assertSame(
            1,
            DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', self::CUENTA_MERMAS)->count(),
            'La cuenta de mermas existe una sola vez.'
        );

        $this->assertSame(
            1,
            DB::table('accounting_account_roles')->where('user_id', $this->usuario()->id)->where('role', 'transfer_shrinkage')->count(),
            'Y su rol, una sola vez.'
        );

        $this->assertEqualsWithDelta(5200, $this->delta_por_nombre(self::CUENTA_MERMAS), self::DELTA, '5.000 + 200.');
        $this->assertEqualsWithDelta(-5200, $this->delta('1.1.06.01'), self::DELTA);
    }

    /**
     * CA10: si el evento de la merma se perdió (bandeja vacía), la conciliación nocturna recupera el asiento.
     *
     * @test
     */
    public function test_conciliacion_recupera()
    {
        $e = $this->escenario_contable();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'merma']])->assertStatus(200);

        $diferencia = $this->diferencia_id($id, 'merma');

        $this->assertNotNull($diferencia);

        DB::table('accounting_events')->where('source_type', self::FUENTE)->delete();

        $this->assertSame(0, $this->cantidad_de_asientos(self::FUENTE), 'Precondición: sin evento y sin procesar, no hay asiento.');

        $this->conciliar('2027-01-01');

        $asientos = $this->asientos_de_la_diferencia($diferencia);

        $this->assertCount(1, $asientos, 'La conciliación recupera el asiento de la merma.');
        $this->assert_lineas($asientos[0]->id, [
            $this->codigo_de_mermas() => [5000, 0],
            '1.1.06.01'               => [0, 5000],
        ], 'Asiento recuperado por la conciliación');
    }

    /**
     * CA10: sin la extensión `contabilidad` la merma no encola nada en la bandeja ni crea la cuenta.
     *
     * @test
     */
    public function test_sin_contabilidad_no_encola()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $this->quitar_extension_contabilidad();

        $antes = DB::table('accounting_events')->count();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'merma']])->assertStatus(200);

        $this->assertNotNull($this->diferencia_id($id, 'merma'), 'Precondición: la merma quedó en la bitácora.');
        $this->assertSame($antes, DB::table('accounting_events')->count(), 'Sin la extensión, cero filas nuevas en accounting_events.');
        $this->assertSame(0, DB::table('accounting_events')->where('source_type', self::FUENTE)->count());
        $this->assertSame(0, DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', self::CUENTA_MERMAS)->count(), 'Ni se crea la cuenta.');
    }
}
