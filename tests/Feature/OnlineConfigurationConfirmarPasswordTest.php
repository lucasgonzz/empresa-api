<?php

namespace Tests\Feature;

use App\Http\Controllers\Helpers\asistente_ia\EsquemaDeDatosIaHelper;
use App\Models\OnlineConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tests de aceptación CA1-CA3 de la misión soporte-t201-m55 (ticket de soporte #201): opción por
 * negocio «Pedir que el cliente confirme la contraseña al registrarse» en la Configuración Online.
 *
 * Contrato: columna `online_configurations.repetir_contrasena_al_registrarse` boolean NOT NULL con
 * default 0 (apagada), sin foreign keys. La escribe sólo `PUT api/online-configuration/{id}` y sólo
 * si el request trae la clave. El asistente IA conoce la opción.
 *
 * DatabaseTransactions (no RefreshDatabase): la base de testing está sembrada de antes y un refresh
 * la vaciaría.
 */
class OnlineConfigurationConfirmarPasswordTest extends TestCase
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
            Schema::hasColumn('online_configurations', 'repetir_contrasena_al_registrarse'),
            'Falta la columna online_configurations.repetir_contrasena_al_registrarse.'
        );

        // Fila creada con lo mínimo: la columna cae a su default de la migración.
        $config = OnlineConfiguration::create(['user_id' => 500]);
        $this->assertSame(0, (int) $config->fresh()->getRawOriginal('repetir_contrasena_al_registrarse'));

        // El up es idempotente (guarda hasColumn): volver a correrlo no lanza.
        $migracion = require base_path('database/migrations/2026_12_03_170000_add_repetir_contrasena_al_registrarse_to_online_configurations.php');
        if (!is_object($migracion)) {
            $migracion = new \AddRepetirContrasenaAlRegistrarseToOnlineConfigurations();
        }
        $migracion->up();
        $this->assertTrue(Schema::hasColumn('online_configurations', 'repetir_contrasena_al_registrarse'));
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
        $payload = array_merge($config->fresh()->toArray(), ['repetir_contrasena_al_registrarse' => true]);
        $this->putJson('api/online-configuration/' . $config->id, $payload)->assertStatus(200);
        $this->assertSame(1, (int) $config->fresh()->getRawOriginal('repetir_contrasena_al_registrarse'));
        $this->assertTrue($config->fresh()->repetir_contrasena_al_registrarse);

        $payload['repetir_contrasena_al_registrarse'] = false;
        $this->putJson('api/online-configuration/' . $config->id, $payload)->assertStatus(200);
        $this->assertSame(0, (int) $config->fresh()->getRawOriginal('repetir_contrasena_al_registrarse'));
    }

    /**
     * CA2: una pantalla vieja que no manda la clave no apaga una opción ya prendida.
     *
     * @test
     */
    public function no_mandar_la_clave_conserva_la_opcion_prendida()
    {
        $this->actingAs($this->usuario_de_testing(), 'web');
        $config = OnlineConfiguration::create(['user_id' => 500, 'repetir_contrasena_al_registrarse' => 1]);

        $payload = $config->fresh()->toArray();
        unset($payload['repetir_contrasena_al_registrarse']);

        $this->putJson('api/online-configuration/' . $config->id, $payload)->assertStatus(200);
        $this->assertSame(1, (int) $config->fresh()->getRawOriginal('repetir_contrasena_al_registrarse'));
    }

    /**
     * CA3: el asistente IA conoce la opción (campo, campo por defecto y descripción), sin perder los
     * campos de la misión P142.
     *
     * @test
     */
    public function el_asistente_conoce_la_opcion()
    {
        EsquemaDeDatosIaHelper::olvidar();
        $declaracion = EsquemaDeDatosIaHelper::declaracion('online_configuration');

        $this->assertArrayHasKey('repetir_contrasena_al_registrarse', $declaracion['campos']);
        $this->assertContains('repetir_contrasena_al_registrarse', $declaracion['campos_por_defecto']);

        $descripcion = $declaracion['descripcion'];
        $this->assertStringContainsString('repetir_contrasena_al_registrarse', $descripcion);
        $this->assertStringContainsString('Confirmar contraseña', $descripcion);
        // Ya no puede afirmar que no hay otras opciones para elegir qué datos se piden.
        $this->assertStringNotContainsString('No hay otra opcion para elegir que datos se piden', $descripcion);
        $this->assertStringNotContainsString('No hay otras opciones para elegir que datos se piden', $descripcion);

        // Los campos de P142 siguen viajando por defecto.
        foreach (['ignorar_stock', 'permitir_pedidos_sin_stock', 'mostrar_stock_disponible', 'pedir_barrio_al_registrarse', 'logear_cliente_al_registrar'] as $campo) {
            $this->assertContains($campo, $declaracion['campos_por_defecto'], $campo);
        }
    }
}
