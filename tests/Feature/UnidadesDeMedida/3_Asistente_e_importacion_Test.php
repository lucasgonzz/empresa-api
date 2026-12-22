<?php

namespace Tests\Feature\UnidadesDeMedida;

use App\Http\Controllers\Helpers\CatalogoDeDatosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\UnidadDeMedidaIaHelper;
use App\Http\Controllers\Helpers\import\article\ProcessRow;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión unidades-medida-familias (CA9 y CA10): el asistente y la importación reconocen las unidades
 * nuevas y sólo ven las del sistema más las propias del dueño.
 */
class Asistente_e_importacion_Test extends EmpresaTestCase
{
    /** @var User */
    protected $owner;

    /** @var User */
    protected $otro;

    /** @var array<string, int> */
    protected $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->otro = User::create([
            'name'     => 'Otro comercio unidades IA',
            'email'    => 'unidades-ia-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        DB::table('unidad_medidas')->delete();

        $sistema = [
            'Unidad', 'Gramo', 'Kilo', 'Litro', 'Centimetro', 'Metro', 'Rollo', 'Par',
            'Miligramo', 'Tonelada', 'Mililitro', 'Milimetro', 'Kilometro', 'Docena',
        ];

        foreach ($sistema as $indice => $nombre) {
            DB::table('unidad_medidas')->insert(['id' => $indice + 1, 'name' => $nombre]);
            $this->ids[$nombre] = $indice + 1;
        }

        $this->ids['Bolsa mia'] = (int) DB::table('unidad_medidas')->insertGetId(['name' => 'Bolsa mia', 'user_id' => $this->owner->id]);
        $this->ids['Cajon ajeno'] = (int) DB::table('unidad_medidas')->insertGetId(['name' => 'Cajon ajeno', 'user_id' => $this->otro->id]);
    }

    /** @test CA9 */
    public function el_resolvedor_reconoce_las_unidades_nuevas()
    {
        $casos = [
            'toneladas' => 'Tonelada',
            'tn'        => 'Tonelada',
            'mg'        => 'Miligramo',
            'ml'        => 'Mililitro',
            'mm'        => 'Milimetro',
            'kms'       => 'Kilometro',
            'docenas'   => 'Docena',
            'doc'       => 'Docena',
            'kilos'     => 'Kilo',
        ];

        foreach ($casos as $dicho => $esperada) {
            $unidad = UnidadDeMedidaIaHelper::resolver($dicho, $this->owner->id);

            $this->assertFalse(is_array($unidad), '"' . $dicho . '": ' . json_encode($unidad));
            $this->assertSame($this->ids[$esperada], (int) $unidad->id, '"' . $dicho . '" es ' . $esperada);
        }
    }

    /** @test CA9: propias sí, ajenas nunca; sin dueño sólo las del sistema. */
    public function el_resolvedor_no_ofrece_ni_resuelve_la_de_otro_dueno()
    {
        $this->assertSame($this->ids['Bolsa mia'], (int) UnidadDeMedidaIaHelper::resolver('bolsa mia', $this->owner->id)->id);

        foreach ([[$this->owner->id, 'cajon ajeno'], [null, 'bolsa mia']] as $caso) {
            $respuesta = UnidadDeMedidaIaHelper::resolver($caso[1], $caso[0]);

            $this->assertTrue(is_array($respuesta) && RespuestaDeCargaIa::es_negativa($respuesta), json_encode($respuesta));

            $opciones = json_decode(json_encode($respuesta['opciones']), true);
            $nombres = array_column($opciones['unidades_de_medida'], 'nombre');

            $this->assertNotContains('Cajon ajeno', $nombres);
            $this->assertContains('Kilo', $nombres);
        }
    }

    /** @test CA9: la masiva pasa el dueño al resolvedor. */
    public function la_masiva_resuelve_la_unidad_propia_del_dueno_y_no_la_ajena()
    {
        $mia = PropuestaActualizacionMasivaIaHelper::traducir_cambios(
            [['campo' => 'unidad_de_medida', 'operacion' => 'asignar', 'valor' => 'bolsa mia']],
            $this->owner->id
        );

        $this->assertArrayHasKey('update_form', $mia, json_encode($mia));
        $this->assertSame($this->ids['Bolsa mia'], (int) $mia['update_form'][0]['value']);

        $ajena = PropuestaActualizacionMasivaIaHelper::traducir_cambios(
            [['campo' => 'unidad_de_medida', 'operacion' => 'asignar', 'valor' => 'cajon ajeno']],
            $this->owner->id
        );

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($ajena), json_encode($ajena));
    }

    /** @test CA9: la consulta genérica de datos lista las del sistema y las propias. */
    public function la_consulta_generica_lista_sistema_y_propias()
    {
        $resultado = CatalogoDeDatosIaHelper::consultar_datos($this->owner->id, 'unidad_medida', [], null, 1, 50);

        $this->assertArrayHasKey('registros', $resultado, json_encode($resultado));

        $nombres = array_column($resultado['registros'], 'name');

        $this->assertContains('Kilo', $nombres);
        $this->assertContains('Bolsa mia', $nombres);
        $this->assertNotContains('Cajon ajeno', $nombres);
    }

    /**
     * El resolvedor real de la importación, con las unidades cargadas como las carga el job.
     *
     * @param string $valor  Celda del Excel.
     * @return int|null
     */
    protected function importar($valor)
    {
        $reflexion = new \ReflectionClass(ProcessRow::class);
        $procesador = $reflexion->newInstanceWithoutConstructor();

        foreach (['columns' => ['unidad_medida' => 0], 'user' => $this->owner] as $nombre => $dato) {
            $propiedad = $reflexion->getProperty($nombre);
            $propiedad->setAccessible(true);
            $propiedad->setValue($procesador, $dato);
        }

        $procesador->set_unidad_medidas();

        return $procesador->get_unidad_medida_id([$valor]);
    }

    /** @test CA10 */
    public function la_importacion_ignora_tildes_y_no_asigna_la_unidad_ajena()
    {
        foreach (['Milímetro', 'milimetro', 'MILÍMETRO'] as $valor) {
            $this->assertSame($this->ids['Milimetro'], $this->importar($valor), $valor);
        }

        foreach (['UN', 'UND', 'U'] as $valor) {
            $this->assertSame($this->ids['Unidad'], $this->importar($valor), $valor);
        }

        $this->assertSame($this->ids['Bolsa mia'], $this->importar('Bolsa mia'));
        $this->assertNull($this->importar('Cajon ajeno'));
    }
}
