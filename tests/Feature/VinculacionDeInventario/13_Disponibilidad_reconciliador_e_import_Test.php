<?php

namespace Tests\Feature\VinculacionDeInventario;

use App\Http\Controllers\Helpers\import\article\motor\StockEnLote;
use App\Models\Article;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Ticket #222 (misión soporte-t222-m61): CA8 (el reconciliador horario recupera las copias que ya
 * quedaron afectadas) y CA9 (el import de Excel por lote también propaga la disponibilidad).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 *
 * @group vinculacion-disponibilidad
 */
class Disponibilidad_reconciliador_e_import_Test extends DisponibilidadDeCopiasTestCase
{
    /**
     * Arma Fénix → Galván con sus sucursales.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->escenario();
        $this->armar_sucursales();
    }

    /**
     * CA8a — `check_inventory_linkages {proveedor_user_id}` reconcilia también la disponibilidad: con el
     * origen en 10 (repuesto sin propagar) y la copia en 0 (estado de producción) la deja en NULL y lo
     * informa.
     *
     * @test
     */
    public function test_reconciliador_recupera_copias_ya_afectadas()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);
        $this->fijar_stock_de_origen($origen, 10);

        $codigo = Artisan::call('check_inventory_linkages', ['proveedor_user_id' => $this->fenix->id]);
        $salida = Artisan::output();

        $this->assertEquals(0, $codigo, 'El reconciliador termina bien: ' . $salida);
        $this->assertNull($this->stock_de($copia->id), 'La copia afectada queda disponible.');
        $this->assertStringContainsString('Disponibilidad: 1 copias a disponible, 0 a agotado', $salida);
        $this->assertEquals(0, $this->movimientos_de($copia->id), 'Sin movimientos en la copia.');
    }

    /**
     * CA8b — sin argumento el comando sigue usando el proveedor 2 (el crontab de producción no cambia):
     * el argumento `proveedor_user_id` existe, es opcional y su valor por defecto es 2.
     *
     * @test
     */
    public function test_sin_argumento_sigue_con_el_proveedor_2()
    {
        $comando = Artisan::all()['check_inventory_linkages'];

        $this->assertTrue(
            $comando->getDefinition()->hasArgument('proveedor_user_id'),
            'check_inventory_linkages tiene que aceptar el argumento opcional proveedor_user_id.'
        );

        $argumento = $comando->getDefinition()->getArgument('proveedor_user_id');

        $this->assertFalse($argumento->isRequired(), 'El argumento es opcional (compatible con el crontab).');
        $this->assertEquals(2, $argumento->getDefault(), 'Por defecto sigue siendo el proveedor 2.');
    }

    /**
     * CA9 — el import de Excel por lote (`StockEnLote::volcar`) repone el origen global (sin depósitos) y
     * la copia pasa a disponible.
     *
     * @test
     */
    public function test_import_por_lote_propaga()
    {
        $origen = $this->crear_fuente();
        DB::table('articles')->where('id', $origen->id)->update(['stock' => 0]);
        $copia = $this->crear_copia($origen);
        DB::table('articles')->where('id', $copia->id)->update(['stock' => 0]);

        $lote = new StockEnLote(User::find($this->fenix->id), $this->fenix->id);
        $lote->agregar_global(Article::find($origen->id), 10, 10);
        $lote->volcar();

        $this->assertEquals(10.0, $this->stock_de($origen->id), 'El import repuso el origen a 10.');
        $this->assertNull($this->stock_de($copia->id), 'La copia pasa a disponible (NULL) con la reposición del import.');
        $this->assertEquals(0, $this->movimientos_de($copia->id), 'La copia no recibe movimientos.');
    }
}
