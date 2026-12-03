<?php

namespace Tests\Feature\FceMipyme;

use App\Http\Controllers\Helpers\Afip\TransporteDeFacturaHelper;
use App\Models\AfipInformation;
use App\Models\AfipTipoComprobante;
use App\Models\IvaCondition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme) - CA14 y CA15: sin la extension `fce_mipyme` no cambia nada
 * (los cuatro endpoints dan 403, no se crean filas y la emision de una FCE no consulta las tablas nuevas) y con
 * la extension un empleado necesita el permiso `comprobantes.index`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Sin_extension_ni_permiso_Test extends FceMipymeTestCase
{
    /** Parte de un dueño sin la extension: cada test decide si se la da. */
    protected $con_extension_fce = false;

    /**
     * Los cuatro endpoints como [metodo, ruta]. El id 999999 no existe: sin extension o sin permiso la respuesta
     * tiene que ser 403 igual (la autorizacion va antes que la busqueda).
     *
     * @return array
     */
    protected function endpoints()
    {
        return [
            ['GET', 'api/fce-trackings'],
            ['GET', 'api/fce-trackings/summary'],
            ['GET', 'api/fce-trackings/999999'],
            ['PUT', 'api/fce-trackings/999999'],
        ];
    }

    /**
     * CA14: sin la extension los cuatro endpoints dan 403 (con el nombre de la extension en el mensaje) y, aun con
     * FCE emitidas, las tablas nuevas no reciben ninguna fila.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_endpoints_403_y_sin_filas()
    {
        $this->quitar_extension_fce();

        $this->escenario_base();

        foreach ($this->endpoints() as $endpoint) {

            $respuesta = $this->json($endpoint[0], $endpoint[1], ['action' => 'accept']);

            $this->assertSame(403, $respuesta->getStatusCode(), $endpoint[0].' '.$endpoint[1].' sin la extension tiene que dar 403.');
            $this->assertStringContainsString('fce_mipyme', (string) $respuesta->json('message'), $endpoint[0].' '.$endpoint[1].': el mensaje nombra la extension.');
        }

        $this->assertTrue(Schema::hasTable('fce_trackings'), 'Las tablas del seguimiento existen (migradas).');
        $this->assertTrue(Schema::hasTable('fce_tracking_events'));
        $this->assertSame(0, DB::table('fce_trackings')->count(), 'Sin la extension el GET no crea filas.');
        $this->assertSame(0, DB::table('fce_tracking_events')->count());
    }

    /**
     * CA14: emitir una FCE y vender (sin la extension) no consulta ni escribe las tablas del seguimiento: ninguna
     * SQL de `POST api/sale` ni de `POST api/afip-ticket` menciona `fce_tracking`. El test exige que las tablas
     * existan: si no, "ninguna SQL las menciona" seria cierto sin medir nada.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_emision_fce_no_consulta_tablas_nuevas()
    {
        $this->quitar_extension_fce();

        $this->assertTrue(Schema::hasTable('fce_trackings'), 'Precondicion: la tabla existe, asi que el test mide algo.');

        $transporte = new TransporteFceMipymeSimulado();
        $this->app->instance(TransporteDeFacturaHelper::class, $transporte);

        $emisor = AfipInformation::create([
            'user_id' => $this->usuario()->id, 'cuit' => '20111111112', 'punto_venta' => 9, 'razon_social' => 'Emisor FCE',
            'iva_condition_id' => IvaCondition::where('name', 'Responsable inscripto')->firstOrFail()->id,
            'cbu' => '0170099220000067797370',
        ]);

        $consultas = [];

        DB::listen(function ($query) use (&$consultas) {
            $consultas[] = $query->sql;
        });

        $venta = $this->venta_fce(121000);

        $respuesta = $this->postJson('api/afip-ticket', [
            'sale_id' => $venta->id, 'ventas_afip_information_id' => $emisor->id,
            'afip_tipo_comprobante_id' => AfipTipoComprobante::where('codigo', 201)->firstOrFail()->id,
            'afip_fecha_emision' => date('Y-m-d'),
        ]);

        $this->assertSame(201, $respuesta->status(), (string) $respuesta->getContent());
        $this->assertSame(1, $transporte->emisiones, 'La FCE se emitio por el transporte simulado.');
        $this->assertGreaterThan(20, count($consultas), 'El listener midio de verdad (hubo consultas).');

        foreach ($consultas as $sql) {
            $this->assertStringNotContainsString('fce_tracking', $sql, 'La venta y la emision de una FCE no tocan el seguimiento.');
        }

        $this->assertSame(0, DB::table('fce_trackings')->count());
    }

    /**
     * CA15: un empleado sin `comprobantes.index` recibe 403 con el mensaje del plan en los cuatro endpoints; con el
     * permiso lee (200) y registra acciones, y el evento guarda quien lo hizo.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_empleado_sin_permiso_403_con_permiso_200()
    {
        $this->dar_extension_fce();

        $esc = $this->escenario_base();

        $id = $this->seguimiento_id($esc['f2']);

        $sin_permiso = $this->crear_empleado([]);

        $this->actuar_como($sin_permiso);

        foreach ($this->endpoints() as $endpoint) {

            $respuesta = $this->json($endpoint[0], $endpoint[1], ['action' => 'accept']);

            $this->assertSame(403, $respuesta->getStatusCode(), $endpoint[0].' '.$endpoint[1].' sin permiso tiene que dar 403.');
            $this->assertSame(self::MSJ_SIN_PERMISO, $respuesta->json('message'), $endpoint[0].' '.$endpoint[1].': mensaje del 403.');
        }

        $this->assertSame(
            0,
            DB::table('fce_tracking_events')->where('fce_tracking_id', $id)->count(),
            'El empleado sin permiso no pudo cambiar nada.'
        );

        $this->volver_al_duenio();

        $con_permiso = $this->crear_empleado(['comprobantes.index']);

        $this->actuar_como($con_permiso);

        $this->getJson('api/fce-trackings')->assertStatus(200);
        $this->getJson('api/fce-trackings/summary')->assertStatus(200);
        $this->getJson('api/fce-trackings/'.$id)->assertStatus(200);

        $aceptar = $this->accionar($id, 'accept', ['date' => '2026-12-01']);

        $aceptar->assertStatus(200);

        $evento = DB::table('fce_tracking_events')->where('fce_tracking_id', $id)->first();

        $this->assertNotNull($evento);
        $this->assertSame($con_permiso->id, (int) $evento->employee_id, 'El evento guarda al empleado que lo registro.');
        $this->assertSame($this->usuario()->id, (int) $evento->user_id, 'Y pertenece al dueño.');
    }
}
