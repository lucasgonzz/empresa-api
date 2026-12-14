<?php

namespace Tests\Feature\Meta;

use App\Models\OnlineConfiguration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E2 (parte empresa) — E2-CA1 y E2-CA2 del plan, con la enmienda 14.
 *
 * El dueño del comercio carga en la configuración de su tienda el píxel de Meta y el token de la API de conversiones.
 * empresa es dueña del esquema; tienda-api (misma base y misma APP_KEY) lo lee. El contrato es EXACTO:
 *   - `online_configurations.meta_pixel_id`              VARCHAR(30) NULL
 *   - `online_configurations.meta_eventos_activos`       TINYINT(1) NOT NULL DEFAULT 0
 *   - `online_configurations.meta_capi_token`            TEXT NULL (cifrado con `Crypt::encryptString`, `$hidden`, nunca en respuestas)
 *   - `online_configurations.meta_capi_test_event_code`  VARCHAR(30) NULL (`$hidden`)
 *   - `orders.meta_purchase_enviado_at`                  TIMESTAMP NULL
 *   - `orders.meta_datos_navegador`                      TEXT NULL (enmienda 14)
 *
 * El PUT es de sólo escritura para el token (molde `mail_password`): vacío o ausente conserva el guardado.
 *
 * 🔴 Todo con la base de testing; ningún pedido sale a Meta.
 *
 * @group meta
 */
class Configuracion_del_pixel_Test extends MetaTestCase
{
    /** Un token de la API de conversiones de prueba (nunca debe aparecer en una respuesta). */
    const TOKEN_CAPI = 'EAAB-token-capi-de-prueba-0123456789';

    /** Un id de píxel de prueba (15 dígitos). */
    const PIXEL = '123456789012345';

    /** @var \App\Models\OnlineConfiguration */
    protected $configuracion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuracion = OnlineConfiguration::create(['user_id' => $this->dueno->id]);

        $this->actingAs($this->dueno, 'web');
    }

    /**
     * El PUT del formulario ABM: manda el modelo entero (como la SPA) con lo que se pise.
     *
     * @param  array  $cambios  Claves a pisar.
     * @param  array  $sacar  Claves a sacar del cuerpo (una pantalla vieja que no las conoce).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function guardar_configuracion(array $cambios = [], array $sacar = [])
    {
        $cuerpo = array_merge($this->configuracion->fresh()->toArray(), $cambios);

        foreach ($sacar as $clave) {
            unset($cuerpo[$clave]);
        }

        return $this->putJson('api/online-configuration/' . $this->configuracion->id, $cuerpo);
    }

    /**
     * La fila cruda de la configuración (con el token cifrado tal como está en la base).
     *
     * @return object
     */
    protected function fila_cruda()
    {
        return DB::table('online_configurations')->where('id', $this->configuracion->id)->first();
    }

    /**
     * La definición de una columna según `information_schema` (tipo, nulidad y default).
     *
     * @param  string  $tabla
     * @param  string  $columna
     * @return object|null
     */
    protected function definicion_de_columna($tabla, $columna)
    {
        $filas = DB::select(
            'SELECT COLUMN_TYPE AS tipo, IS_NULLABLE AS nulo, COLUMN_DEFAULT AS por_defecto FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$tabla, $columna]
        );

        return count($filas) ? $filas[0] : null;
    }

    /**
     * 🔴 E2-CA1. Las columnas existen con el tipo, la nulidad y el default del contrato.
     *
     * @group meta
     * @test
     */
    public function migraciones_con_el_contrato_exacto()
    {
        $esperadas = [
            ['online_configurations', 'meta_pixel_id', 'varchar(30)', 'YES'],
            ['online_configurations', 'meta_eventos_activos', 'tinyint(1)', 'NO'],
            ['online_configurations', 'meta_capi_token', 'text', 'YES'],
            ['online_configurations', 'meta_capi_test_event_code', 'varchar(30)', 'YES'],
            ['orders', 'meta_purchase_enviado_at', 'timestamp', 'YES'],
            ['orders', 'meta_datos_navegador', 'text', 'YES'],
        ];

        foreach ($esperadas as $esperada) {

            $this->assertTrue(Schema::hasColumn($esperada[0], $esperada[1]), 'Falta ' . $esperada[0] . '.' . $esperada[1]);

            $definicion = $this->definicion_de_columna($esperada[0], $esperada[1]);

            $this->assertSame($esperada[2], strtolower((string) $definicion->tipo), $esperada[0] . '.' . $esperada[1] . ' tipo');
            $this->assertSame($esperada[3], $definicion->nulo, $esperada[0] . '.' . $esperada[1] . ' nulidad');
        }

        $this->assertSame('0', (string) $this->definicion_de_columna('online_configurations', 'meta_eventos_activos')->por_defecto, 'meta_eventos_activos arranca apagado.');
    }

    /**
     * 🔴 E2-CA1. Una instalación existente (una fila creada sólo con `user_id`) queda APAGADA y sin nada cargado.
     *
     * @group meta
     * @test
     */
    public function una_fila_existente_queda_apagada()
    {
        $fila = $this->fila_cruda();

        $this->assertSame(0, (int) $fila->meta_eventos_activos);
        $this->assertNull($fila->meta_pixel_id);
        $this->assertNull($fila->meta_capi_token);
        $this->assertNull($fila->meta_capi_test_event_code);
    }

    /**
     * 🔴 E2-CA2. El PUT guarda el píxel, el interruptor, el código de prueba y el token; en la base el token está
     * CIFRADO con `Crypt::encryptString` (el método que descifra tienda-api) y la respuesta no lo trae.
     *
     * @group meta
     * @test
     */
    public function el_put_guarda_y_cifra_el_token()
    {
        $respuesta = $this->guardar_configuracion([
            'meta_pixel_id'             => self::PIXEL,
            'meta_eventos_activos'      => true,
            'meta_capi_token'           => self::TOKEN_CAPI,
            'meta_capi_test_event_code' => 'TEST12345',
        ]);

        $respuesta->assertStatus(200);

        $fila = $this->fila_cruda();

        $this->assertSame(self::PIXEL, $fila->meta_pixel_id);
        $this->assertSame(1, (int) $fila->meta_eventos_activos);
        $this->assertSame('TEST12345', $fila->meta_capi_test_event_code);

        $this->assertNotSame(self::TOKEN_CAPI, $fila->meta_capi_token, 'El token no se guarda en texto plano.');
        $this->assertStringNotContainsString(self::TOKEN_CAPI, (string) $fila->meta_capi_token);
        $this->assertSame(self::TOKEN_CAPI, Crypt::decryptString($fila->meta_capi_token), 'Se cifra con Crypt::encryptString: es lo que descifra tienda-api.');

        // Lo no secreto vuelve en la respuesta.
        $modelo = $respuesta->json('model');
        $this->assertSame(self::PIXEL, $modelo['meta_pixel_id']);
        $this->assertTrue((bool) $modelo['meta_eventos_activos']);
    }

    /**
     * 🔴 E2-CA2. Ni la respuesta del PUT ni el GET traen el token ni el código de prueba; sólo un indicador de que hay
     * un token guardado para que la pantalla pueda decirlo.
     *
     * @group meta
     * @test
     */
    public function ni_el_put_ni_el_get_devuelven_secretos()
    {
        $put = $this->guardar_configuracion([
            'meta_pixel_id'             => self::PIXEL,
            'meta_capi_token'           => self::TOKEN_CAPI,
            'meta_capi_test_event_code' => 'TEST12345',
        ]);

        $put->assertStatus(200);

        $get = $this->getJson('api/online-configuration');
        $get->assertStatus(200);

        foreach ([$put->getContent(), $get->getContent()] as $contenido) {

            $this->assertStringNotContainsString(self::TOKEN_CAPI, $contenido);
            $this->assertStringNotContainsString('"meta_capi_token":', $contenido);
            $this->assertStringNotContainsString('meta_capi_test_event_code', $contenido);
            $this->assertStringNotContainsString('TEST12345', $contenido);
        }

        $this->assertTrue((bool) $put->json('model.has_meta_capi_token'), 'La respuesta avisa que hay un token guardado, sin mostrarlo.');

        $propia = null;

        foreach ($get->json('models') as $modelo) {

            if ((int) $modelo['id'] === (int) $this->configuracion->id) {
                $propia = $modelo;
            }
        }

        $this->assertNotNull($propia);
        $this->assertTrue((bool) $propia['has_meta_capi_token']);
    }

    /**
     * 🔴 E2-CA2. Un PUT sin token (una pantalla que no lo muestra), con el token vacío o sólo con espacios CONSERVA el
     * guardado; un token nuevo lo reemplaza.
     *
     * @group meta
     * @test
     */
    public function un_put_sin_token_conserva_el_guardado()
    {
        $this->guardar_configuracion(['meta_pixel_id' => self::PIXEL, 'meta_capi_token' => self::TOKEN_CAPI])->assertStatus(200);

        $guardado = $this->fila_cruda()->meta_capi_token;
        $this->assertNotEmpty($guardado);

        // Ausente.
        $this->guardar_configuracion(['meta_pixel_id' => self::PIXEL], ['meta_capi_token'])->assertStatus(200);
        $this->assertSame(self::TOKEN_CAPI, Crypt::decryptString($this->fila_cruda()->meta_capi_token), 'Sin la clave conserva.');

        // Vacío.
        $this->guardar_configuracion(['meta_pixel_id' => self::PIXEL, 'meta_capi_token' => ''])->assertStatus(200);
        $this->assertSame(self::TOKEN_CAPI, Crypt::decryptString($this->fila_cruda()->meta_capi_token), 'Vacío conserva.');

        // Null.
        $this->guardar_configuracion(['meta_pixel_id' => self::PIXEL, 'meta_capi_token' => null])->assertStatus(200);
        $this->assertSame(self::TOKEN_CAPI, Crypt::decryptString($this->fila_cruda()->meta_capi_token), 'Null conserva.');

        // Uno nuevo lo reemplaza.
        $this->guardar_configuracion(['meta_pixel_id' => self::PIXEL, 'meta_capi_token' => 'EAAB-otro-token'])->assertStatus(200);
        $this->assertSame('EAAB-otro-token', Crypt::decryptString($this->fila_cruda()->meta_capi_token));
    }

    /**
     * 🔴 E2-CA2. Una pantalla abierta desde antes del deploy (sin ninguna de las claves nuevas) no apaga ni borra lo que
     * el dueño ya cargó: el interruptor, el píxel y el código de prueba se conservan.
     *
     * @group meta
     * @test
     */
    public function un_put_sin_las_claves_nuevas_no_pisa_lo_cargado()
    {
        $this->guardar_configuracion([
            'meta_pixel_id'             => self::PIXEL,
            'meta_eventos_activos'      => true,
            'meta_capi_token'           => self::TOKEN_CAPI,
            'meta_capi_test_event_code' => 'TEST12345',
        ])->assertStatus(200);

        $this->guardar_configuracion([], ['meta_pixel_id', 'meta_eventos_activos', 'meta_capi_token', 'meta_capi_test_event_code', 'has_meta_capi_token'])->assertStatus(200);

        $fila = $this->fila_cruda();

        $this->assertSame(self::PIXEL, $fila->meta_pixel_id);
        $this->assertSame(1, (int) $fila->meta_eventos_activos);
        $this->assertSame('TEST12345', $fila->meta_capi_test_event_code);
        $this->assertSame(self::TOKEN_CAPI, Crypt::decryptString($fila->meta_capi_token));
    }

    /**
     * 🔴 E2-CA2. Se apaga destildando; vaciar el píxel lo borra (queda null, no un texto vacío).
     *
     * @group meta
     * @test
     */
    public function se_apaga_destildando_y_se_borra_el_pixel_vaciandolo()
    {
        $this->guardar_configuracion(['meta_pixel_id' => self::PIXEL, 'meta_eventos_activos' => true])->assertStatus(200);
        $this->assertSame(1, (int) $this->fila_cruda()->meta_eventos_activos);

        $this->guardar_configuracion(['meta_eventos_activos' => false])->assertStatus(200);
        $this->assertSame(0, (int) $this->fila_cruda()->meta_eventos_activos);
        $this->assertSame(self::PIXEL, $this->fila_cruda()->meta_pixel_id, 'Apagar no borra el píxel.');

        $this->guardar_configuracion(['meta_pixel_id' => ''])->assertStatus(200);
        $this->assertNull($this->fila_cruda()->meta_pixel_id);
    }

    /**
     * 🔴 E2-CA2. El id del píxel entra en la dirección que arma tienda-api (`/<pixel>/events`): sólo se guardan dígitos
     * (8 a 20). Cualquier otra cosa se rechaza con 422 y no toca lo guardado.
     *
     * @group meta
     * @test
     */
    public function un_pixel_con_algo_que_no_son_digitos_se_rechaza()
    {
        $this->guardar_configuracion(['meta_pixel_id' => self::PIXEL])->assertStatus(200);

        foreach (['abc', '1234567', '123456789012345678901', '12345678/../me', '1234 5678 9012'] as $malo) {

            $this->guardar_configuracion(['meta_pixel_id' => $malo])->assertStatus(422);

            $this->assertSame(self::PIXEL, $this->fila_cruda()->meta_pixel_id, 'No toca lo guardado con "' . $malo . '".');
        }
    }

    /**
     * 🔴 E2-CA2. El código de eventos de prueba (letras, números, guion y guion bajo, hasta 30) se guarda; algo más largo
     * o con símbolos se rechaza. Vacío lo borra.
     *
     * @group meta
     * @test
     */
    public function el_codigo_de_prueba_se_valida_y_se_puede_borrar()
    {
        $this->guardar_configuracion(['meta_capi_test_event_code' => 'TEST12345'])->assertStatus(200);
        $this->assertSame('TEST12345', $this->fila_cruda()->meta_capi_test_event_code);

        $this->guardar_configuracion(['meta_capi_test_event_code' => str_repeat('A', 31)])->assertStatus(422);
        $this->guardar_configuracion(['meta_capi_test_event_code' => 'TEST 1; DROP'])->assertStatus(422);
        $this->assertSame('TEST12345', $this->fila_cruda()->meta_capi_test_event_code);

        $this->guardar_configuracion(['meta_capi_test_event_code' => ''])->assertStatus(200);
        $this->assertNull($this->fila_cruda()->meta_capi_test_event_code);
    }

    /**
     * 🔴 E2-CA2 (seguridad). El modelo oculta el token y el código de prueba en cualquier serialización, y los demás
     * secretos que ya ocultaba siguen ocultos.
     *
     * @group meta
     * @test
     */
    public function el_modelo_oculta_los_secretos()
    {
        $modelo = new OnlineConfiguration();

        foreach (['meta_capi_token', 'meta_capi_test_event_code', 'mail_password', 'mp_access_token'] as $oculto) {

            $this->assertContains($oculto, $modelo->getHidden(), $oculto . ' va en $hidden.');
        }

        $this->guardar_configuracion(['meta_capi_token' => self::TOKEN_CAPI, 'meta_capi_test_event_code' => 'TEST12345'])->assertStatus(200);

        $serializado = OnlineConfiguration::find($this->configuracion->id)->toArray();

        $this->assertArrayNotHasKey('meta_capi_token', $serializado);
        $this->assertArrayNotHasKey('meta_capi_test_event_code', $serializado);
    }
}
