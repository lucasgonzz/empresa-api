<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Http\Controllers\Helpers\sale\ArticlePurchaseHelper;
use App\Models\Article;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261209, unidad U279 (UTC, informe del 08/12) — una fecha con «Z» no corre el día.
 *
 * 🔴 EL CASO REAL (08/12): el modelo mandó `desde = hasta = "2026-12-08T00:00:00Z"` a `consultar_articulos_mas_vendidos`. El helper
 * la leyó con `strtotime` + `date('Y-m-d')`: medianoche UTC son las 21:00 del 07/12 en Argentina, así que la consulta contó el 07/12.
 * Misma clase en `movimientos_de_cuenta_corriente_detalle`, que usa el mismo `dia_del_input`.
 *
 * Contrato (CA21 del PLAN): el día es el que la fecha trae escrito (la parte AAAA-MM-DD), sin pasar por una zona horaria. Con
 * `Carbon::setTestNow('2026-12-08 15:00')` (hora de Argentina), ventas del 07/12 23:30 y del 08/12 10:00: la consulta del
 * 08/12 cuenta sólo la segunda, se escriba la fecha como «2026-12-08» o como «2026-12-08T00:00:00Z».
 *
 * Nada sale a la red. PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U279_Mas_vendidos_con_fecha_UTC_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** La fecha como la mandó el modelo (medianoche UTC del 08/12). */
    const FECHA_CON_Z = '2026-12-08T00:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        // Las 15:00 del 08/12 en la zona de la aplicación (Argentina).
        Carbon::setTestNow(Carbon::parse('2026-12-08 15:00:00', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Una venta de un artículo propio en el momento dado, con su fila de article_purchases escrita por el sistema.
     *
     * @param  string  $nombre
     * @param  string  $momento  Hora de Argentina, «AAAA-MM-DD HH:MM:SS».
     * @return Sale
     */
    protected function venta_de($nombre, $momento)
    {
        $articulo = Article::create(['name' => $nombre, 'user_id' => $this->dueno->id, 'status' => 'active', 'final_price' => 1000, 'cost' => 500]);

        $venta = Sale::create(['user_id' => $this->dueno->id, 'moneda_id' => 1, 'created_at' => Carbon::parse($momento, config('app.timezone'))]);

        $venta->articles()->attach($articulo->id, ['amount' => 3, 'price' => 1000, 'cost' => 500]);

        (new ArticlePurchaseHelper())->set_article_purcase($venta->fresh());

        return $venta;
    }

    /**
     * Los nombres de artículos que devolvió `consultar_articulos_mas_vendidos` por el despacho real del bucle.
     *
     * @param  string  $desde
     * @param  string  $hasta
     * @return array
     */
    protected function nombres_mas_vendidos($desde, $hasta)
    {
        list($conversation, $assistant) = $this->vuelta('qué se vendió el 8 de diciembre');

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u279_' . uniqid(),
            'name'  => 'consultar_articulos_mas_vendidos',
            'input' => ['desde' => $desde, 'hasta' => $hasta],
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], $resultados[0]['content']);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        $filas = isset($cuerpo['articulos']) ? $cuerpo['articulos'] : $cuerpo;

        return array_column($filas, 'nombre');
    }

    /**
     * 🔴 CA21 (más vendidos): con la fecha con «Z» cuenta sólo la venta del 08/12 (la del 07/12 23:30 queda afuera); con la fecha
     * simple da lo mismo. Hoy la fecha con «Z» corre al 07/12 y cuenta la venta equivocada.
     *
     * @test
     */
    public function test_ca21_mas_vendidos_con_fecha_con_z_cuenta_el_dia_escrito()
    {
        $this->venta_de('zz-u279 vendido el 07', '2026-12-07 23:30:00');
        $this->venta_de('zz-u279 vendido el 08', '2026-12-08 10:00:00');

        $con_z = $this->nombres_mas_vendidos(self::FECHA_CON_Z, self::FECHA_CON_Z);

        $this->assertSame(['zz-u279 vendido el 08'], $con_z, 'El 08/12 es el día escrito; el 07/12 23:30 no entra. Salió: ' . json_encode($con_z, JSON_UNESCAPED_UNICODE));

        $simple = $this->nombres_mas_vendidos('2026-12-08', '2026-12-08');

        $this->assertSame($con_z, $simple, 'La fecha simple y la fecha con Z dan lo mismo.');
    }

    /**
     * 🔴 CA21 (cuenta corriente): `movimientos_de_cuenta_corriente_detalle` con la fecha con «Z» trae sólo el movimiento del 08/12.
     * Hoy trae el del 07/12.
     *
     * @test
     */
    public function test_ca21_movimientos_de_cuenta_corriente_con_fecha_con_z_cuentan_el_dia_escrito()
    {
        $cliente = $this->cliente('Cliente U279');

        foreach ([['zz-u279 mov del 07', '2026-12-07 23:30:00'], ['zz-u279 mov del 08', '2026-12-08 10:00:00']] as $par) {

            CurrentAcount::create([
                'user_id'    => $this->dueno->id,
                'client_id'  => $cliente->id,
                'moneda_id'  => 1,
                'detalle'    => $par[0],
                'debe'       => 100,
                'haber'      => 0,
                'saldo'      => 100,
                'status'     => 'sin_pagar',
                'created_at' => Carbon::parse($par[1], config('app.timezone')),
                'updated_at' => Carbon::parse($par[1], config('app.timezone')),
            ]);
        }

        $con_z = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle($this->dueno->id, $cliente->id, 'todos', self::FECHA_CON_Z, self::FECHA_CON_Z);

        $detalles = array_column($con_z['movimientos'], 'detalle');

        $this->assertContains('zz-u279 mov del 08', $detalles, 'El movimiento del 08/12 está en el día escrito. Salió: ' . json_encode($detalles, JSON_UNESCAPED_UNICODE));
        $this->assertNotContains('zz-u279 mov del 07', $detalles, 'El del 07/12 23:30 no.');

        $simple = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle($this->dueno->id, $cliente->id, 'todos', '2026-12-08', '2026-12-08');

        $this->assertSame($detalles, array_column($simple['movimientos'], 'detalle'), 'La fecha simple y la fecha con Z dan lo mismo.');
    }
}
