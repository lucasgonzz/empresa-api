<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\PdfDeVentaPublico\DescargaTestCase;

/**
 * Misión asistente-diario-20261213-b (P3) — el link del PDF del recibo de un pago de cuenta corriente.
 *
 * 🔴 EL CASO REAL (San Cayetano, conversación 83, mensajes 209-216): «Pasame el comprobante en PDF» del Pago N° 2871 de un
 * cliente. `consultar_link_de_pdf` sólo conoce venta y presupuesto; el asistente no tenía cómo y se disculpó, aunque la ruta del
 * recibo (`current-acount/pdf/{id}?t=<token>`) existe y la pantalla ya la comparte.
 *
 * Lo que fija este archivo:
 *  - CA18: `tipo = recibo` + el N° de recibo (`num_receipt`) devuelve el link firmado de ESE pago, que abre sin sesión con el
 *    token y da 404 sin él;
 *  - CA19: si el número se repite en clientes distintos no adivina (lista cada uno con cliente, fecha e importe) y con
 *    `cliente_id` elige; un pago de otro comercio no aparece; un empleado sin `client.index` recibe el mensaje de permiso; el
 *    enum de la tool incluye `recibo`.
 *
 * Extiende DescargaTestCase: rutas reales con su middleware real y controladores de PDF fingidos (el PDF real termina en exit).
 * Nada sale a la red. PHP 7.4.
 *
 * @group chat-ia
 * @group asistente-diario-20261213-b
 */
class P3_Link_del_recibo_de_pago_Test extends DescargaTestCase
{
    /** La base pública de la API de este comercio en el test. */
    const API_URL = 'https://api-p3.comerciocity.com';

    /** El N° de recibo del caso real. */
    const NUMERO = 2871;

    /** @var string|null api_url original del dueño, para restaurarla. */
    protected $api_url_original = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-deepseek-de-prueba-p3', 'app.VPS' => true]);

        $this->api_url_original = $this->dueno->api_url;

        User::where('id', $this->dueno->id)->update(['api_url' => self::API_URL]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['api_url' => $this->api_url_original]);

        parent::tearDown();
    }

    /**
     * Un pago de cuenta corriente de un cliente del comercio indicado, con su N° de recibo.
     *
     * @param  int  $user_id
     * @param  string  $cliente
     * @param  int  $numero
     * @param  float  $importe
     * @param  string  $fecha
     * @return array{credit_account_id: int, current_acount_id: int, client_id: int}
     */
    protected function pago($user_id, $cliente, $numero, $importe, $fecha = '2026-12-09 10:00:00')
    {
        $cc = $this->cuenta_corriente_de($user_id);

        DB::table('clients')->where('id', $cc['client_id'])->update(['name' => $cliente]);

        DB::table('current_acounts')->where('id', $cc['current_acount_id'])->update([
            'status'      => 'pago_from_client',
            'num_receipt' => $numero,
            'haber'       => $importe,
            'created_at'  => $fecha,
            'updated_at'  => $fecha,
        ]);

        return $cc;
    }

    /**
     * Llama a la tool de lectura por el registro real del service, que es como la llama el loop.
     *
     * @param  array  $input
     * @param  \App\Models\User|null  $persona  Quien escribe (el dueño por defecto).
     * @return array
     */
    protected function link_de_pdf(array $input, $persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([
            ['type' => 'tool_use', 'id' => 'toolu_p3', 'name' => 'consultar_link_de_pdf', 'input' => $input],
        ], $conversation);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * CA18 — El recibo N° 2871: link con el id del pago y su token; con el token abre sin sesión y sin él da 404.
     *
     * @test
     */
    public function ca18_el_link_del_recibo_abre_sin_sesion_con_el_token()
    {
        $pago = $this->pago($this->dueno->id, 'GERARDO FLORES', self::NUMERO, 250);

        $respuesta = $this->link_de_pdf(['tipo' => 'recibo', 'numero' => self::NUMERO]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $link = $respuesta['link'];

        $this->assertStringStartsWith(self::API_URL . '/current-acount/pdf/' . $pago['current_acount_id'] . '?t=', $link);

        $ruta = substr($link, strlen(self::API_URL) + 1);

        $this->sin_sesion();

        $this->get($ruta)->assertStatus(200)->assertSee(self::SERVIDA);

        $this->get('current-acount/pdf/' . $pago['current_acount_id'])->assertStatus(404);
    }

    /**
     * CA19 — Dos pagos con el mismo número en clientes distintos: no adivina, los lista; con `cliente_id` elige el de ese cliente.
     *
     * @test
     */
    public function ca19_si_el_numero_se_repite_pregunta_y_con_cliente_id_elige()
    {
        $uno  = $this->pago($this->dueno->id, 'GERARDO FLORES', self::NUMERO, 250, '2026-12-09 10:00:00');
        $otro = $this->pago($this->dueno->id, 'MARTA GUDINO', self::NUMERO, 975, '2026-11-20 16:30:00');

        $dudosa = $this->link_de_pdf(['tipo' => 'recibo', 'numero' => self::NUMERO]);

        $this->assertFalse($dudosa['ok'], json_encode($dudosa, JSON_UNESCAPED_UNICODE));
        $this->assertNull($dudosa['link']);
        $this->assertStringContainsString('GERARDO FLORES', $dudosa['error']);
        $this->assertStringContainsString('MARTA GUDINO', $dudosa['error']);
        $this->assertStringContainsString('250', $dudosa['error']);
        $this->assertStringContainsString('975', $dudosa['error']);

        $elegida = $this->link_de_pdf(['tipo' => 'recibo', 'numero' => self::NUMERO, 'cliente_id' => $otro['client_id']]);

        $this->assertTrue(!empty($elegida['ok']), json_encode($elegida, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('/current-acount/pdf/' . $otro['current_acount_id'] . '?t=', $elegida['link']);
        $this->assertStringNotContainsString('/current-acount/pdf/' . $uno['current_acount_id'] . '?', $elegida['link']);
    }

    /**
     * CA19 — Un pago de OTRO comercio con ese número no aparece: se contesta como «no encontré».
     *
     * @test
     */
    public function ca19_un_recibo_de_otro_comercio_no_se_encuentra()
    {
        $otro_comercio = $this->crear_otro_comercio();

        $this->pago($otro_comercio->id, 'CLIENTE AJENO', self::NUMERO, 500);

        $respuesta = $this->link_de_pdf(['tipo' => 'recibo', 'numero' => self::NUMERO]);

        $this->assertFalse($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertNull($respuesta['link']);
        $this->assertStringContainsString('2871', $respuesta['error']);
        $this->assertStringNotContainsString('CLIENTE AJENO', $respuesta['error']);
    }

    /**
     * CA19 — Un empleado sin el permiso de ver los pagos de clientes (`client.index`) recibe el mensaje de permiso, no el link.
     *
     * @test
     */
    public function ca19_un_empleado_sin_client_index_recibe_el_mensaje_de_permiso()
    {
        $this->pago($this->dueno->id, 'GERARDO FLORES', self::NUMERO, 250);

        $empleado = User::create([
            'name'     => 'Empleado P3',
            'email'    => 'empleado-p3-' . uniqid() . '@test.local',
            'password' => Hash::make('secreto'),
            'owner_id' => $this->dueno->id,
        ]);

        $respuesta = $this->link_de_pdf(['tipo' => 'recibo', 'numero' => self::NUMERO], $empleado);

        $this->assertFalse($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertNull($respuesta['link']);
        $this->assertStringContainsString('permiso', $respuesta['error']);
    }

    /**
     * CA19 — El enum de la tool incluye `recibo` AL FINAL y `cliente_id` es la última propiedad (por el prefijo del caché).
     *
     * @test
     */
    public function ca19_el_schema_de_la_tool_declara_recibo_y_cliente_id_al_final()
    {
        $definicion = null;

        foreach ((new AsistenteIaService())->build_tools(false) as $herramienta) {

            if ($herramienta['name'] === 'consultar_link_de_pdf') {
                $definicion = $herramienta;
            }
        }

        $this->assertNotNull($definicion, 'La tool consultar_link_de_pdf tiene que estar.');

        $this->assertSame(['venta', 'presupuesto', 'recibo'], $definicion['input_schema']['properties']['tipo']['enum']);

        $propiedades = array_keys($definicion['input_schema']['properties']);

        $this->assertSame('cliente_id', end($propiedades));
    }

    /**
     * CA19 (guarda) — Venta y presupuesto siguen como hoy: un tipo que no existe se rechaza igual.
     *
     * @test
     */
    public function ca19_un_tipo_que_no_existe_se_sigue_rechazando()
    {
        $respuesta = $this->link_de_pdf(['tipo' => 'remito', 'numero' => 1]);

        $this->assertFalse($respuesta['ok']);
        $this->assertNull($respuesta['link']);
    }
}
