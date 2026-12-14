<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaPresupuestoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261211 (K8) — rehacer un presupuesto vencido desde el viejo, reusando sus renglones por id.
 *
 * 🔴 EL CASO REAL (San Blas, conversación 56, mensajes 542-544): el dueño pidió rehacer un presupuesto vencido con artículos de más. El
 * asistente volvió a buscar cada artículo por nombre y pidió nombres que ya estaban en el presupuesto viejo: leer los renglones viejos
 * exigía varias vueltas de `consultar_datos`. Ahora `proponer_presupuesto` acepta `presupuesto_origen` (el número del presupuesto) y
 * copia sus renglones por id, con los precios de hoy.
 *
 * Fixture: presupuesto N° 990025 de «Fulano K8» con «SELLADOR X K8» × 2 y «ARENA K8» × 1 (precios del pivote VIEJOS: 100 y 50), y los
 * artículos con el precio de HOY (1.000 y 500); más «CEMENTO K8» a 3.000 que no estaba.
 *
 * Ningún test sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class K8_Rehacer_presupuesto_desde_otro_Test extends EmpresaTestCase
{
    /** Número del presupuesto del fixture (alto a propósito: ningún presupuesto sembrado choca). */
    const NUMERO = 990025;

    /** @var User */
    protected $dueno;

    /** @var array<int,ExtencionEmpresa> */
    protected $extensiones_enganchadas = [];

    /** @var Client */
    protected $cliente;

    /** @var Article */
    protected $sellador;

    /** @var Article */
    protected $arena;

    /** @var Article */
    protected $cemento;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba-k8']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        foreach (['agentes_ia', PropuestaPresupuestoIaHelper::EXTENSION] as $slug) {

            $extencion = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);

            $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
            $this->extensiones_enganchadas[] = $extencion;
        }

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->actingAs($this->dueno, 'web');

        $this->cliente  = Client::create(['name' => 'Fulano K8', 'user_id' => $this->dueno->id]);
        $this->sellador = $this->crear_articulo_k8('SELLADOR X K8', 1000);
        $this->arena    = $this->crear_articulo_k8('ARENA K8', 500);
        $this->cemento  = $this->crear_articulo_k8('CEMENTO K8', 3000);

        $presupuesto = Budget::create([
            'num'              => self::NUMERO,
            'user_id'          => $this->dueno->id,
            'client_id'        => $this->cliente->id,
            'total'            => 250,
            'budget_status_id' => PropuestaPresupuestoIaHelper::ESTADO_SIN_CONFIRMAR,
            'moneda_id'        => 1,
        ]);

        $presupuesto->articles()->attach($this->sellador->id, ['amount' => 2, 'price' => 100, 'name' => 'SELLADOR X K8']);
        $presupuesto->articles()->attach($this->arena->id, ['amount' => 1, 'price' => 50, 'name' => 'ARENA K8']);
    }

    protected function tearDown(): void
    {
        foreach ($this->extensiones_enganchadas as $extencion) {
            $this->dueno->extencions()->detach($extencion->id);
        }

        parent::tearDown();
    }

    /** Un artículo del dueño con el precio fijo de hoy. */
    protected function crear_articulo_k8($nombre, $precio)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => $precio,
            'cost'        => $precio / 2,
            'stock'       => 100,
            'iva_id'      => 2,
        ]);
    }

    /** Llama a `proponer_presupuesto` por el despacho real y devuelve [conversation, assistant, respuesta]. */
    protected function proponer(array $input)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Rehacé el presupuesto vencido y agregale cemento', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_presupuesto', $input, $conversation, $assistant);

        $cuerpo = json_decode($resultado['content'], true);

        return [$conversation, $assistant, is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultado['content']]];
    }

    /**
     * Los renglones de la tarjeta como [article_id => [amount, price]].
     *
     * @param  int  $tarjeta_id
     * @return array<int, array>
     */
    protected function renglones_de($tarjeta_id)
    {
        $filas = [];

        foreach (AiMessageAction::find($tarjeta_id)->datos['payload']['articles'] as $renglon) {
            $filas[(int) $renglon['id']] = ['amount' => (float) $renglon['amount'], 'price' => (float) $renglon['price']];
        }

        return $filas;
    }

    /**
     * 🔴 CA23 — Con `presupuesto_origen` y un artículo de más por nombre, sin `cliente`: la tarjeta tiene los 3 renglones (los dos del
     * viejo por id y el nuevo), el cliente del viejo, los precios de HOY (no los del pivote) y el aviso «Copiado del presupuesto N°».
     *
     * @test
     */
    public function ca23_rehacer_copia_los_renglones_del_viejo_con_los_precios_de_hoy()
    {
        list(, , $respuesta) = $this->proponer([
            'presupuesto_origen' => self::NUMERO,
            'items'              => [['articulo' => 'CEMENTO K8', 'cantidad' => 2]],
        ]);

        $this->assertTrue(!empty($respuesta['ok']), 'La tarjeta tenía que armarse: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $renglones = $this->renglones_de($respuesta['tarjeta_id']);

        $this->assertCount(3, $renglones, 'Los dos renglones del viejo y el nuevo.');
        $this->assertEqualsWithDelta(2, $renglones[(int) $this->sellador->id]['amount'], 0.001);
        $this->assertEqualsWithDelta(1, $renglones[(int) $this->arena->id]['amount'], 0.001);
        $this->assertEqualsWithDelta(2, $renglones[(int) $this->cemento->id]['amount'], 0.001);
        $this->assertEqualsWithDelta(1000, $renglones[(int) $this->sellador->id]['price'], 0.001, 'El precio es el de hoy, no el del pivote (100).');
        $this->assertEqualsWithDelta(500, $renglones[(int) $this->arena->id]['price'], 0.001);

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame((int) $this->cliente->id, (int) $tarjeta->datos['payload']['client_id'], 'Sin cliente en el pedido se toma el del presupuesto viejo.');
        $this->assertStringContainsString('Copiado del presupuesto N° ' . self::NUMERO, (string) $tarjeta->presentacion['aviso']);
    }

    /**
     * 🔴 CA23 — Si en `items` viene un artículo que ya estaba (por id), gana la cantidad del pedido: ARENA × 5.
     *
     * @test
     */
    public function ca23_la_cantidad_del_pedido_gana_sobre_la_del_viejo()
    {
        list(, , $respuesta) = $this->proponer([
            'presupuesto_origen' => self::NUMERO,
            'items'              => [['articulo_id' => $this->arena->id, 'cantidad' => 5]],
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $renglones = $this->renglones_de($respuesta['tarjeta_id']);

        $this->assertCount(2, $renglones);
        $this->assertEqualsWithDelta(5, $renglones[(int) $this->arena->id]['amount'], 0.001);
        $this->assertEqualsWithDelta(2, $renglones[(int) $this->sellador->id]['amount'], 0.001);
    }

    /**
     * 🔴 CA23 — Un presupuesto que no existe es un error que dice «No encontré el presupuesto N° 999», sin tarjeta.
     *
     * @test
     */
    public function ca23_un_presupuesto_inexistente_es_un_error()
    {
        list($conversation, , $respuesta) = $this->proponer([
            'presupuesto_origen' => 999,
            'cliente'            => $this->cliente->id,
            'items'              => [['articulo' => 'CEMENTO K8', 'cantidad' => 2]],
        ]);

        $this->assertFalse($respuesta['ok']);
        $this->assertStringContainsString('No encontré el presupuesto N° 999', (string) $respuesta['error']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * 🔴 CA23 — El esquema de la herramienta ofrece `presupuesto_origen` y la descripción dice que se usa para rehacer.
     *
     * @test
     */
    public function ca23_el_esquema_ofrece_presupuesto_origen()
    {
        $definicion = null;

        foreach (HerramientasDeCarga::definiciones(true) as $herramienta) {
            if ($herramienta['name'] === 'proponer_presupuesto') {
                $definicion = $herramienta;
            }
        }

        $this->assertNotNull($definicion);
        $this->assertArrayHasKey('presupuesto_origen', $definicion['input_schema']['properties']);
        $this->assertStringContainsString('presupuesto_origen', (string) $definicion['description']);
    }
}
