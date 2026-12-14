<?php

namespace Tests\Feature\Meta;

use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\MetaGuion;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeMeta;
use App\Services\Meta\MetaVideosService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E3 — CA4 del plan: los guiones de los videos que el dueño tiene que
 * grabar. `guardar_guion_de_video {etapa, titulo, texto}` y `consultar_guiones_de_video {}`.
 *
 * Contrato que fija:
 *   - Tabla `meta_guiones` (`id`, `owner_id` con índice `mgu_owner_idx`, `etapa` string(20), `titulo` string(150), `texto`
 *     text, `estado` string(30) default `pendiente_de_grabar`, timestamps). Sin claves foráneas. Modelo `MetaGuion` con
 *     `scopeWithAll`.
 *   - `guardar_guion_de_video` guarda la fila del dueño y devuelve `{ok, guion, instrucciones}`; `instrucciones` es
 *     `MetaVideosService::METODO_DE_GRABACION` (una sola toma de corrido leyendo; si se equivoca dice «voy de vuelta» y
 *     repite la frase; celular vertical, luz de frente, sin ruido, sin cortar). Etapas: frio, remarketing, carrito, contenido.
 *   - ESCRIBE (en un turno desatendido se rechaza antes de ejecutar y no deja fila); `consultar_guiones_de_video` sólo lee.
 *   - No sale nada a Meta.
 *   - La tabla está clasificada en el catálogo del reset (si no, el reset del cliente se niega).
 *
 * @group meta
 */
class Guiones_Test extends MetaTestCase
{
    /**
     * Un pedido válido de `guardar_guion_de_video`.
     *
     * @param  array  $cambios  Campos a pisar.
     * @return array
     */
    protected function pedido_de_guion(array $cambios = [])
    {
        return array_merge([
            'etapa'  => 'frio',
            'titulo' => 'Presentación del local',
            'texto'  => 'Hola, soy Juan de la Ferretería X. Hace 20 años que te ayudamos a resolver tus arreglos. Escribinos por WhatsApp.',
        ], $cambios);
    }

    /**
     * 🔴 CA4. Guarda la fila del dueño en `pendiente_de_grabar` y la respuesta trae el método de grabación: «voy de vuelta» y
     * «celular vertical».
     *
     * @group meta
     * @test
     */
    public function ca4_guarda_el_guion_y_devuelve_las_instrucciones_de_grabacion()
    {
        $this->conector_con_anuncios();
        $this->fake_meta();

        $resultado = $this->herramienta('guardar_guion_de_video', $this->pedido_de_guion());

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $fila = MetaGuion::where('owner_id', $this->dueno->id)->first();

        $this->assertNotNull($fila, 'Tiene que quedar la fila en meta_guiones.');
        $this->assertSame('frio', $fila->etapa);
        $this->assertSame('Presentación del local', $fila->titulo);
        $this->assertStringContainsString('Hace 20 años', $fila->texto);
        $this->assertSame('pendiente_de_grabar', $fila->estado);

        $this->assertTrue($resultado['datos']['ok']);
        $this->assertEquals($fila->id, $resultado['datos']['guion']['id']);
        $this->assertSame('pendiente_de_grabar', $resultado['datos']['guion']['estado']);

        $this->assertSame(MetaVideosService::METODO_DE_GRABACION, $resultado['datos']['instrucciones']);
        $this->assertStringContainsString('voy de vuelta', $resultado['texto']);
        $this->assertStringContainsString('celular vertical', $resultado['texto']);
        $this->assertStringContainsString('una sola toma', MetaVideosService::METODO_DE_GRABACION);
        $this->assertStringContainsString('luz de frente', MetaVideosService::METODO_DE_GRABACION);

        $this->assertSame([], $this->pedidos_a_graph(), 'Guardar un guion es local: no se habla con Meta.');
    }

    /**
     * Lo inválido se rechaza con el motivo y no deja fila: etapa desconocida, título o texto vacíos, título largo.
     *
     * @group meta
     * @test
     */
    public function ca4_rechaza_lo_invalido_sin_dejar_fila()
    {
        $this->conector_con_anuncios();
        $this->fake_meta();

        $invalidos = [
            'etapa desconocida'  => $this->pedido_de_guion(['etapa' => 'viral']),
            'sin etapa'          => ['titulo' => 'x', 'texto' => 'y'],
            'título vacío'       => $this->pedido_de_guion(['titulo' => '  ']),
            'texto vacío'        => $this->pedido_de_guion(['texto' => '']),
            'título demasiado largo' => $this->pedido_de_guion(['titulo' => str_repeat('a', 151)]),
        ];

        foreach ($invalidos as $caso => $input) {

            $resultado = $this->herramienta('guardar_guion_de_video', $input);

            $this->assertRechazada($resultado, $caso . ' tiene que rechazarse');
        }

        $this->assertSame(0, MetaGuion::where('owner_id', $this->dueno->id)->count());
    }

    /**
     * 🔴 En un turno desatendido (lo despertó una tarea programada) guardar un guion se rechaza antes de ejecutar y no
     * deja fila. Es de las que escriben, aunque no salga a Meta.
     *
     * @group meta
     * @test
     */
    public function ca4_en_un_turno_desatendido_no_guarda()
    {
        $this->conector_con_anuncios();
        $this->fake_meta();

        $this->assertTrue(HerramientasDeMeta::escribe('guardar_guion_de_video'));
        $this->assertFalse(HerramientasDeMeta::escribe('consultar_guiones_de_video'));

        $turno = $this->turno_del_agente(null, true);

        $ofrecidas = $this->nombres_de_herramientas($turno);
        $this->assertNotContains('guardar_guion_de_video', $ofrecidas, 'No se ofrece en un turno programado.');
        $this->assertContains('consultar_guiones_de_video', $ofrecidas, 'Leer los guiones sí se puede.');

        $resultado = $this->herramienta('guardar_guion_de_video', $this->pedido_de_guion(), $turno);

        $this->assertTrue($resultado['is_error']);
        $this->assertStringContainsString('En un turno programado no podés hacer esto', $resultado['texto']);
        $this->assertSame(0, MetaGuion::where('owner_id', $this->dueno->id)->count());

        $lectura = $this->herramienta('consultar_guiones_de_video', [], $turno);
        $this->assertFalse($lectura['rechazada'], $lectura['texto']);
    }

    /**
     * `consultar_guiones_de_video` lista los del dueño, el más nuevo primero, y nunca los de otro comercio.
     *
     * @group meta
     * @test
     */
    public function consultar_lista_los_guiones_del_dueno_y_nada_mas()
    {
        $this->conector_con_anuncios();
        $this->fake_meta();

        $otro = User::create(['name' => 'Otro dueño', 'email' => 'otro-guion-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);

        MetaGuion::create(['owner_id' => $otro->id, 'etapa' => 'frio', 'titulo' => 'De otro', 'texto' => 'No se ve', 'estado' => 'pendiente_de_grabar']);

        $this->herramienta('guardar_guion_de_video', $this->pedido_de_guion(['titulo' => 'Primero']));
        $this->herramienta('guardar_guion_de_video', $this->pedido_de_guion(['etapa' => 'remarketing', 'titulo' => 'Segundo']));

        $resultado = $this->herramienta('consultar_guiones_de_video', []);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $guiones = $resultado['datos']['guiones'];

        $this->assertCount(2, $guiones);
        $this->assertSame(['Segundo', 'Primero'], array_map(function ($guion) {
            return $guion['titulo'];
        }, $guiones), 'El más nuevo primero.');
        $this->assertSame('remarketing', $guiones[0]['etapa']);
        $this->assertSame('pendiente_de_grabar', $guiones[0]['estado']);
        $this->assertArrayHasKey('texto', $guiones[0]);
        $this->assertArrayHasKey('id', $guiones[0]);
        $this->assertStringNotContainsString('De otro', $resultado['texto']);
    }

    /**
     * Sin el interruptor de anuncios las dos herramientas de guiones no existen; con un empleado tampoco se ofrecen.
     *
     * @group meta
     * @test
     */
    public function sin_anuncios_prendidos_no_hay_guiones()
    {
        $this->conector_con_anuncios();
        $this->fake_meta();

        foreach (['guardar_guion_de_video', 'consultar_guiones_de_video'] as $nombre) {
            $this->assertTrue(HerramientasDeMeta::maneja($nombre));
        }

        config(['services.meta.anuncios_disponibles' => false]);

        foreach (['guardar_guion_de_video', 'consultar_guiones_de_video'] as $nombre) {
            $this->assertFalse(HerramientasDeMeta::maneja($nombre), $nombre . ' sólo existe con anuncios prendidos.');
            $this->assertNotContains($nombre, $this->nombres_de_herramientas($this->turno_del_agente()));
        }

        $this->assertSame(0, DB::table('meta_guiones')->count());
    }

    /**
     * La tabla: columnas, índice corto sin clave foránea, estado por defecto y el scope estándar del modelo.
     *
     * @group meta
     * @test
     */
    public function la_tabla_cumple_las_reglas_de_migracion()
    {
        $this->assertTrue(Schema::hasTable('meta_guiones'));

        foreach (['id', 'owner_id', 'etapa', 'titulo', 'texto', 'estado', 'created_at', 'updated_at'] as $columna) {
            $this->assertTrue(Schema::hasColumn('meta_guiones', $columna), 'Falta la columna ' . $columna);
        }

        $indices = array_map(function ($fila) {
            return $fila->Key_name;
        }, DB::select('SHOW INDEX FROM meta_guiones'));

        $this->assertContains('mgu_owner_idx', $indices);

        $claves = DB::select(
            "SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'meta_guiones' AND REFERENCED_TABLE_NAME IS NOT NULL"
        );
        $this->assertSame([], $claves, 'Las migraciones nuevas no llevan claves foráneas.');

        $fila = MetaGuion::create(['owner_id' => $this->dueno->id, 'etapa' => 'carrito', 'titulo' => 't', 'texto' => 'x']);

        $this->assertSame('pendiente_de_grabar', $fila->fresh()->estado, 'El estado por defecto.');
        $this->assertNotNull(MetaGuion::withAll()->find($fila->id), 'Todo modelo nuevo trae scopeWithAll.');
    }

    /**
     * 🔴 La tabla nueva está clasificada en el catálogo del reset de datos de negocio: sin clasificar, el reset del cliente
     * se niega. Se conserva (son contenido de marketing del dueño, que no depende de lo que se importó).
     *
     * @group meta
     * @test
     */
    public function la_tabla_esta_clasificada_en_el_catalogo_del_reset()
    {
        $this->assertContains('meta_guiones', CatalogoDeTablasDelResetHelper::tablas_clasificadas());
        $this->assertNotContains('meta_guiones', CatalogoDeTablasDelResetHelper::tablas_sin_clasificar());
        $this->assertSame([], CatalogoDeTablasDelResetHelper::tablas_duplicadas());
    }
}
