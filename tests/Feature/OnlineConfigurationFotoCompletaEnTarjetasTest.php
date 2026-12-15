<?php

namespace Tests\Feature;

use App\Http\Controllers\Helpers\asistente_ia\EsquemaDeDatosIaHelper;
use App\Models\OnlineConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tests de aceptación CA1-CA4 de la misión soporte-t234-m72 (ticket de soporte #234): opción por
 * negocio «Mostrar la foto completa en las tarjetas» en la Configuración Online (con la plantilla
 * ComercioCity las tarjetas de búsqueda y de categoría/marca recortan la foto; con la opción prendida
 * la muestran entera dentro del mismo recuadro).
 *
 * Contrato (§12.2 del plan): columna `online_configurations.mostrar_foto_completa_en_tarjetas`
 * boolean NOT NULL con default 0 (apagada), sin foreign keys. La escribe sólo
 * `PUT api/online-configuration/{id}` y sólo si el request trae la clave. El asistente IA conoce la
 * opción.
 *
 * DatabaseTransactions (no RefreshDatabase): la base de testing está sembrada de antes y un refresh
 * la vaciaría.
 */
class OnlineConfigurationFotoCompletaEnTarjetasTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Ruta de la migración de la misión.
     */
    const MIGRACION = 'database/migrations/2026_12_23_150000_add_mostrar_foto_completa_en_tarjetas_to_online_configurations.php';

    /**
     * Devuelve el usuario 500 sembrado en la base de testing, o marca el test como salteado.
     *
     * @return \App\Models\User
     */
    protected function usuario_de_testing()
    {
        $user = User::find(500);
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }
        return $user;
    }

    /**
     * Carga la migración de la misión (clase con nombre o anónima) y devuelve la instancia.
     *
     * @return object
     */
    protected function migracion_de_la_mision()
    {
        $migracion = require base_path(self::MIGRACION);
        if (!is_object($migracion)) {
            $migracion = new \AddMostrarFotoCompletaEnTarjetasToOnlineConfigurations();
        }
        return $migracion;
    }

    /**
     * CA1: la columna existe y una fila creada sin la clave queda en 0 (apagada).
     *
     * @test
     */
    public function la_columna_existe_y_arranca_apagada()
    {
        $this->assertTrue(
            Schema::hasColumn('online_configurations', 'mostrar_foto_completa_en_tarjetas'),
            'Falta la columna online_configurations.mostrar_foto_completa_en_tarjetas.'
        );

        // Fila creada con lo mínimo: la columna cae a su default de la migración.
        $config = OnlineConfiguration::create(['user_id' => 500]);
        $this->assertSame(0, (int) $config->fresh()->getRawOriginal('mostrar_foto_completa_en_tarjetas'));
    }

    /**
     * CA1: la migración es idempotente (el up dos veces no falla) y reversible (el down quita la
     * columna y el up la vuelve a crear). Se hace sin crear filas: el DDL de MySQL cierra la
     * transacción del test y no debe quedar nada sin deshacer.
     *
     * @test
     */
    public function la_migracion_es_idempotente_y_reversible()
    {
        $migracion = $this->migracion_de_la_mision();

        // El up es idempotente (guarda hasColumn): volver a correrlo no lanza.
        $migracion->up();
        $migracion->up();
        $this->assertTrue(Schema::hasColumn('online_configurations', 'mostrar_foto_completa_en_tarjetas'));

        // El down la quita (y también es idempotente) ...
        $migracion->down();
        $migracion->down();
        $this->assertFalse(Schema::hasColumn('online_configurations', 'mostrar_foto_completa_en_tarjetas'));

        // ... y se vuelve a crear con el up, dejando la base como estaba.
        $migracion->up();
        $this->assertTrue(Schema::hasColumn('online_configurations', 'mostrar_foto_completa_en_tarjetas'));
    }

    /**
     * CA2: el PUT con true prende la opción y con false la apaga, sin tocar a otro comercio.
     *
     * @test
     */
    public function guardar_prende_y_apaga_solo_en_ese_comercio()
    {
        $this->actingAs($this->usuario_de_testing(), 'web');
        $config = OnlineConfiguration::create(['user_id' => 500]);
        // Otro comercio (otro dueño) con su configuración, que no se toca durante el test.
        $otro_comercio = OnlineConfiguration::create(['user_id' => 501]);

        // El formulario ABM manda el modelo entero: se parte de los valores actuales.
        $payload = array_merge($config->fresh()->toArray(), ['mostrar_foto_completa_en_tarjetas' => true]);
        $this->putJson('api/online-configuration/' . $config->id, $payload)->assertStatus(200);
        $this->assertSame(1, (int) $config->fresh()->getRawOriginal('mostrar_foto_completa_en_tarjetas'));
        $this->assertTrue($config->fresh()->mostrar_foto_completa_en_tarjetas);

        $payload['mostrar_foto_completa_en_tarjetas'] = false;
        $this->putJson('api/online-configuration/' . $config->id, $payload)->assertStatus(200);
        $this->assertSame(0, (int) $config->fresh()->getRawOriginal('mostrar_foto_completa_en_tarjetas'));

        // El otro comercio sigue apagado después de los dos PUT.
        $this->assertSame(0, (int) $otro_comercio->fresh()->getRawOriginal('mostrar_foto_completa_en_tarjetas'));
    }

    /**
     * CA3: una pantalla vieja que no manda la clave no apaga una opción ya prendida.
     *
     * @test
     */
    public function no_mandar_la_clave_conserva_la_opcion_prendida()
    {
        $this->actingAs($this->usuario_de_testing(), 'web');
        $config = OnlineConfiguration::create(['user_id' => 500, 'mostrar_foto_completa_en_tarjetas' => 1]);

        $payload = $config->fresh()->toArray();
        unset($payload['mostrar_foto_completa_en_tarjetas']);

        $this->putJson('api/online-configuration/' . $config->id, $payload)->assertStatus(200);
        $this->assertSame(1, (int) $config->fresh()->getRawOriginal('mostrar_foto_completa_en_tarjetas'));
    }

    /**
     * CA4: el asistente IA conoce la opción (campo, campo por defecto y descripción) sin perder las
     * opciones de las misiones anteriores.
     *
     * @test
     */
    public function el_asistente_conoce_la_opcion()
    {
        EsquemaDeDatosIaHelper::olvidar();
        $declaracion = EsquemaDeDatosIaHelper::declaracion('online_configuration');

        $this->assertArrayHasKey('mostrar_foto_completa_en_tarjetas', $declaracion['campos']);
        $this->assertContains('mostrar_foto_completa_en_tarjetas', $declaracion['campos_por_defecto']);

        $descripcion = $declaracion['descripcion'];
        $this->assertStringContainsString('mostrar_foto_completa_en_tarjetas', $descripcion);

        // Las opciones de t201 y t190 siguen viajando por defecto.
        foreach (['repetir_contrasena_al_registrarse', 'leyenda_retiro_deposito'] as $campo) {
            $this->assertContains($campo, $declaracion['campos_por_defecto'], $campo);
        }
    }
}
