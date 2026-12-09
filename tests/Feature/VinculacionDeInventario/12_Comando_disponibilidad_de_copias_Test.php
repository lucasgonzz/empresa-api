<?php

namespace Tests\Feature\VinculacionDeInventario;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * Ticket #222 (misión soporte-t222-m61): CA11 y CA12, el comando repetible
 * `vinculacion:disponibilidad-de-copias` que detecta y repara las copias que ya quedaron afectadas
 * (como 236495 de Galván).
 *
 * CA11: simulación por defecto (no escribe ni crea carpetas), `--aplicar` con respaldo y reversión,
 * alcance por vinculación y por artículo (id del origen), idempotencia.
 * CA12: entradas inválidas o conflictos recuperables -> código de salida 1, el texto exacto del plan, sin
 * trazas ni "Server Error" y sin escribir nada.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 *
 * @group vinculacion-disponibilidad
 */
class Comando_disponibilidad_de_copias_Test extends DisponibilidadDeCopiasTestCase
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
     * Un origen de Fénix ya repuesto (10) por un escritor que no propagó, con su copia afectada (en 0):
     * el estado en que está producción.
     *
     * @return array [\App\Models\Article $origen, \App\Models\Article $copia]
     */
    protected function origen_repuesto_con_copia_afectada()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);
        $this->fijar_stock_de_origen($origen, 10);

        return [Article::find($origen->id), Article::find($copia->id)];
    }

    /**
     * Las carpetas de respaldo que ya existen en la ubicación por defecto del comando.
     *
     * @return array
     */
    protected function respaldos_por_defecto()
    {
        $glob = glob(storage_path('app/respaldos/disponibilidad-copias') . '/*');

        return $glob ? $glob : [];
    }

    /**
     * CA11a — sin `--aplicar` el comando simula: imprime el aviso, el resumen de la vinculación con las
     * exclusiones por motivo, no cambia ninguna copia y no crea carpeta de respaldo.
     *
     * @test
     */
    public function test_simulacion()
    {
        list($origen, $copia) = $this->origen_repuesto_con_copia_afectada();

        // Otra copia con stock propio (no se repara y se informa como excluida).
        $origen_propio = $this->origen_en_cero_con_deposito();
        $copia_propia = $this->copia_manual($origen_propio, null, 7);
        $this->fijar_stock_de_origen($origen_propio, 10);

        $respaldos_antes = $this->respaldos_por_defecto();

        list($codigo, $salida) = $this->correr_disponibilidad();

        $this->assertEquals(0, $codigo, 'La simulación termina bien: ' . $salida);
        $this->assertStringContainsString('SIMULACIÓN: no se escribe nada. Para reparar, repetí con --aplicar.', $salida);
        $this->assertRegExp(
            '/Vinculación ' . $this->vinculacion->id . ' \(.+ → .+\): 1 copias pasan a disponible, 0 pasan a agotado, 1 excluidas\./u',
            $salida
        );
        $this->assertStringContainsString('Excluidas por stock propio: 1 (ej.: ' . $copia_propia->id . ')', $salida);

        $this->assertEquals(0.0, $this->stock_de($copia->id), 'La simulación no cambia la copia.');
        $this->assertEquals(7.0, $this->stock_de($copia_propia->id), 'La copia con stock propio no se toca.');
        $this->assertEquals($respaldos_antes, $this->respaldos_por_defecto(), 'La simulación no crea carpeta de respaldo.');
    }

    /**
     * CA11b — `--aplicar` repara la copia, escribe el respaldo con la fila, imprime el resumen y cómo
     * deshacer; repetirlo es idempotente.
     *
     * @test
     */
    public function test_aplicar_con_respaldo_e_idempotente()
    {
        list($origen, $copia) = $this->origen_repuesto_con_copia_afectada();
        $salida_dir = $this->carpeta_de_respaldo();

        list($codigo, $salida) = $this->correr_disponibilidad(['--aplicar' => true, '--salida' => $salida_dir]);

        $this->assertEquals(0, $codigo, 'Aplicar termina bien: ' . $salida);
        $this->assertNull($this->stock_de($copia->id), 'La copia pasa a disponible (NULL).');
        $this->assertStringContainsString('Reparadas 1 copias', $salida);
        $this->assertStringContainsString('Para deshacer: php artisan vinculacion:disponibilidad-de-copias --revertir=', $salida);

        $this->assertFileExists($salida_dir . '/respaldo.json', 'Se escribió el respaldo.');
        $respaldo = json_decode(file_get_contents($salida_dir . '/respaldo.json'), true);
        $this->assertEquals(1, $respaldo['version']);
        $this->assertCount(1, $respaldo['filas']);
        $this->assertEquals($copia->id, $respaldo['filas'][0]['copia_id']);
        $this->assertEquals($origen->id, $respaldo['filas'][0]['origen_id']);
        $this->assertEquals(0.0, (float) $respaldo['filas'][0]['stock_antes'], 'El respaldo guarda el stock de antes (0).');
        $this->assertNull($respaldo['filas'][0]['stock_despues'], 'El respaldo guarda el stock de después (NULL).');

        // Idempotente: la segunda corrida no tiene nada que reparar.
        list($codigo2, $salida2) = $this->correr_disponibilidad(['--aplicar' => true, '--salida' => $this->carpeta_de_respaldo()]);

        $this->assertEquals(0, $codigo2);
        $this->assertStringContainsString('Reparadas 0 copias', $salida2);
        $this->assertNull($this->stock_de($copia->id), 'La copia sigue disponible.');
    }

    /**
     * CA11c — `--vinculacion` y `--articulo` (id del origen) limitan el alcance: lo que queda fuera no se
     * toca.
     *
     * @test
     */
    public function test_alcance_por_vinculacion_y_articulo()
    {
        list($origen, $copia) = $this->origen_repuesto_con_copia_afectada();

        // Segundo origen del mismo cliente (misma vinculación).
        $origen_dos = $this->origen_en_cero_con_deposito();
        $copia_dos = $this->copia_afectada($origen_dos);
        $this->fijar_stock_de_origen($origen_dos, 10);

        // Segundo cliente (otra vinculación) con una copia del primer origen.
        list($cuenta_dos, $vinculacion_dos) = $this->segundo_cliente();
        $copia_del_otro_cliente = $this->copia_manual($origen, $cuenta_dos, 0);

        // Por vinculación: sólo las copias del primer cliente.
        list($codigo, $salida) = $this->correr_disponibilidad([
            '--aplicar'     => true,
            '--vinculacion' => $this->vinculacion->id,
            '--salida'      => $this->carpeta_de_respaldo(),
        ]);

        $this->assertEquals(0, $codigo, $salida);
        $this->assertNull($this->stock_de($copia->id), 'Por vinculación: repara la copia del cliente.');
        $this->assertNull($this->stock_de($copia_dos->id), 'Por vinculación: repara las dos copias del cliente.');
        $this->assertEquals(0.0, $this->stock_de($copia_del_otro_cliente->id), 'Por vinculación: no toca al otro cliente.');

        // Se vuelve al estado afectado y se prueba el alcance por artículo (origen).
        DB::table('articles')->whereIn('id', [$copia->id, $copia_dos->id])->update(['stock' => 0]);

        list($codigo2, $salida2) = $this->correr_disponibilidad([
            '--aplicar'  => true,
            '--articulo' => $origen->id,
            '--salida'   => $this->carpeta_de_respaldo(),
        ]);

        $this->assertEquals(0, $codigo2, $salida2);
        $this->assertNull($this->stock_de($copia->id), 'Por artículo: repara la copia de ese origen.');
        $this->assertNull($this->stock_de($copia_del_otro_cliente->id), 'Por artículo: repara también la del otro cliente (mismo origen).');
        $this->assertEquals(0.0, $this->stock_de($copia_dos->id), 'Por artículo: no toca las copias de otro origen.');
    }

    /**
     * CA11d — `--revertir` deja la copia como estaba; sin `--aplicar` no escribe; si la copia recibió un
     * movimiento propio después de la reparación no se revierte y se avisa.
     *
     * @test
     */
    public function test_revertir()
    {
        list($origen, $copia) = $this->origen_repuesto_con_copia_afectada();
        $salida_dir = $this->carpeta_de_respaldo();

        $this->correr_disponibilidad(['--aplicar' => true, '--salida' => $salida_dir]);
        $this->assertNull($this->stock_de($copia->id), 'Precondición: la copia quedó reparada.');
        $ruta = $salida_dir . '/respaldo.json';

        // Sin --aplicar: simula y no escribe.
        list($codigo_sim, $salida_sim) = $this->correr_disponibilidad(['--revertir' => $ruta]);
        $this->assertEquals(0, $codigo_sim, $salida_sim);
        $this->assertNull($this->stock_de($copia->id), 'Revertir sin --aplicar no escribe.');

        // Con --aplicar: la copia vuelve a 0.
        list($codigo, $salida) = $this->correr_disponibilidad(['--revertir' => $ruta, '--aplicar' => true]);
        $this->assertEquals(0, $codigo, $salida);
        $this->assertEquals(0.0, $this->stock_de($copia->id), 'La copia vuelve a su estado anterior.');

        // Se vuelve a reparar y la copia recibe un movimiento propio: ya no se revierte.
        $this->correr_disponibilidad(['--aplicar' => true, '--salida' => $this->carpeta_de_respaldo()]);
        $this->assertNull($this->stock_de($copia->id));
        $this->movimiento_propio($copia->id, 1);

        list($codigo_mov, $salida_mov) = $this->correr_disponibilidad(['--revertir' => $ruta, '--aplicar' => true]);

        $this->assertEquals(0, $codigo_mov, $salida_mov);
        $this->assertNull($this->stock_de($copia->id), 'La copia con movimiento propio no se revierte.');
        $this->assertStringContainsString('Copia ' . $copia->id . ': cambió después de la reparación', $salida_mov);
    }

    /**
     * Casos de CA12: la clave identifica el caso (los ids reales se arman en el test).
     *
     * @return array
     */
    public function entradas_invalidas()
    {
        return [
            'vinculacion no numerica'                => ['vinculacion_abc'],
            'vinculacion inexistente'                => ['vinculacion_inexistente'],
            'articulo inexistente'                   => ['articulo_inexistente'],
            'articulo que es una copia'              => ['articulo_copia'],
            'articulo de otro dueño'                 => ['articulo_de_otro_dueno'],
            'articulo del proveedor sin copias'      => ['articulo_sin_copias'],
            'respaldo inexistente'                   => ['respaldo_inexistente'],
            'respaldo con json roto'                 => ['respaldo_roto'],
        ];
    }

    /**
     * CA12 — cada entrada inválida termina con código 1, el texto exacto del plan, sin traza ni
     * "Server Error", y sin escribir nada (se pasa `--aplicar` a propósito para probarlo).
     *
     * @dataProvider entradas_invalidas
     * @test
     *
     * @param string $caso
     */
    public function test_entradas_invalidas_con_mensaje_claro($caso)
    {
        list($origen, $copia) = $this->origen_repuesto_con_copia_afectada();
        $parametros = ['--aplicar' => true];
        $esperado = '';

        if ($caso === 'vinculacion_abc') {
            $parametros['--vinculacion'] = 'abc';
            $esperado = '--vinculacion tiene que ser un número (recibí «abc»).';
        } elseif ($caso === 'vinculacion_inexistente') {
            $parametros['--vinculacion'] = 999999;
            $esperado = 'No existe la vinculación 999999.';
        } elseif ($caso === 'articulo_inexistente') {
            $parametros['--articulo'] = 999999;
            $esperado = 'No existe el artículo 999999 (o está en la papelera).';
        } elseif ($caso === 'articulo_copia') {
            $parametros['--articulo'] = $copia->id;
            $esperado = 'El artículo ' . $copia->id . ' es una copia vinculada (su origen es ' . $origen->id . '): pasá el id del artículo del proveedor.';
        } elseif ($caso === 'articulo_de_otro_dueno') {
            $ajeno = $this->crear_articulo($this->galvan, ['name' => 'zz Articulo de otro dueño']);
            $parametros['--vinculacion'] = $this->vinculacion->id;
            $parametros['--articulo'] = $ajeno->id;
            $esperado = 'El artículo ' . $ajeno->id . ' no pertenece al proveedor de la vinculación ' . $this->vinculacion->id . '.';
        } elseif ($caso === 'articulo_sin_copias') {
            $sin_copias = $this->crear_fuente();
            $parametros['--articulo'] = $sin_copias->id;
            $esperado = 'El artículo ' . $sin_copias->id . ' no tiene copias vinculadas.';
        } elseif ($caso === 'respaldo_inexistente') {
            $parametros = ['--revertir' => '/no/existe.json', '--aplicar' => true];
            $esperado = 'No encuentro el respaldo /no/existe.json. Los respaldos están en storage/app/respaldos/disponibilidad-copias/.';
        } else {
            $ruta = sys_get_temp_dir() . '/disp_roto_' . uniqid() . '.json';
            file_put_contents($ruta, '{no json');
            $parametros = ['--revertir' => $ruta, '--aplicar' => true];
            $esperado = 'El respaldo ' . $ruta . ' no tiene el formato esperado: ';
        }

        list($codigo, $salida) = $this->correr_disponibilidad($parametros);

        $this->assertEquals(1, $codigo, 'Entrada inválida: código de salida 1. Salida: ' . $salida);
        $this->assertStringContainsString($esperado, $salida);
        $this->assertStringNotContainsString('Server Error', $salida);
        $this->assertStringNotContainsString('Stack trace', $salida);
        $this->assertStringNotContainsString('Exception', $salida);

        $this->assertEquals(0.0, $this->stock_de($copia->id), 'Ninguna entrada inválida escribe: la copia sigue en 0.');
    }
}
