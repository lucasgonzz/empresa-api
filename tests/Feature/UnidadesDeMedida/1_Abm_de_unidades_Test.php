<?php

namespace Tests\Feature\UnidadesDeMedida;

use App\Models\Article;
use App\Models\UnidadMedida;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión unidades-medida-familias (CA3 a CA8): el ABM de unidades de medida por familia.
 *
 * Las unidades del sistema (user_id NULL) las ven todos y nadie las toca; las propias (user_id =
 * dueño) las crea, edita y borra sólo su dueño. Cada test arma su catálogo dentro de la transacción
 * (ids explícitos, Unidad = 1 como en una base real), así no depende de lo que tenga sembrado.
 */
class Abm_de_unidades_Test extends EmpresaTestCase
{
    /** @var User El dueño del fixture, ya autenticado por EmpresaTestCase. */
    protected $owner;

    /** @var User Otro comercio de la misma base. */
    protected $otro;

    /** @var array<string, int> id de cada unidad del sistema, por nombre. */
    protected $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->otro = User::create([
            'name'     => 'Otro comercio unidades',
            'email'    => 'unidades-otro-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        DB::table('unidad_medidas')->delete();

        // nombre => [magnitude, base_factor]
        $sistema = [
            'Unidad'     => ['unit', 1],
            'Gramo'      => ['mass', 1],
            'Kilo'       => ['mass', 1000],
            'Litro'      => ['volume', 1000],
            'Centimetro' => ['length', 1],
            'Metro'      => ['length', 100],
            'Rollo'      => [null, null],
            'Par'        => ['unit', 2],
            'Miligramo'  => ['mass', 0.001],
            'Tonelada'   => ['mass', 1000000],
            'Mililitro'  => ['volume', 1],
            'Milimetro'  => ['length', 0.1],
            'Kilometro'  => ['length', 100000],
            'Docena'     => ['unit', 12],
        ];

        $id = 0;

        foreach ($sistema as $nombre => $datos) {
            $id++;

            DB::table('unidad_medidas')->insert([
                'id'          => $id,
                'name'        => $nombre,
                'magnitude'   => $datos[0],
                'base_factor' => $datos[1],
            ]);

            $this->ids[$nombre] = $id;
        }
    }

    /**
     * Inserta una unidad propia directamente en la base.
     *
     * @return int
     */
    protected function propia($user_id, $nombre, $magnitud, $factor)
    {
        return (int) DB::table('unidad_medidas')->insertGetId([
            'name'        => $nombre,
            'magnitude'   => $magnitud,
            'base_factor' => $factor,
            'user_id'     => $user_id,
        ]);
    }

    /** Fila cruda de la unidad. */
    protected function fila($id)
    {
        return DB::table('unidad_medidas')->where('id', $id)->first();
    }

    /** Artículo del dueño con la unidad dada. */
    protected function articulo_con_unidad($unidad_id)
    {
        return Article::create([
            'name'             => 'zz unidad ' . uniqid(),
            'user_id'          => $this->owner->id,
            'status'           => 'active',
            'unidad_medida_id' => $unidad_id,
        ]);
    }

    /** POST de alta que no debe crear nada y devuelve el mensaje exacto. */
    protected function assert_alta_rechazada(array $payload, $mensaje)
    {
        $antes = UnidadMedida::count();

        $respuesta = $this->postJson('api/unidad-medida', $payload);

        $respuesta->assertStatus(422);
        $this->assertSame($mensaje, $respuesta->json('message'), json_encode($payload));
        $this->assertSame($antes, UnidadMedida::count(), 'No se creó nada: ' . json_encode($payload));
    }

    /** @test CA3: sistema + propias, nunca ajenas, en orden y con los campos calculados. */
    public function el_listado_trae_sistema_y_propias_ordenadas_por_familia()
    {
        $this->propia($this->owner->id, 'Bolsa 25 kg', 'mass', 25000);
        $this->propia($this->owner->id, 'Pallet', null, null);
        $this->propia($this->otro->id, 'Ajena', 'mass', 500);

        $respuesta = $this->getJson('api/unidad-medida');

        $respuesta->assertStatus(200);

        $modelos = $respuesta->json('models');

        $this->assertSame([
            'Unidad', 'Par', 'Docena',
            'Miligramo', 'Gramo', 'Kilo', 'Tonelada', 'Bolsa 25 kg',
            'Mililitro', 'Litro',
            'Milimetro', 'Centimetro', 'Metro', 'Kilometro',
            'Rollo', 'Pallet',
        ], array_column($modelos, 'name'));

        $por_nombre = [];

        foreach ($modelos as $modelo) {
            $por_nombre[$modelo['name']] = $modelo;
        }

        $this->assertSame('mass', $por_nombre['Tonelada']['family']);
        $this->assertSame('Peso', $por_nombre['Tonelada']['family_name']);
        $this->assertEquals(1000, $por_nombre['Tonelada']['equivalence']);
        $this->assertSame('1 Tonelada = 1.000 Kilos', $por_nombre['Tonelada']['equivalence_text']);
        $this->assertSame('1 Kilo = 1.000 Gramos', $por_nombre['Gramo']['equivalence_text']);
        $this->assertSame('Unidad de referencia', $por_nombre['Kilo']['equivalence_text']);
        $this->assertSame('1 Docena = 12 Unidades', $por_nombre['Docena']['equivalence_text']);
        $this->assertSame('1 Metro = 100 Centimetros', $por_nombre['Centimetro']['equivalence_text']);
        $this->assertSame('other', $por_nombre['Rollo']['family']);
        $this->assertSame('Otras', $por_nombre['Rollo']['family_name']);
        $this->assertNull($por_nombre['Rollo']['equivalence']);
        $this->assertSame('Sin equivalencia', $por_nombre['Rollo']['equivalence_text']);
        $this->assertNull($por_nombre['Kilo']['user_id']);
        $this->assertEquals($this->owner->id, $por_nombre['Pallet']['user_id']);
    }

    /** @test CA4: alta de una propia; el user_id del pedido se ignora. */
    public function crea_una_unidad_propia_del_dueno()
    {
        $respuesta = $this->postJson('api/unidad-medida', [
            'name'        => 'Bolsa 25 kg',
            'family'      => 'mass',
            'equivalence' => 25,
            'user_id'     => $this->otro->id,
        ]);

        $respuesta->assertStatus(201);
        $this->assertEquals(25, $respuesta->json('model.equivalence'));

        $fila = $this->fila($respuesta->json('model.id'));

        $this->assertSame('mass', $fila->magnitude);
        $this->assertEquals(25000, (float) $fila->base_factor);
        $this->assertEquals($this->owner->id, $fila->user_id);
    }

    /** @test CA4: sin familia va a "Otras"; una equivalencia menor que 1 sin inversa entera. */
    public function sin_familia_queda_en_otras_y_la_equivalencia_chica_se_escribe_con_coma()
    {
        $respuesta = $this->postJson('api/unidad-medida', ['name' => 'Caja']);

        $respuesta->assertStatus(201);
        $this->assertSame('other', $respuesta->json('model.family'));
        $this->assertNull($this->fila($respuesta->json('model.id'))->magnitude);
        $this->assertNull($this->fila($respuesta->json('model.id'))->base_factor);

        $onza = $this->postJson('api/unidad-medida', ['name' => 'Onza', 'family' => 'mass', 'equivalence' => 0.0283495]);

        $onza->assertStatus(201);
        $this->assertSame('1 Onza = 0,0283495 Kilos', $onza->json('model.equivalence_text'));
    }

    /** @test CA4: un empleado crea para su dueño. */
    public function el_empleado_crea_para_su_dueno()
    {
        $empleado = User::create([
            'name'     => 'Empleado unidades',
            'email'    => 'unidades-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->owner->id,
        ]);

        $this->actingAs($empleado, 'web');

        $respuesta = $this->postJson('api/unidad-medida', ['name' => 'Caja chica', 'family' => 'unit', 'equivalence' => 6]);

        $respuesta->assertStatus(201);
        $this->assertEquals($this->owner->id, $this->fila($respuesta->json('model.id'))->user_id);
    }

    /** @test CA5: datos inválidos, con el mensaje exacto y sin crear nada. */
    public function rechaza_datos_invalidos()
    {
        $this->assert_alta_rechazada(['name' => '  '], 'Escribí el nombre de la unidad de medida.');
        $this->assert_alta_rechazada(['name' => str_repeat('a', 61)], 'El nombre puede tener hasta 60 caracteres.');
        $this->assert_alta_rechazada(['name' => 'KG.'], 'Ya existe la unidad Kilo.');
        $this->assert_alta_rechazada(['name' => 'Caja', 'family' => 'xx'], 'Elegí una familia de la lista.');

        $mensaje = 'Indicá a cuántos kilos equivale (un número mayor a 0).';

        $this->assert_alta_rechazada(['name' => 'Caja', 'family' => 'mass', 'equivalence' => 0], $mensaje);
        $this->assert_alta_rechazada(['name' => 'Caja', 'family' => 'mass', 'equivalence' => 'abc'], $mensaje);
        $this->assert_alta_rechazada(['name' => 'Caja', 'family' => 'mass'], $mensaje);
        $this->assert_alta_rechazada(['name' => 'Caja', 'family' => 'mass', 'equivalence' => 1e-12], $mensaje);
        $this->assert_alta_rechazada(['name' => 'Caja', 'family' => 'mass', 'equivalence' => 1e10], $mensaje);
        $this->assert_alta_rechazada(['name' => 'Caja', 'family' => 'volume'], 'Indicá a cuántos litros equivale (un número mayor a 0).');
        $this->assert_alta_rechazada(['name' => 'Caja', 'family' => 'length'], 'Indicá a cuántos metros equivale (un número mayor a 0).');
        $this->assert_alta_rechazada(['name' => 'Caja', 'family' => 'unit'], 'Indicá a cuántas unidades equivale (un número mayor a 0).');
    }

    /** @test CA5: repetida contra una propia (normalizada), sin contarse a sí misma. */
    public function no_repite_nombres_contra_las_propias_y_permite_guardar_la_misma()
    {
        $id = $this->propia($this->owner->id, 'Bolsa 25 kg', 'mass', 25000);
        $this->propia($this->otro->id, 'Cajón', null, null);

        $this->assert_alta_rechazada(['name' => 'bolsa 25KG'], 'Ya existe la unidad Bolsa 25 kg.');

        // La de otro dueño no cuenta.
        $this->postJson('api/unidad-medida', ['name' => 'Cajón'])->assertStatus(201);

        $this->putJson('api/unidad-medida/' . $id, ['name' => 'Bolsa 25 kg'])->assertStatus(200);
    }

    /** @test CA6: las del sistema no se editan ni se borran. */
    public function las_del_sistema_no_se_editan_ni_se_borran()
    {
        $id = $this->ids['Gramo'];
        $antes = (array) $this->fila($id);

        $editar = $this->putJson('api/unidad-medida/' . $id, ['name' => 'Otro nombre', 'family' => 'unit', 'equivalence' => 3]);
        $editar->assertStatus(403);
        $this->assertSame('Esta unidad viene con el sistema y no se puede modificar.', $editar->json('message'));

        $borrar = $this->deleteJson('api/unidad-medida/' . $id);
        $borrar->assertStatus(403);
        $this->assertSame('Esta unidad viene con el sistema y no se puede eliminar.', $borrar->json('message'));

        $masivo = $this->putJson('api/delete/unidad_medida', ['models_id' => [$id]]);
        $masivo->assertStatus(200);
        $this->assertSame([], $masivo->json('models'));
        $this->assertEquals($id, $masivo->json('not_deleted.0.id'));

        $actualizar = $this->putJson('api/update/unidad_medida', [
            'models_id'   => [$id],
            'update_form' => [['key' => 'name', 'value' => 'zz masivo']],
        ]);
        $actualizar->assertStatus(422);
        $this->assertSame('Las unidades de medida no se actualizan en forma masiva.', $actualizar->json('message'));

        $this->assertSame($antes, (array) $this->fila($id), 'La fila quedó intacta.');
    }

    /** @test CA6: una ajena o inexistente da 404. */
    public function una_unidad_ajena_o_inexistente_da_404()
    {
        $ajena = $this->propia($this->otro->id, 'Ajena', 'mass', 500);

        foreach ([$ajena, 999999] as $id) {
            foreach ([
                $this->getJson('api/unidad-medida/' . $id),
                $this->putJson('api/unidad-medida/' . $id, ['name' => 'x']),
                $this->deleteJson('api/unidad-medida/' . $id),
            ] as $respuesta) {
                $respuesta->assertStatus(404);
                $this->assertSame('No se encontró la unidad de medida.', $respuesta->json('message'));
            }
        }

        $this->assertSame('Ajena', $this->fila($ajena)->name);
    }

    /** @test Editar una propia; sin family ni equivalence no las cambia. */
    public function edita_una_propia()
    {
        $id = $this->propia($this->owner->id, 'Bolsa', 'mass', 25000);

        $this->putJson('api/unidad-medida/' . $id, ['name' => 'Bolsón'])->assertStatus(200);

        $this->assertSame('mass', $this->fila($id)->magnitude);
        $this->assertEquals(25000, (float) $this->fila($id)->base_factor);
        $this->assertSame('Bolsón', $this->fila($id)->name);

        $this->putJson('api/unidad-medida/' . $id, ['name' => 'Bidón', 'family' => 'volume', 'equivalence' => 5])->assertStatus(200);

        $this->assertSame('volume', $this->fila($id)->magnitude);
        $this->assertEquals(5000, (float) $this->fila($id)->base_factor);

        $this->deleteJson('api/unidad-medida/' . $id)->assertStatus(200);
        $this->assertNull($this->fila($id));
    }

    /** @test CA7: propia en uso. */
    public function una_propia_en_uso_no_se_borra_ni_cambia_de_equivalencia()
    {
        $id = $this->propia($this->owner->id, 'Bolsa', 'mass', 25000);

        $this->articulo_con_unidad($id);
        $this->articulo_con_unidad($id);

        $borrar = $this->deleteJson('api/unidad-medida/' . $id);
        $borrar->assertStatus(422);
        $this->assertSame('La usan 2 artículos. Cambiales la unidad antes de eliminarla.', $borrar->json('message'));

        $mensaje = 'La usan 2 artículos: cambiar la familia o la equivalencia alteraría sus fórmulas. Creá una unidad nueva o cambiásela antes a esos artículos.';

        foreach ([['mass', 30], ['volume', 25]] as $cambio) {
            $editar = $this->putJson('api/unidad-medida/' . $id, ['name' => 'Bolsa', 'family' => $cambio[0], 'equivalence' => $cambio[1]]);
            $editar->assertStatus(422);
            $this->assertSame($mensaje, $editar->json('message'));
        }

        // El nombre sí se puede cambiar, mandando la misma equivalencia.
        $this->putJson('api/unidad-medida/' . $id, ['name' => 'Bolsita', 'family' => 'mass', 'equivalence' => 25])->assertStatus(200);

        $this->assertSame('Bolsita', $this->fila($id)->name);
        $this->assertEquals(25000, (float) $this->fila($id)->base_factor);
    }

    /** @test CA7: singular con un solo artículo. */
    public function con_un_solo_articulo_el_mensaje_va_en_singular()
    {
        $id = $this->propia($this->owner->id, 'Bolsa', 'mass', 25000);
        $this->articulo_con_unidad($id);

        $borrar = $this->deleteJson('api/unidad-medida/' . $id);
        $borrar->assertStatus(422);
        $this->assertStringStartsWith('La usa 1 artículo.', $borrar->json('message'));
    }

    /** @test CA8: sólo en la papelera: se borra y el artículo pasa a Unidad, sin tocar updated_at. */
    public function usada_solo_en_la_papelera_se_borra_y_el_articulo_pasa_a_unidad()
    {
        $id = $this->propia($this->owner->id, 'Bolsa', 'mass', 25000);

        $articulo = $this->articulo_con_unidad($id);
        $articulo->delete();

        DB::table('articles')->where('id', $articulo->id)->update(['updated_at' => '2020-01-01 00:00:00']);

        $this->deleteJson('api/unidad-medida/' . $id)->assertStatus(200);

        $fila = DB::table('articles')->where('id', $articulo->id)->first();

        $this->assertNull($this->fila($id));
        $this->assertEquals(1, $fila->unidad_medida_id);
        $this->assertSame('2020-01-01 00:00:00', $fila->updated_at);
    }
}
