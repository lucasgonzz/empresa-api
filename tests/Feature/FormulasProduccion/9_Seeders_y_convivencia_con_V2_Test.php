<?php

namespace Tests\Feature\FormulasProduccion;

use App\Models\ExtencionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Formulas y produccion (a2a) - convivencia con Produccion V2 y seeders.
 *
 * Cubre CA17 (V2 no lista ni borra las ordenes nuevas, ni les mueve stock) y CA19 (seeders
 * general + standalone idempotentes: extension, padron y magnitudes de las unidades de medida).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Seeders_y_convivencia_con_V2_Test extends FormulasProduccionTestCase
{
    /** Este dueño parte sin la extension: el test de seeders la arma a mano. */
    protected $con_formulas = true;

    /**
     * Corre un seeder por Artisan, como en produccion (`php artisan db:seed --class=...`).
     *
     * @param string $clase
     * @return void
     */
    protected function sembrar($clase)
    {
        Artisan::call('db:seed', ['--class' => $clase]);
    }

    /**
     * CA17: con V2 y la extension, `GET production-batch` lista el lote V2 y no la orden;
     * `DELETE production-batch/{orden}` y un movimiento V2 sobre la orden devuelven 422 y el stock
     * no cambia.
     *
     * @group formulas
     * @test
     */
    public function test_v2_no_lista_ni_borra_ordenes()
    {
        $e = $this->escenario_base();

        $v2 = $this->armar_v2();

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $orden_id = $this->confirmar_orden($recipe_id, 12, ['production_date' => '2026-12-01']);

        /* El listado de V2 trae su lote y no la orden. */
        $respuesta = $this->getJson('api/production-batch');

        $respuesta->assertStatus(200);

        $ids = [];

        foreach ($respuesta->json('models') as $modelo) {
            $ids[] = (int) $modelo['id'];
        }

        $this->assertContains((int) $v2['lote']->id, $ids, 'El lote V2 sigue en el listado.');
        $this->assertNotContains($orden_id, $ids, 'La orden de produccion no aparece en V2.');

        $stock_leche = $this->stock($e['leche']);
        $stock_producto = $this->stock($e['producto']);
        $movimientos = DB::table('stock_movements')->count();

        $mensaje = 'Esta orden se anula desde Fórmulas y producción.';

        /* Borrar la orden desde V2. */
        $borrado = $this->deleteJson('api/production-batch/'.$orden_id);

        $borrado->assertStatus(422);
        $this->assertSame($mensaje, $borrado->json('message'));

        /* Un movimiento V2 sobre la orden. */
        $payload = $this->payload_movimiento_v2($v2, 5);
        $payload['production_batch_id'] = $orden_id;

        $movimiento = $this->postJson('api/production-batch-movement', $payload);

        $movimiento->assertStatus(422);
        $this->assertSame($mensaje, $movimiento->json('message'));

        $this->assertEquals($stock_leche, $this->stock($e['leche']), 'El stock de la leche no cambia.');
        $this->assertEquals($stock_producto, $this->stock($e['producto']));
        $this->assertEquals($movimientos, DB::table('stock_movements')->count(), 'Ni un movimiento.');
        $this->assertNotNull($this->orden($orden_id), 'La orden sigue existiendo.');
    }

    /**
     * CA19: seeders general y standalone, idempotentes.
     *
     * @group formulas
     * @test
     */
    public function test_seeders_idempotentes()
    {
        /* General: el catalogo de extensiones, el padron de descripciones y las unidades. */
        $this->assertStringContainsString(
            "'formulas_produccion'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug formulas_produccion.'
        );

        $padron = ExtencionEmpresaDescriptionSeeder::padron();

        // Union de siete misiones: el padron suma formulas_produccion, contabilidad, remitos_entregas, fce_mipyme, aviso_precio_compras y bienes_de_uso y centros_de_costo e importaciones y multiempresa (108) y nota_credito_proveedor_a_compra (109).
        $this->assertCount(109, $padron, 'El padron suma formulas_produccion, contabilidad, remitos_entregas, fce_mipyme, aviso_precio_compras y bienes_de_uso y centros_de_costo e importaciones y multiempresa a las 98 anteriores y nota_credito_proveedor_a_compra (108 a 109).');

        $slugs = [];

        foreach ($padron as $fila) {
            $slugs[] = $fila['slug'];
        }

        $this->assertContains('formulas_produccion', $slugs);

        $this->assertStringContainsString(
            'magnitude',
            file_get_contents(base_path('database/seeders/UnidadMedidaSeeder.php')),
            'UnidadMedidaSeeder tiene que sembrar la magnitud de sus unidades.'
        );

        /* Precondicion "base vieja", armada dentro de la transaccion del test. */
        $this->usuario()->extencions()->detach();

        ExtencionEmpresa::where('slug', 'formulas_produccion')->delete();

        $this->assertEquals(0, ExtencionEmpresa::where('slug', 'formulas_produccion')->count(), 'Precondicion: la base no tiene la extension.');

        /* Standalone de la extension: dos corridas, una fila, con name, modulo y description. */
        $this->sembrar('ExtencionFormulasProduccionSeeder');
        $this->sembrar('ExtencionFormulasProduccionSeeder');

        $extensiones = ExtencionEmpresa::where('slug', 'formulas_produccion')->get();

        $this->assertCount(1, $extensiones, 'Dos corridas dejan UNA extension.');
        $this->assertNotEmpty($extensiones[0]->name);
        $this->assertEquals('Produccion y depositos', $extensiones[0]->modulo);
        $this->assertNotEmpty($extensiones[0]->description, 'La extension lleva descripcion.');

        /*
         * Standalone de las magnitudes: partimos de unidades sin magnitud (como una base de
         * produccion anterior a la mision), con una "Kg" creada por el dueño.
         */
        $nombres = ['Kilo', 'Litro', 'Gramo', 'Kg', 'Rollo'];

        foreach ($nombres as $nombre) {
            $this->unidad($nombre, null, null);
        }

        $filas_antes = DB::table('unidad_medidas')->count();

        $this->sembrar('UnidadMedidaMagnitudesSeeder');
        $this->sembrar('UnidadMedidaMagnitudesSeeder');

        $this->assertEquals($filas_antes, DB::table('unidad_medidas')->count(), 'El seeder no crea ni borra filas.');

        $esperadas = [
            'Kilo'  => ['mass', 1000],
            'Litro' => ['volume', 1000],
            'Gramo' => ['mass', 1],
            'Kg'    => ['mass', 1000],
        ];

        foreach ($esperadas as $nombre => $esperado) {

            $fila = DB::table('unidad_medidas')->where('name', $nombre)->orderBy('id')->first();

            $this->assertNotNull($fila, 'Existe la unidad '.$nombre);
            $this->assertSame($esperado[0], $fila->magnitude, 'Magnitud de '.$nombre);
            $this->assertEquals($esperado[1], (float) $fila->base_factor, 'Factor de '.$nombre);
        }

        $rollo = DB::table('unidad_medidas')->where('name', 'Rollo')->orderBy('id')->first();

        $this->assertNull($rollo->magnitude, 'Rollo queda sin magnitud.');
        $this->assertNull($rollo->base_factor);
    }
}
