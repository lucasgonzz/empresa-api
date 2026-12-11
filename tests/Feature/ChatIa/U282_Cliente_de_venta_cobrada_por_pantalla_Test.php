<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeAccionesDePantallaIaHelper as Catalogo;
use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Models\AfipTicket;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\ArticlePurchase;
use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;

/**
 * Misión venta-cobrada-cambiar-cliente, CA10 y CA11 — el ASISTENTE y el cliente de una venta ya cobrada.
 *
 * EL CASO REAL (Ferre Total, venta N° 66040). El dueño le pidió al asistente «agregarle un cliente que me
 * olvidé» a una venta cobrada en caja. El asistente propuso `PUT api/sale/{sale}`, la tarjeta se armó, el
 * dueño la confirmó y recién ahí llegó el rechazo: «La venta ya movio una caja y no se puede modificar».
 * Una tarjeta que se sabe que va a fallar no se arma: la persona se entera ANTES.
 *
 * Lo que se fija:
 *  - CA10: proponer `PUT api/sale/{sale}` sobre una venta que ya movió una caja NO deja tarjeta: devuelve
 *    `ok: false` con el motivo y, como el cambio de cliente sí se puede, le indica al modelo el camino
 *    (`PUT api/sale/{sale_id}/client`); y proponer ese camino sobre una venta a cuenta corriente o ya
 *    facturada tampoco deja tarjeta y explica el motivo de cada una;
 *  - CA11: el caso feliz. En «directo» el cambio de cliente igual SIEMPRE se confirma (el cliente se elige
 *    por nombre y un homónimo mal elegido no se ejecuta solo), la venta no cambia hasta el clic y al
 *    confirmar cambia SÓLO el cliente; y el catálogo trae la acción con su flag e indicaciones.
 *
 * 🔴 Sin red. PHP 7.4.
 *
 * @group chat-ia
 */
class U282_Cliente_de_venta_cobrada_por_pantalla_Test extends EmpresaTestCase
{
    use EscenariosDePlata;
    use OtorgaAgentesIa;

    /** Monto de la venta de la escena. */
    const MONTO = 1000;

    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Nunca la clave real del .env.testing: este archivo no sale a la red.
        config(['services.deepseek.api_key' => 'clave-de-prueba-u282']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $this->otorgar_agentes_ia($this->dueno);

        // En «cauteloso» toda propuesta deja tarjeta salvo que se la frene antes: lo que prueban los CA10.
        User::where('id', $this->dueno->id)->update(['agente_confianza' => ConfianzaDelAgenteIaHelper::CAUTELOSO]);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        Catalogo::olvidar();
    }

    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Escena
    // ---------------------------------------------------------------------

    /**
     * El cliente B del escenario: al que se le quiere pasar la venta.
     *
     * @return \App\Models\Client
     */
    protected function cliente_b()
    {
        return $this->resolver_cliente_por_nombre(TestingFerreteriaSeeder::CLIENTE_EXENTO);
    }

    /**
     * El renglón de la venta: el artículo centinela del fixture.
     *
     * @return array
     */
    protected function renglon()
    {
        $articulo = \App\Models\Article::where('name', TestingFerreteriaSeeder::ARTICULO_CENTINELA)
                                        ->where('user_id', $this->dueno->id)
                                        ->first();

        if (is_null($articulo)) {
            $this->fail('No existe el artículo "' . TestingFerreteriaSeeder::ARTICULO_CENTINELA . '" en el fixture.');
        }

        return ['is_article' => true, 'id' => $articulo->id, 'price_vender' => self::MONTO, 'amount' => 1];
    }

    /**
     * Una venta de contado SIN cliente, cobrada en la Caja Efectivo por el endpoint real: movió una caja
     * (`sales.caja_id`), como la del caso 66040.
     *
     * @return \App\Models\Sale
     */
    protected function venta_cobrada_sin_cliente()
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            self::MONTO,
            [
                'client_id' => null,
                'items'     => [$this->renglon()],
                'caja_id'   => $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO)->id,
            ]
        );

        $this->assertGreaterThan(0, (int) $venta->caja_id, 'La venta de la escena tiene que haber movido una caja.');

        return $venta;
    }

    /**
     * Una venta a cuenta corriente del cliente, por el endpoint real (con su débito, sin caja).
     *
     * @param  \App\Models\Client  $cliente
     * @return \App\Models\Sale
     */
    protected function venta_a_cuenta_corriente($cliente)
    {
        CreditAccountHelper::crear_credit_accounts('client', $cliente->id, $this->dueno->id);

        $this->avanzar_reloj_de_ventas();

        $response = $this->postJson('api/sale', [
            'client_id'                  => $cliente->id,
            'address_id'                 => null,
            'save_current_acount'        => 1,
            'omitir_en_cuenta_corriente' => 0,
            'to_check'                   => 0,
            'discounts_in_services'      => 1,
            'surchages_in_services'      => 1,
            'employee_id'                => null,
            'sub_total'                  => self::MONTO,
            'total'                      => self::MONTO,
            'terminada'                  => 1,
            'seller_id'                  => null,
            'cantidad_cuotas'            => null,
            'cuota_descuento'            => 0,
            'cuota_recargo'              => 0,
            'caja_id'                    => null,
            'afip_tipo_comprobante_id'   => null,
            'descuento'                  => 0,
            'moneda_id'                  => 1,
            'discounts'                  => [],
            'surchages'                  => [],
            'items'                      => [$this->renglon()],
        ]);

        $venta_id = $this->extraer_id_de_respuesta($response, 'api/sale');

        $this->ventas_creadas_por_escenarios[] = $venta_id;

        $venta = Sale::find($venta_id);

        $this->assertNotNull(CurrentAcount::where('sale_id', $venta->id)->first(), 'Precondición: la venta dejó su débito.');

        return $venta;
    }

    /**
     * Conversación del dueño con su mensaje del asistente «pendiente» y las acciones habilitadas.
     *
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Agregale un cliente a la venta que me olvidé',
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Propone una acción de pantalla por el mismo camino que el loop del servicio.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $ruta
     * @param  array  $parametros
     * @param  array  $cuerpo
     * @param  string  $descripcion
     * @return array  La respuesta de la herramienta, decodificada.
     */
    protected function proponer($conversation, $assistant, $ruta, array $parametros, array $cuerpo, $descripcion)
    {
        $resultado = HerramientasDeCarga::ejecutar('proponer_accion_de_pantalla', [
            'metodo'      => 'PUT',
            'ruta'        => $ruta,
            'parametros'  => $parametros,
            'cuerpo'      => $cuerpo,
            'descripcion' => $descripcion,
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Confirma la tarjeta por el endpoint de la pantalla (el mensaje pasa a listo antes: la SPA recién
     * ahí la muestra).
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * La fila cruda de `sales`.
     *
     * @param  int  $sale_id
     * @return array
     */
    protected function foto_de_la_venta($sale_id)
    {
        return (array) DB::table('sales')->where('id', $sale_id)->first();
    }

    /**
     * Afirma que la propuesta se frenó ANTES de armar la tarjeta: `ok` falso, 0 tarjetas en la
     * conversación y la venta sin cambios.
     *
     * @param  array  $respuesta
     * @param  AiConversation  $conversation
     * @param  int  $sale_id
     * @param  array  $foto_antes
     * @return void
     */
    protected function assert_sin_tarjeta($respuesta, $conversation, $sale_id, $foto_antes)
    {
        $this->assertFalse(!empty($respuesta['ok']), 'Una propuesta que se sabe rechazada no tiene que dejar tarjeta: ' . json_encode($respuesta));
        $this->assertSame(
            0,
            AiMessageAction::where('ai_conversation_id', $conversation->id)->count(),
            'No tiene que quedar ninguna tarjeta en la conversación.'
        );
        $this->assertEquals($foto_antes, $this->foto_de_la_venta($sale_id), 'La venta no cambia.');
    }

    // ---------------------------------------------------------------------
    // CA10 — el asistente explica ANTES de armar la tarjeta
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA10.a: editar por pantalla (`PUT api/sale/{sale}`) una venta que ya movió una caja no deja
     * tarjeta. El error trae el motivo de la regla general y, como el cliente sí se puede cambiar, el
     * camino para el modelo: `PUT api/sale/{sale_id}/client`. Es el caso 66040 sin el rechazo tardío.
     *
     * @test
     */
    public function editar_una_venta_con_caja_no_deja_tarjeta_y_ofrece_el_camino()
    {
        $venta = $this->venta_cobrada_sin_cliente();

        $antes = $this->foto_de_la_venta($venta->id);

        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->proponer(
            $conversation,
            $assistant,
            'api/sale/{sale}',
            ['sale' => (int) $venta->id],
            ['client_id' => (int) $this->cliente_b()->id],
            'Agregarle el cliente a la venta'
        );

        $this->assert_sin_tarjeta($respuesta, $conversation, $venta->id, $antes);

        $this->assertStringContainsString('movio una caja', (string) $respuesta['error'], json_encode($respuesta));
        $this->assertStringContainsString('api/sale/{sale_id}/client', (string) $respuesta['error'], 'El error le indica al modelo el camino acotado del cliente.');
    }

    /**
     * 🔴 CA10.b: proponer el cambio de cliente de una venta a cuenta corriente no deja tarjeta y dice por
     * qué (la deuda es del cliente), en lugar de dejar que falle al confirmar.
     *
     * @test
     */
    public function cambiar_cliente_de_venta_a_cuenta_corriente_no_deja_tarjeta()
    {
        $venta = $this->venta_a_cuenta_corriente($this->resolver_cliente_por_nombre(TestingFerreteriaSeeder::CLIENTE_CC));

        $antes = $this->foto_de_la_venta($venta->id);

        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->proponer(
            $conversation,
            $assistant,
            'api/sale/{sale_id}/client',
            ['sale_id' => (int) $venta->id],
            ['client_id' => (int) $this->cliente_b()->id],
            'Cambiar el cliente de la venta'
        );

        $this->assert_sin_tarjeta($respuesta, $conversation, $venta->id, $antes);

        $this->assertStringContainsString('La venta está en la cuenta corriente del cliente', (string) $respuesta['error'], json_encode($respuesta));
    }

    /**
     * 🔴 CA10.c: lo mismo con una venta ya facturada (ARCA con CAE): sin tarjeta y con el motivo.
     *
     * @test
     */
    public function cambiar_cliente_de_venta_facturada_no_deja_tarjeta()
    {
        $venta = $this->venta_cobrada_sin_cliente();

        AfipTicket::create([
            'sale_id'            => $venta->id,
            'resultado'          => 'A',
            'importe_total'      => $venta->total,
            'afip_fecha_emision' => date('Y-m-d'),
            'cbte_numero'        => (string) $venta->id,
            'cbte_letra'         => 'B',
            'cbte_tipo'          => 6,
            'cuit_negocio'       => '20000000000',
            'cae'                => '12345678901234',
        ]);

        $antes = $this->foto_de_la_venta($venta->id);

        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->proponer(
            $conversation,
            $assistant,
            'api/sale/{sale_id}/client',
            ['sale_id' => (int) $venta->id],
            ['client_id' => (int) $this->cliente_b()->id],
            'Cambiar el cliente de la venta'
        );

        $this->assert_sin_tarjeta($respuesta, $conversation, $venta->id, $antes);

        $this->assertStringContainsString('La venta ya fue facturada', (string) $respuesta['error'], json_encode($respuesta));
    }

    // ---------------------------------------------------------------------
    // CA11 — el caso feliz
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA11.a: en «directo» el cambio de cliente de una venta cobrada sigue dejando tarjeta (el cliente
     * se elige por nombre: un homónimo mal elegido no se ejecuta solo); la venta no cambia hasta el clic y
     * al confirmar cambia SÓLO el cliente (la caja y los importes quedan como estaban).
     *
     * @test
     */
    public function cambiar_cliente_siempre_confirma_y_al_confirmar_cambia_solo_el_cliente()
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => ConfianzaDelAgenteIaHelper::DIRECTO]);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $venta = $this->venta_cobrada_sin_cliente();

        $cliente_b = $this->cliente_b();

        $antes = $this->foto_de_la_venta($venta->id);
        $antes_caja = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->proponer(
            $conversation,
            $assistant,
            'api/sale/{sale_id}/client',
            ['sale_id' => (int) $venta->id],
            ['client_id' => (int) $cliente_b->id],
            'Agregarle el cliente a la venta'
        );

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertArrayNotHasKey('estado', $respuesta, 'Una respuesta con "estado" es la de la auto-ejecución: el cambio se hizo solo en "directo".');
        $this->assertTrue($respuesta['requiere_confirmacion'], 'El cambio de cliente siempre se confirma.');

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado_guardado());
        $this->assertEquals($antes, $this->foto_de_la_venta($venta->id), 'Hasta el clic la venta no cambia.');

        // El clic.
        $confirmacion = $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id']);

        $confirmacion->assertStatus(200);

        $despues = $this->foto_de_la_venta($venta->id);

        $this->assertSame($cliente_b->id, (int) $despues['client_id']);
        $this->assertSame(1, (int) $despues['omitir_en_cuenta_corriente']);
        $this->assertEqualsWithDelta((float) $antes['total'], (float) $despues['total'], 0.001);
        $this->assertSame((int) $antes['caja_id'], (int) $despues['caja_id']);
        $this->assertSame([$cliente_b->id], array_values(array_unique(ArticlePurchase::where('sale_id', $venta->id)->pluck('client_id')->all())));

        $this->assertEqualsWithDelta(
            $antes_caja['saldo_contable'],
            $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'],
            0.01,
            'La caja no se mueve.'
        );
    }

    /**
     * 🔴 CA11.b: el catálogo de acciones de pantalla trae la ruta nueva, apuntando a su método, con la
     * marca de «siempre confirma» y las indicaciones que le dicen al modelo cuándo sirve.
     *
     * @test
     */
    public function el_catalogo_trae_la_ruta_con_indicaciones()
    {
        $declaracion = Catalogo::declaracion('PUT', 'api/sale/{sale_id}/client');

        $this->assertNotNull($declaracion, 'La ruta nueva tiene que estar en el catálogo de acciones de pantalla.');
        $this->assertSame('SaleController@update_client', $declaracion['accion']);
        $this->assertTrue($declaracion['siempre_confirma']);
        $this->assertNotEmpty($declaracion['motivo_confirmacion']);
        $this->assertNotEmpty($declaracion['indicaciones']);
        $this->assertStringContainsString('client_id', $declaracion['indicaciones']);
    }
}
