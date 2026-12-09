<?php

namespace Tests\Feature\WhatsappNumerosDelCliente;

use App\Http\Controllers\Helpers\ClientWhatsappNumberHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Números extra de WhatsApp de un cliente (misión whatsapp-numeros-del-cliente, pedido de Servian):
 * `GET|POST api/client/{client_id}/whatsapp-numbers`. Al mandar un comprobante por WhatsApp a un número
 * distinto del principal, el sistema lo guarda (normalizado, sin repetir) y lo ofrece de nuevo en la lista.
 *
 * Tests de aceptación EN ROJO: la ruta, la tabla `client_whatsapp_numbers` y el helper todavía no existen.
 * Todos arrancan con una aserción sobre la respuesta HTTP de un cliente PROPIO válido, así un 404 de
 * "ruta inexistente" no se confunde con el 404 de aislamiento entre comercios.
 *
 * Todo lo que se siembra va con `DB::table()` y dentro de la transacción de EmpresaTestCase.
 */
class Numeros_extra_del_cliente_Test extends EmpresaTestCase
{
    /** @var int Id del dueño del fixture (USER_ID del .env.testing). */
    const DUENO_ID = 500;

    /** @var string Mismo número, escrito como lo cargaría un usuario. */
    const EXTRA_E164 = '5493515551234';

    /** @return void */
    protected function setUp(): void
    {
        parent::setUp();

        // Ningún test le pega a Pusher si algo dispara un broadcast.
        config(['broadcasting.default' => 'null']);
    }

    /**
     * Un cliente del comercio indicado.
     *
     * @param  int          $user_id  Dueño del cliente.
     * @param  string|null  $phone    Teléfono principal (null = sin teléfono).
     * @return int  Id del cliente.
     */
    protected function cliente_de($user_id, $phone = '1126322965')
    {
        return DB::table('clients')->insertGetId([
            'name'       => 'Cliente whatsapp extra',
            'phone'      => $phone,
            'user_id'    => $user_id,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * Un comercio distinto (dueño, sin owner_id).
     *
     * @return int  Id del usuario.
     */
    protected function otro_comercio_id()
    {
        return DB::table('users')->insertGetId([
            'name'         => 'Otro comercio whatsapp extra',
            'company_name' => 'Otro comercio whatsapp extra',
            'email'        => 'wa-extra-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'status'       => 'commerce',
            'api_url'      => 'https://api-otro-wa.comerciocity.com',
            'created_at'   => Carbon::now(),
            'updated_at'   => Carbon::now(),
        ]);
    }

    /**
     * Un empleado del dueño del fixture.
     *
     * @return \App\Models\User
     */
    protected function empleado_del_dueno()
    {
        $id = DB::table('users')->insertGetId([
            'name'       => 'Empleado whatsapp extra',
            'email'      => 'wa-extra-empleado-' . uniqid() . '@test.local',
            'password'   => Hash::make('secret'),
            'status'     => 'commerce',
            'owner_id'   => self::DUENO_ID,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        return \App\Models\User::find($id);
    }

    /**
     * Filas de números extra de un cliente, en el orden en que se crearon.
     *
     * @param  int  $client_id
     * @return \Illuminate\Support\Collection
     */
    protected function filas_de($client_id)
    {
        return DB::table('client_whatsapp_numbers')->where('client_id', $client_id)->orderBy('id')->get();
    }

    /**
     * CA2: agregar un número lo guarda normalizado, con el dueño del comercio, el autor y el último uso.
     *
     * @test
     */
    public function agregar_un_numero_lo_guarda_normalizado_con_dueno_y_autor()
    {
        $client_id = $this->cliente_de(self::DUENO_ID);

        $respuesta = $this->postJson('api/client/' . $client_id . '/whatsapp-numbers', ['phone' => '+54 9 351 555-1234']);

        $respuesta->assertStatus(201);
        $this->assertSame(self::EXTRA_E164, $respuesta->json('model.phone'));
        $this->assertSame($client_id, $respuesta->json('model.client_id'));

        $filas = $this->filas_de($client_id);
        $this->assertCount(1, $filas);
        $this->assertSame(self::EXTRA_E164, $filas[0]->phone);
        $this->assertEquals(self::DUENO_ID, $filas[0]->user_id);
        $this->assertEquals(self::DUENO_ID, $filas[0]->created_by_user_id);
        $this->assertNotNull($filas[0]->last_used_at);
    }

    /**
     * CA3: la lista viene por último uso (el más nuevo primero) y usar uno viejo lo sube.
     *
     * @test
     */
    public function la_lista_viene_por_ultimo_uso_y_usar_uno_lo_sube()
    {
        $client_id = $this->cliente_de(self::DUENO_ID);
        $url = 'api/client/' . $client_id . '/whatsapp-numbers';

        $this->postJson($url, ['phone' => '351 555 1234'])->assertStatus(201);
        $this->postJson($url, ['phone' => '341 444 5678'])->assertStatus(201);

        // El segundo se agregó después: va primero.
        $lista = $this->getJson($url);
        $lista->assertStatus(200);
        $this->assertSame(['5493414445678', self::EXTRA_E164], array_column($lista->json('models'), 'phone'));

        // Hacemos viejo el primero a mano (los dos se crearon en el mismo segundo) y lo volvemos a usar.
        DB::table('client_whatsapp_numbers')->where('client_id', $client_id)->where('phone', self::EXTRA_E164)
            ->update(['last_used_at' => Carbon::now()->subDays(2)]);
        DB::table('client_whatsapp_numbers')->where('client_id', $client_id)->where('phone', '5493414445678')
            ->update(['last_used_at' => Carbon::now()->subDay()]);

        $viejo = DB::table('client_whatsapp_numbers')->where('client_id', $client_id)->where('phone', self::EXTRA_E164)->value('last_used_at');

        $this->postJson($url, ['phone' => self::EXTRA_E164])->assertStatus(200);

        $nuevo = DB::table('client_whatsapp_numbers')->where('client_id', $client_id)->where('phone', self::EXTRA_E164)->value('last_used_at');
        $this->assertTrue(Carbon::parse($nuevo)->gt(Carbon::parse($viejo)), 'Usar un número tiene que subir su last_used_at.');

        $lista = $this->getJson($url);
        $this->assertSame([self::EXTRA_E164, '5493414445678'], array_column($lista->json('models'), 'phone'));
    }

    /**
     * CA4: el mismo número escrito de cuatro formas deja UNA fila; la primera responde 201 y las
     * siguientes 200 (sólo cambian el último uso).
     *
     * @test
     */
    public function el_mismo_numero_en_cuatro_formatos_queda_en_una_fila()
    {
        $client_id = $this->cliente_de(self::DUENO_ID);
        $url = 'api/client/' . $client_id . '/whatsapp-numbers';

        $this->postJson($url, ['phone' => '351 555 1234'])->assertStatus(201);

        foreach (['+54 9 351 555-1234', '0351 15 555-1234', self::EXTRA_E164] as $formato) {
            $respuesta = $this->postJson($url, ['phone' => $formato]);
            $respuesta->assertStatus(200);
            $this->assertSame(self::EXTRA_E164, $respuesta->json('model.phone'), 'Formato: ' . $formato);
        }

        $filas = $this->filas_de($client_id);
        $this->assertCount(1, $filas, 'Los cuatro formatos son el mismo número: una sola fila.');
        $this->assertSame(self::EXTRA_E164, $filas[0]->phone);
    }

    /**
     * CA4: el teléfono principal del cliente (aunque llegue con otro formato) no se guarda como extra:
     * 200 con `model: null` e `is_main_phone: true`.
     *
     * @test
     */
    public function el_numero_principal_no_se_guarda_como_extra()
    {
        $client_id = $this->cliente_de(self::DUENO_ID, '1126322965');

        $respuesta = $this->postJson('api/client/' . $client_id . '/whatsapp-numbers', ['phone' => '+54 9 11 2632-2965']);

        $respuesta->assertStatus(200);
        $respuesta->assertJson(['model' => null, 'is_main_phone' => true]);
        $this->assertCount(0, $this->filas_de($client_id));
    }

    /**
     * CA6: un cliente sin teléfono acepta un número nuevo y lo guarda.
     *
     * @test
     */
    public function cliente_sin_telefono_acepta_un_numero_nuevo()
    {
        $client_id = $this->cliente_de(self::DUENO_ID, null);

        $respuesta = $this->postJson('api/client/' . $client_id . '/whatsapp-numbers', ['phone' => '3515551234']);

        $respuesta->assertStatus(201);
        $this->assertSame(self::EXTRA_E164, $respuesta->json('model.phone'));

        $filas = $this->filas_de($client_id);
        $this->assertCount(1, $filas);
        $this->assertSame(self::EXTRA_E164, $filas[0]->phone);
    }

    /**
     * CA8: un cliente de otro comercio, uno inexistente, uno borrado y un id raro dan el mismo 404, sin
     * dejar filas (ni al listar ni al agregar). El cliente propio, en cambio, responde 200.
     *
     * @test
     */
    public function cliente_de_otro_comercio_inexistente_o_id_raro_da_el_mismo_404_sin_filas()
    {
        $propio_id = $this->cliente_de(self::DUENO_ID);
        $this->getJson('api/client/' . $propio_id . '/whatsapp-numbers')->assertStatus(200);

        $ajeno_id = $this->cliente_de($this->otro_comercio_id());
        $borrado_id = $this->cliente_de(self::DUENO_ID);
        DB::table('clients')->where('id', $borrado_id)->update(['deleted_at' => Carbon::now()]);

        $ids = [$ajeno_id, 999999999, $borrado_id, $ajeno_id . 'abc'];

        $referencia = $this->getJson('api/client/' . $ajeno_id . '/whatsapp-numbers');
        $referencia->assertStatus(404);
        $referencia->assertJson(['message' => 'No encontrado.']);

        foreach ($ids as $id) {
            $get = $this->getJson('api/client/' . $id . '/whatsapp-numbers');
            $post = $this->postJson('api/client/' . $id . '/whatsapp-numbers', ['phone' => '3515551234']);

            $get->assertStatus(404);
            $post->assertStatus(404);
            $this->assertSame($referencia->getContent(), $get->getContent(), 'GET con id ' . $id);
            $this->assertSame($referencia->getContent(), $post->getContent(), 'POST con id ' . $id);
        }

        $this->assertSame(0, DB::table('client_whatsapp_numbers')->count(), 'Un 404 no puede dejar ninguna fila.');
    }

    /**
     * CA8: un empleado del comercio lista y agrega; la fila queda con el dueño como `user_id` y el
     * empleado como `created_by_user_id`.
     *
     * @test
     */
    public function el_empleado_lista_y_agrega_con_el_dueno_como_user_id()
    {
        $client_id = $this->cliente_de(self::DUENO_ID);
        $empleado = $this->empleado_del_dueno();

        $this->app['auth']->forgetGuards();
        $this->actingAs($empleado, 'web');

        $url = 'api/client/' . $client_id . '/whatsapp-numbers';

        $this->getJson($url)->assertStatus(200);
        $this->postJson($url, ['phone' => '3515551234'])->assertStatus(201);

        $filas = $this->filas_de($client_id);
        $this->assertCount(1, $filas);
        $this->assertEquals(self::DUENO_ID, $filas[0]->user_id);
        $this->assertEquals($empleado->id, $filas[0]->created_by_user_id);
    }

    /**
     * CA8: sin sesión, 401 en las dos rutas (y sin filas).
     *
     * @test
     */
    public function sin_sesion_da_401()
    {
        $client_id = $this->cliente_de(self::DUENO_ID);
        $url = 'api/client/' . $client_id . '/whatsapp-numbers';

        // Con sesión la ruta existe: así el 401 de abajo no puede ser un 404 disfrazado.
        $this->getJson($url)->assertStatus(200);

        $this->app['auth']->forgetGuards();

        $this->getJson($url)->assertStatus(401);
        $this->postJson($url, ['phone' => '3515551234'])->assertStatus(401);

        $this->assertSame(0, DB::table('client_whatsapp_numbers')->count());
    }

    /**
     * CA9: un número que no se puede normalizar (`123`, `abc`, vacío, fijo sin área) da 422 con mensaje y
     * no deja fila. Un número válido del mismo cliente sí entra (la ruta existe).
     *
     * @test
     */
    public function numero_invalido_da_422_sin_fila()
    {
        $client_id = $this->cliente_de(self::DUENO_ID);
        $url = 'api/client/' . $client_id . '/whatsapp-numbers';

        $this->postJson($url, ['phone' => '3515551234'])->assertStatus(201);
        DB::table('client_whatsapp_numbers')->where('client_id', $client_id)->delete();

        foreach (['123', 'abc', '', '15 622139'] as $invalido) {
            $respuesta = $this->postJson($url, ['phone' => $invalido]);

            $respuesta->assertStatus(422);
            $respuesta->assertJson(['message' => 'El número no es válido para WhatsApp.']);
        }

        // Sin el campo `phone` también.
        $this->postJson($url, [])->assertStatus(422);

        $this->assertCount(0, $this->filas_de($client_id));
    }

    /**
     * CA4/CA9: `normalize_phone` unifica los formatos argentinos, acepta internacionales de 11 a 15
     * dígitos (`+598 99 123 456` → `59899123456`) y devuelve null para lo que no es confiable.
     *
     * @test
     */
    public function normalize_phone_unifica_formatos_y_acepta_internacionales()
    {
        $this->assertTrue(
            class_exists(ClientWhatsappNumberHelper::class),
            'Falta App\Http\Controllers\Helpers\ClientWhatsappNumberHelper.'
        );

        foreach (['11 2632-2965', '+54 9 11 2632 2965', '011 15 2632-2965', '5491126322965'] as $formato) {
            $this->assertSame('5491126322965', ClientWhatsappNumberHelper::normalize_phone($formato), $formato);
        }

        $this->assertSame('59899123456', ClientWhatsappNumberHelper::normalize_phone('+598 99 123 456'));

        foreach (['15 622139', '123', 'abc', '', null, '1234567890123456'] as $invalido) {
            $this->assertNull(ClientWhatsappNumberHelper::normalize_phone($invalido), var_export($invalido, true));
        }
    }
}
