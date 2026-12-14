<?php

namespace Tests\Feature;

use App\Http\Controllers\Helpers\asistente_ia\EsquemaDeDatosIaHelper;
use App\Models\OnlineConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tests de aceptación CA1-CA4 de la misión soporte-t190-m66 (ticket de soporte #190): opción por
 * negocio «leyenda de retiro por depósito» en la Configuración Online (la ficha dice «Retirá gratis por nuestro depósito» en vez de «por el local»).
 *
 * Contrato: columna `online_configurations.leyenda_retiro_deposito` boolean NOT NULL con
 * default 0 (apagada), sin foreign keys. La escribe sólo `PUT api/online-configuration/{id}` y sólo
 * si el request trae la clave. El asistente IA conoce la opción.
 *
 * DatabaseTransactions (no RefreshDatabase): la base de testing está sembrada de antes y un refresh
 * la vaciaría.
 */
class OnlineConfigurationLeyendaRetiroDepositoTest extends TestCase
{
    use DatabaseTransactions;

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
     * CA1: la columna existe, arranca apagada (0) y correr el `up` de nuevo no falla.
     *
     * @test
     */
    public function la_columna_existe_y_arranca_apagada()
    {
        $this->assertTrue(
            Schema::hasColumn('online_configurations', 'leyenda_retiro_deposito'),
            'Falta la columna online_configurations.leyenda_retiro_deposito.'
        );

        // Fila creada con lo mínimo: la columna cae a su default de la migración.
        $config = OnlineConfiguration::create(['user_id' => 500]);
        $this->assertSame(0, (int) $config->fresh()->getRawOriginal('leyenda_retiro_deposito'));

        // El up es idempotente (guarda hasColumn): volver a correrlo no lanza.
        $migracion = require base_path('database/migrations/2026_12_17_140000_add_leyenda_retiro_deposito_to_online_configurations.php');
        if (!is_object($migracion)) {
            $migracion = new \AddLeyendaRetiroDepositoToOnlineConfigurations();
        }
        $migracion->up();
        $this->assertTrue(Schema::hasColumn('online_configurations', 'leyenda_retiro_deposito'));
    }

    /**
     * CA2: el PUT con true prende la opción y con false la apaga.
     *
     * @test
     */
    public function guardar_prende_y_apaga_la_opcion()
    {
        $this->actingAs($this->usuario_de_testing(), 'web');
        $config = OnlineConfiguration::create(['user_id' => 500]);

        // El formulario ABM manda el modelo entero: se parte de los valores actuales.
        $payload = array_merge($config->fresh()->toArray(), ['leyenda_retiro_deposito' => true]);
        $this->putJson('api/online-configuration/' . $config->id, $payload)->assertStatus(200);
        $this->assertSame(1, (int) $config->fresh()->getRawOriginal('leyenda_retiro_deposito'));
        $this->assertTrue($config->fresh()->leyenda_retiro_deposito);

        $payload['leyenda_retiro_deposito'] = false;
        $this->putJson('api/online-configuration/' . $config->id, $payload)->assertStatus(200);
        $this->assertSame(0, (int) $config->fresh()->getRawOriginal('leyenda_retiro_deposito'));
    }

    /**
     * CA3: una pantalla vieja que no manda la clave no apaga una opción ya prendida.
     *
     * @test
     */
    public function no_mandar_la_clave_conserva_la_opcion_prendida()
    {
        $this->actingAs($this->usuario_de_testing(), 'web');
        $config = OnlineConfiguration::create(['user_id' => 500, 'leyenda_retiro_deposito' => 1]);

        $payload = $config->fresh()->toArray();
        unset($payload['leyenda_retiro_deposito']);

        $this->putJson('api/online-configuration/' . $config->id, $payload)->assertStatus(200);
        $this->assertSame(1, (int) $config->fresh()->getRawOriginal('leyenda_retiro_deposito'));
    }

    /**
     * CA4: el asistente IA conoce la opción (campo, campo por defecto y descripción) sin perder los
     * campos anteriores.
     *
     * @test
     */
    public function el_asistente_conoce_la_opcion()
    {
        EsquemaDeDatosIaHelper::olvidar();
        $declaracion = EsquemaDeDatosIaHelper::declaracion('online_configuration');

        $this->assertArrayHasKey('leyenda_retiro_deposito', $declaracion['campos']);
        $this->assertContains('leyenda_retiro_deposito', $declaracion['campos_por_defecto']);

        $descripcion = $declaracion['descripcion'];
        $this->assertStringContainsString('leyenda_retiro_deposito', $descripcion);
        $this->assertStringContainsString('Retirá gratis por nuestro depósito', $descripcion);

        // Los campos previos siguen viajando por defecto.
        foreach (['retiro_por_local', 'repetir_contrasena_al_registrarse'] as $campo) {
            $this->assertContains($campo, $declaracion['campos_por_defecto'], $campo);
        }
    }
}
