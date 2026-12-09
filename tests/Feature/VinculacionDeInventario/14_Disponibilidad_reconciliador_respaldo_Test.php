<?php

namespace Tests\Feature\VinculacionDeInventario;

use App\Models\Article;
use Illuminate\Support\Facades\Artisan;

/**
 * Ticket #222 (misión soporte-t222-m61), ronda 2: el reconciliador horario (`check_inventory_linkages`)
 * sigue reparando la disponibilidad de las copias, pero cada corrida que cambia al menos una copia deja un
 * respaldo reversible con el mismo formato que `vinculacion:disponibilidad-de-copias --aplicar`.
 *
 * Todos los respaldos van a una carpeta temporal (config `inventory_linkage.availability_backup_dir`) que
 * se borra en tearDown: no queda nada en storage del repo.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 *
 * @group vinculacion-disponibilidad
 */
class Disponibilidad_reconciliador_respaldo_Test extends DisponibilidadDeCopiasTestCase
{
    /** @var string Carpeta temporal base de los respaldos del reconciliador. */
    protected $base_respaldos;

    /**
     * Arma Fénix → Galván y apunta los respaldos del reconciliador a una carpeta temporal.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->escenario();
        $this->armar_sucursales();

        $this->base_respaldos = sys_get_temp_dir() . '/disp_reconciliador_' . uniqid();
        config(['inventory_linkage.availability_backup_dir' => $this->base_respaldos]);
    }

    /**
     * Borra la carpeta temporal de respaldos (y un posible archivo que la tapaba).
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->borrar_recursivo($this->base_respaldos);

        parent::tearDown();
    }

    /**
     * Borra un archivo o carpeta con todo su contenido.
     *
     * @param  string $ruta
     * @return void
     */
    protected function borrar_recursivo($ruta)
    {
        if (is_dir($ruta)) {
            foreach (glob($ruta . '/*') as $hijo) {
                $this->borrar_recursivo($hijo);
            }
            @rmdir($ruta);
        } elseif (file_exists($ruta)) {
            @unlink($ruta);
        }
    }

    /**
     * Corre el reconciliador del proveedor Fénix y devuelve [código, salida].
     *
     * @return array
     */
    protected function correr_reconciliador()
    {
        $codigo = Artisan::call('check_inventory_linkages', ['proveedor_user_id' => $this->fenix->id]);

        return [$codigo, Artisan::output()];
    }

    /**
     * Los respaldo.json que dejó el reconciliador.
     *
     * @return array
     */
    protected function respaldos_del_reconciliador()
    {
        return glob($this->base_respaldos . '/*/respaldo.json') ?: [];
    }

    /**
     * La corrida que cambia una copia deja el respaldo con ESA copia (formato del comando), en una
     * carpeta <fecha>-proveedor<id>, y la salida dice la ruta.
     *
     * @test
     */
    public function test_el_reconciliador_deja_respaldo_de_las_copias_cambiadas()
    {
        list($origen, $copia) = $this->crear_origen_repuesto_con_copia_afectada();
        // Otra copia (de otro origen) con stock propio: no es candidata, no tiene que entrar al respaldo.
        $otro_origen = $this->fijar_stock_de_origen($this->crear_fuente(), 10);
        $propia = $this->copia_manual($otro_origen, null, 5);

        list($codigo, $salida) = $this->correr_reconciliador();

        $this->assertEquals(0, $codigo, $salida);
        $this->assertNull($this->stock_de($copia->id), 'La copia afectada se repara.');

        $respaldos = $this->respaldos_del_reconciliador();
        $this->assertCount(1, $respaldos, 'Una corrida, un respaldo.');
        $this->assertStringContainsString('-proveedor' . $this->fenix->id, dirname($respaldos[0]));
        $this->assertStringContainsString($respaldos[0], $salida, 'La salida dice la ruta del respaldo.');

        $respaldo = json_decode(file_get_contents($respaldos[0]), true);
        $this->assertEquals(1, $respaldo['version']);
        $this->assertCount(1, $respaldo['filas'], 'Sólo la copia que cambió, no la que tiene stock propio.');
        $fila = $respaldo['filas'][0];
        $this->assertEquals($copia->id, $fila['copia_id']);
        $this->assertEquals($origen->id, $fila['origen_id']);
        $this->assertEquals($this->galvan->id, $fila['cliente_user_id']);
        $this->assertArrayHasKey('vinculacion_id', $fila);
        $this->assertEquals(0.0, (float) $fila['stock_antes']);
        $this->assertNull($fila['stock_despues']);
        $this->assertEquals(5.0, $this->stock_de($propia->id), 'La copia con stock propio no se toca.');
    }

    /**
     * El respaldo del reconciliador se revierte con el comando y la copia vuelve a su valor previo.
     *
     * @test
     */
    public function test_el_respaldo_del_reconciliador_se_revierte_con_el_comando()
    {
        list($origen, $copia) = $this->crear_origen_repuesto_con_copia_afectada();

        $this->correr_reconciliador();
        $respaldos = $this->respaldos_del_reconciliador();
        $this->assertCount(1, $respaldos);
        $this->assertNull($this->stock_de($copia->id));

        list($codigo, $salida) = $this->correr_disponibilidad(['--revertir' => dirname($respaldos[0]), '--aplicar' => true]);

        $this->assertEquals(0, $codigo, $salida);
        $this->assertStringContainsString('Revertidas 1 copias', $salida);
        $this->assertEquals(0.0, $this->stock_de($copia->id), 'La copia vuelve a su valor previo (0).');
    }

    /**
     * Una corrida que no cambia nada no crea archivo ni carpeta.
     *
     * @test
     */
    public function test_corrida_sin_cambios_no_crea_respaldo()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $this->copia_afectada($origen);
        // El origen sigue en 0 y la copia en 0: ya está como corresponde.

        list($codigo, $salida) = $this->correr_reconciliador();

        $this->assertEquals(0, $codigo, $salida);
        $this->assertCount(0, $this->respaldos_del_reconciliador());
        $this->assertFileDoesNotExist($this->base_respaldos, 'No se creó ni la carpeta base.');
    }

    /**
     * Si no se puede escribir el respaldo la corrida no repara ese vínculo, lo dice con un mensaje claro
     * (salida y Log) y no lanza una excepción.
     *
     * @test
     */
    public function test_si_falla_el_respaldo_no_repara_y_avisa()
    {
        list($origen, $copia) = $this->crear_origen_repuesto_con_copia_afectada();

        // La "carpeta base" es un archivo común: no se puede crear nada adentro.
        file_put_contents($this->base_respaldos, 'x');

        \Illuminate\Support\Facades\Log::spy();

        list($codigo, $salida) = $this->correr_reconciliador();

        $this->assertEquals(0, $codigo, 'El resto del reconciliador sigue: ' . $salida);
        $this->assertEquals(0.0, $this->stock_de($copia->id), 'Sin respaldo no se repara.');
        $this->assertStringContainsString('No se pudo escribir el respaldo', $salida);
        $this->assertStringContainsString('no se escribe sin respaldo', $salida);
        $this->assertStringContainsString('permisos de escritura', $salida);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(function ($mensaje) {
            return strpos($mensaje, 'No se pudo escribir el respaldo') !== false;
        })->atLeast()->once();
    }

    /**
     * Origen repuesto sin propagar + copia afectada (estado de producción).
     *
     * @return array [origen, copia]
     */
    protected function crear_origen_repuesto_con_copia_afectada()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);
        $this->fijar_stock_de_origen($origen, 10);

        return [Article::find($origen->id), Article::find($copia->id)];
    }
}
