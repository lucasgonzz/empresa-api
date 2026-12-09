<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaVentaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Discount;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261209, unidad U278 (D3, arrastre del 03/12) — descuento libre («dejalo en $X») en `proponer_venta`.
 *
 * 🔴 EL CASO REAL (03/12): el dueño arregló con el cliente «dejalo en $639.000» sobre una venta de $674.000 y el asistente contestó
 * «cargalo desde Vender > Descuentos»: `proponer_venta` sólo aceptaba un descuento de venta YA CARGADO con ese porcentaje exacto.
 *
 * Contrato (CA17, CA18 del PLAN):
 *  - `descuento_porcentaje` acepta cualquier % (0 < x < 100) y parámetro nuevo `total_final` (el total que pidió el dueño);
 *  - si hay un `Discount` cargado con ese %, se usa (como hoy); si no, con el permiso `sale.discount_surchage.aplicar` se usa el
 *    descuento técnico del dueño «Descuento acordado» (uno solo por dueño, al 0 %) y el % real va en el pivote
 *    `discount_sale.percentage`, así el total de la venta y la cuenta corriente cierran al peso;
 *  - `total_final` → % = (1 − total_final / subtotal) × 100 con 6 decimales; la tarjeta lo muestra antes del sí;
 *  - sin permiso, con `total_final` ≥ subtotal o ≤ 0, o con `total_final` y `descuento_porcentaje` juntos → error sin tarjeta.
 *
 * Corre sobre el fixture de plata (TestingFerreteriaSeeder). Se cobra por «Transferencia» (sin descuento propio del método).
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U278_Descuento_libre_en_venta_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Nombre del descuento técnico del dueño. */
    const NOMBRE_DEL_DESCUENTO_ACORDADO = 'Descuento acordado';

    /** @var User */
    protected $dueno;

    /** @var Article Precio 474.000. */
    protected $heladera;

    /** @var Article Precio 200.000. */
    protected $cocina;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->heladera = Article::create(['name' => 'zz-u278 Heladera', 'user_id' => $this->dueno->id, 'status' => 'active', 'final_price' => 474000, 'cost' => 300000, 'stock' => 50, 'iva_id' => 2]);
        $this->cocina   = Article::create(['name' => 'zz-u278 Cocina', 'user_id' => $this->dueno->id, 'status' => 'active', 'final_price' => 200000, 'cost' => 120000, 'stock' => 50, 'iva_id' => 2]);

        $this->asegurar_caja_abierta($this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO));
    }

    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    /**
     * @param  User  $persona
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion(User $persona)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Vendé una heladera y una cocina zz-u278 por transferencia a la caja efectivo y dejalo en 639.000', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * El input de la venta del caso (1× $474.000 + 1× $200.000 = $674.000) con lo que se agregue (el descuento).
     *
     * @param  array  $extra
     * @return array
     */
    protected function input(array $extra = [])
    {
        return array_merge([
            'items' => [
                ['articulo_id' => $this->heladera->id, 'cantidad' => 1],
                ['articulo_id' => $this->cocina->id, 'cantidad' => 1],
            ],
            'cobro'          => 'contado',
            'metodo_de_pago' => 'Transferencia',
            'caja'           => TestingFerreteriaSeeder::CAJA_EFECTIVO,
        ], $extra);
    }

    /**
     * Propone la venta con el contexto de la conversación (como lo haría HerramientasDeCarga).
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  array  $input
     * @return array
     */
    protected function proponer($conversation, $assistant, array $input)
    {
        return PropuestaVentaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $input);
    }

    /**
     * Confirma la tarjeta por el endpoint real y devuelve la venta creada (anotándola para la limpieza).
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @return Sale
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta.';
        $assistant->estado = 'listo';
        $assistant->save();

        $movimientos_antes = $this->max_id_movimiento_caja();

        $http = $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');

        $this->registrar_movimientos_caja_nuevos($movimientos_antes);

        $this->assertSame(200, $http->getStatusCode(), json_encode($http->json()));

        $venta_id = (int) $http->json('model.resultado.venta_id');

        $this->ventas_creadas_por_escenarios[] = $venta_id;

        return Sale::findOrFail($venta_id);
    }

    /**
     * El valor de un renglón de la tarjeta por su etiqueta.
     *
     * @param  array  $presentacion
     * @param  string  $etiqueta
     * @return string|null
     */
    protected function renglon(array $presentacion, $etiqueta)
    {
        foreach ($presentacion['renglones'] as $renglon) {
            if ($renglon['etiqueta'] === $etiqueta) {
                return $renglon['valor'];
            }
        }

        return null;
    }

    /**
     * Un empleado con el permiso de vender pero SIN el de aplicar descuentos de venta.
     *
     * @return User
     */
    protected function empleado_sin_descuentos()
    {
        $empleado = User::create([
            'name'       => 'zz-u278 Empleado',
            'email'      => 'u278-empleado-' . uniqid() . '@test.local',
            'doc_number' => 'DOC-U278-' . uniqid(),
            'password'   => Hash::make('otra'),
            'owner_id'   => $this->dueno->id,
        ]);

        $permiso = PermissionEmpresa::where('slug', PropuestaVentaIaHelper::PERMISO)->first();

        if (is_null($permiso)) {
            $permiso = PermissionEmpresa::forceCreate(['name' => 'zz-u278 venta', 'slug' => PropuestaVentaIaHelper::PERMISO, 'model_name' => 'sale']);
        }

        $empleado->permissions()->sync([$permiso->id]);
        $empleado->load('permissions');

        return $empleado;
    }

    /**
     * 🔴 CA17 (total_final): «dejalo en $639.000» sobre $674.000 → la tarjeta dice «Descuento acordado 5,19 %» y «Total $639.000»;
     * al confirmar la venta vale 639.000 (±0,01), el pivote `discount_sale.percentage` es ≈ 5,192878 y apunta al descuento técnico
     * «Descuento acordado» del dueño (al 0 %). Hoy el parámetro no existe y la tarjeta sale sin descuento a $674.000.
     *
     * @test
     */
    public function test_ca17_dejalo_en_un_total_aplica_el_descuento_acordado_y_cierra_al_peso()
    {
        list($conversation, $assistant) = $this->conversacion($this->dueno);

        $respuesta = $this->proponer($conversation, $assistant, $this->input(['total_final' => 639000]));

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::findOrFail($respuesta['tarjeta_id']);

        $descuento = (string) $this->renglon($tarjeta->presentacion, 'Descuento');

        $this->assertNotFalse(strpos($descuento, self::NOMBRE_DEL_DESCUENTO_ACORDADO), 'La tarjeta nombra el descuento antes del sí. Salió: «' . $descuento . '»');
        $this->assertNotFalse(strpos($descuento, '5,19 %'), 'Y su porcentaje con dos decimales. Salió: «' . $descuento . '»');
        $this->assertNotFalse(strpos((string) $this->renglon($tarjeta->presentacion, 'Total'), '639.000'), 'El total de la tarjeta es el que pidió el dueño.');
        $this->assertEqualsWithDelta(639000, $tarjeta->datos['payload']['total'], 0.01);

        $venta = $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id']);

        $this->assertEqualsWithDelta(639000, (float) $venta->total, 0.01, 'La venta guardada tiene el total pedido.');

        $pivote = DB::table('discount_sale')->where('sale_id', $venta->id)->first();

        $this->assertNotNull($pivote, 'El descuento queda adjunto a la venta.');
        $this->assertEqualsWithDelta(5.192878, (float) $pivote->percentage, 0.00001, 'El porcentaje REAL va en el pivote.');

        $acordado = Discount::where('user_id', $this->dueno->id)->where('name', self::NOMBRE_DEL_DESCUENTO_ACORDADO)->get();

        $this->assertCount(1, $acordado);
        $this->assertSame((int) $acordado[0]->id, (int) $pivote->discount_id);
        $this->assertEquals(0, $acordado[0]->percentage, 'El descuento técnico es de 0 %: el porcentaje real vive en la venta.');
    }

    /**
     * 🔴 CA17 (porcentaje libre): `descuento_porcentaje: 7.5` sin un descuento de 7,5 % cargado → total 623.450 (674.000 − 7,5 %);
     * una segunda venta con otro porcentaje reusa el MISMO «Descuento acordado» (queda uno solo); y con un `Discount` cargado de
     * 5 % y `descuento_porcentaje: 5` se usa ese, como hoy. Hoy responde «No tenés un descuento de venta del 7,5 %».
     *
     * @test
     */
    public function test_ca17_un_porcentaje_libre_usa_el_descuento_acordado_y_uno_cargado_sigue_ganando()
    {
        list($conversation, $assistant) = $this->conversacion($this->dueno);

        $respuesta = $this->proponer($conversation, $assistant, $this->input(['descuento_porcentaje' => 7.5]));

        $this->assertTrue(!empty($respuesta['ok']), 'Un % libre no se rechaza: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $venta = $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id']);

        $this->assertEqualsWithDelta(623450, (float) $venta->total, 0.01);

        // Otra venta (otro total: el guard anti-duplicado mira cliente, empleado y total) con otro porcentaje libre.
        list($conversation_2, $assistant_2) = $this->conversacion($this->dueno);

        $segunda = $this->proponer($conversation_2, $assistant_2, $this->input(['descuento_porcentaje' => 12.25]));

        $this->assertTrue(!empty($segunda['ok']), json_encode($segunda, JSON_UNESCAPED_UNICODE));

        $this->confirmar($conversation_2, $assistant_2, $segunda['tarjeta_id']);

        $this->assertSame(
            1,
            Discount::where('user_id', $this->dueno->id)->where('name', self::NOMBRE_DEL_DESCUENTO_ACORDADO)->count(),
            'El descuento técnico es uno solo por dueño, aunque se hagan dos ventas.'
        );

        // Uno cargado con ese porcentaje exacto sigue ganando (no se crea otro).
        $cinco = Discount::create(['name' => 'Cinco U278', 'percentage' => 5, 'user_id' => $this->dueno->id]);

        list($conversation_3, $assistant_3) = $this->conversacion($this->dueno);

        $con_cargado = $this->proponer($conversation_3, $assistant_3, $this->input(['descuento_porcentaje' => 5]));

        $this->assertTrue(!empty($con_cargado['ok']), json_encode($con_cargado, JSON_UNESCAPED_UNICODE));

        $payload = AiMessageAction::findOrFail($con_cargado['tarjeta_id'])->datos['payload'];

        $this->assertCount(1, $payload['discounts']);
        $this->assertSame((int) $cinco->id, (int) $payload['discounts'][0]['id'], 'Con un descuento cargado de ese %, se usa ese.');
        $this->assertEqualsWithDelta(640300, $payload['total'], 0.01);
    }

    /**
     * 🔴 CA18 (permiso): un empleado sin `sale.discount_surchage.aplicar` que pide `total_final` recibe el error de permiso y no
     * queda ninguna tarjeta. Hoy el parámetro se ignora y la tarjeta sale sin descuento (a $674.000) sin avisar nada.
     *
     * @test
     */
    public function test_ca18_sin_permiso_de_descuentos_no_hay_tarjeta()
    {
        list($conversation, $assistant) = $this->conversacion($this->empleado_sin_descuentos());

        $respuesta = $this->proponer($conversation, $assistant, $this->input(['total_final' => 639000]));

        $this->assertFalse(!empty($respuesta['ok']), 'Sin el permiso no se arma la tarjeta: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertNotFalse(strpos(mb_strtolower((string) $respuesta['error']), 'permiso'), 'Salió: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, AiMessageAction::where('ai_message_id', $assistant->id)->count());
    }

    /**
     * 🔴 CA18 (rangos y exclusión): `total_final` igual o mayor al subtotal, cero o negativo → error claro; `total_final` junto con
     * `descuento_porcentaje` → error «uno u otro». Ninguno deja tarjeta. Se exige primero el caso feliz para que los cortes no se
     * cumplan por no estar implementado el parámetro.
     *
     * @test
     */
    public function test_ca18_total_final_fuera_de_rango_o_junto_con_el_porcentaje_da_error()
    {
        list($conversation, $assistant) = $this->conversacion($this->dueno);

        $feliz = $this->proponer($conversation, $assistant, $this->input(['total_final' => 639000]));

        $this->assertTrue(!empty($feliz['ok']), 'El caso feliz arma la tarjeta: ' . json_encode($feliz, JSON_UNESCAPED_UNICODE));

        $tarjetas_antes = AiMessageAction::where('ai_message_id', $assistant->id)->count();

        foreach ([674000, 700000, 0, -5] as $total_final) {

            $r = $this->proponer($conversation, $assistant, $this->input(['total_final' => $total_final]));

            $this->assertFalse(!empty($r['ok']), 'total_final ' . $total_final . ' tiene que cortar: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
            $this->assertNotFalse(strpos(mb_strtolower((string) $r['error']), 'total'), 'El error dice qué pasa con el total: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        }

        $junto = $this->proponer($conversation, $assistant, $this->input(['total_final' => 639000, 'descuento_porcentaje' => 5]));

        $this->assertFalse(!empty($junto['ok']), json_encode($junto, JSON_UNESCAPED_UNICODE));
        $this->assertNotFalse(strpos((string) $junto['error'], 'uno u otro'), 'Salió: ' . json_encode($junto, JSON_UNESCAPED_UNICODE));

        $this->assertSame($tarjetas_antes, AiMessageAction::where('ai_message_id', $assistant->id)->count(), 'Ninguno de los cortes dejó tarjeta.');

        // Una propuesta nueva reemplaza a la anterior del mismo mensaje: los cortes no pueden haber tocado la del caso feliz.
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::findOrFail($feliz['tarjeta_id'])->estado_guardado(), 'La tarjeta del caso feliz sigue propuesta.');
    }
}
